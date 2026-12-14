<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, [
    'http://localhost:8081',
    'http://localhost:8083',
    'http://localhost:19006',
    'http://127.0.0.1:8081',
    'http://127.0.0.1:8083',
], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): void
{
    respond(['error' => $message], $status);
}

function input_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        fail('Request body must be a JSON object.', 400);
    }
    return $decoded;
}

function bearer_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }
    return preg_match('/^Bearer ([A-Za-z0-9_-]{40,})$/', $header, $matches) ? $matches[1] : null;
}

function current_api_user(PDO $pdo): array
{
    $token = bearer_token();
    if ($token === null) {
        fail('Sign in is required.', 401);
    }
    $query = $pdo->prepare(
        'SELECT u.id, u.name, u.email, u.is_active, r.name AS role,
                m.id AS member_id, m.member_no, m.expiry_date, m.status AS member_status
         FROM api_tokens t
         JOIN users u ON u.id = t.user_id
         JOIN roles r ON r.id = u.role_id
         LEFT JOIN members m ON m.user_id = u.id
         WHERE t.token_hash = ? AND t.expires_at > NOW() AND t.revoked_at IS NULL'
    );
    $query->execute([hash('sha256', $token)]);
    $user = $query->fetch();
    if (!$user || (int)$user['is_active'] !== 1) {
        fail('Your sign-in has expired. Please sign in again.', 401);
    }
    unset($user['is_active']);
    return $user;
}

function require_staff(array $user): void
{
    if (!in_array($user['role'], ['admin', 'librarian'], true)) {
        fail('Only library staff can perform this action.', 403);
    }
}

function audit_api(PDO $pdo, array $user, string $action, string $table, ?int $id = null, ?array $new = null): void
{
    $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, table_name, record_id, new_values, ip_address)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $user['id'],
        $action,
        $table,
        $id,
        $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
        $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
}

function member_id_for(PDO $pdo, array $user): int
{
    if (!$user['member_id'] || $user['member_status'] !== 'active' || $user['expiry_date'] < date('Y-m-d')) {
        fail('An active, unexpired library membership is required.', 403);
    }
    return (int)$user['member_id'];
}

function book_select_sql(): string
{
    return "SELECT b.id, b.isbn, b.title, b.publication_year, b.description,
                   p.name AS publisher, c.name AS category,
                   COALESCE((SELECT GROUP_CONCAT(a.name ORDER BY a.name SEPARATOR ', ')
                             FROM book_authors ba JOIN authors a ON a.id = ba.author_id
                             WHERE ba.book_id = b.id), '') AS authors,
                   (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.status = 'available') AS available_copies,
                   (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.status = 'loaned') AS loaned_copies,
                   (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.status = 'reserved') AS reserved_copies,
                   (b.ebook_path IS NOT NULL AND b.ebook_path <> '') AS has_ebook,
                   (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id) AS total_copies
            FROM books b
            LEFT JOIN publishers p ON p.id = b.publisher_id
            LEFT JOIN categories c ON c.id = b.category_id";
}

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$path = trim((string)($_GET['route'] ?? ''), '/');
$body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? input_json() : [];

