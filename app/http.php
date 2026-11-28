<?php

declare(strict_types=1);

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/realtime.php';

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json($data);
}

function readJson(): array
{
    $raw = file_get_contents('php://input', length: 32_769);
    if ($raw === false || strlen($raw) > 32_768) {
        throw new RequestError(413, 'Тело запроса слишком большое.');
    }
    $data = json_decode($raw, true, 16);
    if (!is_array($data) || array_is_list($data)) {
        throw new RequestError(400, 'Ожидается JSON-объект.');
    }
    return $data;
}

function sessionStudio(PDO $db, bool $create = false): string
{
    $name = 'studio';
    if (preg_match('/^(?:localhost|127\.0\.0\.1)(?::(\d{1,5}))?$/D', $_SERVER['HTTP_HOST'] ?? '', $loopback)) {
        $name .= '_' . ($loopback[1] ?? '80');
    }
    $legacy = $name !== 'studio' && !isset($_COOKIE[$name]) && isset($_COOKIE['studio']);
    $cookie = $legacy ? $_COOKIE['studio'] : ($_COOKIE[$name] ?? '');
    if (is_string($cookie) && preg_match('/^[0-9a-f]{64}$/D', $cookie)) {
        $studio = query($db, 'SELECT s.id FROM studios s LEFT JOIN studio_memberships m ON m.studio_id = s.id WHERE s.secret_hash = ? AND m.studio_id IS NULL',
            [hash('sha256', $cookie)])->fetchColumn();
        if (is_string($studio)) {
            if ($legacy) {
                setStudioCookie($name, $cookie);
            }
            return $studio;
        }
    }
    if (!$create) {
        throw new RequestError(401, 'Рабочая сессия недоступна. Обновите страницу.');
    }
    $studio = bin2hex(random_bytes(16));
    $cookie = bin2hex(random_bytes(32));
    query($db, 'INSERT INTO studios (id, secret_hash) VALUES (?, ?)', [$studio, hash('sha256', $cookie)]);
    setStudioCookie($name, $cookie);
    return $studio;
}

function setStudioCookie(string $name, string $value): void
{
    setcookie($name, $value, [
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Strict',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || getenv('STUDIO_HTTPS') === '1',
    ]);
}

function selectedStudio(PDO $db, string $root, mixed $requested): string
{
    if ($requested === null || $requested === $root) {
        return $root;
    }
    if (!is_string($requested) || !preg_match('/^[a-f0-9]{32}$/D', $requested)
        || !query($db, 'SELECT 1 FROM studio_memberships WHERE root_id = ? AND studio_id = ?', [$root, $requested])->fetchColumn()) {
        throw new RequestError(404, 'Карточка недоступна.');
    }
    return $requested;
}

function addStudio(PDO $db, string $root): string
{
    return transaction($db, static function () use ($db, $root): string {
        $studio = bin2hex(random_bytes(16));
        query($db, 'INSERT INTO studios (id, secret_hash) VALUES (?, ?)', [$studio, bin2hex(random_bytes(32))]);
        query($db, 'INSERT INTO studio_memberships (studio_id, root_id) VALUES (?, ?)', [$studio, $root]);
        return $studio;
    });
}

