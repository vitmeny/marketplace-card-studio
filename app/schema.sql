CREATE TABLE IF NOT EXISTS studios (
    id TEXT PRIMARY KEY,
    secret_hash TEXT NOT NULL UNIQUE,
    source_file TEXT,
    settings TEXT,
    revision INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS studio_memberships (
    studio_id TEXT PRIMARY KEY REFERENCES studios(id),
    root_id TEXT NOT NULL REFERENCES studios(id)
);

CREATE INDEX IF NOT EXISTS studio_memberships_root ON studio_memberships(root_id);

CREATE TABLE IF NOT EXISTS operations (
    id INTEGER PRIMARY KEY,
    studio_id TEXT NOT NULL REFERENCES studios(id),
    request_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('generate', 'edit')),
    parent_id INTEGER REFERENCES versions(id),
    settings TEXT NOT NULL,
    command TEXT NOT NULL,
    answer TEXT,
    status TEXT NOT NULL CHECK (status IN ('queued', 'running', 'question', 'completed', 'failed', 'unknown')),
    question TEXT,
    error TEXT,
    revision INTEGER NOT NULL DEFAULT 1,
    updated_at INTEGER NOT NULL DEFAULT (unixepoch()),
    UNIQUE (studio_id, request_id)
);

CREATE INDEX IF NOT EXISTS operations_status ON operations(status, id);

CREATE TABLE IF NOT EXISTS operation_inputs (
    operation_id INTEGER PRIMARY KEY REFERENCES operations(id),
    source_file TEXT,
    history_message_id INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS studio_images (
    id INTEGER PRIMARY KEY,
    studio_id TEXT NOT NULL REFERENCES studios(id),
    purpose TEXT NOT NULL CHECK (purpose IN ('card', 'chat')),
    file TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS studio_images_scope ON studio_images(studio_id, purpose, id);

CREATE TABLE IF NOT EXISTS studio_backgrounds (
    id INTEGER PRIMARY KEY,
    studio_id TEXT NOT NULL REFERENCES studios(id),
    file TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS studio_backgrounds_scope ON studio_backgrounds(studio_id, id);

CREATE TABLE IF NOT EXISTS removed_card_images (
    image_id INTEGER PRIMARY KEY REFERENCES studio_images(id)
);

CREATE TABLE IF NOT EXISTS operation_images (
    operation_id INTEGER NOT NULL REFERENCES operations(id),
    image_id INTEGER NOT NULL REFERENCES studio_images(id),
    stage TEXT NOT NULL CHECK (stage IN ('card', 'command', 'answer')),
    PRIMARY KEY (operation_id, image_id, stage)
);

CREATE TABLE IF NOT EXISTS operation_phases (
    operation_id INTEGER PRIMARY KEY REFERENCES operations(id),
    phase TEXT NOT NULL CHECK (phase = 'image')
);

CREATE TABLE IF NOT EXISTS versions (
    id INTEGER PRIMARY KEY,
    studio_id TEXT NOT NULL REFERENCES studios(id),
    operation_id INTEGER NOT NULL UNIQUE REFERENCES operations(id),
    parent_id INTEGER REFERENCES versions(id),
    image_file TEXT NOT NULL,
    settings TEXT NOT NULL,
    created_at INTEGER NOT NULL DEFAULT (unixepoch())
);

CREATE INDEX IF NOT EXISTS versions_studio ON versions(studio_id, id);

CREATE TABLE IF NOT EXISTS version_contexts (
    version_id INTEGER PRIMARY KEY REFERENCES versions(id),
    context TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS version_review_backgrounds (
    version_id INTEGER NOT NULL REFERENCES versions(id),
    file TEXT NOT NULL,
    PRIMARY KEY (version_id, file)
);

CREATE TABLE IF NOT EXISTS version_review_references (
    version_id INTEGER NOT NULL REFERENCES versions(id),
    file TEXT NOT NULL,
    role TEXT NOT NULL,
    instruction TEXT NOT NULL,
    PRIMARY KEY (version_id, file, role)
);

CREATE TABLE IF NOT EXISTS removed_versions (
    version_id INTEGER PRIMARY KEY REFERENCES versions(id),
    removed_at INTEGER NOT NULL DEFAULT (unixepoch())
);

CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY,
    studio_id TEXT NOT NULL REFERENCES studios(id),
    operation_id INTEGER NOT NULL REFERENCES operations(id),
    kind TEXT NOT NULL CHECK (kind IN ('command', 'question', 'answer', 'result')),
    body TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS messages_studio ON messages(studio_id, id);

CREATE TABLE IF NOT EXISTS provider_requests (
    id INTEGER PRIMARY KEY,
    operation_id INTEGER NOT NULL REFERENCES operations(id),
    stage TEXT NOT NULL CHECK (stage IN ('clarify', 'image')),
    model TEXT NOT NULL,
    provider_id TEXT,
    outcome TEXT NOT NULL,
    usage TEXT,
    created_at INTEGER NOT NULL DEFAULT (unixepoch()),
    UNIQUE (operation_id, stage)
);

CREATE TABLE IF NOT EXISTS image_reviews (
    version_id INTEGER PRIMARY KEY REFERENCES versions(id),
    status TEXT NOT NULL CHECK (status IN ('queued', 'running', 'completed', 'failed')),
    message_id INTEGER REFERENCES messages(id),
    updated_at INTEGER NOT NULL DEFAULT (unixepoch())
);

CREATE TABLE IF NOT EXISTS agent_requests (
    id INTEGER PRIMARY KEY,
    operation_id INTEGER NOT NULL REFERENCES operations(id),
    stage TEXT NOT NULL CHECK (stage IN ('decision', 'followup', 'review')),
    model TEXT NOT NULL,
    provider_id TEXT,
    outcome TEXT NOT NULL,
    usage TEXT,
    created_at INTEGER NOT NULL DEFAULT (unixepoch()),
    UNIQUE (operation_id, stage)
);

CREATE VIEW IF NOT EXISTS request_usage AS
SELECT operation_id, stage, model, provider_id, outcome, usage, created_at FROM provider_requests
UNION ALL
SELECT operation_id, stage, model, provider_id, outcome, usage, created_at FROM agent_requests;
