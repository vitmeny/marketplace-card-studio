<?php

declare(strict_types=1);

require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/openrouter.php';

function claimOperation(PDO $db): array|false
{
    return transaction($db, static function () use ($db): array|false {
        $expired = query($db, "UPDATE operations SET status = 'unknown', error = ?, revision = revision + 1, updated_at = unixepoch() WHERE status = 'running' AND updated_at < unixepoch() - 420 RETURNING studio_id", ['Исполнитель прервался. Исход запроса пока не подтверждён.'])->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_unique($expired) as $studio) {
            touchStudio($db, $studio);
        }
        $statement = query($db, "UPDATE operations SET status = 'running', revision = revision + 1, updated_at = unixepoch() WHERE id = (SELECT id FROM operations WHERE status = 'queued' ORDER BY id LIMIT 1) RETURNING *");
        $operation = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if ($operation) {
            touchStudio($db, $operation['studio_id']);
        }
        return $operation;
    });
}

function processOperation(PDO $db, array $operation): void
{
    $file = null;
    $studio = $operation['studio_id'];
    $context = decodeVersionContext(null);
    try {
        $input = query($db, 'SELECT
                CASE WHEN i.operation_id IS NULL THEN s.source_file ELSE i.source_file END AS source_file,
                i.history_message_id
            FROM studios s LEFT JOIN operation_inputs i ON i.operation_id = ? WHERE s.id = ?', [$operation['id'], $studio])->fetch(PDO::FETCH_ASSOC);
        $original = $input['source_file'];
        $operation['history_message_id'] = $input['history_message_id'];
        $version = $operation['parent_id'] === null ? null : studioVersion($db, $studio, $operation['parent_id']);
        $decision = null;
        $fromChat = $operation['command'] !== '';
        $images = [];
        foreach (['card', 'command', 'answer'] as $stage) {
            $linked = linkedImages($db, $operation['id'], $stage);
            if ($stage === 'command' && $linked !== []) $fromChat = true;
            foreach ($linked as $image) {
                $images[$image['id']] = $image + ['origin' => $stage];
            }
        }
        if ($version !== null) {
            $productReference = decodeVersionContext($version['context'])['product_reference_id'] ?? null;
            if ($productReference !== null) {
                $productFile = query($db, 'SELECT file FROM studio_images WHERE studio_id = ? AND id = ?', [$studio, $productReference])->fetchColumn();
                if ($productFile !== false) {
                    unset($images[$productReference]);
                    if ($original !== null) {
                        $images = [0 => ['id' => 0, 'file' => $original, 'origin' => 'source']] + $images;
                    }
                    $original = $productFile;
                }
            }
            $decision = decideChat($db, $operation, $version, $original, array_values($images));
        } else {
            $hasPreviousVersion = query($db, 'SELECT 1 FROM versions WHERE studio_id = ? AND operation_id < ? LIMIT 1', [$studio, $operation['id']])->fetchColumn();
            $history = $fromChat || !$hasPreviousVersion ? creationChatHistory($db, $operation) : [];
            $wish = decodeSettings($operation['settings'])['wish'] ?? '';
            if ($fromChat || $history !== [] || $wish !== '' || $operation['answer'] !== null) {
                $decision = decideCreation($db, $operation, $original, array_values($images), $history, !$fromChat);
            } elseif ($images !== []) {
                $operation['references'] = initialReferences($db, $operation, $original, array_values($images));
            }
        }
        if ($decision !== null) {
            if (in_array($decision['action'], ['ask', 'reply'], true)) {
                transaction($db, static function () use ($db, $operation, $decision, $studio): void {
                    $question = $decision['action'] === 'ask';
                    moveOperation($db, $operation, $question ? 'question' : 'completed', $question ? $decision['content'] : null);
                    addMessage($db, $operation, $question ? 'question' : 'result', $decision['content']);
                    touchStudio($db, $studio);
                });
                return;
            }
            $operation['instruction'] = $decision['content'];
            $operation['render_text'] = $decision['render_text'];
            $operation['references'] = $decision['references'];
            $context = $decision['context'] ?? $context;
            if ($decision['action'] === 'create' && $decision['render_text'] !== '') {
                $context['approved_text'] = $decision['render_text'];
            }
            $operation['context'] = $context;
            transaction($db, static function () use ($db, $operation, $studio): void {
                query($db, "INSERT INTO operation_phases (operation_id, phase) VALUES (?, 'image')", [$operation['id']]);
                moveOperation($db, $operation, 'running');
                touchStudio($db, $studio);
            });
            $operation['revision']++;
        }
        if ($version === null) {
            $product = array_find($operation['references'] ?? [], static fn(array $reference): bool => $reference['role'] === 'product');
            if ($product !== null && $product['id'] !== 0) {
                $context['product_reference_id'] = $product['id'];
            }
        }
        $rendered = generateImage($db, $operation, $original, $version['image_file'] ?? null);
        $file = $rendered['file'];
        transaction($db, static function () use ($db, $operation, $file, $studio, $context, $decision, $rendered): void {
            query($db, 'INSERT INTO versions (studio_id, operation_id, parent_id, image_file, settings) VALUES (?, ?, ?, ?, ?)',
                [$studio, $operation['id'], $operation['parent_id'], $file, $operation['settings']]);
            $version = (int) $db->lastInsertId();
            query($db, 'INSERT INTO version_contexts (version_id, context) VALUES (?, ?)', [$version, json($context)]);
            foreach ($rendered['references'] as $reference) {
                query($db, 'INSERT INTO version_review_references (version_id, file, role, instruction) VALUES (?, ?, ?, ?)
                    ON CONFLICT (version_id, file, role) DO NOTHING', [$version, $reference['file'], $reference['role'], $reference['instruction']]);
            }
            query($db, "INSERT INTO image_reviews (version_id, status) VALUES (?, 'queued')", [$version]);
            moveOperation($db, $operation, 'completed');
            if ($operation['kind'] === 'edit') {
                addMessage($db, $operation, 'result', 'Правка готова.');
            } elseif ($decision !== null) {
                addMessage($db, $operation, 'result', 'Карточка готова.');
            }
            touchStudio($db, $studio);
        });
    } catch (Throwable $error) {
        if ($file !== null) {
            @unlink(imagePath($file));
        }
        $status = $error instanceof ProviderError && $error->uncertain ? 'unknown' : 'failed';
        $message = $error instanceof ProviderError ? $error->getMessage() : 'Не удалось сохранить результат. Предыдущий кадр доступен.';
        if (!$error instanceof ProviderError) {
            fwrite(STDERR, 'Operation ' . $operation['id'] . ': ' . $error::class . PHP_EOL);
        }
        transaction($db, static function () use ($db, $operation, $status, $message, $studio): void {
            moveOperation($db, $operation, $status, error: $message);
            touchStudio($db, $studio);
        });
    }
}

function claimReview(PDO $db): array|false
{
    return transaction($db, static function () use ($db): array|false {
        $expired = query($db, "UPDATE image_reviews SET status = 'failed', updated_at = unixepoch() WHERE status = 'running' AND updated_at < unixepoch() - 120 RETURNING version_id")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($expired as $version) {
            signalReview($db, (int) $version);
        }
        $claim = query($db, "UPDATE image_reviews SET status = 'running', updated_at = unixepoch() WHERE version_id = (SELECT r.version_id FROM image_reviews r LEFT JOIN removed_versions x ON x.version_id = r.version_id WHERE r.status = 'queued' AND x.version_id IS NULL ORDER BY r.version_id LIMIT 1) RETURNING version_id");
        $version = $claim->fetchColumn();
        $claim->closeCursor();
        if ($version === false) {
            return false;
        }
        signalReview($db, (int) $version);
        return query($db, 'SELECT v.*, COALESCE(si.file, CASE WHEN i.operation_id IS NULL THEN s.source_file ELSE i.source_file END) AS source_file,
            o.command, o.answer, vc.context, p.image_file AS parent_file FROM versions v
            JOIN studios s ON s.id = v.studio_id JOIN operations o ON o.id = v.operation_id
            LEFT JOIN operation_inputs i ON i.operation_id = o.id
            LEFT JOIN version_contexts vc ON vc.version_id = v.id LEFT JOIN versions p ON p.id = v.parent_id AND p.studio_id = v.studio_id
            LEFT JOIN studio_images si ON si.studio_id = v.studio_id AND si.id = json_extract(vc.context, \'$.product_reference_id\')
            WHERE v.id = ?', [$version])->fetch(PDO::FETCH_ASSOC);
    });
}

function signalReview(PDO $db, int $version): void
{
    query($db, 'UPDATE operations SET revision = revision + 1 WHERE id = (SELECT operation_id FROM versions WHERE id = ?)', [$version]);
    query($db, 'UPDATE studios SET revision = revision + 1 WHERE id = (SELECT studio_id FROM versions WHERE id = ?)', [$version]);
}

function processReview(PDO $db, array $review): void
{
    $comment = null;
    try {
        $comment = commentImage($db, $review);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Review ' . $review['id'] . ': ' . $error::class . PHP_EOL);
    }
    transaction($db, static function () use ($db, $review, $comment): void {
        $status = query($db, 'SELECT status FROM image_reviews WHERE version_id = ?', [$review['id']])->fetchColumn();
        if ($status !== 'running') {
            return;
        }
        $message = null;
        if ($comment !== null) {
            addMessage($db, ['studio_id' => $review['studio_id'], 'id' => $review['operation_id']], 'result', $comment);
            $message = (int) $db->lastInsertId();
        }
        query($db, 'UPDATE image_reviews SET status = ?, message_id = ?, updated_at = unixepoch() WHERE version_id = ?',
            [$message === null ? 'failed' : 'completed', $message, $review['id']]);
        signalReview($db, $review['id']);
    });
}

function moveOperation(PDO $db, array $operation, string $status, ?string $question = null, ?string $error = null): void
{
    $update = query($db, "UPDATE operations SET status = ?, question = COALESCE(?, question), error = ?, revision = revision + 1, updated_at = unixepoch() WHERE id = ? AND status = 'running' AND revision = ?",
        [$status, $question, $error, $operation['id'], $operation['revision']]);
    if (!$update->rowCount()) {
        throw new RuntimeException('Operation already closed');
    }
}

$connection = db();
while (true) {
    try {
        $review = claimReview($connection);
        if ($review) {
            processReview($connection, $review);
            continue;
        }
        $operation = claimOperation($connection);
        if ($operation) {
            processOperation($connection, $operation);
            continue;
        }
    } catch (Throwable $error) {
        fwrite(STDERR, 'Studio worker: ' . $error::class . PHP_EOL);
    }
    usleep(400_000);
}
