CREATE TABLE IF NOT EXISTS responses (
    id CHAR(26) PRIMARY KEY,
    survey TEXT NOT NULL,
    locale TEXT NOT NULL,
    token_hash TEXT NOT NULL,
    email_key TEXT,
    email TEXT,
    data JSONB NOT NULL,
    data_text JSONB NOT NULL,
    consent_at TEXT,
    consent_invite_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    completed_at TEXT,
    UNIQUE (survey, token_hash),
    UNIQUE (survey, email_key)
);
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket CHAR(64) PRIMARY KEY,
    hits INTEGER NOT NULL,
    reset_at BIGINT NOT NULL
);
CREATE TABLE IF NOT EXISTS notifications (
    id CHAR(26) PRIMARY KEY,
    response_id CHAR(26) NOT NULL,
    channel TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    next_at BIGINT NOT NULL,
    sent_at TEXT
);
