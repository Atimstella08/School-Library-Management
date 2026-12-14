USE school_library;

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