function snapshot(PDO $db, string $studio, string $root): array
{
    return transaction($db, static function () use ($db, $studio, $root): array {
        $state = query($db, 'SELECT source_file, settings, revision, secret_hash FROM studios WHERE id = ?', [$studio])->fetch(PDO::FETCH_ASSOC);
        $cards = query($db, 'SELECT studio_id FROM studio_memberships WHERE root_id = ? ORDER BY rowid', [$root])->fetchAll(PDO::FETCH_COLUMN);
        $versions = [];
        $removed = [];
        $rows = query($db, 'SELECT v.id, v.operation_id, v.parent_id, v.settings, vc.context, ir.status AS review, rv.removed_at FROM versions v LEFT JOIN version_contexts vc ON vc.version_id = v.id LEFT JOIN image_reviews ir ON ir.version_id = v.id LEFT JOIN removed_versions rv ON rv.version_id = v.id WHERE v.studio_id = ? ORDER BY v.id', [$studio])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $index => $version) {
            $version['number'] = $index + 1;
            if ($version['removed_at'] !== null) {
                $removed[] = ['id' => $version['id'], 'number' => $version['number'], 'removed_at' => $version['removed_at']];
                continue;
            }
            unset($version['removed_at']);
            $version['settings'] = decodeSettings($version['settings']);
            $version['context'] = decodeVersionContext($version['context']);
            $version['url'] = '/api/image?studio=' . $studio . '&version=' . $version['id'];
            $versions[] = $version;
        }
        $operations = query($db, "SELECT o.id, o.request_id, o.kind, o.parent_id, o.command, o.answer, o.status, o.question, o.error, o.revision,
            COALESCE(p.phase, CASE WHEN o.kind = 'edit' OR o.command <> '' OR EXISTS (
                SELECT 1 FROM operation_images oi WHERE oi.operation_id = o.id AND oi.stage = 'command'
            ) THEN 'agent' ELSE 'image' END) AS phase
            FROM operations o LEFT JOIN operation_phases p ON p.operation_id = o.id WHERE o.studio_id = ? ORDER BY o.id", [$studio])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($operations as &$operation) {
            if (str_contains($operation['error'] ?? '', 'OpenRouter')) {
                $operation['error'] = $operation['status'] === 'unknown'
                    ? 'Пока не удалось подтвердить результат.' : 'Не удалось выполнить запрос. Попробуйте снова.';
            }
        }
        unset($operation);
        $messages = query($db, 'SELECT m.id, m.operation_id, m.kind, m.body, ir.version_id AS reviewed_version FROM messages m LEFT JOIN image_reviews ir ON ir.message_id = m.id WHERE m.studio_id = ? ORDER BY m.id', [$studio])->fetchAll(PDO::FETCH_ASSOC);
        $attachments = query($db, "SELECT oi.operation_id, oi.stage, oi.image_id FROM operation_images oi JOIN operations o ON o.id = oi.operation_id
            WHERE o.studio_id = ? AND oi.stage IN ('command', 'answer') ORDER BY oi.rowid", [$studio])->fetchAll(PDO::FETCH_ASSOC);
        $messageImages = [];
        foreach ($attachments as $attachment) {
            $messageImages[$attachment['operation_id']][$attachment['stage']][] = imageAsset($studio, $attachment['image_id']);
        }
        foreach ($messages as &$message) {
            $message['images'] = $messageImages[$message['operation_id']][$message['kind']] ?? [];
        }
        unset($message);
        $references = cardImageIds($db, $studio);
        $background = query($db, 'SELECT id FROM studio_backgrounds WHERE studio_id = ? ORDER BY id DESC LIMIT 1', [$studio])->fetchColumn();
        return [
            'studio' => $studio,
            'cards' => [$root, ...$cards],
            'revision' => $state['revision'],
            'source' => $state['source_file'] ? '/api/image?studio=' . $studio . '&version=source' : null,
            'settings' => $state['settings'] ? decodeSettings($state['settings']) : null,
            'references' => array_map(static fn(int $id): array => imageAsset($studio, $id), $references),
            'background' => $background === false ? null : ['id' => $background, 'url' => '/api/image?studio=' . $studio . '&background=' . $background],
            'realtime' => realtimeConfig($studio, $state['secret_hash']),
            'versions' => $versions,
            'removed' => $removed,
            'operations' => $operations,
            'messages' => $messages,
        ];
    }, write: false);
}

