<?php

declare(strict_types=1);

require __DIR__ . '/../app/storage.php';
require __DIR__ . '/socket.php';

function request(string $path, mixed $body = null, string $cookie = '', int $expected = 200, bool $raw = false): mixed
{
    $curl = curl_init('http://127.0.0.1:18080/api/' . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => $cookie, CURLOPT_TIMEOUT => 10]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        if (is_array($body) && isset($body['photo'])) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        } else {
            curl_setopt($curl, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($curl, CURLOPT_POSTFIELDS, is_string($body) ? $body : json($body));
        }
    }
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response === false || $status !== $expected) {
        throw new RuntimeException($path . ' expected ' . $expected . ', got ' . $status . ' ' . curl_error($curl));
    }
    $header = substr($response, 0, curl_getinfo($curl, CURLINFO_HEADER_SIZE));
    $body = substr($response, strlen($header));
    if ($raw) {
        return $body;
    }
    $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    if ($cookie === '' && preg_match('/Set-Cookie: (studio_18080=[^;]+)/i', $header, $match)) {
        $decoded['cookie'] = $match[1];
    }
    return $decoded;
}

function expect(bool $result, string $description): void
{
    if (!$result) {
        throw new RuntimeException($description);
    }
}

function waitFor(string $cookie, int $operation, string $status, string $studio = ''): array
{
    $path = $studio === '' ? 'state' : 'state?studio=' . $studio;
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $state = request($path, cookie: $cookie);
        foreach ($state['operations'] as $candidate) {
            if ($candidate['id'] === $operation && $candidate['status'] === $status) {
                return $state;
            }
        }
        usleep(100_000);
    }
    throw new RuntimeException("Operation $operation did not reach $status");
}

function waitForReview(string $cookie, string $target, int $version): array
{
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $state = request('state' . $target, cookie: $cookie);
        foreach ($state['messages'] as $message) {
            if ($message['reviewed_version'] === $version) return $message;
        }
        usleep(100_000);
    }
    throw new RuntimeException("Version $version did not receive a review");
}

function simultaneousSubmissions(array $body, string $cookie): array
{
    $multi = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 2; $i++) {
        $handle = curl_init('http://127.0.0.1:18080/api/operations');
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => $cookie, CURLOPT_TIMEOUT => 10,
            CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json($body)]);
        curl_multi_add_handle($multi, $handle);
        $handles[] = $handle;
    }
    do {
        $result = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 0.1);
        }
    } while ($result === CURLM_OK && $running);
    expect($result === CURLM_OK, 'Concurrent HTTP requests did not finish');
    $ids = [];
    foreach ($handles as $handle) {
        expect(curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 202, 'Concurrent submission should be accepted');
        $ids[] = json_decode(curl_multi_getcontent($handle), true, flags: JSON_THROW_ON_ERROR)['id'];
        curl_multi_remove_handle($multi, $handle);
    }
    curl_multi_close($multi);
    return $ids;
}

function writeFlatPng(string $path, int $width, int $height): void
{
    $chunk = static fn(string $type, string $body): string => pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));
    $encoder = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 1]);
    $row = str_repeat("\0", 1 + $width * 3);
    $pixels = '';
    for ($y = 0; $y < $height; $y++) {
        $pixels .= deflate_add($encoder, $row, $y + 1 === $height ? ZLIB_FINISH : ZLIB_NO_FLUSH);
    }
    file_put_contents($path, "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNC5', $width, $height, 8, 2, 0, 0, 0))
        . $chunk('IDAT', $pixels) . $chunk('IEND', ''));
}

$photo = dataDirectory() . '/fixture.png';
file_put_contents($photo, file_get_contents('http://127.0.0.1:18081/fixture.png'));
$cookie = request('state')['cookie'];
$other = request('state')['cookie'];
$truncated = dataDirectory() . '/truncated.png';
file_put_contents($truncated, substr(file_get_contents($photo), 0, 33));
request('source', ['photo' => new CURLFile($truncated, 'image/png')], $cookie, 422);
expect(request('state', cookie: $cookie)['source'] === null, 'Broken upload must not take the source slot');
$oversized = dataDirectory() . '/oversized.png';
$handle = fopen($oversized, 'wb');
ftruncate($handle, 12 * 1024 * 1024);
fclose($handle);
request('source', ['photo' => new CURLFile($oversized, 'image/png')], $cookie, 413);
expect(request('state', cookie: $cookie)['source'] === null, 'Oversized upload must not take the source slot');
request('operations', '{invalid', $cookie, 400);
request('operations', '{"extra":"' . str_repeat('a', 32_768) . '"}', $cookie, 413);

$sample = imagecreatefrompng($photo);
foreach (['jpeg' => 'imagejpeg', 'webp' => 'imagewebp'] as $format => $encode) {
    $path = dataDirectory() . '/fixture.' . $format;
    expect($encode($sample, $path), "Fixture could not encode $format");
    $formatCookie = request('state')['cookie'];
    request('source', ['photo' => new CURLFile($path, 'image/' . $format)], $formatCookie);
    expect(request('image?version=source', cookie: $formatCookie, raw: true) === file_get_contents($path), "Valid $format must be stored intact");
}
foreach ([8000 => 200, 8001 => 422] as $width => $status) {
    $path = dataDirectory() . '/pixel-boundary.png';
    writeFlatPng($path, $width, 5000);
    $largeCookie = request('state')['cookie'];
    $uploaded = request('source', ['photo' => new CURLFile($path, 'image/png')], $largeCookie, $status);
    if ($status === 200) {
        expect($uploaded['source'] !== null, 'A decodable image at exactly 40 megapixels must be accepted');
    } else {
        expect(request('state', cookie: $largeCookie)['source'] === null, 'Image above 40 megapixels must not take the source slot');
    }
}

request('source', ['photo' => new CURLFile($photo, 'image/png')], $cookie);
request('source', ['photo' => new CURLFile($photo, 'image/png')], $cookie, 409);
$body = ['request_id' => '00000000-0000-4000-a000-000000000001', 'kind' => 'generate', 'settings' => ['type' => 'catalog', 'scene' => 'white', 'format' => '1:1']];
$invalid = array_replace_recursive($body, ['settings' => ['scene' => 'window']]);
request('operations', $invalid, $cookie, 422);
request('operations', array_replace_recursive($body, ['settings' => ['scene' => 'custom']]), $cookie, 422);
[$operation, $duplicate] = simultaneousSubmissions($body, $cookie);
expect($operation === $duplicate, 'Concurrent submissions should return the same operation');
expect(request('operations', $body, $cookie, 202)['id'] === $operation, 'Identical submission should return the same operation');
request('operations', array_replace_recursive($body, ['settings' => ['scene' => 'gray']]), $cookie, 409);
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === 1 && $state['versions'][0]['parent_id'] === null, 'Expected one catalogue version from the source');
expect((int) query(db(), 'SELECT COUNT(*) FROM provider_requests WHERE operation_id = ?', [$operation])->fetchColumn() === 1, 'Duplicate generation called provider more than once');
$first = $state['versions'][0]['id'];
request('image?version=' . $first, cookie: $other, expected: 404);
expect(substr(request('image?version=source', cookie: $cookie, raw: true), 1, 3) === 'PNG', 'Original must be reachable');

