<?php

declare(strict_types=1);

require_once __DIR__ . '/storage.php';

function realtimeConfig(string $studio, string $secretHash): ?array
{
    $port = getenv('STUDIO_WS_PORT');
    $url = getenv('STUDIO_WS_URL');
    if (!$port && !$url) {
        return null;
    }
    $expires = time() + 900;
    $claim = "$studio.$expires";
    return [
        'port' => $port ? (int) $port : null,
        'url' => $url ?: null,
        'ticket' => $claim . '.' . hash_hmac('sha256', $claim, $secretHash),
    ];
}

function ticketStudio(PDO $db, string $ticket): ?string
{
    if (!preg_match('/^([0-9a-f]{32})\.(\d{10})\.([0-9a-f]{64})$/D', $ticket, $matches) || (int) $matches[2] < time()) {
        return null;
    }
    [, $studio, $expires, $signature] = $matches;
    $secret = query($db, 'SELECT secret_hash FROM studios WHERE id = ?', [$studio])->fetchColumn();
    return $secret && hash_equals(hash_hmac('sha256', "$studio.$expires", $secret), $signature) ? $studio : null;
}

function upgradeResponse(string $request): ?string
{
    $lines = explode("\r\n", $request);
    if (array_shift($lines) !== 'GET /events HTTP/1.1') {
        return null;
    }
    $headers = [];
    foreach ($lines as $line) {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $headers[strtolower($parts[0])] = trim($parts[1]);
        }
    }
    $key = $headers['sec-websocket-key'] ?? '';
    $origin = $headers['origin'] ?? '';
    $expectedOrigin = getenv('STUDIO_WS_ORIGIN');
    $originMatches = $expectedOrigin ? $origin === $expectedOrigin : preg_match('~^http://(?:127\.0\.0\.1|localhost)(?::\d+)?$~D', $origin);
    if (!$originMatches || strtolower($headers['upgrade'] ?? '') !== 'websocket' || ($headers['sec-websocket-version'] ?? '') !== '13'
        || !in_array('upgrade', array_map('trim', explode(',', strtolower($headers['connection'] ?? ''))), true)
        || strlen(base64_decode($key, true) ?: '') !== 16) {
        return null;
    }
    $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    return "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n";
}

function readFrame(string &$buffer): ?array
{
    if (strlen($buffer) < 2) {
        return null;
    }
    $type = ord($buffer[0]);
    $length = ord($buffer[1]) & 127;
    if (($type & 240) !== 128 || !(ord($buffer[1]) & 128) || $length > 126) {
        throw new RuntimeException('Unsupported frame');
    }
    $offset = 2;
    if ($length === 126) {
        if (strlen($buffer) < 4) {
            return null;
        }
        $length = unpack('n', substr($buffer, 2, 2))[1];
        $offset = 4;
    }
    $opcode = $type & 15;
    if ($length > 1024 || ($opcode >= 8 && $length > 125)) {
        throw new RuntimeException('Frame too large');
    }
    $end = $offset + 4 + $length;
    if (strlen($buffer) < $end) {
        return null;
    }
    $mask = substr($buffer, $offset, 4);
    $payload = substr($buffer, $offset + 4, $length) ^ substr(str_repeat($mask, (int) ceil($length / 4)), 0, $length);
    $buffer = substr($buffer, $end);
    return [$opcode, $payload];
}

function publishFrame($client, string $payload, int $opcode = 1): bool
{
    $length = strlen($payload);
    $frame = chr(128 | $opcode) . ($length <= 125 ? chr($length) : chr(126) . pack('n', $length)) . $payload;
    return @fwrite($client, $frame) === strlen($frame);
}