function receivePhoto(array $photo): string
{
    $limit = 10 * 1024 * 1024;
    $uploadError = $photo['error'] ?? UPLOAD_ERR_NO_FILE;
    if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        || ($photo['size'] ?? 0) > $limit
        || ($uploadError === UPLOAD_ERR_NO_FILE && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 11 * 1024 * 1024)) {
        throw new RequestError(413, 'Выберите фото до 10 МБ.');
    }
    if ($uploadError !== UPLOAD_ERR_OK || !is_string($photo['tmp_name'] ?? null) || !is_uploaded_file($photo['tmp_name'])) {
        throw new RequestError(422, 'Не удалось прочитать фото. Выберите JPEG, PNG или WebP до 10 МБ.');
    }
    $bytes = @file_get_contents($photo['tmp_name'], length: $limit + 1);
    if ($bytes === false) {
        throw new RequestError(422, 'Не удалось прочитать фото. Попробуйте загрузить его снова.');
    }
    if (strlen($bytes) > $limit) {
        throw new RequestError(413, 'Выберите фото до 10 МБ.');
    }
    $filename = storeImage($bytes);
    if ($filename === null) {
        throw new RequestError(422, 'Не удалось открыть фото. Выберите исправный JPEG, PNG или WebP до 40 мегапикселей.');
    }
    return $filename;
}

function saveSource(PDO $db, string $studio, array $photo): void
{
    $filename = receivePhoto($photo);
    try {
        $update = query($db, 'UPDATE studios SET source_file = ?, revision = revision + 1 WHERE id = ? AND source_file IS NULL', [$filename, $studio]);
        if (!$update->rowCount()) {
            throw new RequestError(409, 'В этой сессии уже есть исходное фото.');
        }
    } catch (Throwable $error) {
        @unlink(imagePath($filename));
        throw $error;
    }
}

function imageAsset(string $studio, int $id): array
{
    return ['id' => $id, 'url' => '/api/image?studio=' . $studio . '&asset=' . $id];
}

function cardImageIds(PDO $db, string $studio): array
{
    return query($db, "SELECT i.id FROM studio_images i LEFT JOIN removed_card_images r ON r.image_id = i.id
        WHERE i.studio_id = ? AND i.purpose = 'card' AND r.image_id IS NULL ORDER BY i.id", [$studio])->fetchAll(PDO::FETCH_COLUMN);
}

function removeCardImage(PDO $db, string $studio, mixed $id): void
{
    if (!is_int($id) || $id <= 0) {
        throw new RequestError(422, 'Выберите дополнительное фото.');
    }
    transaction($db, static function () use ($db, $studio, $id): void {
        if (!query($db, "SELECT 1 FROM studio_images WHERE id = ? AND studio_id = ? AND purpose = 'card'", [$id, $studio])->fetchColumn()) {
            throw new RequestError(404, 'Фото недоступно.');
        }
        $update = query($db, 'INSERT INTO removed_card_images (image_id) VALUES (?) ON CONFLICT (image_id) DO NOTHING', [$id]);
        if ($update->rowCount()) touchStudio($db, $studio);
    });
}

function saveAttachment(PDO $db, string $studio, array $photo, mixed $purpose): array
{
    if (!in_array($purpose, ['card', 'chat'], true)) {
        throw new RequestError(422, 'Укажите, куда добавить фото.');
    }
    $filename = receivePhoto($photo);
    try {
        return transaction($db, static function () use ($db, $studio, $purpose, $filename): array {
            if ($purpose === 'card' && !query($db, 'SELECT source_file FROM studios WHERE id = ?', [$studio])->fetchColumn()) {
                throw new RequestError(422, 'Сначала загрузите фото товара.');
            }
            if ($purpose === 'card' && count(cardImageIds($db, $studio)) >= EXTRA_IMAGE_LIMIT) {
                throw new RequestError(422, 'К карточке можно добавить до четырёх дополнительных фото.');
            }
            query($db, 'INSERT INTO studio_images (studio_id, purpose, file) VALUES (?, ?, ?)', [$studio, $purpose, $filename]);
            $id = (int) $db->lastInsertId();
            if ($purpose === 'card') touchStudio($db, $studio);
            return imageAsset($studio, $id);
        });
    } catch (Throwable $error) {
        @unlink(imagePath($filename));
        throw $error;
    }
}

function saveBackground(PDO $db, string $studio, array $photo): void
{
    $filename = receivePhoto($photo);
    try {
        transaction($db, static function () use ($db, $studio, $filename): void {
            query($db, 'INSERT INTO studio_backgrounds (studio_id, file) VALUES (?, ?)', [$studio, $filename]);
            touchStudio($db, $studio);
        });
    } catch (Throwable $error) {
        @unlink(imagePath($filename));
        throw $error;
    }
}

function sendImage(PDO $db, string $studio, mixed $version, mixed $asset = null, mixed $background = null): void
{
    if ($background !== null) {
        $file = is_string($background) && ctype_digit($background) ? backgroundFile($db, $studio, (int) $background) : false;
    } elseif ($asset !== null) {
        $file = is_string($asset) && ctype_digit($asset)
            ? query($db, 'SELECT file FROM studio_images WHERE studio_id = ? AND id = ?', [$studio, (int) $asset])->fetchColumn() : false;
    } elseif ($version === 'source') {
        $file = query($db, 'SELECT source_file FROM studios WHERE id = ?', [$studio])->fetchColumn();
    } elseif (is_string($version) && ctype_digit($version)) {
        $file = visibleVersion($db, $studio, (int) $version)['image_file'];
    } else {
        throw new RequestError(404, 'Изображение недоступно.');
    }
    if (!is_string($file) || !is_file(imagePath($file))) {
        throw new RequestError(404, 'Изображение недоступно.');
    }
    $path = imagePath($file);
    header('Content-Type: ' . match (pathinfo($path, PATHINFO_EXTENSION)) {
        'png' => 'image/png',
        'webp' => 'image/webp',
        default => 'image/jpeg',
    });
    header('Content-Length: ' . filesize($path));
    readfile($path);
}

function requestId(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $value)) {
        throw new RequestError(422, 'Не удалось отправить запрос. Обновите страницу.');
    }
    return $value;
}

