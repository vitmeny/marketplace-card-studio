<?php

declare(strict_types=1);

function productPng(int $width, int $height, int $background): string
{
    $chunk = static fn(string $type, string $body): string => pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));
    $pixels = '';
    for ($y = 0; $y < $height; $y++) {
        $pixels .= "\0";
        for ($x = 0; $x < $width; $x++) {
            $center = abs($x / $width - 0.5);
            $position = $y / $height;
            $pixels .= match (true) {
                $center < 0.18 && $position > 0.17 && $position < 0.25 => "\x26\x23\x31",
                $center < 0.145 && $position > 0.25 && $position < 0.81 => $position > 0.47 && $position < 0.53 ? "\xD8\xD4\xD0" : "\x76\x52\x96",
                default => chr($background) . chr($background - 6) . chr($background - 12),
            };
        }
    }
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNC5', $width, $height, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress($pixels)) . $chunk('IEND', '');
}

function reviewBackground(array $request, array $input, array $background): ?array
{
    $content = $request['messages'][1]['content'];
    $number = $background['image_number'];
    $uri = $content[$number]['image_url']['url'] ?? '';
    $data = base64_decode(explode(',', $uri, 2)[1] ?? '', true);
    if (count($content) !== count($input['images']) + 1 || !$data || getimagesizefromstring($data) === false
        || !str_contains($request['messages'][0]['content'], 'never by number')) {
        return null;
    }
    if ($input['requested_edit'] === 'поставь товар на этот фон' && ($number !== 3 || (getimagesizefromstring($data)[0] ?? 0) !== 420)) {
        return null;
    }
    return ['comment' => 'Фон сопоставлен с референсом.'];
}

function imageWithPurpose(array $manifest, string $role): ?array
{
    return array_find($manifest, static fn(array $image): bool => in_array($role, array_column($image['purposes'] ?? [], 'role'), true));
}

function inputWidth(array $input): int
{
    $parts = explode(',', $input['image_url']['url'] ?? '', 2);
    $bytes = base64_decode($parts[1] ?? '', true);
    return $bytes ? (getimagesizefromstring($bytes)[0] ?? 0) : 0;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/fixture.png') {
    header('Content-Type: image/png');
    echo productPng(360, 420, 199);
    return;
}