$body['request_id'] = '00000000-0000-4000-a000-000000000002';
$body['settings'] = ['type' => 'interior', 'scene' => 'window', 'format' => '3:4', 'wish' => 'Оставь этикетку читаемой'];
$operation = request('operations', $body, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
$window = $state['versions'][1]['id'];
[$width, $height] = getimagesizefromstring(request('image?version=' . $window, cookie: $cookie, raw: true));
expect($width * 4 === $height * 3, 'Expected portrait image');

$ticket = $state['realtime']['ticket'];
fclose(connectSocket(substr_replace($ticket, str_repeat('0', 64), -64), valid: false));
$secretHash = query(db(), 'SELECT secret_hash FROM studios WHERE id = ?', [$state['studio']])->fetchColumn();
$expiredClaim = $state['studio'] . '.' . (time() - 5);
fclose(connectSocket($expiredClaim . '.' . hash_hmac('sha256', $expiredClaim, $secretHash), valid: false));
$socket = connectSocket($ticket);

$edit = ['request_id' => '00000000-0000-4000-a000-000000000003', 'kind' => 'edit', 'version' => $window, 'command' => 'Долгая правка'];
request('operations', $edit, $other, 404);
$operation = request('operations', $edit, $cookie, 202)['id'];
waitFor($cookie, $operation, 'running');
expect(request('operations', $edit, $cookie, 202)['id'] === $operation, 'Pending retry should reuse the operation');
request('operations', array_replace($edit, ['version' => $first]), $cookie, 409);
$running = request('state', cookie: $cookie);
expect(count($running['versions']) === 2, 'Existing versions should be available while provider is working');
$event = null;
for ($attempt = 0; $attempt < 8; $attempt++) {
    $candidate = json_decode(socketFrame($socket)['body'], true);
    if ($candidate['id'] === $operation && $candidate['status'] === 'completed') {
        $event = $candidate;
        break;
    }
}
expect(is_array($event), 'Expected completion signal for the edit');
$state = request('state', cookie: $cookie);
$version = $state['versions'][2];
expect(request('image?version=' . $version['id'], cookie: $cookie, raw: true) !== '', 'Completion signal must follow the committed image');
expect($version['parent_id'] === $window && count(array_filter($state['messages'], static fn(array $message): bool => $message['operation_id'] === $operation && $message['reviewed_version'] === null)) === 2,
    'Edit should preserve its parent and create one command and result');
expect((int) query(db(), "SELECT COUNT(*) FROM provider_requests WHERE operation_id = ? AND stage = 'image'", [$operation])->fetchColumn() === 1, 'Expected one edit image call');
fclose($socket);

$edit['request_id'] = '00000000-0000-4000-a000-000000000004';
$edit['command'] = 'Вызвать ошибку';
$operation = request('operations', $edit, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'failed');
expect(count($state['versions']) === 3 && end($state['operations'])['command'] === $edit['command'], 'Failure must retain command and all versions');
fclose(connectSocket($state['realtime']['ticket']));

$edit['request_id'] = '00000000-0000-4000-a000-000000000005';
$edit['command'] = 'Уточнить сцену';
$operation = request('operations', $edit, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'question');
expect(count($state['versions']) === 3 && count(array_filter($state['messages'], static fn(array $message): bool => $message['operation_id'] === $operation && $message['kind'] === 'question')) === 1,
    'Clarification must pause generation');
$answer = ['request_id' => $edit['request_id'], 'answer' => 'Тёплый свет'];
request('answer', $answer, $cookie, 202);
request('answer', $answer, $cookie, 202);
request('answer', array_replace($answer, ['answer' => 'Холодный свет']), $cookie, 409);
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === 4, 'Answer must create one result');

expect((int) query(db(), 'SELECT COUNT(*) FROM provider_requests WHERE usage IS NOT NULL')->fetchColumn() > 0, 'Provider usage should be stored');

$edit['request_id'] = '00000000-0000-4000-a000-000000000006';
$edit['command'] = 'Долгая правка после обрыва';
$socket = connectSocket($state['realtime']['ticket']);
$operation = request('operations', $edit, $cookie, 202)['id'];
waitFor($cookie, $operation, 'running');
fclose($socket);
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === 5, 'HTTP must restore a successful edit whose event was missed');
fclose(connectSocket($state['realtime']['ticket']));

$edit['request_id'] = '00000000-0000-4000-a000-000000000007';
$edit['command'] = 'Как выглядит товар?';
$operation = request('operations', $edit, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === 5, 'A text answer should not create a version');
expect(count(array_filter($state['messages'], static fn(array $message): bool => $message['operation_id'] === $operation && $message['kind'] === 'result')) === 1,
    'A text answer should be saved in chat');
expect((int) query(db(), 'SELECT COUNT(*) FROM agent_requests WHERE stage = ? AND outcome = ? AND usage IS NOT NULL', ['review', 'received'])->fetchColumn() > 0,
    'An independent agent review should be saved and metered');
expect(count(array_filter($state['messages'], static fn(array $message): bool => $message['reviewed_version'] === $first)) === 1, 'A visual comment should be tied to the generated version');

$edit['request_id'] = '00000000-0000-4000-a000-000000000008';
$edit['command'] = 'Встрой красивую надпись «450 мл»';
$operation = request('operations', $edit, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === 6, 'Typography should be rendered in a new image via GPT Image');
$edit['request_id'] = '00000000-0000-4000-a000-000000000009';
$edit['command'] = 'Придумай надпись';
$operation = request('operations', $edit, $cookie, 202)['id'];
waitFor($cookie, $operation, 'failed');
expect((int) query(db(), 'SELECT COUNT(*) FROM provider_requests WHERE operation_id = ?', [$operation])->fetchColumn() === 0, 'Unprovided lettering must never be sent to the image model');

