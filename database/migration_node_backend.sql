-- Additive migration for the Node.js application.
-- Safe to apply to an existing PharmaCare database.

CREATE TABLE IF NOT EXISTS node_sessions (
    session_id VARCHAR(128) NOT NULL PRIMARY KEY,
    expires BIGINT UNSIGNED NOT NULL,
    data MEDIUMTEXT NOT NULL,
    INDEX idx_node_sessions_expires (expires)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stored_uploads (
    path VARCHAR(255) NOT NULL PRIMARY KEY,
    content_type VARCHAR(100) NOT NULL,
    image_data LONGBLOB NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
