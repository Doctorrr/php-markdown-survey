CREATE TABLE IF NOT EXISTS responses (
    id CHAR(26) PRIMARY KEY,
    survey VARCHAR(64) NOT NULL,
    locale VARCHAR(10) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    email_key CHAR(64),
    email VARCHAR(255),
    data JSON NOT NULL,
    data_text JSON NOT NULL,
    consent_at VARCHAR(20),
    consent_invite_at VARCHAR(20),
    created_at VARCHAR(20) NOT NULL,
    updated_at VARCHAR(20) NOT NULL,
    completed_at VARCHAR(20),
    UNIQUE (survey, token_hash),
    UNIQUE (survey, email_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket CHAR(64) PRIMARY KEY,
    hits INTEGER NOT NULL,
    reset_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS notifications (
    id CHAR(26) PRIMARY KEY,
    response_id CHAR(26) NOT NULL,
    channel VARCHAR(20) NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    next_at BIGINT NOT NULL,
    sent_at VARCHAR(20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
