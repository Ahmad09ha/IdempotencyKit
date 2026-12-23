CREATE TABLE IF NOT EXISTS idempotencykit_records (
    scope_key_hash varchar(67) PRIMARY KEY
        CHECK (scope_key_hash REGEXP '^v1:[0-9a-f]{64}$'),
    request_fingerprint varchar(67) NOT NULL
        CHECK (request_fingerprint REGEXP '^v1:[0-9a-f]{64}$'),
    state varchar(12) NOT NULL
        CHECK (state IN ('processing','completed','uncertain')),
    owner_token varchar(36),
    lease_expires_at datetime(6),
    response_status integer,
    response_content_type text,
    response_body mediumblob,
    response_headers text,
    created_at datetime(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    completed_at datetime(6),
    expires_at datetime(6),
    CONSTRAINT ik_records_state_shape CHECK (
        (state = 'processing'
            AND owner_token IS NOT NULL AND lease_expires_at IS NOT NULL
            AND response_status IS NULL AND response_content_type IS NULL
            AND response_body IS NULL AND response_headers IS NULL
            AND completed_at IS NULL AND expires_at IS NULL)
        OR (state = 'uncertain'
            AND owner_token IS NULL AND lease_expires_at IS NULL
            AND response_status IS NULL AND response_content_type IS NULL
            AND response_body IS NULL AND response_headers IS NULL
            AND completed_at IS NULL AND expires_at IS NULL)
        OR (state = 'completed'
            AND owner_token IS NULL AND lease_expires_at IS NULL
            AND response_status IS NOT NULL AND response_status BETWEEN 200 AND 299
            AND response_content_type IS NOT NULL
            AND response_body IS NOT NULL
            AND octet_length(response_body) <= 262144
            AND response_headers IS NOT NULL
            AND JSON_VALID(response_headers) AND JSON_TYPE(response_headers) = 'OBJECT'
            AND completed_at IS NOT NULL AND expires_at IS NOT NULL
            AND expires_at > completed_at)
    ),
    INDEX ik_records_completed_expiry (state, expires_at, scope_key_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
