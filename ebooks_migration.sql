USE school_library;

ALTER TABLE books
    ADD COLUMN ebook_path VARCHAR(69) NULL AFTER description;

CREATE TABLE IF NOT EXISTS ebook_access_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    book_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_ebook_access_expiry (expires_at)
) ENGINE=InnoDB;