function validateSettings(mixed $input): array
{
    if (!is_array($input)) {
        throw new RequestError(422, 'Выберите настройки.');
    }
    $type = $input['type'] ?? null;
    $scene = $input['scene'] ?? null;
    $format = $input['format'] ?? null;
    if (!is_string($type) || !is_string($scene) || !isset(SCENES[$type][$scene]) || !in_array($format, FORMATS, true)) {
        throw new RequestError(422, 'Проверьте тип фото, оформление и формат.');
    }
    $settings = [
        'type' => $type,
        'scene' => $scene,
        'format' => $format,
        'wish' => boundedText($input['wish'] ?? '', 600, 'Пожелание должно быть короче 601 символа.'),
    ];
    if ($scene === 'custom') {
        $color = $input['color'] ?? null;
        if (!is_string($color) || !preg_match('/^#[0-9a-f]{6}$/iD', $color)) {
            throw new RequestError(422, 'Выберите цвет фона.');
        }
        $settings['color'] = strtolower($color);
    }
    if ($scene === 'uploaded') {
        $background = $input['background_id'] ?? null;
        if (!is_int($background) || $background <= 0) {
            throw new RequestError(422, 'Загрузите изображение для фона.');
        }
        $settings['background_id'] = $background;
    }
    return $settings;
}

function chatImageIds(PDO $db, string $studio, mixed $ids): array
{
    if (!is_array($ids) || !array_is_list($ids) || count($ids) > EXTRA_IMAGE_LIMIT
        || !array_all($ids, static fn($id): bool => is_int($id) && $id > 0) || count($ids) !== count(array_unique($ids))) {
        throw new RequestError(422, 'К сообщению можно прикрепить до четырёх фотографий.');
    }
    foreach ($ids as $id) {
        if (!query($db, "SELECT 1 FROM studio_images WHERE studio_id = ? AND id = ? AND purpose = 'chat'", [$studio, $id])->fetchColumn()) {
            throw new RequestError(404, 'Вложение недоступно.');
        }
    }
    return $ids;
}

function linkImages(PDO $db, int $operation, string $stage, array $ids): void
{
    foreach ($ids as $id) {
        query($db, 'INSERT INTO operation_images (operation_id, image_id, stage) VALUES (?, ?, ?)', [$operation, $id, $stage]);
    }
}

