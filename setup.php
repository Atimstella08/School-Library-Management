<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->beginTransaction();
    foreach (['admin' => 'System administrator', 'librarian' => 'Library staff', 'teacher' => 'Teacher', 'student' => 'Student'] as $role => $description) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO roles (name, description) VALUES (?, ?)');
        $stmt->execute([$role, $description]);
    }
    $accounts = [
        ['System Admin', 'admin@campus.local', 'admin', 'Admin123!'],
        ['Morgan Librarian', 'librarian@campus.local', 'librarian', 'Library123!'],
        ['Taylor Teacher', 'teacher@campus.local', 'teacher', 'Teacher123!'],
        ['Jamie Student', 'student@campus.local', 'student', 'Student123!']
    ];
    $roles = $pdo->query('SELECT name,id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($accounts as [$name, $email, $role, $password]) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO users (role_id,name,email,password) VALUES (?,?,?,?)');
        $stmt->execute([$roles[$role], $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
    }
    $pdo->commit();
    $users = $pdo->query('SELECT email,id FROM users')->fetchAll(PDO::FETCH_KEY_PAIR);
    $pdo->beginTransaction();
    foreach ([
        ['teacher@campus.local', 'TCH-001'],
        ['student@campus.local', 'STU-001']
    ] as [$email, $number]) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO members (user_id,member_no,expiry_date) VALUES (?,?,?)');
        $stmt->execute([$users[$email], $number, date('Y-12-31')]);
    }
    $pdo->commit();
    $count = (int)$pdo->query('SELECT COUNT(*) FROM books')->fetchColumn();
    if ($count === 0) {
        $pdo->beginTransaction();
        $publisher = $pdo->prepare('INSERT INTO publishers (name,contact) VALUES (?,?)');
        $publisher->execute(['Campus Press', 'press@campus.local']);
        $publisherId = (int)$pdo->lastInsertId();
        $category = $pdo->prepare('INSERT INTO categories (name) VALUES (?)');
        $bookData = [
            ['9780000000001', 'Introduction to Biology', 'A. Green', 'Science'],
            ['9780000000002', 'Foundations of Mathematics', 'M. Taylor', 'Mathematics'],
            ['9780000000003', 'The World of Literature', 'J. Rivera', 'Literature'],
            ['9780000000004', 'Computer Science Essentials', 'R. Chen', 'Technology'],
        ];
        foreach ($bookData as $position => [$isbn, $title, $authorName, $categoryName]) {
            $category->execute([$categoryName]);
            $categoryId = (int)$pdo->lastInsertId();
            $stmt = $pdo->prepare('INSERT INTO books (isbn,title,publisher_id,publication_year,category_id) VALUES (?,?,?,?,?)');
            $stmt->execute([$isbn, $title, $publisherId, 2024, $categoryId]);
            $bookId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO authors (name) VALUES (?)')->execute([$authorName]);
            $pdo->prepare('INSERT INTO book_authors (book_id,author_id) VALUES (?,?)')->execute([$bookId, (int)$pdo->lastInsertId()]);
            for ($copy = 1; $copy <= ($position === 0 ? 2 : 1); $copy++) {
                $pdo->prepare('INSERT INTO book_copies (book_id,copy_no,shelf) VALUES (?,?,?)')
                    ->execute([$bookId, 'CL-' . str_pad((string)$bookId, 4, '0', STR_PAD_LEFT) . '-' . $copy, 'A-' . ($position + 1)]);
            }
        }
        $pdo->commit();
    }
    echo '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="assets/app.css"><main class="login-card"><div class="brand-mark">CL</div><p class="eyebrow">SETUP COMPLETE</p><h1>Your library is ready.</h1><p class="muted">Demo accounts (change these passwords before using this system with real data):</p><div class="setup-accounts"><p><b>Admin</b> admin@campus.local / Admin123!</p><p><b>Librarian</b> librarian@campus.local / Library123!</p><p><b>Teacher</b> teacher@campus.local / Teacher123!</p><p><b>Student</b> student@campus.local / Student123!</p></div><a class="button primary full" href="index.php">Open library portal →</a><p class="login-note">Remove or restrict setup.php after setup.</p></main>';
} catch (Throwable $exception) {
    http_response_code(500);
    echo '<h1>Setup could not complete</h1><p>Import schema.sql in phpMyAdmin, confirm config.php database credentials, then try again.</p><pre>' . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') . '</pre>';
}