$body = ['request_id' => '00000000-0000-4000-a000-000000000010', 'kind' => 'generate', 'settings' => ['type' => 'catalog', 'scene' => 'custom', 'format' => '1:1', 'color' => '#2468AB']];
$operation = request('operations', $body, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
expect($state['versions'][6]['settings']['color'] === '#2468ab', 'Custom colour must be validated and persisted with the version');
request('version-visibility', ['version' => $window, 'removed' => true], $other, 404);
$state = request('version-visibility', ['version' => $window, 'removed' => true], $cookie);
expect($state['removed'][0]['id'] === $window && count($state['versions']) === 6, 'Removed version must be hidden and restorable');
expect($state['versions'][1]['parent_id'] === $window && $state['versions'][1]['number'] === 3, 'Removing a parent should keep the child and its number');
request('image?version=' . $window, cookie: $cookie, expected: 404);
$state = request('version-visibility', ['version' => $window, 'removed' => false], $cookie);
expect($state['removed'] === [] && $state['versions'][1]['id'] === $window, 'Undo must restore the same version');

$edit['request_id'] = '00000000-0000-4000-a000-000000000011';
$edit['command'] = 'Исход неизвестен';
$operation = request('operations', $edit, $cookie, 202)['id'];
waitFor($cookie, $operation, 'unknown');
expect(request('operations', $edit, $cookie, 202)['id'] === $operation, 'An unconfirmed attempt must remain the source of truth');
request('operations', array_replace($edit, ['request_id' => '00000000-0000-4000-a000-000000000012']), $cookie, 409);

$before = request('state', cookie: $cookie);
$edit['request_id'] = '00000000-0000-4000-a000-000000000013';
$edit['command'] = 'Повреждённый кадр';
$operation = request('operations', $edit, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'failed');
expect(array_column($state['versions'], 'id') === array_column($before['versions'], 'id'), 'Corrupted response must leave all previous versions intact');

$edit['request_id'] = '00000000-0000-4000-a000-000000000014';
$edit['command'] = 'Ошибка сохранения';
db()->exec("CREATE TRIGGER simulate_write_failure BEFORE INSERT ON versions WHEN (SELECT command FROM operations WHERE id = NEW.operation_id) = 'Ошибка сохранения' BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
$files = glob(dataDirectory() . '/images/*');
$operation = request('operations', $edit, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'failed');
expect(array_column($state['versions'], 'id') === array_column($before['versions'], 'id'), 'Failed commit must not show a new version');
expect(glob(dataDirectory() . '/images/*') === $files, 'Failed commit must remove the incomplete image');
$latest = end($state['versions'])['id'];
expect(request('image?version=' . $latest, cookie: $cookie, raw: true) !== '', 'Last good image should still be available for download');

$same = ['version' => $latest, 'removed' => true];
$hidden = request('version-visibility', $same, $cookie);
expect(request('version-visibility', $same, $cookie)['revision'] === $hidden['revision'], 'Repeated deletion must have no additional side effect');
request('image?version=' . $latest, cookie: $cookie, expected: 404);
$same['removed'] = false;
$visible = request('version-visibility', $same, $cookie);
expect(request('version-visibility', $same, $cookie)['revision'] === $visible['revision'], 'Repeated restoration must have no additional side effect');

query(db(), "INSERT INTO operations (studio_id, request_id, kind, parent_id, settings, command, status, updated_at) VALUES (?, ?, 'edit', ?, ?, ?, 'running', unixepoch() - 421)",
    [$state['studio'], '00000000-0000-4000-a000-000000000015', $latest, json(end($state['versions'])['settings']), 'Исполнение прервалось']);
$interrupted = (int) db()->lastInsertId();
$state = waitFor($cookie, $interrupted, 'unknown');
expect((int) query(db(), 'SELECT COUNT(*) FROM request_usage WHERE operation_id = ?', [$interrupted])->fetchColumn() === 0, 'Interrupted operation must not call the provider again');
expect(array_column($state['versions'], 'id') === array_column($before['versions'], 'id'), 'Recovery must preserve previous versions');

$copy = ['request_id' => '00000000-0000-4000-a000-000000000016', 'kind' => 'edit', 'version' => $latest, 'command' => 'Опиши преимущества лампы для карточки'];
$operation = request('operations', $copy, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
$versionCount = count($state['versions']);
expect((int) query(db(), 'SELECT COUNT(*) FROM provider_requests WHERE operation_id = ?', [$operation])->fetchColumn() === 0, 'A suggestion must not start an image edit');
$approval = array_replace($copy, ['request_id' => '00000000-0000-4000-a000-000000000017', 'command' => 'ок примени']);
$operation = request('operations', $approval, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === $versionCount + 1, 'Approving a visible draft must create a new version without retyping it');

foreach ([18 => 'Применить неподтверждённые характеристики', 19 => 'Применить ответ с неверным номером'] as $id => $command) {
    $invalid = array_replace($approval, ['request_id' => sprintf('00000000-0000-4000-a000-%012d', $id), 'command' => $command]);
    $operation = request('operations', $invalid, $cookie, 202)['id'];
    waitFor($cookie, $operation, 'failed');
    expect((int) query(db(), 'SELECT COUNT(*) FROM provider_requests WHERE operation_id = ?', [$operation])->fetchColumn() === 0, 'A wrong quote or reply reference must not reach the image model');
}

$paused = array_replace($approval, ['request_id' => '00000000-0000-4000-a000-000000000020', 'command' => 'Уточнить сцену']);
$operation = request('operations', $paused, $cookie, 202)['id'];
waitFor($cookie, $operation, 'question');
request('answer', ['request_id' => $paused['request_id'], 'answer' => 'Примени предложенный текст'], $cookie, 202);
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === $versionCount + 2, 'Replying to an existing clarification can approve the visible draft');

for ($id = 21; $id <= 26; $id++) {
    $question = array_replace($copy, ['request_id' => sprintf('00000000-0000-4000-a000-%012d', $id), 'version' => $first, 'command' => 'Как выглядит товар?']);
    $operation = request('operations', $question, $cookie, 202)['id'];
    waitFor($cookie, $operation, 'completed');
}
$historic = array_replace($copy, ['request_id' => '00000000-0000-4000-a000-000000000027', 'version' => $first, 'command' => 'Примени текст про лампу из другой версии']);
$operation = request('operations', $historic, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
expect(count($state['versions']) === $versionCount + 3 && end($state['versions'])['parent_id'] === $first,
    'An explicitly requested earlier draft can be applied to the selected version without changing the target');

$lettered = end($state['versions']);
$letteredVersion = $lettered['id'];
$approvedText = $lettered['context']['approved_text'];
expect(is_string($approvedText) && str_starts_with($approvedText, 'Кольцевая лампа с держателем для телефона'), 'The confirmed wording must be saved with the generated version');
$background = array_replace($copy, ['request_id' => '00000000-0000-4000-a000-000000000029', 'version' => $letteredVersion,
    'command' => 'Поменяй только фон на светло-серый; оставь кольцо по центру']);
$operation = request('operations', $background, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
$firstBackground = end($state['versions']);
expect($firstBackground['context']['approved_text'] === $approvedText && $firstBackground['context']['changed_parts'] === ['background']
    && $firstBackground['context']['preserve_notes']['view'] === 'оставь кольцо по центру', 'A background edit must inherit the exact wording and save the new preservation note');

$warmer = array_replace($background, ['request_id' => '00000000-0000-4000-a000-000000000030', 'version' => $firstBackground['id'], 'command' => 'Сделай только фон теплее']);
$operation = request('operations', $warmer, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
$secondBackground = end($state['versions']);
expect($secondBackground['context'] === $firstBackground['context'], 'Repeated background edits must inherit the saved context');
expect(array_any($state['messages'], static fn(array $message): bool => $message['reviewed_version'] === $firstBackground['id']
    && $message['body'] === 'Фон изменён. Надпись, ракурс и маркировка сохранены.'), 'Review must compare the new frame with its parent and receive the protected context');

$angle = array_replace($background, ['request_id' => '00000000-0000-4000-a000-000000000031', 'version' => $secondBackground['id'], 'command' => 'Поменяй ракурс на вид сверху']);
$operation = request('operations', $angle, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
$newAngle = end($state['versions']);
expect($newAngle['context']['approved_text'] === $approvedText && !isset($newAngle['context']['preserve_notes']['view']), 'Explicitly changing the view should replace only the old view constraint');

$removeText = array_replace($copy, ['request_id' => '00000000-0000-4000-a000-000000000028', 'version' => $secondBackground['id'], 'command' => 'Убери надпись с кадра']);
$operation = request('operations', $removeText, $cookie, 202)['id'];
$state = waitFor($cookie, $operation, 'completed');
$withoutText = end($state['versions']);
expect(count($state['versions']) === $versionCount + 7 && $withoutText['parent_id'] === $secondBackground['id']
    && $withoutText['context']['approved_text'] === '' && $withoutText['context']['preserve_notes']['view'] === 'оставь кольцо по центру',
    'Removing model-rendered text should clear the child version wording and preserve its other constraints');
expect(array_find($state['versions'], static fn(array $card): bool => $card['id'] === $secondBackground['id'])['context']['approved_text'] === $approvedText,
    'A change in one branch must not change the stored wording of the parent');
expect((int) query(db(), "SELECT COUNT(*) FROM provider_requests WHERE operation_id = ? AND stage = 'image'", [$operation])->fetchColumn() === 1, 'Removing text must invoke the image model');

$originalResult = request('image?version=' . $letteredVersion, cookie: $cookie, raw: true);
db()->exec("ALTER TABLE versions ADD COLUMN label TEXT NOT NULL DEFAULT ''");
query(db(), 'UPDATE versions SET label = ? WHERE id = ?', ['старая плашка', $letteredVersion]);
$state = request('state', cookie: $cookie);
$legacyVersion = array_find($state['versions'], static fn(array $card): bool => $card['id'] === $letteredVersion);
expect($legacyVersion !== null && !array_key_exists('label', $legacyVersion), 'The browser must not receive saved overlays from older databases');
request('label', ['version' => $letteredVersion, 'label' => 'ручная плашка'], $cookie, 404);
expect(request('image?version=' . $letteredVersion, cookie: $cookie, raw: true) === $originalResult, 'Ignoring an old label must preserve stored model image bytes');
query(db(), 'DELETE FROM version_contexts WHERE version_id = ?', [$letteredVersion]);
$state = request('state', cookie: $cookie);
$older = array_find($state['versions'], static fn(array $card): bool => $card['id'] === $letteredVersion);
expect($older['context']['approved_text'] === null && $older['context']['preserve_parts'] === ['view', 'markings', 'product', 'lettering'],
    'A previously stored version should have safe defaults without a guessed transcription');

$oldSource = request('image?version=source', cookie: $cookie, raw: true);
$newStudio = request('studios', [], $cookie, 201)['studio'];
$target = '?studio=' . $newStudio;
$empty = request('state' . $target, cookie: $cookie);
expect($empty['source'] === null && $empty['versions'] === [] && $empty['messages'] === [] && $empty['settings'] === null,
    'A new card must start with a fresh source, empty history and default settings');
expect($empty['cards'] === [$state['studio'], $newStudio], 'Both cards must be accessible with the original session cookie');
request('state' . $target, cookie: $other, expected: 404);
request('image' . $target . '&version=source', cookie: $other, expected: 404);

$otherPhoto = imagecreatefrompng($photo);
imagesetpixel($otherPhoto, 0, 0, 0x182040);
$newFile = dataDirectory() . '/second-product.png';
imagepng($otherPhoto, $newFile);
$uploaded = request('source' . $target, ['photo' => new CURLFile($newFile, 'image/png')], $cookie);
expect(request(substr($uploaded['source'], 5), cookie: $cookie, raw: true) === file_get_contents($newFile), 'The second card must serve its own source');
expect(request('image?version=source', cookie: $cookie, raw: true) === $oldSource, 'The first card source must remain unchanged');
request('operations' . $target, $copy, $cookie, 404);

$generation = ['request_id' => '00000000-0000-4000-a000-000000000050', 'kind' => 'generate', 'settings' => ['type' => 'catalog', 'scene' => 'white', 'format' => '1:1']];
$operation = request('operations' . $target, $generation, $cookie, 202)['id'];
$newState = waitFor($cookie, $operation, 'completed', $newStudio);
expect(count($newState['versions']) === 1 && $newState['versions'][0]['number'] === 1, 'Generation on the second card must create its own first version');
request(substr($newState['versions'][0]['url'], 5), cookie: $other, expected: 404);
expect(count(request('state', cookie: $cookie)['versions']) === count($state['versions']), 'Generating on the second card must not change the first card history');

$referenceFile = dataDirectory() . '/reference.png';
writeFlatPng($referenceFile, 420, 200);
$referenceUpload = ['photo' => new CURLFile($referenceFile, 'image/png'), 'purpose' => 'card'];
$refs = [];
for ($i = 0; $i < EXTRA_IMAGE_LIMIT; $i++) {
    $refs[] = request('attachments' . $target, $referenceUpload, $cookie, 201);
}
request('attachments' . $target, $referenceUpload, $cookie, 422);
$reference = $refs[0];
expect(request('state' . $target, cookie: $cookie)['references'] === $refs, 'Card references must survive an HTTP refresh in upload order');
expect(request(substr($reference['url'], 5), cookie: $cookie, raw: true) === file_get_contents($referenceFile), 'The owner can recover reference image bytes');
request(substr($reference['url'], 5), cookie: $other, expected: 404);
request('image?asset=' . $reference['id'], cookie: $cookie, expected: 404);

$generation['request_id'] = '00000000-0000-4000-a000-000000000051';
$generation['settings']['wish'] = 'Товар на втором фото';
$operation = request('operations' . $target, $generation, $cookie, 202)['id'];
$newState = waitFor($cookie, $operation, 'completed', $newStudio);
$mixedVersion = end($newState['versions']);
expect($mixedVersion['context']['product_reference_id'] === $reference['id'], 'The agent-selected product photo must remain the fidelity reference in child versions');
expect((int) query(db(), "SELECT COUNT(*) FROM request_usage WHERE operation_id = ? AND stage = 'decision'", [$operation])->fetchColumn() === 1, 'Initial reference classification is recorded in provider usage');

$referenceUpload['purpose'] = 'chat';
$chatImage = request('attachments' . $target, $referenceUpload, $cookie, 201);
$extraChatImage = request('attachments' . $target, $referenceUpload, $cookie, 201);
$otherChatImage = request('attachments', $referenceUpload, $cookie, 201);
$edit = [
    'request_id' => '00000000-0000-4000-a000-000000000052', 'kind' => 'edit', 'version' => $mixedVersion['id'],
    'command' => 'Замени фон как на приложенном фото', 'images' => [$chatImage['id'], $extraChatImage['id']],
];
request('operations' . $target, array_replace($edit, ['images' => [$otherChatImage['id']]]), $cookie, 404);
request('operations' . $target, array_replace($edit, ['images' => [$reference['id']]]), $cookie, 404);
request('operations' . $target, array_replace($edit, ['images' => array_fill(0, 5, $chatImage['id'])]), $cookie, 422);
$operation = request('operations' . $target, $edit, $cookie, 202)['id'];
expect(request('operations' . $target, $edit, $cookie, 202)['id'] === $operation, 'Resending the same attachment does not start another operation');
request('operations' . $target, array_replace($edit, ['images' => []]), $cookie, 409);
$newState = waitFor($cookie, $operation, 'completed', $newStudio);
$editVersion = end($newState['versions']);
$posted = array_find($newState['messages'], static fn(array $message): bool => $message['operation_id'] === $operation && $message['kind'] === 'command');
expect($posted['images'] === [$chatImage, $extraChatImage] && $editVersion['parent_id'] === $mixedVersion['id'] && $editVersion['context']['changed_parts'] === ['background']
    && $editVersion['context']['product_reference_id'] === $reference['id'], 'Chat attachments and selective edits must persist without changing the parent version');

$badPlan = array_replace($edit, ['request_id' => '00000000-0000-4000-a000-000000000053', 'command' => 'Неверный ID референса']);
$operation = request('operations' . $target, $badPlan, $cookie, 202)['id'];
waitFor($cookie, $operation, 'failed', $newStudio);
expect((int) query(db(), "SELECT COUNT(*) FROM provider_requests WHERE operation_id = ? AND stage = 'image'", [$operation])->fetchColumn() === 0, 'Model-selected IDs must be validated before rendering');

foreach (['' => 'Только фон', 'Нужен пример фона' => ''] as $command => $answer) {
    $pending = array_replace($edit, [
        'request_id' => $command === '' ? '00000000-0000-4000-a000-000000000054' : '00000000-0000-4000-a000-000000000055',
        'command' => $command,
        'images' => $command === '' ? [$chatImage['id']] : [],
    ]);
    $operation = request('operations' . $target, $pending, $cookie, 202)['id'];
    waitFor($cookie, $operation, 'question', $newStudio);
    $clarification = ['request_id' => $pending['request_id'], 'answer' => $answer, 'images' => $answer === '' ? [$chatImage['id']] : []];
    request('answer' . $target, $clarification, $cookie, 202);
    request('answer' . $target, $clarification, $cookie, 202);
    $newState = waitFor($cookie, $operation, 'completed', $newStudio);
    $posted = array_find($newState['messages'], static fn(array $message): bool => $message['operation_id'] === $operation && $message['kind'] === 'answer');
    expect($posted['images'] === ($answer === '' ? [$chatImage] : []), 'The clarification preserves images and supports an attachment-only answer');
}
$reuse = array_replace($edit, ['request_id' => '00000000-0000-4000-a000-000000000056', 'command' => 'Используй прошлое фото как фон', 'images' => []]);
$operation = request('operations' . $target, $reuse, $cookie, 202)['id'];
waitFor($cookie, $operation, 'completed', $newStudio);

$remove = ['id' => $refs[3]['id']];
request('attachment-removal', $remove, $cookie, 404);
request('attachment-removal' . $target, ['id' => $chatImage['id']], $cookie, 404);
$stateWithoutReference = request('attachment-removal' . $target, $remove, $cookie);
expect($stateWithoutReference['references'] === array_slice($refs, 0, 3), 'Removing a saved reference must update the card immediately');
expect(request('attachment-removal' . $target, $remove, $cookie)['revision'] === $stateWithoutReference['revision'], 'Removing an already removed image is idempotent');
request('attachments' . $target, array_replace($referenceUpload, ['purpose' => 'card']), $cookie, 201);
$generation['request_id'] = '00000000-0000-4000-a000-000000000057';
$operation = request('operations' . $target, $generation, $cookie, 202)['id'];
expect(!in_array($remove['id'], array_column(linkedImages(db(), $operation, 'card'), 'id'), true), 'New operations exclude a removed reference');
expect(count(waitFor($cookie, $operation, 'completed', $newStudio)['versions']) === count($stateWithoutReference['versions']) + 1,
    'Removing a reference frees an upload slot and preserves the old versions');

$planningStudio = request('studios', [], $cookie, 201)['studio'];
$planningTarget = '?studio=' . $planningStudio;
$planningImage = request('attachments' . $planningTarget, $referenceUpload, $cookie, 201);
$settings = ['type' => 'interior', 'scene' => 'window', 'format' => '1:1'];
$plan = ['request_id' => '00000000-0000-4000-a000-000000000060', 'kind' => 'generate', 'settings' => $settings];
request('operations' . $planningTarget, $plan, $cookie, 422);
$message = $plan + ['command' => 'Пока только обсудим кадр у окна с надписью «450 мл»', 'images' => [$planningImage['id']]];
$operation = request('operations' . $planningTarget, $message, $cookie, 202)['id'];
$planningState = waitFor($cookie, $operation, 'completed', $planningStudio);
expect($planningState['source'] === null && $planningState['versions'] === [] && count($planningState['messages']) === 2
    && $planningState['messages'][0]['images'] === [$planningImage] && $planningState['messages'][1]['kind'] === 'result',
    'Before uploading a source the seller receives a chat reply with the description and reference preserved');
expect((int) query(db(), "SELECT COUNT(*) FROM request_usage WHERE operation_id = ? AND stage = 'image'", [$operation])->fetchColumn() === 0,
    'Planning without a source does not start the image model');
request('source' . $planningTarget, ['photo' => new CURLFile($photo, 'image/png')], $cookie);
$plan['request_id'] = '00000000-0000-4000-a000-000000000061';
$plan['settings']['scene'] = 'original';
$operation = request('operations' . $planningTarget, $plan, $cookie, 202)['id'];
$planningState = waitFor($cookie, $operation, 'completed', $planningStudio);
expect(count($planningState['versions']) === 1 && $planningState['versions'][0]['context']['approved_text'] === '450 мл'
    && $planningState['versions'][0]['settings']['scene'] === 'original',
    'The first generation from Settings can use an earlier chat brief and the exact seller wording');

$directStudio = request('studios', [], $cookie, 201)['studio'];
$directTarget = '?studio=' . $directStudio;
request('source' . $directTarget, ['photo' => new CURLFile($photo, 'image/png')], $cookie);
$direct = array_replace($plan, ['request_id' => '00000000-0000-4000-a000-000000000062', 'settings' => $settings, 'command' => 'Сделай кадр у окна']);
$operation = request('operations' . $directTarget, $direct, $cookie, 202)['id'];
expect(request('operations' . $directTarget, $direct, $cookie, 202)['id'] === $operation, 'The first chat creation can be retried with the same request ID');
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
expect(count($directState['versions']) === 1 && $directState['versions'][0]['parent_id'] === null
    && array_any($directState['messages'], static fn(array $message): bool => $message['body'] === 'Карточка готова.'),
    'An explicit first-frame request from chat creates the first version');

foreach (['catalog', 'interior'] as $index => $type) {
    $preserveBackground = array_replace($plan, ['request_id' => sprintf('00000000-0000-4000-a000-%012d', 63 + $index),
        'settings' => ['type' => $type, 'scene' => 'original', 'format' => '3:4']]);
    $operation = request('operations' . $directTarget, $preserveBackground, $cookie, 202)['id'];
    $directState = waitFor($cookie, $operation, 'completed', $directStudio);
    $version = end($directState['versions']);
    expect($version['settings']['scene'] === 'original' && $version['settings']['format'] === '3:4',
        'Both photo types support keeping the original background and the chosen aspect ratio');
}

$ownBackground = array_replace($plan, ['request_id' => '00000000-0000-4000-a000-000000000065',
    'settings' => ['type' => 'catalog', 'scene' => 'uploaded', 'format' => '1:1']]);
request('operations' . $directTarget, $ownBackground, $cookie, 422);
$backgroundUpload = ['photo' => new CURLFile($referenceFile, 'image/png')];
$background = request('background' . $directTarget, $backgroundUpload, $cookie, 201)['background'];
request('background' . $directTarget, ['photo' => new CURLFile($truncated, 'image/png')], $cookie, 422);
expect(request('state' . $directTarget, cookie: $cookie)['background'] === $background, 'An invalid upload keeps the current background');
expect(request(substr($background['url'], 5), cookie: $cookie, raw: true) === file_get_contents($referenceFile),
    'The owner can preview the exact uploaded background');
request(substr($background['url'], 5), cookie: $other, expected: 404);
$ownBackground['settings']['background_id'] = $background['id'];
request('operations' . $planningTarget, $ownBackground, $cookie, 404);
$operation = request('operations' . $directTarget, $ownBackground, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$version = end($directState['versions']);
expect($version['settings']['scene'] === 'uploaded' && $version['settings']['background_id'] === $background['id'],
    'A generated version records the uploaded background it used');
$replacement = request('background' . $directTarget, $backgroundUpload, $cookie, 201)['background'];
expect($replacement['id'] !== $background['id']
    && request(substr($background['url'], 5), cookie: $cookie, raw: true) === file_get_contents($referenceFile),
    'Replacing a background preserves the file referenced by earlier versions');

$copyStudio = request('studios', [], $cookie, 201)['studio'];
$copyTarget = '?studio=' . $copyStudio;
request('source' . $copyTarget, ['photo' => new CURLFile($photo, 'image/png')], $cookie);
$offer = array_replace($direct, ['request_id' => '00000000-0000-4000-a000-000000000066', 'command' => 'Опиши преимущества лампы для карточки']);
$operation = request('operations' . $copyTarget, $offer, $cookie, 202)['id'];
expect(waitFor($cookie, $operation, 'completed', $copyStudio)['versions'] === [], 'A copy suggestion before the first frame must stay in the chat');
$confirm = array_replace($offer, ['request_id' => '00000000-0000-4000-a000-000000000067', 'command' => 'ок примени']);
$operation = request('operations' . $copyTarget, $confirm, $cookie, 202)['id'];
$copyState = waitFor($cookie, $operation, 'completed', $copyStudio);
$firstCopy = $copyState['versions'][0];
expect(str_starts_with($firstCopy['context']['approved_text'], 'Кольцевая лампа с держателем для телефона'),
    'Explicit approval before the first frame renders the exact earlier assistant draft');
$applyPrepared = ['request_id' => '00000000-0000-4000-a000-000000000068', 'kind' => 'edit', 'version' => $firstCopy['id'], 'command' => 'Примени текст из подготовки'];
$operation = request('operations' . $copyTarget, $applyPrepared, $cookie, 202)['id'];
$copyState = waitFor($cookie, $operation, 'completed', $copyStudio);
expect(end($copyState['versions'])['context']['approved_text'] === $firstCopy['context']['approved_text'],
    'Editing a frame can verify and render a draft from the preparation chat');

$wish = array_replace($direct, ['request_id' => '00000000-0000-4000-a000-000000000069', 'command' => '',
    'settings' => array_replace($settings, ['wish' => 'Добавь надпись «450 мл»'])]);
$operation = request('operations' . $directTarget, $wish, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
expect(end($directState['versions'])['context']['approved_text'] === '450 мл', 'The first-frame wish participates in exact lettering validation');

$raceStudio = request('studios', [], $cookie, 201)['studio'];
$raceTarget = '?studio=' . $raceStudio;
$slow = array_replace($wish, ['request_id' => '00000000-0000-4000-a000-000000000070',
    'settings' => array_replace($settings, ['wish' => 'Медленный кадр'])]);
$operation = request('operations' . $directTarget, $slow, $cookie, 202)['id'];
waitFor($cookie, $operation, 'running', $directStudio);
$race = array_replace($direct, ['request_id' => '00000000-0000-4000-a000-000000000071']);
$operation = request('operations' . $raceTarget, $race, $cookie, 202)['id'];
request('source' . $raceTarget, ['photo' => new CURLFile($photo, 'image/png')], $cookie);
$raceState = waitFor($cookie, $operation, 'completed', $raceStudio);
expect($raceState['source'] !== null && $raceState['versions'] === []
    && (int) query(db(), "SELECT COUNT(*) FROM request_usage WHERE operation_id = ? AND stage = 'image'", [$operation])->fetchColumn() === 0,
    'Uploading a source after submitting a queued message cannot turn it into an image charge');

$clarify = array_replace($applyPrepared, ['request_id' => '00000000-0000-4000-a000-000000000072', 'command' => 'Уточнить сцену']);
$operation = request('operations' . $copyTarget, $clarify, $cookie, 202)['id'];
waitFor($cookie, $operation, 'question', $copyStudio);
request('version-visibility' . $copyTarget, ['version' => $firstCopy['id'], 'removed' => true], $cookie);
request('answer' . $copyTarget, ['request_id' => $clarify['request_id'], 'answer' => 'Светлее'], $cookie, 404);
$copyState = request('state' . $copyTarget, cookie: $cookie);
expect(end($copyState['operations'])['status'] === 'question',
    'A new answer cannot restart an edit of a hidden version');

$backgroundChatStudio = request('studios', [], $cookie, 201)['studio'];
$backgroundChatTarget = '?studio=' . $backgroundChatStudio;
request('source' . $backgroundChatTarget, ['photo' => new CURLFile($photo, 'image/png')], $cookie);
$backgroundFromChat = request('attachments' . $backgroundChatTarget, $referenceUpload, $cookie, 201);
$useChatBackground = array_replace($direct, ['request_id' => '00000000-0000-4000-a000-000000000073',
    'command' => 'поставь товар на этот фон', 'images' => [$backgroundFromChat['id']]]);
$operation = request('operations' . $backgroundChatTarget, $useChatBackground, $cookie, 202)['id'];
$backgroundChatState = waitFor($cookie, $operation, 'completed', $backgroundChatStudio);
$created = $backgroundChatState['versions'][0]['id'];
expect(waitForReview($cookie, $backgroundChatTarget, $created)['body'] === 'Фон сопоставлен с референсом.',
    'Review of the first version sees the actual background image selected for creation');

$newCardQuestion = array_replace($slow, ['request_id' => '00000000-0000-4000-a000-000000000074',
    'settings' => array_replace($settings, ['wish' => 'Уточнить фон новой версии'])]);
$operation = request('operations' . $backgroundChatTarget, $newCardQuestion, $cookie, 202)['id'];
$backgroundChatState = waitFor($cookie, $operation, 'question', $backgroundChatStudio);
expect(count($backgroundChatState['versions']) === 1, 'Clarifying a new generation leaves the selected version intact');
request('answer' . $backgroundChatTarget, ['request_id' => $newCardQuestion['request_id'], 'answer' => 'Тёплый'], $cookie, 202);
$backgroundChatState = waitFor($cookie, $operation, 'completed', $backgroundChatStudio);
expect(count($backgroundChatState['versions']) === 2 && $backgroundChatState['versions'][1]['parent_id'] === null,
    'An answer to a new generation question creates a new root version');

$directState = request('state' . $directTarget, cookie: $cookie);
$beforeReplacement = array_find($directState['versions'], static fn(array $version): bool => $version['context']['approved_text'] === '450 мл');
$replacementProduct = request('attachments' . $directTarget, $referenceUpload, $cookie, 201);
$typedEdit = ['request_id' => '00000000-0000-4000-a000-000000000075', 'kind' => 'edit', 'version' => $beforeReplacement['id'],
    'command' => 'Поменяй товар на этот', 'images' => [$replacementProduct['id']]];
$operation = request('operations' . $directTarget, $typedEdit, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$replacedProduct = end($directState['versions']);
expect($replacedProduct['context']['product_reference_id'] === $replacementProduct['id']
    && $replacedProduct['context']['changed_parts'] === ['product', 'markings']
    && $replacedProduct['context']['approved_text'] === '450 мл'
    && $replacedProduct['parent_id'] === $beforeReplacement['id'],
    'Product replacement updates the identity and preserves existing card copy and history');
expect(waitForReview($cookie, $directTarget, $replacedProduct['id'])['body'] === 'Товар и его маркировка сопоставлены с фото замены.',
    'The review uses the actual replacement product and knows that the identity has changed');

$keepNewProduct = array_replace($typedEdit, ['request_id' => '00000000-0000-4000-a000-000000000076', 'version' => $replacedProduct['id'],
    'command' => 'Оставь новый товар, сделай фон теплее', 'images' => []]);
$operation = request('operations' . $directTarget, $keepNewProduct, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$keptProduct = end($directState['versions']);
expect($keptProduct['context']['product_reference_id'] === $replacementProduct['id'], 'A later background edit keeps the replacement product as its identity reference');

$revert = array_replace($keepNewProduct, ['request_id' => '00000000-0000-4000-a000-000000000077',
    'version' => $keptProduct['id'], 'command' => 'Верни исходный товар']);
$operation = request('operations' . $directTarget, $revert, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$reverted = end($directState['versions']);
expect(!isset($reverted['context']['product_reference_id']) && $reverted['context']['approved_text'] === '450 мл',
    'The seller can deliberately return to the primary product photo');

$elementFile = dataDirectory() . '/element.png';
writeFlatPng($elementFile, 480, 190);
$elementImage = request('attachments' . $directTarget, ['photo' => new CURLFile($elementFile, 'image/png'), 'purpose' => 'chat'], $cookie, 201);
$elementEdit = array_replace($typedEdit, ['request_id' => '00000000-0000-4000-a000-000000000078',
    'command' => 'Замени крышку на эту', 'images' => [$elementImage['id'], $replacementProduct['id']]]);
$operation = request('operations' . $directTarget, $elementEdit, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$elementVersion = end($directState['versions']);
expect(!isset($elementVersion['context']['product_reference_id']) && $elementVersion['context']['approved_text'] === '450 мл'
    && waitForReview($cookie, $directTarget, $elementVersion['id'])['body'] === 'Крышка сопоставлена с приложенным фото.',
    'Replacing one element sends only the chosen attachment and keeps the main product identity');

$lighting = array_replace($typedEdit, ['request_id' => '00000000-0000-4000-a000-000000000079', 'command' => 'Возьми направление света с фото']);
$operation = request('operations' . $directTarget, $lighting, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$lightingVersion = end($directState['versions']);
expect(waitForReview($cookie, $directTarget, $lightingVersion['id'])['body'] === 'Свет сопоставлен с приложенным фото.',
    'A free-form image purpose reaches both generation and review');

$outOfScope = array_replace($typedEdit, ['request_id' => '00000000-0000-4000-a000-000000000080', 'command' => 'Замени только фон']);
$operation = request('operations' . $directTarget, $outOfScope, $cookie, 202)['id'];
waitFor($cookie, $operation, 'failed', $directStudio);
expect((int) query(db(), "SELECT COUNT(*) FROM request_usage WHERE operation_id = ? AND stage = 'image'", [$operation])->fetchColumn() === 0,
    'A replacement role cannot expand a background-only edit');

$backgroundFile = dataDirectory() . '/compound-background.png';
writeFlatPng($backgroundFile, 510, 170);
$sceneImage = request('attachments' . $directTarget, ['photo' => new CURLFile($backgroundFile, 'image/png'), 'purpose' => 'chat'], $cookie, 201);
$previousPixels = request(substr($beforeReplacement['url'], 5), cookie: $cookie, raw: true);
$compound = array_replace($typedEdit, [
    'request_id' => '00000000-0000-4000-a000-000000000081',
    'command' => 'Поменяй товар и фон по этим фото',
    'images' => [$sceneImage['id'], $elementImage['id'], $replacementProduct['id']],
]);
$operation = request('operations' . $directTarget, $compound, $cookie, 202)['id'];
expect(request('operations' . $directTarget, $compound, $cookie, 202)['id'] === $operation, 'A repeated compound edit reuses its operation');
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$compoundVersion = end($directState['versions']);
expect($compoundVersion['parent_id'] === $beforeReplacement['id']
    && $compoundVersion['context']['product_reference_id'] === $replacementProduct['id']
    && $compoundVersion['context']['changed_parts'] === ['product', 'background', 'markings']
    && $compoundVersion['context']['approved_text'] === '450 мл'
    && request(substr($beforeReplacement['url'], 5), cookie: $cookie, raw: true) === $previousPixels,
    'A compound edit distinguishes product and scene, preserves card copy and leaves the parent image intact');
expect(waitForReview($cookie, $directTarget, $compoundVersion['id'])['body'] === 'Товар и фон сопоставлены со своими фотографиями.',
    'The review receives both applied references and excludes the unrelated attachment');

$beforeQuestion = count($directState['versions']);
$ambiguous = array_replace($typedEdit, [
    'request_id' => '00000000-0000-4000-a000-000000000082', 'version' => $compoundVersion['id'],
    'command' => 'Поменяй на это', 'images' => [$elementImage['id']],
]);
$operation = request('operations' . $directTarget, $ambiguous, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'question', $directStudio);
expect(count($directState['versions']) === $beforeQuestion
    && (int) query(db(), "SELECT COUNT(*) FROM request_usage WHERE operation_id = ? AND stage = 'image'", [$operation])->fetchColumn() === 0,
    'An ambiguous attachment prompts a question without sending an image request');
$answer = ['request_id' => $ambiguous['request_id'], 'answer' => 'Только крышку'];
request('answer' . $directTarget, $answer, $cookie, 202);
expect(request('answer' . $directTarget, $answer, $cookie, 202)['id'] === $operation, 'The same clarification answer is idempotent');
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$clarifiedElement = end($directState['versions']);
expect(count($directState['versions']) === $beforeQuestion + 1
    && $clarifiedElement['parent_id'] === $compoundVersion['id']
    && $clarifiedElement['context']['changed_parts'] === ['element']
    && $clarifiedElement['context']['product_reference_id'] === $replacementProduct['id']
    && waitForReview($cookie, $directTarget, $clarifiedElement['id'])['body'] === 'Крышка сопоставлена с приложенным фото.',
    'Clarification reuses its attachment and keeps the current product identity');

$warmerWithLid = array_replace($typedEdit, [
    'request_id' => '00000000-0000-4000-a000-000000000083', 'version' => $clarifiedElement['id'],
    'command' => 'Сделай фон теплее, крышку оставь', 'images' => [],
]);
$operation = request('operations' . $directTarget, $warmerWithLid, $cookie, 202)['id'];
$directState = waitFor($cookie, $operation, 'completed', $directStudio);
$warmVersion = end($directState['versions']);
expect($warmVersion['parent_id'] === $clarifiedElement['id']
    && $warmVersion['context']['product_reference_id'] === $replacementProduct['id']
    && waitForReview($cookie, $directTarget, $warmVersion['id'])['body'] === 'Крышка проверена по предыдущей версии.',
    'The next edit and review treat the previous frame as the source for the already changed lid');

$conceptStudio = request('studios', [], $cookie, 201)['studio'];
$conceptTarget = '?studio=' . $conceptStudio;
$concept = ['request_id' => '00000000-0000-4000-a000-000000000084', 'kind' => 'generate',
    'settings' => ['type' => 'catalog', 'scene' => 'white', 'format' => '3:4'], 'command' => 'Создай фото вымышленной синей кружки'];
$operation = request('operations' . $conceptTarget, $concept, $cookie, 202)['id'];
expect(request('operations' . $conceptTarget, $concept, $cookie, 202)['id'] === $operation, 'A retried text-only creation reuses its operation');
$conceptState = waitFor($cookie, $operation, 'completed', $conceptStudio);
$firstConcept = $conceptState['versions'][0];
$conceptPng = request(substr($firstConcept['url'], 5), cookie: $cookie, raw: true);
expect($conceptState['source'] === null && count($conceptState['versions']) === 1
    && getimagesizefromstring($conceptPng)[1] === 320
    && waitForReview($cookie, $conceptTarget, $firstConcept['id'])['body'] === 'Концепт оценён по описанию.',
    'Text-only creation saves and reviews a downloadable portrait version without a source upload');

request('source' . $conceptTarget, ['photo' => new CURLFile($photo, 'image/png')], $cookie);
$conceptEdit = ['request_id' => '00000000-0000-4000-a000-000000000085', 'kind' => 'edit',
    'version' => $firstConcept['id'], 'command' => 'Замени только фон концепта'];
$operation = request('operations' . $conceptTarget, $conceptEdit, $cookie, 202)['id'];
$conceptState = waitFor($cookie, $operation, 'completed', $conceptStudio);
$editedConcept = end($conceptState['versions']);
expect($conceptState['source'] !== null && $editedConcept['parent_id'] === $firstConcept['id']
    && request(substr($firstConcept['url'], 5), cookie: $cookie, raw: true) === $conceptPng
    && request(substr($editedConcept['url'], 5), cookie: $cookie, raw: true) !== $conceptPng
    && waitForReview($cookie, $conceptTarget, $editedConcept['id'])['body'] === 'Правка сопоставлена с предыдущей версией.',
    'A later upload does not change which image defines an existing concept or its edits');

echo "HTTP and WebSocket integration passed\n";