function saveOperationInputs(PDO $db, string $studio, int $operation): void
{
    query($db, 'INSERT INTO operation_inputs (operation_id, source_file, history_message_id)
        SELECT o.id, CASE WHEN parent_input.operation_id IS NULL THEN s.source_file ELSE parent_input.source_file END,
            COALESCE((SELECT MAX(id) FROM messages WHERE studio_id = s.id), 0)
        FROM operations o JOIN studios s ON s.id = o.studio_id
        LEFT JOIN versions parent ON parent.id = o.parent_id AND parent.studio_id = s.id
        LEFT JOIN operation_inputs parent_input ON parent_input.operation_id = parent.operation_id
        WHERE o.id = ? AND s.id = ?
        ON CONFLICT (operation_id) DO UPDATE SET source_file = excluded.source_file, history_message_id = excluded.history_message_id',
        [$operation, $studio]);
}

function submitOperation(PDO $db, string $studio, array $payload): array
{
    $request = requestId($payload['request_id'] ?? null);
    $kind = $payload['kind'] ?? null;
    if (!in_array($kind, ['generate', 'edit'], true)) {
        throw new RequestError(422, 'Неизвестное действие.');
    }
    $parent = $payload['version'] ?? null;
    $command = boundedText($payload['command'] ?? '', 900, 'Сообщение должно быть короче 901 символа.');
    $attachments = chatImageIds($db, $studio, $payload['images'] ?? []);
    $hasMessage = $command !== '' || $attachments !== [];
    if ($kind === 'edit') {
        if (!is_int($parent) || $parent <= 0) {
            throw new RequestError(422, 'Выберите версию для правки.');
        }
        $settings = studioVersion($db, $studio, $parent)['settings'];
        if (!$hasMessage) {
            throw new RequestError(422, 'Введите команду или приложите фото.');
        }
    } else {
        if ($parent !== null) {
            throw new RequestError(422, 'Для правки готового кадра выберите версию.');
        }
        $input = validateSettings($payload['settings'] ?? null);
        if (isset($input['background_id']) && !backgroundFile($db, $studio, $input['background_id'])) {
            throw new RequestError(404, 'Фон недоступен.');
        }
        $settings = json($input);
    }

    return transaction($db, static function () use ($db, $studio, $request, $kind, $parent, $settings, $command, $attachments, $hasMessage): array {
        $existing = query($db, 'SELECT id, kind, parent_id, settings, command, status FROM operations WHERE studio_id = ? AND request_id = ?', [$studio, $request])->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ($existing['kind'] !== $kind || $existing['parent_id'] !== $parent || $existing['settings'] !== $settings || $existing['command'] !== $command
                || array_column(linkedImages($db, $existing['id'], 'command'), 'id') !== $attachments) {
                throw new RequestError(409, 'Эта отправка уже была принята с другой командой.');
            }
            return ['id' => $existing['id'], 'status' => $existing['status']];
        }
        if ($parent !== null) {
            visibleVersion($db, $studio, $parent);
        }
        $source = query($db, 'SELECT source_file FROM studios WHERE id = ?', [$studio])->fetchColumn();
        if (!$source && !$hasMessage) {
            throw new RequestError(422, 'Сначала загрузите исходное фото.');
        }
        if (!$source && $kind === 'generate' && decodeSettings($settings)['scene'] === 'original') {
            throw new RequestError(422, 'Чтобы сохранить оригинальный фон, загрузите исходное фото.');
        }
        $cardImages = cardImageIds($db, $studio);
        $unconfirmed = query($db, "SELECT o.id, o.command, o.answer FROM operations o LEFT JOIN operation_inputs i ON i.operation_id = o.id
            WHERE o.studio_id = ? AND o.kind = ? AND o.parent_id IS ? AND o.settings = ? AND o.status = 'unknown'
            AND (o.kind = 'edit' OR i.operation_id IS NULL OR i.source_file IS ?)
            AND (command = ? OR trim(command || char(10) || answer, char(10)) = ? OR answer = ?)",
            [$studio, $kind, $parent, $settings, $source, $command, $command, $command])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($unconfirmed as $attempt) {
            $prior = array_column(linkedImages($db, $attempt['id'], 'command'), 'id');
            $answerImages = array_column(linkedImages($db, $attempt['id'], 'answer'), 'id');
            $combined = array_values(array_unique([...$prior, ...$answerImages]));
            $priorText = trim($attempt['command'] . "\n" . ($attempt['answer'] ?? ''), "\n");
            if (array_column(linkedImages($db, $attempt['id'], 'card'), 'id') !== $cardImages) {
                continue;
            }
            if (($command === $attempt['command'] && $prior === $attachments)
                || (($command === $priorText || $command === $attempt['answer']) && array_slice($combined, -EXTRA_IMAGE_LIMIT) === $attachments)) {
                throw new RequestError(409, 'Пока не удалось подтвердить результат предыдущего запроса.');
            }
        }
        query($db, "INSERT INTO operations (studio_id, request_id, kind, parent_id, settings, command, status) VALUES (?, ?, ?, ?, ?, ?, 'queued')", [$studio, $request, $kind, $parent, $settings, $command]);
        $id = (int) $db->lastInsertId();
        saveOperationInputs($db, $studio, $id);
        linkImages($db, $id, 'card', $cardImages);
        linkImages($db, $id, 'command', $attachments);
        if ($hasMessage) {
            addMessage($db, ['studio_id' => $studio, 'id' => $id], 'command', $command);
        }
        if ($kind === 'generate' && $source) {
            query($db, 'UPDATE studios SET settings = ? WHERE id = ?', [$settings, $studio]);
        }
        touchStudio($db, $studio);
        return ['id' => $id, 'status' => 'queued'];
    });
}

