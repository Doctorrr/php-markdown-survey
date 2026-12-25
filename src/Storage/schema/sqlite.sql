CREATE TABLE IF NOT EXISTS responses (
    id TEXT PRIMARY KEY,
    survey TEXT NOT NULL,
    locale TEXT NOT NULL,
    token_hash TEXT NOT NULL,
    email_key TEXT,
    email TEXT,
    data TEXT NOT NULL,
    data_text TEXT NOT NULL,
    consent_at TEXT,
    consent_invite_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    completed_at TEXT,
    UNIQUE (survey, token_hash),
    UNIQUE (survey, email_key)
);
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket TEXT PRIMARY KEY,
    hits INTEGER NOT NULL,
    reset_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS notifications (
    id TEXT PRIMARY KEY,
    response_id TEXT NOT NULL,
    channel TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    next_at INTEGER NOT NULL,
    sent_at TEXT
);
