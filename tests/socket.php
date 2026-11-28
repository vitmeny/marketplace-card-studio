<?php

declare(strict_types=1);

function connectSocket(string $ticket, bool $valid = true)
{
    $socket = stream_socket_client('tcp://127.0.0.1:8081');
    stream_set_timeout($socket, 4);
    $key = base64_encode(random_bytes(16));
    fwrite($socket, "GET /events HTTP/1.1\r\nHost: 127.0.0.1:8081\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nOrigin: http://127.0.0.1:18080\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: $key\r\n\r\n");
    expect(str_contains(fgets($socket) ?: '', '101 Switching Protocols'), 'Socket handshake did not complete');
    while (($line = fgets($socket)) !== false && $line !== "\r\n") {
    }
    $payload = json(['ticket' => $ticket]);
    $mask = random_bytes(4);
    fwrite($socket, "\x81" . chr(128 | strlen($payload)) . $mask . ($payload ^ substr(str_repeat($mask, 32), 0, strlen($payload))));
    $reply = socketFrame($socket);
    if ($valid) {
        expect($reply['opcode'] === 1 && json_decode($reply['body'], true)['type'] === 'ready', 'Socket must authorize the session');
    } else {
        expect($reply['opcode'] === 8, 'Invalid session ticket should close the connection');
    }
    return $socket;
}

function socketFrame($socket): array
{
    $bytes = static function (int $length) use ($socket): string {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $part = fread($socket, $length - strlen($buffer));
            if (!$part) {
                throw new RuntimeException('Socket frame unavailable');
            }
            $buffer .= $part;
        }
        return $buffer;
    };
    [$type, $length] = array_values(unpack('Copcode/Clength', $bytes(2)));
    if ($length === 126) {
        $length = unpack('n', $bytes(2))[1];
    }
    return ['opcode' => $type & 15, 'body' => $bytes($length)];
}