function answerOperation(PDO $db, string $studio, array $payload): array
{
    $request = requestId($payload['request_id'] ?? null);
    $answer = boundedText($payload['answer'] ?? '', 900, 'Ответ должен быть короче 901 символа.');
    $attachments = chatImageIds($db, $studio, $payload['images'] ?? []);
    if ($answer === '' && $attachments === []) {
        throw new RequestError(422, 'Введите ответ или приложите фото.');
    }
    return transaction($db, static function () use ($db, $studio, $request, $answer, $attachments): array {
        $operation = query($db, 'SELECT * FROM operations WHERE studio_id = ? AND request_id = ?', [$studio, $request])->fetch(PDO::FETCH_ASSOC);
        if (!$operation) {
            throw new RequestError(404, 'Правка недоступна.');
        }
        if ($operation['answer'] === $answer && array_column(linkedImages($db, $operation['id'], 'answer'), 'id') === $attachments) {
            return ['id' => $operation['id'], 'status' => $operation['status']];
        }
        if ($operation['status'] !== 'question') {
            throw new RequestError(409, 'Для этой операции нельзя отправить новый ответ.');
        }
        if ($operation['parent_id'] !== null) {
            visibleVersion($db, $studio, $operation['parent_id']);
        }
        saveOperationInputs($db, $studio, $operation['id']);
        query($db, "UPDATE operations SET answer = ?, status = 'queued', revision = revision + 1, updated_at = unixepoch() WHERE id = ?", [$answer, $operation['id']]);
        linkImages($db, $operation['id'], 'answer', $attachments);
        addMessage($db, $operation, 'answer', $answer);
        touchStudio($db, $studio);
        return ['id' => $operation['id'], 'status' => 'queued'];
    });
}

function changeVersionVisibility(PDO $db, string $studio, array $payload): void
{
    $version = $payload['version'] ?? null;
    $removed = $payload['removed'] ?? null;
    if (!is_int($version) || !is_bool($removed)) {
        throw new RequestError(422, 'Выберите версию и действие.');
    }
    transaction($db, static function () use ($db, $studio, $version, $removed): void {
        studioVersion($db, $studio, $version);
        $change = $removed
            ? query($db, 'INSERT OR IGNORE INTO removed_versions (version_id) VALUES (?)', [$version])
            : query($db, 'DELETE FROM removed_versions WHERE version_id = ?', [$version]);
        if ($change->rowCount()) {
            touchStudio($db, $studio);
        }
    });
}