try {
    if ($path === 'health' && $method === 'GET') {
        $pdo->query('SELECT 1');
        respond(['ok' => true, 'service' => 'Campus Library API']);
    }

    if (preg_match('#^ebooks/([0-9]+)$#', $path, $matches) && $method === 'GET') {
        $accessToken = (string)($_GET['access_token'] ?? '');
        $accessQuery = $pdo->prepare(
            'SELECT b.ebook_path FROM ebook_access_tokens eat
             JOIN books b ON b.id=eat.book_id
             WHERE eat.book_id=? AND eat.token_hash=? AND eat.expires_at>NOW() LIMIT 1'
        );
        $accessQuery->execute([(int)$matches[1], hash('sha256', $accessToken)]);
        $ebookPath = $accessQuery->fetchColumn();
        if (!$ebookPath) {
            fail('This e-book link has expired. Reopen the book from the library app.', 403);
        }
        $filePath = private_ebook_file_path((string)$ebookPath);
        if (!is_file($filePath)) {
            fail('The e-book file is missing. Contact library staff.', 404);
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="library-book.pdf"');
        header('Content-Length: ' . (string)filesize($filePath));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        readfile($filePath);
        exit;
    }

    if (in_array($path, ['auth/login', 'auth/register'], true) && $method === 'POST') {
        $ipAddress = substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
        $rateLimit = $pdo->prepare(
            'SELECT COUNT(*) FROM api_login_attempts
             WHERE ip_address = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
        );
        $rateLimit->execute([$ipAddress]);
        if ((int)$rateLimit->fetchColumn() >= 10) {
            fail('Too many sign-in attempts. Please wait 15 minutes and try again.', 429);
        }
        $pdo->prepare('DELETE FROM api_login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)')
            ->execute();
        $email = trim((string)($body['email'] ?? ''));
        $password = (string)($body['password'] ?? '');
        if ($path === 'auth/register') {
            $name = trim((string)($body['name'] ?? ''));
            if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                strlen($email) > 190 || strlen($password) < 10 || strlen($password) > 72) {
                fail('Enter your name, a valid email, and a password of at least 10 characters.', 422);
            }
            $roleQuery = $pdo->prepare("SELECT id FROM roles WHERE name='student'");
            $roleQuery->execute();
            $roleId = (int)$roleQuery->fetchColumn();
            if (!$roleId) {
                fail('Student registration is not configured. Contact the library administrator.', 503);
            }
            $pdo->beginTransaction();
            $existing = $pdo->prepare('SELECT id FROM users WHERE email=?');
            $existing->execute([$email]);
            if ($existing->fetchColumn()) {
                fail('An account with this email already exists.', 409);
            }
            $pdo->prepare('INSERT INTO users (role_id, name, email, password) VALUES (?, ?, ?, ?)')
                ->execute([$roleId, $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int)$pdo->lastInsertId();
            $memberNo = 'STU-' . str_pad((string)$userId, 6, '0', STR_PAD_LEFT);
            $expiry = date('Y') . '-12-31';
            $pdo->prepare('INSERT INTO members (user_id, member_no, expiry_date) VALUES (?, ?, ?)')
                ->execute([$userId, $memberNo, $expiry]);
            $memberId = (int)$pdo->lastInsertId();
            $plainToken = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))')
                ->execute([$userId, hash('sha256', $plainToken)]);
            $expiryQuery = $pdo->prepare('SELECT expires_at FROM api_tokens WHERE token_hash=?');
            $expiryQuery->execute([hash('sha256', $plainToken)]);
            $expiresAt = $expiryQuery->fetchColumn();
            $pdo->prepare('DELETE FROM api_login_attempts WHERE ip_address=?')->execute([$ipAddress]);
            audit_api($pdo, ['id' => $userId], 'mobile sign up', 'users', $userId, ['email' => $email, 'role' => 'student']);
            $pdo->commit();
            respond([
                'token' => $plainToken,
                'expires_at' => $expiresAt,
                'user' => [
                    'id' => $userId, 'name' => $name, 'email' => $email, 'role' => 'student',
                    'member_id' => $memberId, 'member_no' => $memberNo,
                    'expiry_date' => $expiry, 'member_status' => 'active',
                ],
            ], 201);
        }
        if ($email === '' || strlen($email) > 190 || $password === '') {
            fail('Enter your email and password.', 422);
        }
        $stmt = $pdo->prepare(
            'SELECT u.id, u.name, u.email, u.password, u.is_active, r.name AS role
             FROM users u JOIN roles r ON r.id = u.role_id WHERE u.email = ? LIMIT 1'
        );
        $stmt->execute([$email]);
        $account = $stmt->fetch();
        if (!$account || (int)$account['is_active'] !== 1 || !password_verify($password, $account['password'])) {
            $pdo->prepare('INSERT INTO api_login_attempts (ip_address) VALUES (?)')->execute([$ipAddress]);
            fail('Email or password is incorrect.', 401);
        }
        $plainToken = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))')
            ->execute([$account['id'], hash('sha256', $plainToken)]);
        $expiryQuery = $pdo->prepare('SELECT expires_at FROM api_tokens WHERE token_hash=?');
        $expiryQuery->execute([hash('sha256', $plainToken)]);
        $expiresAt = $expiryQuery->fetchColumn();
        $pdo->prepare('DELETE FROM api_login_attempts WHERE ip_address=?')->execute([$ipAddress]);
        audit_api($pdo, $account, 'mobile login', 'api_tokens', (int)$pdo->lastInsertId());
        unset($account['password'], $account['is_active']);
        $member = $pdo->prepare('SELECT id AS member_id, member_no, expiry_date, status AS member_status FROM members WHERE user_id = ?');
        $member->execute([$account['id']]);
        respond(['token' => $plainToken, 'expires_at' => $expiresAt, 'user' => $account + ($member->fetch() ?: [])]);
    }

    $user = current_api_user($pdo);

    if ($path === 'auth/logout' && $method === 'POST') {
        $pdo->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE token_hash = ? AND revoked_at IS NULL')
            ->execute([hash('sha256', (string)bearer_token())]);
        audit_api($pdo, $user, 'mobile logout', 'api_tokens');
        respond(['ok' => true]);
    }

    if ($path === 'me' && $method === 'GET') {
        respond(['user' => $user]);
    }

    if (preg_match('#^ebooks/([0-9]+)/access$#', $path, $matches) && $method === 'POST') {
        member_id_for($pdo, $user);
        $bookId = (int)$matches[1];
        $book = $pdo->prepare('SELECT title,ebook_path FROM books WHERE id=?');
        $book->execute([$bookId]);
        $ebook = $book->fetch();
        if (!$ebook) {
            fail('Book not found.', 404);
        }
        if (!$ebook['ebook_path']) {
            fail('No e-book is available for this title.', 404);
        }
        if (!is_file(private_ebook_file_path((string)$ebook['ebook_path']))) {
            fail('The e-book file is missing. Contact library staff.', 404);
        }
        $pdo->prepare('DELETE FROM ebook_access_tokens WHERE expires_at<=NOW()')->execute();
        $accessToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo->prepare(
            'INSERT INTO ebook_access_tokens (book_id,user_id,token_hash,expires_at)
             VALUES (?,?,?,DATE_ADD(NOW(), INTERVAL 10 MINUTE))'
        )->execute([$bookId, $user['id'], hash('sha256', $accessToken)]);
        audit_api($pdo, $user, 'open e-book', 'books', $bookId);
        respond(['access_token' => $accessToken, 'title' => $ebook['title']]);
    }

    if ($path === 'books' && $method === 'GET') {
        $query = trim((string)($_GET['q'] ?? ''));
        $isbn = trim((string)($_GET['isbn'] ?? ''));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $sql = book_select_sql();
        $params = [];
        if ($isbn !== '') {
            $sql .= " WHERE REPLACE(REPLACE(b.isbn, '-', ''), ' ', '') = ?";
            $params[] = str_replace(['-', ' '], '', $isbn);
        } elseif ($query !== '') {
            $sql .= " WHERE b.title LIKE ? OR b.isbn LIKE ?
                      OR REPLACE(REPLACE(b.isbn, '-', ''), ' ', '') LIKE ? OR EXISTS
                      (SELECT 1 FROM book_authors qba JOIN authors qa ON qa.id=qba.author_id
                       WHERE qba.book_id=b.id AND qa.name LIKE ?)";
            $wildcard = '%' . $query . '%';
            array_push($params, $wildcard, $wildcard, '%' . str_replace(['-', ' '], '', $query) . '%', $wildcard);
        }
        $sql .= ' ORDER BY b.title LIMIT ' . $limit . ' OFFSET ' . $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        respond(['books' => $stmt->fetchAll(), 'limit' => $limit, 'offset' => $offset]);
    }

    if ($path === 'loans' && $method === 'GET') {
        $memberId = member_id_for($pdo, $user);
        $stmt = $pdo->prepare(
            'SELECT l.id, l.loan_date, l.due_date, l.return_date, bc.copy_no, bc.shelf,
                    b.id AS book_id, b.title, b.isbn,
                    (b.ebook_path IS NOT NULL AND b.ebook_path <> \'\') AS has_ebook,
                    COALESCE(GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR \', \'), \'\') AS authors,
                    GREATEST(DATEDIFF(CURDATE(), l.due_date), 0) AS overdue_days
             FROM loans l
             JOIN book_copies bc ON bc.id = l.copy_id
             JOIN books b ON b.id = bc.book_id
             LEFT JOIN book_authors ba ON ba.book_id = b.id
             LEFT JOIN authors a ON a.id = ba.author_id
             WHERE l.member_id = ?
             GROUP BY l.id, bc.copy_no, bc.shelf, b.id, b.title, b.isbn
             ORDER BY l.return_date IS NULL DESC, l.due_date'
        );
        $stmt->execute([$memberId]);
        respond(['loans' => $stmt->fetchAll()]);
    }

    if ($path === 'reservations' && $method === 'GET') {
        $memberId = member_id_for($pdo, $user);
        $stmt = $pdo->prepare(
            "SELECT r.id, r.book_id, r.reserved_at, r.status, b.title, b.isbn, bc.copy_no,
                    (SELECT COUNT(*) FROM reservations ahead
                     WHERE ahead.book_id = r.book_id AND ahead.status = 'waiting'
                       AND (ahead.reserved_at < r.reserved_at
                            OR (ahead.reserved_at = r.reserved_at AND ahead.id < r.id))) + 1 AS queue_position
             FROM reservations r JOIN books b ON b.id = r.book_id
             LEFT JOIN book_copies bc ON bc.id = r.ready_copy_id
             WHERE r.member_id = ? AND r.status IN ('waiting','ready')
             ORDER BY r.reserved_at"
        );
        $stmt->execute([$memberId]);
        respond(['reservations' => $stmt->fetchAll()]);
    }

    if ($path === 'reservations' && $method === 'POST') {
        $memberId = member_id_for($pdo, $user);
        $bookId = filter_var($body['book_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$bookId || $bookId < 1) {
            fail('Choose a valid book.', 422);
        }
        $pdo->beginTransaction();
        $book = $pdo->prepare('SELECT id FROM books WHERE id = ? FOR UPDATE');
        $book->execute([$bookId]);
        if (!$book->fetchColumn()) {
            fail('Book not found.', 404);
        }
        $totalCopies = $pdo->prepare('SELECT COUNT(*) FROM book_copies WHERE book_id=?');
        $totalCopies->execute([$bookId]);
        if ((int)$totalCopies->fetchColumn() === 0) {
            fail('This title has no physical copies to reserve.', 409);
        }
        $available = $pdo->prepare("SELECT COUNT(*) FROM book_copies WHERE book_id = ? AND status = 'available'");
        $available->execute([$bookId]);
        if ((int)$available->fetchColumn() > 0) {
            fail('This book has an available copy. Borrow it instead of reserving it.', 409);
        }
        $duplicate = $pdo->prepare("SELECT id FROM reservations WHERE book_id = ? AND member_id = ? AND status IN ('waiting','ready') FOR UPDATE");
        $duplicate->execute([$bookId, $memberId]);
        if ($duplicate->fetchColumn()) {
            fail('You already have an active reservation for this book.', 409);
        }
        $pdo->prepare("INSERT INTO reservations (book_id, member_id, status) VALUES (?, ?, 'waiting')")
            ->execute([$bookId, $memberId]);
        $id = (int)$pdo->lastInsertId();
        audit_api($pdo, $user, 'reserve', 'reservations', $id, ['book_id' => $bookId]);
        $pdo->commit();
        respond(['ok' => true, 'reservation_id' => $id], 201);
    }

    if (preg_match('#^reservations/([0-9]+)$#', $path, $matches) && $method === 'DELETE') {
        $memberId = member_id_for($pdo, $user);
        $pdo->beginTransaction();
        $reservationQuery = $pdo->prepare(
            "SELECT id, book_id, status, ready_copy_id FROM reservations
             WHERE id=? AND member_id=? AND status IN ('waiting','ready') FOR UPDATE"
        );
        $reservationQuery->execute([(int)$matches[1], $memberId]);
        $reservation = $reservationQuery->fetch();
        if (!$reservation) {
            fail('Reservation was not found or can no longer be cancelled.', 404);
        }
        $pdo->prepare("UPDATE reservations SET status='cancelled', ready_copy_id=NULL WHERE id=?")
            ->execute([$reservation['id']]);
        if ($reservation['status'] === 'ready' && $reservation['ready_copy_id']) {
            $next = $pdo->prepare(
                "SELECT r.id, m.user_id FROM reservations r JOIN members m ON m.id=r.member_id
                 WHERE r.book_id=? AND r.status='waiting'
                 ORDER BY r.reserved_at, r.id LIMIT 1 FOR UPDATE"
            );
            $next->execute([$reservation['book_id']]);
            $nextReservation = $next->fetch();
            if ($nextReservation) {
                $pdo->prepare("UPDATE reservations SET status='ready', ready_copy_id=? WHERE id=?")
                    ->execute([$reservation['ready_copy_id'], $nextReservation['id']]);
                $pdo->prepare("INSERT INTO notifications (user_id, message, type) VALUES (?, ?, 'reservation')")
                    ->execute([$nextReservation['user_id'], 'A reserved book is now ready for pickup.']);
            } else {
                $pdo->prepare("UPDATE book_copies SET status='available' WHERE id=?")
                    ->execute([$reservation['ready_copy_id']]);
            }
        }
        audit_api($pdo, $user, 'cancel reservation', 'reservations', (int)$matches[1]);
        $pdo->commit();
        respond(['ok' => true]);
    }

    if ($path === 'circulation-requests' && $method === 'GET') {
        $memberId = member_id_for($pdo, $user);
        $stmt = $pdo->prepare(
            "SELECT cr.id, cr.request_type, cr.status, cr.book_id, cr.loan_id, cr.created_at,
                    b.title, bc.copy_no
             FROM circulation_requests cr
             LEFT JOIN loans l ON l.id = cr.loan_id
             LEFT JOIN book_copies bc ON bc.id = l.copy_id
             LEFT JOIN books b ON b.id = COALESCE(cr.book_id, bc.book_id)
             WHERE cr.member_id = ?
             ORDER BY cr.created_at DESC LIMIT 100"
        );
        $stmt->execute([$memberId]);
        respond(['requests' => $stmt->fetchAll()]);
    }

    if ($path === 'circulation-requests' && $method === 'POST') {
        $memberId = member_id_for($pdo, $user);
        $requestType = (string)($body['request_type'] ?? '');
        if (!in_array($requestType, ['borrow', 'return'], true)) {
            fail('Choose a valid circulation request.', 422);
        }
        $pdo->beginTransaction();
        if ($requestType === 'borrow') {
            $bookId = filter_var($body['book_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$bookId || $bookId < 1) {
                fail('Choose a valid book.', 422);
            }
            $bookQuery = $pdo->prepare('SELECT id FROM books WHERE id=? FOR UPDATE');
            $bookQuery->execute([$bookId]);
            if (!$bookQuery->fetchColumn()) {
                fail('Book not found.', 404);
            }
            $available = $pdo->prepare("SELECT COUNT(*) FROM book_copies WHERE book_id=? AND status='available'");
            $available->execute([$bookId]);
            if ((int)$available->fetchColumn() === 0) {
                fail('No copies are available. Join the reservation queue instead.', 409);
            }
            $queue = $pdo->prepare(
                "SELECT member_id FROM reservations
                 WHERE book_id=? AND status='waiting' ORDER BY reserved_at, id LIMIT 1 FOR UPDATE"
            );
            $queue->execute([$bookId]);
            $firstInQueue = $queue->fetchColumn();
            if ($firstInQueue && (int)$firstInQueue !== $memberId) {
                fail('This title has a reservation queue. Join it instead.', 409);
            }
            $activeLoan = $pdo->prepare(
                'SELECT l.id FROM loans l JOIN book_copies bc ON bc.id=l.copy_id
                 WHERE l.member_id=? AND bc.book_id=? AND l.return_date IS NULL LIMIT 1'
            );
            $activeLoan->execute([$memberId, $bookId]);
            if ($activeLoan->fetchColumn()) {
                fail('You already have this book checked out.', 409);
            }
            $duplicate = $pdo->prepare(
                "SELECT id FROM circulation_requests
                 WHERE member_id=? AND book_id=? AND request_type='borrow' AND status='pending' FOR UPDATE"
            );
            $duplicate->execute([$memberId, $bookId]);
            if ($duplicate->fetchColumn()) {
                fail('You already have a pending borrow request for this book.', 409);
            }
            $pdo->prepare(
                "INSERT INTO circulation_requests (member_id, request_type, book_id) VALUES (?, 'borrow', ?)"
            )->execute([$memberId, $bookId]);
            $requestId = (int)$pdo->lastInsertId();
            audit_api($pdo, $user, 'request borrow', 'circulation_requests', $requestId, ['book_id' => $bookId]);
        } else {
            $loanId = filter_var($body['loan_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$loanId || $loanId < 1) {
                fail('Choose a valid active loan.', 422);
            }
            $loanQuery = $pdo->prepare(
                'SELECT id FROM loans WHERE id=? AND member_id=? AND return_date IS NULL FOR UPDATE'
            );
            $loanQuery->execute([$loanId, $memberId]);
            if (!$loanQuery->fetchColumn()) {
                fail('Active loan not found.', 404);
            }
            $duplicate = $pdo->prepare(
                "SELECT id FROM circulation_requests
                 WHERE loan_id=? AND request_type='return' AND status='pending' FOR UPDATE"
            );
            $duplicate->execute([$loanId]);
            if ($duplicate->fetchColumn()) {
                fail('You already have a pending return request for this loan.', 409);
            }
            $pdo->prepare(
                "INSERT INTO circulation_requests (member_id, request_type, loan_id) VALUES (?, 'return', ?)"
            )->execute([$memberId, $loanId]);
            $requestId = (int)$pdo->lastInsertId();
            audit_api($pdo, $user, 'request return', 'circulation_requests', $requestId, ['loan_id' => $loanId]);
        }
        $pdo->commit();
        respond(['ok' => true, 'request_id' => $requestId], 201);
    }

    if (preg_match('#^circulation-requests/([0-9]+)$#', $path, $matches) && $method === 'DELETE') {
        $memberId = member_id_for($pdo, $user);
        $stmt = $pdo->prepare(
            "UPDATE circulation_requests SET status='cancelled', handled_at=NOW()
             WHERE id=? AND member_id=? AND status='pending'"
        );
        $stmt->execute([(int)$matches[1], $memberId]);
        if (!$stmt->rowCount()) {
            fail('Pending circulation request not found.', 404);
        }
        audit_api($pdo, $user, 'cancel circulation request', 'circulation_requests', (int)$matches[1]);
        respond(['ok' => true]);
    }

    if ($path === 'fines' && $method === 'GET') {
        $memberId = member_id_for($pdo, $user);
        $stmt = $pdo->prepare(
            'SELECT f.id, f.loan_id, f.amount, f.reason, f.paid, f.created_at,
                    b.title, l.due_date, l.return_date
             FROM fines f JOIN loans l ON l.id = f.loan_id
             JOIN book_copies bc ON bc.id = l.copy_id JOIN books b ON b.id = bc.book_id
             WHERE l.member_id = ? ORDER BY f.paid, f.created_at DESC'
        );
        $stmt->execute([$memberId]);
        respond(['fines' => $stmt->fetchAll()]);
    }

    if ($path === 'notifications' && $method === 'GET') {
        if ($user['member_id'] && $user['member_status'] === 'active') {
            $dueLoans = $pdo->prepare(
                'SELECT b.title, l.due_date FROM loans l
                 JOIN book_copies bc ON bc.id=l.copy_id JOIN books b ON b.id=bc.book_id
                 WHERE l.member_id=? AND l.return_date IS NULL
                   AND l.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)'
            );
            $dueLoans->execute([$user['member_id']]);
            $alreadySent = $pdo->prepare(
                "SELECT id FROM notifications WHERE user_id=? AND type='due_reminder' AND message=? LIMIT 1"
            );
            $createReminder = $pdo->prepare(
                "INSERT INTO notifications (user_id, message, type) VALUES (?, ?, 'due_reminder')"
            );
            foreach ($dueLoans->fetchAll() as $dueLoan) {
                $message = 'Your copy of "' . $dueLoan['title'] . '" is due on ' . $dueLoan['due_date'] . '.';
                $alreadySent->execute([$user['id'], $message]);
                if (!$alreadySent->fetchColumn()) {
                    $createReminder->execute([$user['id'], $message]);
                }
            }
        }
        $stmt = $pdo->prepare('SELECT id, message, type, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 100');
        $stmt->execute([$user['id']]);
        respond(['notifications' => $stmt->fetchAll()]);
    }

    if (preg_match('#^notifications/([0-9]+)/read$#', $path, $matches) && $method === 'POST') {
        $stmt = $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?');
        $stmt->execute([(int)$matches[1], $user['id']]);
        if (!$stmt->rowCount()) {
            $exists = $pdo->prepare('SELECT id FROM notifications WHERE id=? AND user_id=?');
            $exists->execute([(int)$matches[1], $user['id']]);
            if (!$exists->fetchColumn()) {
                fail('Notification not found.', 404);
            }
        }
        respond(['ok' => true]);
    }

    if ($path === 'staff/loans' && $method === 'GET') {
        require_staff($user);
        $stmt = $pdo->query(
            'SELECT l.id, l.due_date, bc.copy_no, b.title, m.member_no, u.name AS member_name,
                    GREATEST(DATEDIFF(CURDATE(), l.due_date), 0) AS overdue_days
             FROM loans l JOIN book_copies bc ON bc.id=l.copy_id
             JOIN books b ON b.id=bc.book_id JOIN members m ON m.id=l.member_id
             JOIN users u ON u.id=m.user_id
             WHERE l.return_date IS NULL ORDER BY l.due_date, b.title LIMIT 200'
        );
        respond(['loans' => $stmt->fetchAll()]);
    }

    if ($path === 'staff/circulation-requests' && $method === 'GET') {
        require_staff($user);
        $stmt = $pdo->query(
            "SELECT cr.id, cr.request_type, cr.book_id, cr.loan_id, cr.created_at,
                    b.title, m.member_no, u.name AS member_name, bc.copy_no
             FROM circulation_requests cr
             JOIN members m ON m.id=cr.member_id
             JOIN users u ON u.id=m.user_id
             LEFT JOIN loans l ON l.id=cr.loan_id
             LEFT JOIN book_copies bc ON bc.id=l.copy_id
             LEFT JOIN books b ON b.id=COALESCE(cr.book_id, bc.book_id)
             WHERE cr.status='pending'
             ORDER BY cr.created_at LIMIT 200"
        );
        respond(['requests' => $stmt->fetchAll()]);
    }

    if ($path === 'staff/circulation-requests/decline' && $method === 'POST') {
        require_staff($user);
        $requestId = filter_var($body['request_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$requestId || $requestId < 1) {
            fail('Choose a valid circulation request.', 422);
        }
        $stmt = $pdo->prepare(
            "UPDATE circulation_requests
             SET status='declined', handled_at=NOW(), handled_by=?
             WHERE id=? AND status='pending'"
        );
        $stmt->execute([$user['id'], $requestId]);
        if (!$stmt->rowCount()) {
            fail('Pending circulation request not found.', 404);
        }
        audit_api($pdo, $user, 'decline circulation request', 'circulation_requests', $requestId);
        respond(['ok' => true]);
    }

    if ($path === 'staff/fines' && $method === 'GET') {
        require_staff($user);
        $stmt = $pdo->query(
            'SELECT f.id, f.loan_id, f.amount, f.reason, f.paid, f.created_at,
                    b.title, m.member_no, u.name AS member_name
             FROM fines f JOIN loans l ON l.id=f.loan_id
             JOIN book_copies bc ON bc.id=l.copy_id JOIN books b ON b.id=bc.book_id
             JOIN members m ON m.id=l.member_id JOIN users u ON u.id=m.user_id
             WHERE f.paid=0 ORDER BY f.created_at LIMIT 200'
        );
        respond(['fines' => $stmt->fetchAll()]);
    }

    if ($path === 'staff/members' && $method === 'GET') {
        require_staff($user);
        $query = trim((string)($_GET['q'] ?? ''));
        if ($query === '') {
            respond(['members' => []]);
        }
        $stmt = $pdo->prepare(
            "SELECT m.id, m.member_no, m.status, m.expiry_date, u.name, u.email,
                    (SELECT COUNT(*) FROM loans l WHERE l.member_id=m.id AND l.return_date IS NULL) AS open_loans
             FROM members m JOIN users u ON u.id=m.user_id
             WHERE m.member_no = ? OR u.email LIKE ? OR u.name LIKE ?
             ORDER BY u.name LIMIT 20"
        );
        $stmt->execute([$query, '%' . $query . '%', '%' . $query . '%']);
        respond(['members' => $stmt->fetchAll()]);
    }

    if ($path === 'staff/checkout' && $method === 'POST') {
        require_staff($user);
        $memberNo = trim((string)($body['member_no'] ?? ''));
        $copyNo = trim((string)($body['copy_no'] ?? ''));
        if ($memberNo === '' || $copyNo === '') {
            fail('Scan or enter both the member number and copy barcode.', 422);
        }
        $pdo->beginTransaction();
        $memberQuery = $pdo->prepare(
            "SELECT m.id, m.user_id, m.status, m.expiry_date, r.name AS role
             FROM members m JOIN users u ON u.id=m.user_id JOIN roles r ON r.id=u.role_id
             WHERE m.member_no=? AND u.is_active=1 FOR UPDATE"
        );
        $memberQuery->execute([$memberNo]);
        $member = $memberQuery->fetch();
        if (!$member || $member['status'] !== 'active' || $member['expiry_date'] < date('Y-m-d')) {
            fail('Member not found or membership is inactive/expired.', 409);
        }
        $copyQuery = $pdo->prepare("SELECT id, book_id, status FROM book_copies WHERE copy_no=? FOR UPDATE");
        $copyQuery->execute([$copyNo]);
        $copy = $copyQuery->fetch();
        if (!$copy || !in_array($copy['status'], ['available', 'reserved'], true)) {
            fail('Copy not found or not available for checkout.', 409);
        }
        $requestId = filter_var($body['request_id'] ?? null, FILTER_VALIDATE_INT);
        if ($requestId) {
            $request = $pdo->prepare(
                "SELECT id FROM circulation_requests
                 WHERE id=? AND member_id=? AND book_id=? AND request_type='borrow' AND status='pending'
                 FOR UPDATE"
            );
            $request->execute([$requestId, $member['id'], $copy['book_id']]);
            if (!$request->fetchColumn()) {
                fail('The selected borrow request is no longer pending for this member and book.', 409);
            }
        }
        $readyQuery = $pdo->prepare(
            "SELECT id FROM reservations WHERE book_id=? AND member_id=? AND status='ready' AND ready_copy_id=? FOR UPDATE"
        );
        $readyQuery->execute([$copy['book_id'], $member['id'], $copy['id']]);
        $readyReservationId = $readyQuery->fetchColumn();
        if ($copy['status'] === 'reserved' && !$readyReservationId) {
            fail('This copy is being held for another member.', 409);
        }
        if ($copy['status'] === 'available') {
            $queue = $pdo->prepare("SELECT id, member_id FROM reservations WHERE book_id=? AND status='waiting' ORDER BY reserved_at, id LIMIT 1 FOR UPDATE");
            $queue->execute([$copy['book_id']]);
            $firstReservation = $queue->fetch();
            if ($firstReservation && (int)$firstReservation['member_id'] !== (int)$member['id']) {
                fail('This title is reserved for a member who is first in the queue.', 409);
            }
            $readyReservationId = $firstReservation ? (int)$firstReservation['id'] : null;
        }
        $loanLimit = $member['role'] === 'admin' ? 10 : 5;
        $count = $pdo->prepare('SELECT COUNT(*) FROM loans WHERE member_id=? AND return_date IS NULL');
        $count->execute([$member['id']]);
        if ((int)$count->fetchColumn() >= $loanLimit) {
            fail('This member has reached the active-loan limit.', 409);
        }
        $pdo->prepare('INSERT INTO loans (copy_id, member_id, loan_date, due_date) VALUES (?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY))')
            ->execute([$copy['id'], $member['id']]);
        $loanId = (int)$pdo->lastInsertId();
        $dueQuery = $pdo->prepare('SELECT due_date FROM loans WHERE id=?');
        $dueQuery->execute([$loanId]);
        $dueDate = $dueQuery->fetchColumn();
        $pdo->prepare("UPDATE book_copies SET status='loaned' WHERE id=?")->execute([$copy['id']]);
        if ($readyReservationId) {
            $pdo->prepare("UPDATE reservations SET status='fulfilled' WHERE id=?")->execute([$readyReservationId]);
        }
        if ($requestId) {
            $pdo->prepare(
                "UPDATE circulation_requests
                 SET status='completed', handled_at=NOW(), handled_by=? WHERE id=?"
            )->execute([$user['id'], $requestId]);
        }
        audit_api($pdo, $user, 'issue', 'loans', $loanId, ['copy_id' => (int)$copy['id'], 'member_id' => (int)$member['id']]);
        $pdo->commit();
        respond(['ok' => true, 'loan_id' => $loanId, 'due_date' => $dueDate], 201);
    }

    if ($path === 'staff/return' && $method === 'POST') {
        require_staff($user);
        $copyNo = trim((string)($body['copy_no'] ?? ''));
        if ($copyNo === '') {
            fail('Scan or enter the copy barcode.', 422);
        }
        $pdo->beginTransaction();
        $loanQuery = $pdo->prepare(
            "SELECT l.id, l.copy_id, l.member_id, l.due_date, bc.book_id, b.title, m.user_id
             FROM book_copies bc JOIN loans l ON l.copy_id=bc.id AND l.return_date IS NULL
             JOIN books b ON b.id=bc.book_id
             JOIN members m ON m.id=l.member_id WHERE bc.copy_no=? FOR UPDATE"
        );
        $loanQuery->execute([$copyNo]);
        $loan = $loanQuery->fetch();
        if (!$loan) {
            fail('No active loan was found for that copy barcode.', 404);
        }
        $requestId = filter_var($body['request_id'] ?? null, FILTER_VALIDATE_INT);
        if ($requestId) {
            $request = $pdo->prepare(
                "SELECT id FROM circulation_requests
                 WHERE id=? AND loan_id=? AND request_type='return' AND status='pending' FOR UPDATE"
            );
            $request->execute([$requestId, $loan['id']]);
            if (!$request->fetchColumn()) {
                fail('The selected return request is no longer pending for this copy.', 409);
            }
        }
        $pdo->prepare('UPDATE loans SET return_date=CURDATE() WHERE id=?')->execute([$loan['id']]);
        if ($requestId) {
            $pdo->prepare(
                "UPDATE circulation_requests
                 SET status='completed', handled_at=NOW(), handled_by=? WHERE id=?"
            )->execute([$user['id'], $requestId]);
        }
        $late = $pdo->prepare('SELECT GREATEST(DATEDIFF(CURDATE(), ?), 0)');
        $late->execute([$loan['due_date']]);
        $lateDays = (int)$late->fetchColumn();
        $fineAmount = min($lateDays * 100, 5000);
        if ($fineAmount > 0) {
            $pdo->prepare('INSERT INTO fines (loan_id, amount, reason) VALUES (?, ?, ?)')
                ->execute([$loan['id'], $fineAmount, 'Overdue by ' . $lateDays . ' day(s)']);
            $pdo->prepare("INSERT INTO notifications (user_id, message, type) VALUES (?, ?, 'fine')")
                ->execute([$loan['user_id'], 'An overdue fine has been added for "' . $loan['title'] . '".']);
        }
        $nextReservation = $pdo->prepare(
            "SELECT r.id, r.member_id, m.user_id
             FROM reservations r JOIN members m ON m.id=r.member_id
             WHERE r.book_id=? AND r.status='waiting'
             ORDER BY r.reserved_at, r.id LIMIT 1 FOR UPDATE"
        );
        $nextReservation->execute([$loan['book_id']]);
        $reservation = $nextReservation->fetch();
        if ($reservation) {
            $pdo->prepare("UPDATE book_copies SET status='reserved' WHERE id=?")->execute([$loan['copy_id']]);
            $pdo->prepare("UPDATE reservations SET status='ready', ready_copy_id=? WHERE id=?")
                ->execute([$loan['copy_id'], $reservation['id']]);
            $pdo->prepare("INSERT INTO notifications (user_id, message, type) VALUES (?, ?, 'reservation')")
                ->execute([$reservation['user_id'], 'Your reserved book is ready for pickup.']);
        } else {
            $pdo->prepare("UPDATE book_copies SET status='available' WHERE id=?")->execute([$loan['copy_id']]);
        }
        audit_api($pdo, $user, 'return', 'loans', (int)$loan['id'], ['overdue_days' => $lateDays, 'reservation_ready' => (bool)$reservation]);
        $pdo->commit();
        respond(['ok' => true, 'overdue_days' => $lateDays, 'fine_amount' => $fineAmount, 'reservation_ready' => (bool)$reservation]);
    }

    if ($path === 'staff/settle-fine' && $method === 'POST') {
        require_staff($user);
        $fineId = filter_var($body['fine_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$fineId || $fineId < 1) {
            fail('Choose a valid fine.', 422);
        }
        $pdo->beginTransaction();
        $fineQuery = $pdo->prepare('SELECT id, amount, paid FROM fines WHERE id=? FOR UPDATE');
        $fineQuery->execute([$fineId]);
        $fine = $fineQuery->fetch();
        if (!$fine || (int)$fine['paid'] === 1) {
            fail('Fine not found or already settled.', 409);
        }
        $pdo->prepare('INSERT INTO payments (fine_id, amount, payment_date) VALUES (?, ?, CURDATE())')
            ->execute([$fineId, $fine['amount']]);
        $pdo->prepare('UPDATE fines SET paid=1 WHERE id=?')->execute([$fineId]);
        audit_api($pdo, $user, 'settle fine at desk', 'fines', (int)$fineId, ['amount' => $fine['amount']]);
        $pdo->commit();
        respond(['ok' => true]);
    }

    fail('API endpoint not found.', 404);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Campus Library API error: ' . $error->getMessage());
    fail('The request could not be completed. Please try again.', 500);
}
