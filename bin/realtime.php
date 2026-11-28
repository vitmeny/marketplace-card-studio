<?php

declare(strict_types=1);

require __DIR__ . '/../app/realtime.php';

$server = stream_socket_server('tcp://0.0.0.0:8081');
if (!$server) {
    exit(1);
}
stream_set_blocking($server, false);
$db = db();
$clients = [];
$nextPoll = 0.0;

function disconnect(array &$clients, int $id): void
{
    fclose($clients[$id]['stream']);
    unset($clients[$id]);
}

function receive(array &$client, PDO $db): bool
{
    $stream = $client['stream'];
    $chunk = fread($stream, 4096);
    if ($chunk === false || feof($stream)) {
        return false;
    }
    $client['buffer'] .= $chunk;
    if (strlen($client['buffer']) > 8192) {
        return false;
    }
    if (!$client['upgraded']) {
        $end = strpos($client['buffer'], "\r\n\r\n");
        if ($end === false) {
            return true;
        }
        $response = upgradeResponse(substr($client['buffer'], 0, $end));
        if ($response === null || @fwrite($stream, $response) !== strlen($response)) {
            return false;
        }
        $client['upgraded'] = true;
        $client['buffer'] = substr($client['buffer'], $end + 4);
    }
    while ($frame = readFrame($client['buffer'])) {
        [$opcode, $body] = $frame;
        if ($opcode === 8) {
            publishFrame($stream, $body, 8);
            return false;
        }
        if ($opcode === 9 && !publishFrame($stream, $body, 10)) {
            return false;
        }
        if ($opcode === 1 && $client['studio'] === null) {
            $ticket = json_decode($body, true)['ticket'] ?? null;
            $studio = is_string($ticket) ? ticketStudio($db, $ticket) : null;
            if ($studio === null) {
                publishFrame($stream, pack('n', 1008), 8);
                return false;
            }
            $client['studio'] = $studio;
            $client['revision'] = (int) query($db, 'SELECT revision FROM studios WHERE id = ?', [$studio])->fetchColumn();
            if (!publishFrame($stream, json(['type' => 'ready', 'studio' => $studio]))) {
                return false;
            }
            $client['operations'] = [];
        }
    }
    return true;
}

function notifyChanges(array &$client, PDO $db): bool
{
    $studio = $client['studio'];
    return transaction($db, static function () use (&$client, $db, $studio): bool {
        $revision = (int) query($db, 'SELECT revision FROM studios WHERE id = ?', [$studio])->fetchColumn();
        if ($client['revision'] >= $revision) {
            return true;
        }
        $operations = query($db, 'SELECT id, status, revision FROM operations WHERE studio_id = ? ORDER BY id', [$studio]);
        foreach ($operations as $operation) {
            if (($client['operations'][$operation['id']] ?? 0) >= $operation['revision']) {
                continue;
            }
            $event = ['type' => 'operation', 'studio' => $studio, 'id' => $operation['id'], 'status' => $operation['status'], 'revision' => $operation['revision']];
            if (!publishFrame($client['stream'], json($event))) {
                return false;
            }
            $client['operations'][$operation['id']] = $operation['revision'];
        }
        $client['revision'] = $revision;
        return true;
    }, write: false);
}

while (true) {
    $read = [$server, ...array_column($clients, 'stream')];
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 300_000) === false) {
        continue;
    }
    foreach ($read as $stream) {
        if ($stream === $server) {
            $socket = @stream_socket_accept($server, 0);
            if ($socket && count($clients) < 120) {
                stream_set_blocking($socket, false);
                $clients[(int) $socket] = ['stream' => $socket, 'buffer' => '', 'upgraded' => false, 'studio' => null, 'deadline' => microtime(true) + 7];
            } elseif ($socket) {
                fclose($socket);
            }
            continue;
        }
        $id = (int) $stream;
        try {
            if (!receive($clients[$id], $db)) {
                disconnect($clients, $id);
            }
        } catch (Throwable) {
            disconnect($clients, $id);
        }
    }
    $now = microtime(true);
    if ($now < $nextPoll) {
        continue;
    }
    $nextPoll = $now + 0.3;
    foreach ($clients as $id => &$client) {
        try {
            if ($client['studio'] === null ? $client['deadline'] < $now : !notifyChanges($client, $db)) {
                disconnect($clients, $id);
            }
        } catch (Throwable) {
            disconnect($clients, $id);
        }
    }
    unset($client);
}