header('Content-Type: application/json');
$request = json_decode(file_get_contents('php://input'), true);
$usage = ['prompt_tokens' => 10, 'completion_tokens' => 4, 'total_tokens' => 14, 'cost' => 0];
$lampTitle = 'Кольцевая лампа с держателем для телефона';
$lampDetails = "\n\n• Кольцевая форма — для освещения при фото- и видеосъёмке.\n• Держатель в центре кольца — удобно расположить телефон для съёмки.\n• Настольное основание — лампу можно разместить на рабочей поверхности.";
$lampDraft = $lampTitle . $lampDetails;
$lampNote = 'Яркость, режимы света и способ питания по фото определить нельзя.';
if ($path === '/chat/completions' && !empty($request['messages'][1]['content'])) {
    $required = $request['response_format']['json_schema']['schema']['required'] ?? null;
    $input = json_decode($request['messages'][1]['content'][0]['text'], true);
    $command = $input['message'] ?? '';
    $approval = $input['latest_reply']['id'] ?? 0;
    $historicDraft = array_find($input['history'] ?? [], static fn(array $message): bool => ($message['chat_reply'] ?? false) && str_contains($message['body'], $lampTitle));
    $target = array_find($input['versions'] ?? [], static fn(array $version): bool => $version['id'] === $input['selected_version_id']);
    $reviewContext = $input['context'] ?? [];
    $viewNote = 'оставь кольцо по центру';
    $manifest = $input['images'] ?? [];
    $attached = array_find($manifest, static fn(array $image): bool => in_array($image['origin'] ?? '', ['command', 'answer'], true));
    $compoundCommand = 'Поменяй товар и фон по этим фото';
    $compoundProduct = null;
    $compoundBackground = null;
    if ($command === $compoundCommand) {
        foreach ($manifest as $image) {
            $width = inputWidth($request['messages'][1]['content'][$image['image_number']]);
            if ($width === 420) $compoundProduct = $image;
            if ($width === 510) $compoundBackground = $image;
        }
    }
    $historicalImage = array_find($manifest, static fn(array $image): bool => ($image['origin'] ?? '') === 'history'
        && array_any($input['history'], static fn(array $message): bool => $message['id'] === $image['message_id'] && $message['has_images']));
    $validCount = count($request['messages'][1]['content']) === 2 + (int) ($input['product_identity_available'] ?? false) + count($manifest);
    $creationSchema = ['action', 'content', 'render_text', 'approved_reply_id', 'references'];
    $primary = ['id' => 0, 'role' => 'product', 'instruction' => 'Основное фото товара.'];
    $creationReference = array_find($manifest, static fn(array $image): bool => ($image['origin'] ?? '') === 'history');
    $reviewBackground = imageWithPurpose($manifest, 'background');
    $reviewProduct = imageWithPurpose($manifest, 'replacement_product');
    $reviewElement = imageWithPurpose($manifest, 'element');
    $reviewOther = imageWithPurpose($manifest, 'other');
    $plannedWording = array_any($input['history'] ?? [], static fn(array $message): bool => str_contains($message['body'], '450 мл'));
    $data = match (true) {
        $required === $creationSchema && count($request['messages'][1]['content']) !== 1 + count($manifest) => null,
        $required === $creationSchema && $command === 'Опиши преимущества лампы для карточки' =>
            ['action' => 'reply', 'content' => "Вариант текста для карточки:\n\n**$lampTitle**$lampDetails\n\n$lampNote", 'render_text' => '', 'references' => []],
        $required === $creationSchema && !$input['source_available'] && $command === 'Создай фото вымышленной синей кружки' =>
            ['action' => 'create', 'content' => $command, 'render_text' => '', 'references' => []],
        $required === $creationSchema && !$input['source_available'] =>
            ['action' => 'reply', 'content' => 'Загрузите фото товара, чтобы создать кадр по описанию.', 'render_text' => '', 'references' => []],
        $required === $creationSchema && $command === 'поставь товар на этот фон' && $attached !== null =>
            ['action' => 'create', 'content' => 'Поставь товар на приложенный фон', 'render_text' => '',
                'references' => [$primary, ['id' => $attached['id'], 'role' => 'background', 'instruction' => 'Используй только фон.']]],
        $required === $creationSchema && $input['create_button'] && $input['settings']['wish'] === 'Уточнить фон новой версии' && $input['answer'] === null =>
            ['action' => 'ask', 'content' => 'Какой оттенок фона выбрать?', 'render_text' => '', 'references' => []],
        $required === $creationSchema && $command === 'ок примени' && $historicDraft !== null =>
            ['action' => 'create', 'content' => 'Добавь согласованный текст', 'render_text' => $lampDraft,
                'approved_reply_id' => $historicDraft['id'], 'references' => [$primary]],
        $required === $creationSchema && $input['create_button'] && $creationReference !== null && $plannedWording =>
            ['action' => 'create', 'content' => 'Сделай мягкий свет у окна', 'render_text' => '450 мл',
                'references' => [$primary, ['id' => $creationReference['id'], 'role' => 'style', 'instruction' => 'Мягкий свет, как у окна.']]],
        $required === $creationSchema && $command === 'Сделай кадр у окна' =>
            ['action' => 'create', 'content' => $command, 'render_text' => '', 'references' => [$primary]],
        $required === $creationSchema && $input['create_button'] && $input['settings']['wish'] === 'Товар на втором фото' =>
            ['action' => 'create', 'content' => 'Создай кадр товара со второго фото', 'render_text' => '',
                'references' => [['id' => 0, 'role' => 'style', 'instruction' => 'Используй только мягкий свет.'],
                    ['id' => $manifest[1]['id'], 'role' => 'product', 'instruction' => 'Основное фото товара.']]],
        $required === $creationSchema && $input['create_button'] =>
            ['action' => 'create', 'content' => 'Сохрани детали товара', 'render_text' => str_contains($input['settings']['wish'], '450 мл') ? '450 мл' : '',
                'references' => [$primary, ...array_map(static fn(array $image): array => ['id' => $image['id'], 'role' => 'style', 'instruction' => 'Мягкий свет.'], array_slice($manifest, 1, 1))]],
        $required === $creationSchema => null,
        $required === ['references'] && count($request['messages'][1]['content']) === 1 + count($manifest) && $manifest[0]['id'] === 0 =>
            $input['settings']['wish'] === 'Товар на втором фото' ? [
                'references' => [
                    ['id' => 0, 'role' => 'style', 'instruction' => 'Используй только мягкий свет.'],
                    ['id' => $manifest[1]['id'], 'role' => 'product', 'instruction' => 'Основное фото товара.'],
                ],
            ] : [
                'references' => [
                    ['id' => 0, 'role' => 'product', 'instruction' => 'Основное фото товара.'],
                    ['id' => $manifest[1]['id'], 'role' => 'style', 'instruction' => 'Используй только мягкий свет.'],
                ],
            ],
        $required === ['comment'] && $input['requested_edit'] === $compoundCommand =>
            $reviewProduct !== null && $reviewBackground !== null && count($manifest) === 4
                && inputWidth($request['messages'][1]['content'][$reviewProduct['image_number']]) === 420
                && inputWidth($request['messages'][1]['content'][$reviewBackground['image_number']]) === 510
                && in_array('Возьми обстановку без товара.', array_column($reviewBackground['purposes'], 'instruction'), true)
                ? ['comment' => 'Товар и фон сопоставлены со своими фотографиями.'] : null,
        $required === ['comment'] && $reviewBackground !== null => reviewBackground($request, $input, $reviewBackground),
        $required === ['comment'] && $reviewProduct !== null =>
            $reviewProduct['image_number'] === imageWithPurpose($manifest, 'product_identity')['image_number']
                && imageWithPurpose($manifest, 'previous_version') !== null
                && in_array('markings', $reviewContext['changed_parts'], true)
                && in_array(inputWidth($request['messages'][1]['content'][$reviewProduct['image_number']]), [360, 420], true)
                && in_array('Перенеси только новый товар и его маркировку.', array_column($reviewProduct['purposes'], 'instruction'), true)
                ? ['comment' => 'Товар и его маркировка сопоставлены с фото замены.'] : null,
        $required === ['comment'] && $reviewElement !== null =>
            inputWidth($request['messages'][1]['content'][$reviewElement['image_number']]) === 480
                && imageWithPurpose($manifest, 'previous_version') !== null
                && $reviewContext['changed_parts'] === ['element'] && $reviewProduct === null
                && in_array('Перенеси только крышку.', array_column($reviewElement['purposes'], 'instruction'), true)
                ? ['comment' => 'Крышка сопоставлена с приложенным фото.'] : null,
        $required === ['comment'] && $reviewOther !== null =>
            in_array('Возьми направление света справа.', array_column($reviewOther['purposes'], 'instruction'), true)
                ? ['comment' => 'Свет сопоставлен с приложенным фото.'] : null,
        $required === ['comment'] && $input['requested_edit'] === 'Сделай фон теплее, крышку оставь' =>
            $reviewElement === null && $reviewProduct === null
                && inputWidth($request['messages'][1]['content'][imageWithPurpose($manifest, 'product_identity')['image_number']]) === 420
                && str_contains($request['messages'][0]['content'], 'It takes priority over the identity image for previously edited details')
                ? ['comment' => 'Крышка проверена по предыдущей версии.'] : null,
        $required === ['comment'] && in_array($input['requested_edit'], ['Поменяй только фон на светло-серый; оставь кольцо по центру', 'Сделай только фон теплее'], true) =>
            count($request['messages'][1]['content']) === 4 && $reviewContext['approved_text'] === $lampDraft
                && ($reviewContext['preserve_notes']['view'] ?? null) === $viewNote
                ? ['comment' => 'Фон изменён. Надпись, ракурс и маркировка сохранены.'] : null,
        $required === ['comment'] && $input['requested_edit'] === 'Создай фото вымышленной синей кружки' =>
            imageWithPurpose($manifest, 'result') !== null && count($manifest) === 1
                ? ['comment' => 'Концепт оценён по описанию.'] : null,
        $required === ['comment'] && $input['requested_edit'] === 'Замени только фон концепта' =>
            imageWithPurpose($manifest, 'previous_version') !== null && imageWithPurpose($manifest, 'result') !== null && count($manifest) === 2
                ? ['comment' => 'Правка сопоставлена с предыдущей версией.'] : null,
        $required === ['comment'] => ['comment' => 'Форма и цвет термокружки сохранены.'],
        $required !== ['action', 'content', 'render_text', 'approved_reply_id', 'changed_parts', 'remove_text', 'preserve_notes', 'references'] || !$validCount => null,
        $command === 'Замени только фон концепта' => !$input['product_identity_available'] && $manifest === []
            ? ['action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['background']] : null,
        $command === $compoundCommand && $compoundProduct !== null && $compoundBackground !== null => [
            'action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['product', 'background'],
            'references' => [
                ['id' => $compoundBackground['id'], 'role' => 'background', 'instruction' => 'Возьми обстановку без товара.'],
                ['id' => $compoundProduct['id'], 'role' => 'replacement_product', 'instruction' => 'Перенеси только новый товар и его маркировку.'],
            ],
        ],
        $command === 'Поменяй на это' && $attached !== null && $input['answer'] === null =>
            ['action' => 'ask', 'content' => 'Какую часть кадра заменить по этому фото?', 'render_text' => ''],
        $command === 'Поменяй на это' && $input['answer'] === 'Только крышку' && $attached !== null => [
            'action' => 'edit', 'content' => 'Замени крышку после уточнения', 'render_text' => '', 'changed_parts' => ['element'],
            'references' => [['id' => $attached['id'], 'role' => 'element', 'instruction' => 'Перенеси только крышку.']],
        ],
        $command === 'Сделай фон теплее, крышку оставь' =>
            ['action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['background']],
        $command === 'Поменяй товар на этот' && $attached !== null => [
            'action' => 'edit', 'content' => 'Замени товар целиком', 'render_text' => '', 'changed_parts' => ['product'],
            'references' => [['id' => $attached['id'], 'role' => 'replacement_product', 'instruction' => 'Перенеси только новый товар и его маркировку.']],
        ],
        $command === 'Верни исходный товар' && in_array(0, array_column($manifest, 'id'), true) => [
            'action' => 'edit', 'content' => 'Верни исходный товар', 'render_text' => '', 'changed_parts' => ['product'],
            'references' => [['id' => 0, 'role' => 'replacement_product', 'instruction' => 'Перенеси только новый товар и его маркировку.']],
        ],
        $command === 'Замени крышку на эту' && $attached !== null => [
            'action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['element'],
            'references' => [['id' => $attached['id'], 'role' => 'element', 'instruction' => 'Перенеси только крышку.']],
        ],
        $command === 'Возьми направление света с фото' && $attached !== null => [
            'action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['lighting'],
            'references' => [['id' => $attached['id'], 'role' => 'other', 'instruction' => 'Возьми направление света справа.']],
        ],
        $command === 'Оставь новый товар, сделай фон теплее' =>
            ['action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['background']],
        $command === 'Замени только фон' && $attached !== null => [
            'action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['background'],
            'references' => [['id' => $attached['id'], 'role' => 'replacement_product', 'instruction' => 'Конфликтующая роль.']],
        ],
        $command === '' && $attached !== null && $input['answer'] === null =>
            ['action' => 'ask', 'content' => 'Использовать фото как пример фона или стиля?', 'render_text' => ''],
        $command === 'Нужен пример фона' && $input['answer'] === null =>
            ['action' => 'ask', 'content' => 'Прикрепите фото фона.', 'render_text' => ''],
        $attached !== null && ($command === 'Замени фон как на приложенном фото' || $input['answer'] === 'Только фон' || ($input['answer'] === '' && $attached['origin'] === 'answer')) =>
            ['action' => 'edit', 'content' => 'Возьми с приложенного фото только фон', 'render_text' => '', 'changed_parts' => ['background'],
                'references' => [['id' => $attached['id'], 'role' => 'background', 'instruction' => 'Перенеси только цвет и фактуру фона.']]],
        $command === 'Используй прошлое фото как фон' => $historicalImage !== null
            ? ['action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['background'],
                'references' => [['id' => $historicalImage['id'], 'role' => 'background', 'instruction' => 'Перенеси только фон.']]]
            : null,
        $command === 'Неверный ID референса' && $attached !== null =>
            ['action' => 'edit', 'content' => 'Замени фон', 'render_text' => '', 'changed_parts' => ['background'],
                'references' => [['id' => -1, 'role' => 'background', 'instruction' => 'Фон.']]],
        $command === 'Уточнить сцену' && $input['answer'] === null => ['action' => 'ask', 'content' => 'Какое оформление выбрать?', 'render_text' => ''],
        $command === 'Уточнить сцену' && $input['answer'] === 'Сбой после уточнения' =>
            ['action' => 'edit', 'content' => 'Вызвать ошибку после задержки', 'render_text' => ''],
        $command === 'Как выглядит товар?' => ['action' => 'reply', 'content' => 'Термокружка лежит на светлом фоне.', 'render_text' => ''],
        $command === 'Опиши преимущества лампы для карточки' => ['action' => 'reply', 'content' => "Вариант текста для карточки:\n\n**$lampTitle**$lampDetails\n\n$lampNote", 'render_text' => ''],
        $command === 'ок примени' || ($input['answer'] ?? null) === 'Примени предложенный текст' =>
            ['action' => 'edit', 'content' => 'Добавь согласованный текст на свободную часть кадра', 'render_text' => $lampDraft, 'approved_reply_id' => $approval],
        $command === 'Примени текст про лампу из другой версии' && $historicDraft !== null && count($input['history']) > 10
            && $historicDraft['selected_version_id'] !== $input['selected_version_id'] =>
            ['action' => 'edit', 'content' => 'Добавь согласованный текст на свободную часть кадра', 'render_text' => $lampDraft, 'approved_reply_id' => $historicDraft['id']],
        $command === 'Примени текст про лампу из другой версии' => null,
        $command === 'Примени текст из подготовки' && $historicDraft !== null && $historicDraft['selected_version_id'] === null =>
            ['action' => 'edit', 'content' => 'Добавь согласованный текст', 'render_text' => $lampDraft, 'approved_reply_id' => $historicDraft['id']],
        $command === 'Применить неподтверждённые характеристики' =>
            ['action' => 'edit', 'content' => 'Добавь надпись', 'render_text' => 'Мощность 50 Вт', 'approved_reply_id' => $approval],
        $command === 'Применить ответ с неверным номером' =>
            ['action' => 'edit', 'content' => 'Добавь надпись', 'render_text' => $lampDraft, 'approved_reply_id' => $approval + 1],
        $command === 'Поменяй только фон на светло-серый; оставь кольцо по центру' && $target['context']['approved_text'] === $lampDraft =>
            ['action' => 'edit', 'content' => 'Поменяй только фон на светло-серый', 'render_text' => '', 'changed_parts' => ['background'], 'preserve_notes' => [['part' => 'view', 'text' => $viewNote]]],
        $command === 'Сделай только фон теплее' && $target['context']['approved_text'] === $lampDraft && $target['context']['preserve_notes']['view'] === $viewNote =>
            ['action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['background']],
        in_array($command, ['Поменяй только фон на светло-серый; оставь кольцо по центру', 'Сделай только фон теплее'], true) => null,
        $command === 'Поменяй ракурс на вид сверху' => ['action' => 'edit', 'content' => $command, 'render_text' => '', 'changed_parts' => ['view']],
        $command === 'Убери надпись с кадра' => ['action' => 'edit', 'content' => $command, 'render_text' => '', 'remove_text' => true, 'changed_parts' => ['lettering']],
        $command === 'Придумай надпись' => ['action' => 'edit', 'content' => $command, 'render_text' => '900 мл'],
        default => ['action' => 'edit', 'content' => $command, 'render_text' => str_contains($command, '450 мл') ? '450 мл' : ''],
    };
    if ($data === null) {
        http_response_code(400);
        echo '{"error":"unexpected schema"}';
        return;
    }
    if (isset($data['action'])) {
        $data += [
            'approved_reply_id' => 0,
            'changed_parts' => $data['action'] === 'edit' ? [$data['render_text'] !== '' ? 'lettering' : 'other'] : [],
            'remove_text' => false,
            'preserve_notes' => [],
            'references' => [],
        ];
    }
    echo json_encode(['id' => 'fixture-chat', 'model' => 'openai/gpt-6.1-terra', 'usage' => $usage, 'choices' => [['message' => ['content' => json_encode($data)]]]]);
    return;
}

$prompt = $request['prompt'] ?? '';
$ratio = $request['aspect_ratio'] ?? '';
$references = $request['input_references'] ?? [];
$concept = str_contains($prompt, 'Agreed brief: Создай фото вымышленной синей кружки');
$conceptEdit = str_contains($prompt, 'Requested edit: Замени только фон концепта');
$expected = match (true) {
    $concept => 0,
    $conceptEdit => 1,
    default => str_contains($prompt, 'Requested edit:') ? 2 : 1,
};
$withRoles = str_contains($prompt, 'Use these numbered input images only for their assigned roles:');
$onlyProduct = $withRoles && $expected === 1 && !str_contains($prompt, '"image_number":2');
$withUploadedBackground = str_contains($prompt, 'with the separately uploaded background');
$sceneReference = str_contains($prompt, 'Поставь товар на приложенный фон');
$compoundEdit = str_contains($prompt, 'Requested edit: Поменяй товар и фон по этим фото');
$replacementEdit = $compoundEdit || str_contains($prompt, 'Requested edit: Замени товар целиком') || str_contains($prompt, 'Requested edit: Верни исходный товар');
$clarifiedElement = str_contains($prompt, 'Requested edit: Замени крышку после уточнения');
$elementEdit = $clarifiedElement || str_contains($prompt, 'Requested edit: Замени крышку на эту');
$lightingEdit = str_contains($prompt, 'Requested edit: Возьми направление света с фото');
$keepLid = str_contains($prompt, 'Requested edit: Сделай фон теплее, крышку оставь');
$newSubject = $keepLid || str_contains($prompt, 'Requested edit: Оставь новый товар, сделай фон теплее');
if ($path !== '/images' || !in_array($ratio, ['1:1', '3:4'], true)
    || count($references) !== $expected + (int) ($compoundEdit || ($withRoles && !$onlyProduct && !$replacementEdit)) + (int) $withUploadedBackground) {
    http_response_code(400);
    echo '{"error":"invalid fixture request"}';
    return;
}
$widths = array_map('inputWidth', $references);
$baseWidths = match (true) {
    $concept => [],
    $conceptEdit => [240],
    $expected === 2 => [240, $newSubject ? 420 : 360],
    default => [360],
};
if (!$withRoles && !$withUploadedBackground && $widths !== $baseWidths) {
    http_response_code(400);
    echo '{"error":"wrong reference images or order"}';
    return;
}
if ($withUploadedBackground && ($widths[0] !== 360 || end($widths) <= 0
    || !str_contains($prompt, 'Use input image ' . count($references) . ' as the designated background')
    || !str_contains($prompt, 'Use only the background from the designated image'))) {
    http_response_code(400);
    echo '{"error":"uploaded background was not supplied alongside the product photo"}';
    return;
}
if ($onlyProduct && (!$withRoles || $widths !== [360] || !str_contains($prompt, '"image_number":1,"role":"product"'))) {
    http_response_code(400);
    echo '{"error":"first frame from chat is missing its product reference"}';
    return;
}
if ($replacementEdit && (!str_contains($prompt, 'Replace the product in the first image with the product shown in the second image')
    || !str_contains($prompt, '"image_number":2,"role":"replacement_product"')
    || !str_contains($prompt, $compoundEdit ? 'Change only the requested parts: product, background, markings.' : 'Change only the requested parts: product, markings.')
    || str_contains($prompt, 'the original product markings, logo, label')
    || !str_contains($prompt, 'the existing card typography, including wording, layout, position, size and style')
    || ($compoundEdit ? ($widths !== [240, 420, 510] || !str_contains($prompt, '"image_number":3,"role":"background"'))
        : $widths !== [240, str_contains($prompt, 'Верни исходный товар') ? 360 : 420]))) {
    http_response_code(400);
    echo '{"error":"replacement must use the new product without disturbing the rest of the frame"}';
    return;
}
if ($elementEdit && ($widths !== [240, $clarifiedElement ? 420 : 360, 480] || !str_contains($prompt, '"image_number":3,"role":"element"')
    || !str_contains($prompt, 'Change only the requested parts: element.')
    || !str_contains($prompt, 'the product shape, proportions, material and color in the selected image outside the specified element'))) {
    http_response_code(400);
    echo '{"error":"element edit must keep its scope and reference"}';
    return;
}
if ($keepLid && (!str_contains($prompt, 'The selected frame takes priority for earlier changes, including replaced components')
    || !str_contains($prompt, 'Change only the requested parts: background.'))) {
    http_response_code(400);
    echo '{"error":"followup must preserve the component in the selected frame"}';
    return;
}
if ($lightingEdit && ($widths !== [240, 360, 420] || !str_contains($prompt, '"image_number":3,"role":"other"')
    || !str_contains($prompt, 'Change only the requested parts: lighting.') || !str_contains($prompt, 'Возьми направление света справа.'))) {
    http_response_code(400);
    echo '{"error":"arbitrary reference purpose was not carried through"}';
    return;
}
if ($withRoles && !$onlyProduct && !$replacementEdit && !$elementEdit && !$lightingEdit && ($expected === 1 ? (
    !str_contains($prompt, '"image_number":1,"role":"product"') || !str_contains($prompt, '"image_number":2,"role":"' . ($sceneReference ? 'background' : 'style') . '"') ||
    (str_contains($prompt, 'Товар на втором фото') ? $widths !== [420, 360] : $widths[0] !== 360 || $widths[1] <= 0)
) : (
    !str_contains($prompt, '"image_number":3,"role":"background"') || str_contains($prompt, '"role":"style"') ||
    !str_contains($prompt, 'Change only the requested parts: background.') ||
    !str_contains($prompt, 'the exact camera angle, framing, scale and position') ||
    !str_contains($prompt, 'the original product markings, logo, label') ||
    !str_contains($prompt, 'the existing card typography, including wording, layout, position, size and style') ||
    $widths[0] !== 240 || !in_array($widths[1], [360, 420], true) || $widths[2] <= 0
))) {
    http_response_code(400);
    echo '{"error":"reference roles, files, or edit scope were not applied"}';
    return;
}
if (str_contains($prompt, 'Agreed brief: Сделай мягкий свет у окна')
    && (!str_contains($prompt, 'only allowed new lettering is this exact seller-approved string: "450 мл"')
        || !str_contains($prompt, '"image_number":2,"role":"style"'))) {
    http_response_code(400);
    echo '{"error":"first frame did not carry over the planned text and reference"}';
    return;
}
if (str_contains($prompt, 'with the background from the original source photo')
    && (!str_contains($prompt, 'Keep the exact existing background from input image 1')
        || !str_contains($prompt, 'Do not replace, restyle, clean up or blur that background')
        || $widths[0] !== 360 || str_contains($prompt, '"role":"background"'))) {
    http_response_code(400);
    echo '{"error":"original background was not anchored on the source photo"}';
    return;
}
if (str_contains($prompt, 'Вызвать ошибку')) {
    if (str_contains($prompt, 'после задержки')) sleep(2);
    http_response_code(429);
    echo '{"error":"controlled failure"}';
    return;
}
if (str_contains($prompt, 'Исход неизвестен')) {
    http_response_code(503);
    echo '{"error":"unconfirmed result"}';
    return;
}
if (str_contains($prompt, 'Встрой красивую надпись «450 мл»') && !str_contains($prompt, 'only allowed new lettering is this exact seller-approved string: "450 мл"')) {
    http_response_code(400);
    echo '{"error":"exact typography missing"}';
    return;
}
if (str_contains($prompt, 'Seller preference: Добавь надпись «450 мл»') && !str_contains($prompt, 'only allowed new lettering is this exact seller-approved string: "450 мл"')) {
    http_response_code(400);
    echo '{"error":"the settings wish lost the seller-provided lettering"}';
    return;
}
if (str_contains($prompt, 'Добавь согласованный текст')
    && (!str_contains($prompt, json_encode($lampDraft, JSON_UNESCAPED_UNICODE)) || str_contains($prompt, $lampNote))) {
    http_response_code(400);
    echo '{"error":"wrong approved text on artwork"}';
    return;
}
if (str_contains($prompt, 'Убери надпись с кадра') && (!str_contains($prompt, 'Remove only the added card copy.') || !str_contains($prompt, 'Do not add or replace any lettering.'))) {
    http_response_code(400);
    echo '{"error":"removing an overlay must not introduce lettering"}';
    return;
}
if ((str_contains($prompt, 'Поменяй только фон на светло-серый') || str_contains($prompt, 'Сделай только фон теплее'))
    && (!str_contains($prompt, 'Change only the requested parts: background.') || !str_contains($prompt, 'the exact camera angle, framing, scale and position') || !str_contains($prompt, 'the original product markings, logo, label')
        || !str_contains($prompt, 'the existing card typography, including wording, layout, position, size and style')
        || !str_contains($prompt, 'Preserve this exact approved wording: ' . json_encode($lampDraft, JSON_UNESCAPED_UNICODE))
        || !str_contains($prompt, 'оставь кольцо по центру'))) {
    http_response_code(400);
    echo '{"error":"background-only edit lost a preservation constraint"}';
    return;
}
if (str_contains($prompt, 'Change only the requested parts: view.') && (str_contains($prompt, 'the exact camera angle') || str_contains($prompt, 'оставь кольцо по центру'))) {
    http_response_code(400);
    echo '{"error":"an explicitly requested new angle must be allowed"}';
    return;
}
if (str_contains($prompt, 'Медленный кадр')) {
    sleep(6);
} elseif (str_contains($prompt, 'Долгая правка')) {
    sleep(2);
} elseif ($sceneReference) {
    sleep(2);
}
$height = $ratio === '1:1' ? 240 : 320;
$bytes = productPng(240, $height, $expected === 2 || $conceptEdit ? 227 : 241);
if (str_contains($prompt, 'Повреждённый кадр')) {
    $bytes = substr($bytes, 0, 33);
}
echo json_encode(['id' => 'fixture-image', 'usage' => $usage, 'data' => [['b64_json' => base64_encode($bytes)]]]);
