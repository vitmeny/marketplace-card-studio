<?php

declare(strict_types=1);

const FORMATS = ['1:1', '3:4'];
const EXTRA_IMAGE_LIMIT = 4;
const VERSION_PROTECTED_PARTS = [
    'view' => 'the exact camera angle, framing, scale and position of the product in the selected image',
    'markings' => 'the original product markings, logo, label and their placement, keeping lettering readable',
    'product' => 'the product shape, proportions, material and color in the selected image',
    'lettering' => 'the existing card typography, including wording, layout, position, size and style',
];
const EDIT_PARTS = ['background', 'lighting', 'view', 'markings', 'product', 'element', 'lettering', 'other'];
const SCENES = [
    'catalog' => [
        'white' => 'plain white studio background',
        'gray' => 'plain light gray studio background',
        'beige' => 'plain light beige studio background',
        'custom' => 'plain studio background',
        'original' => 'with the background from the original source photo',
        'uploaded' => 'with the separately uploaded background',
    ],
    'interior' => [
        'wood' => 'on a light wooden table',
        'stone' => 'on a light stone surface',
        'window' => 'by a window with soft natural light',
        'original' => 'with the background from the original source photo',
        'uploaded' => 'with the separately uploaded background',
    ],
];

final class RequestError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

function dataDirectory(): string
{
    return getenv('STUDIO_DATA_DIR') ?: '/data';
}

function db(): PDO
{
    static $connection = null;
    if ($connection !== null) {
        return $connection;
    }
    $directory = dataDirectory();
    if (!is_dir($directory . '/images')) {
        @mkdir($directory . '/images', 0770, true);
    }
    $lock = fopen($directory . '/schema.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot open the database initialization lock');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock database initialization');
        }
        $database = new PDO('sqlite:' . $directory . '/studio.sqlite', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database->exec('PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON;');
        if ($database->query('PRAGMA journal_mode')->fetchColumn() !== 'wal') {
            $database->exec('PRAGMA journal_mode = WAL;');
        }
        $database->exec(file_get_contents(__DIR__ . '/schema.sql'));
    } finally {
        fclose($lock);
    }
    $connection = $database;
    return $connection;
}

function query(PDO $db, string $sql, array $arguments = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($arguments);
    return $statement;
}

function transaction(PDO $db, callable $work, bool $write = true): mixed
{
    $db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function json(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function touchStudio(PDO $db, string $studio): void
{
    query($db, 'UPDATE studios SET revision = revision + 1 WHERE id = ?', [$studio]);
}

function addMessage(PDO $db, array $operation, string $kind, string $body): void
{
    query($db, 'INSERT INTO messages (studio_id, operation_id, kind, body) VALUES (?, ?, ?, ?)',
        [$operation['studio_id'], $operation['id'], $kind, $body]);
}

function imagePath(string $name): string
{
    return dataDirectory() . '/images/' . $name;
}

function backgroundFile(PDO $db, string $studio, int $id): string|false
{
    return query($db, 'SELECT file FROM studio_backgrounds WHERE studio_id = ? AND id = ?', [$studio, $id])->fetchColumn();
}

function linkedImages(PDO $db, int $operation, string $stage): array
{
    return query($db, 'SELECT si.id, si.file FROM operation_images oi JOIN studio_images si ON si.id = oi.image_id
        WHERE oi.operation_id = ? AND oi.stage = ? ORDER BY oi.rowid', [$operation, $stage])->fetchAll(PDO::FETCH_ASSOC);
}

function storeImage(string $bytes): ?string
{
    if (strlen($bytes) > 20_000_000) {
        return null;
    }
    $info = @getimagesizefromstring($bytes);
    $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    $extension = $extensions[$info[2] ?? 0] ?? null;
    if ($extension === null || $info[0] <= 0 || $info[1] <= 0 || $info[0] * $info[1] > 40_000_000 || !decodesImage($bytes)) {
        return null;
    }
    $file = bin2hex(random_bytes(20)) . '.' . $extension;
    if (@file_put_contents(imagePath($file), $bytes) !== strlen($bytes)) {
        @unlink(imagePath($file));
        throw new RuntimeException('Image write failed');
    }
    return $file;
}

function decodesImage(string $bytes): bool
{
    $warning = false;
    set_error_handler(static function () use (&$warning): bool {
        $warning = true;
        return true;
    }, E_WARNING | E_NOTICE);
    try {
        $image = imagecreatefromstring($bytes);
    } finally {
        restore_error_handler();
    }
    return $image !== false && !$warning;
}

function decodeSettings(string $settings): array
{
    return json_decode($settings, true, flags: JSON_THROW_ON_ERROR);
}

function decodeVersionContext(?string $context): array
{
    $stored = $context === null ? [] : json_decode($context, true, flags: JSON_THROW_ON_ERROR);
    return $stored + ['approved_text' => null, 'preserve_parts' => array_keys(VERSION_PROTECTED_PARTS), 'preserve_notes' => [], 'changed_parts' => [], 'removed_text' => false];
}

function studioVersion(PDO $db, string $studio, int $version): array
{
    return query($db, 'SELECT v.*, vc.context FROM versions v LEFT JOIN version_contexts vc ON vc.version_id = v.id WHERE v.studio_id = ? AND v.id = ?', [$studio, $version])->fetch(PDO::FETCH_ASSOC)
        ?: throw new RequestError(404, 'Версия недоступна.');
}

function visibleVersion(PDO $db, string $studio, int $version): array
{
    $row = studioVersion($db, $studio, $version);
    if (query($db, 'SELECT 1 FROM removed_versions WHERE version_id = ?', [$version])->fetchColumn()) {
        throw new RequestError(404, 'Версия удалена. Восстановите её, чтобы продолжить.');
    }
    return $row;
}

function boundedText(mixed $input, int $max, string $message): string
{
    if (!is_string($input) || !preg_match('//u', $input) || mb_strlen($input) > $max) {
        throw new RequestError(422, $message);
    }
    return trim($input);
}
