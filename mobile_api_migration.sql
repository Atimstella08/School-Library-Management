USE school_library;

CREATE TABLE IF NOT EXISTS api_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_api_tokens_user (user_id, expires_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS api_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_api_login_attempts_ip_date (ip_address, attempted_at)
) ENGINE=InnoDB;

ALTER TABLE book_copies
    MODIFY status ENUM('available','loaned','reserved','lost','damaged','withdrawn')
    NOT NULL DEFAULT 'available';

ALTER TABLE reservations
    ADD COLUMN IF NOT EXISTS ready_copy_id INT UNSIGNED NULL AFTER member_id;

SET @ready_copy_fk_exists = (
    SELECT COUNT(*)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'reservations'
      AND COLUMN_NAME = 'ready_copy_id'
      AND REFERENCED_TABLE_NAME = 'book_copies'
      AND REFERENCED_COLUMN_NAME = 'id'
);
SET @add_ready_copy_fk = IF(
    @ready_copy_fk_exists = 0,
    'ALTER TABLE reservations ADD CONSTRAINT fk_reservations_ready_copy FOREIGN KEY (ready_copy_id) REFERENCES book_copies(id) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE add_ready_copy_fk FROM @add_ready_copy_fk;
EXECUTE add_ready_copy_fk;
DEALLOCATE PREPARE add_ready_copy_fk;

CREATE TABLE IF NOT EXISTS circulation_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    request_type ENUM('borrow','return') NOT NULL,
    book_id INT UNSIGNED NULL,
    loan_id INT UNSIGNED NULL,
    status ENUM('pending','completed','declined','cancelled') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at DATETIME NULL,
    handled_by INT UNSIGNED NULL,
    FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE,
    FOREIGN KEY (loan_id) REFERENCES loans(id) ON DELETE CASCADE,
    FOREIGN KEY (handled_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_circulation_requests_member (member_id, created_at),
    INDEX idx_circulation_requests_pending (status, request_type, created_at)
) ENGINE=InnoDB;
