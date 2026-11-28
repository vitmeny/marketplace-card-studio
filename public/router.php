<?php

declare(strict_types=1);

require __DIR__ . '/../app/http.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET' && in_array($path, ['/assets/studio.js', '/assets/studio.css', '/assets/preview.js', '/assets/realtime.js'], true)) {
    return false;
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

if ($method === 'GET' && $path === '/') {
    header('Content-Type: text/html; charset=UTF-8');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' blob: data:; connect-src 'self' ws: wss:; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    readfile(__DIR__ . '/index.html');
    return true;
}

header('Cache-Control: private, no-store');

try {
    if ($method === 'POST' && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        throw new RequestError(403, 'Запрос недоступен из другого сайта.');
    }
    $connection = db();

    $root = sessionStudio($connection, create: $method === 'GET' && $path === '/api/state');
    if ($method === 'POST' && $path === '/api/studios') {
        respond(['studio' => addStudio($connection, $root)], 201);
        return true;
    }

    $studio = selectedStudio($connection, $root, $_GET['studio'] ?? null);
    if ($method === 'GET' && $path === '/api/state') {
        respond(snapshot($connection, $studio, $root));
        return true;
    }

    if ($method === 'GET' && $path === '/api/image') {
        sendImage($connection, $studio, $_GET['version'] ?? 'source', $_GET['asset'] ?? null, $_GET['background'] ?? null);
        return true;
    }

    if ($method === 'POST' && $path === '/api/source') {
        saveSource($connection, $studio, $_FILES['photo'] ?? []);
        respond(snapshot($connection, $studio, $root));
        return true;
    }

    if ($method === 'POST' && $path === '/api/attachments') {
        respond(saveAttachment($connection, $studio, $_FILES['photo'] ?? [], $_POST['purpose'] ?? null), 201);
        return true;
    }

    if ($method === 'POST' && $path === '/api/background') {
        saveBackground($connection, $studio, $_FILES['photo'] ?? []);
        respond(snapshot($connection, $studio, $root), 201);
        return true;
    }

    if ($method === 'POST' && $path === '/api/attachment-removal') {
        removeCardImage($connection, $studio, readJson()['id'] ?? null);
        respond(snapshot($connection, $studio, $root));
        return true;
    }

    if ($method === 'POST' && $path === '/api/operations') {
        respond(submitOperation($connection, $studio, readJson()), 202);
        return true;
    }

    if ($method === 'POST' && $path === '/api/answer') {
        respond(answerOperation($connection, $studio, readJson()), 202);
        return true;
    }

    if ($method === 'POST' && $path === '/api/version-visibility') {
        changeVersionVisibility($connection, $studio, readJson());
        respond(snapshot($connection, $studio, $root));
        return true;
    }

    throw new RequestError(404, 'Страница недоступна.');
} catch (RequestError $error) {
    respond(['error' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    error_log('Studio HTTP: ' . $error::class);
    respond(['error' => 'Сервер не смог выполнить запрос. Попробуйте снова.'], 500);
}

return true;
