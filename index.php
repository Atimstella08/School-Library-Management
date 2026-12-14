<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';
$pdo = db();
$page = (string)($_GET['page'] ?? (current_user() ? 'dashboard' : 'login'));
$user = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $pendingEbookPath = null;
    try {
        if ($action === 'login') {
            $stmt = $pdo->prepare('SELECT u.id, u.name, u.email, u.password, r.name AS role
                FROM users u JOIN roles r ON r.id = u.role_id WHERE u.email = ? AND u.is_active = 1');
            $stmt->execute([trim((string)($_POST['email'] ?? ''))]);
            $account = $stmt->fetch();
            if (!$account || !password_verify((string)($_POST['password'] ?? ''), $account['password'])) {
                throw new RuntimeException('Email or password is incorrect.');
            }
            unset($account['password']);
            session_regenerate_id(true);
            $_SESSION['user'] = $account;
            audit('login', 'users', (int)$account['id']);
            redirect_page();
        }
        if ($action === 'signup') {
            $name = trim((string)($_POST['name'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $passwordConfirm = (string)($_POST['password_confirmation'] ?? '');
            if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                throw new RuntimeException('Enter your name and a valid email address.');
            }
            if (strlen($password) < 10 || strlen($password) > 72 || !hash_equals($password, $passwordConfirm)) {
                throw new RuntimeException('Passwords must match and be at least 10 characters long.');
            }
            $roleQuery = $pdo->prepare("SELECT id FROM roles WHERE name='student'");
            $roleQuery->execute();
            $studentRoleId = (int)$roleQuery->fetchColumn();
            if (!$studentRoleId) {
                throw new RuntimeException('Student registration is not configured. Please contact the library administrator.');
            }
            $pdo->beginTransaction();
            $duplicate = $pdo->prepare('SELECT id FROM users WHERE email=?');
            $duplicate->execute([$email]);
            if ($duplicate->fetchColumn()) {
                throw new RuntimeException('An account with this email already exists. Please sign in instead.');
            }
            $pdo->prepare('INSERT INTO users (role_id,name,email,password) VALUES (?,?,?,?)')
                ->execute([$studentRoleId, $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $newUserId = (int)$pdo->lastInsertId();
            $memberNo = 'STU-' . str_pad((string)$newUserId, 6, '0', STR_PAD_LEFT);
            $expiry = date('Y') . '-12-31';
            $pdo->prepare('INSERT INTO members (user_id,member_no,expiry_date) VALUES (?,?,?)')
                ->execute([$newUserId, $memberNo, $expiry]);
            $newMemberId = (int)$pdo->lastInsertId();
            $pdo->commit();

            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => $newUserId, 'name' => $name, 'email' => $email, 'role' => 'student'];
            audit('sign up', 'users', $newUserId, null, ['name' => $name, 'email' => $email, 'role' => 'student']);
            audit('register member', 'members', $newMemberId, null, ['member_no' => $memberNo, 'expiry_date' => $expiry]);
            flash('success', 'Your student account is ready. Welcome to the library!');
            redirect_page();
        }

        $user = require_login();
        if ($action === 'logout') {
            audit('logout', 'users', (int)$user['id']);
            $_SESSION = [];
            session_destroy();
            redirect_page('login');
        }
        if ($action === 'issue' && is_staff($user)) {
            $memberId = (int)($_POST['member_id'] ?? 0);
            $copyId = (int)($_POST['copy_id'] ?? 0);
            $pdo->beginTransaction();
            $copy = $pdo->prepare("SELECT id, book_id, status FROM book_copies WHERE id = ? AND status IN ('available','reserved') FOR UPDATE");
            $copy->execute([$copyId]);
            $copyRow = $copy->fetch();
            $member = $pdo->prepare("SELECT id FROM members WHERE id = ? AND status = 'active' AND expiry_date >= CURDATE()");
            $member->execute([$memberId]);
            if (!$copyRow || !$member->fetch()) {
                throw new RuntimeException('Choose a borrowable copy and an active, unexpired member.');
            }
            $reservation = $pdo->prepare(
                "SELECT id, member_id FROM reservations WHERE book_id = ? AND status = 'waiting'
                 ORDER BY reserved_at, id LIMIT 1 FOR UPDATE"
            );
            $reservation->execute([$copyRow['book_id']]);
            $firstWaiting = $reservation->fetch();
            $readyReservation = $pdo->prepare(
                "SELECT id FROM reservations
                 WHERE book_id = ? AND member_id = ? AND status = 'ready' AND ready_copy_id = ? FOR UPDATE"
            );
            $readyReservation->execute([$copyRow['book_id'], $memberId, $copyId]);
            $readyReservationId = $readyReservation->fetchColumn();
            if ($copyRow['status'] === 'reserved' && !$readyReservationId) {
                throw new RuntimeException('This copy is being held for another member.');
            }
            if ($copyRow['status'] === 'available' && $firstWaiting && (int)$firstWaiting['member_id'] !== $memberId) {
                throw new RuntimeException('This title is reserved for a member who is first in the queue.');
            }
            if ($copyRow['status'] === 'available' && $firstWaiting) {
                $readyReservationId = (int)$firstWaiting['id'];
            }
            $openLoans = $pdo->prepare('SELECT COUNT(*) FROM loans WHERE member_id = ? AND return_date IS NULL');
            $openLoans->execute([$memberId]);
            if ((int)$openLoans->fetchColumn() >= ($user['role'] === 'admin' ? 10 : 5)) {
                throw new RuntimeException('This member has reached the active-loan limit.');
            }
            $pdo->prepare('INSERT INTO loans (copy_id, member_id, loan_date, due_date) VALUES (?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY))')
                ->execute([$copyId, $memberId]);
            $loanId = (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE book_copies SET status = 'loaned' WHERE id = ?")->execute([$copyId]);
            if ($readyReservationId) {
                $pdo->prepare("UPDATE reservations SET status = 'fulfilled' WHERE id = ?")->execute([$readyReservationId]);
            }
            audit('issue', 'loans', $loanId, null, ['copy_id' => $copyId, 'member_id' => $memberId]);
            $pdo->commit();
            flash('success', 'Book issued. It is due in 14 days.');
            redirect_page('circulation');
        }
        if ($action === 'return' && is_staff($user)) {
            $loanId = (int)($_POST['loan_id'] ?? 0);
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'SELECT l.id, l.copy_id, l.due_date, bc.book_id
                 FROM loans l JOIN book_copies bc ON bc.id = l.copy_id
                 WHERE l.id = ? AND l.return_date IS NULL FOR UPDATE'
            );
            $stmt->execute([$loanId]);
            $loan = $stmt->fetch();
            if (!$loan) {
                throw new RuntimeException('That loan is already returned or does not exist.');
            }
            $pdo->prepare('UPDATE loans SET return_date = CURDATE() WHERE id = ?')->execute([$loanId]);
            $lateDays = max(0, (int)$pdo->query('SELECT DATEDIFF(CURDATE(), ' . $pdo->quote($loan['due_date']) . ')')->fetchColumn());
            if ($lateDays > 0) {
                $pdo->prepare('INSERT INTO fines (loan_id, amount, reason) VALUES (?, ?, ?)')
                    ->execute([$loanId, min($lateDays * 100, 5000), 'Overdue by ' . $lateDays . ' day(s)']);
            }
            $nextReservation = $pdo->prepare(
                "SELECT r.id, m.user_id FROM reservations r JOIN members m ON m.id = r.member_id
                 WHERE r.book_id = ? AND r.status = 'waiting'
                 ORDER BY r.reserved_at, r.id LIMIT 1 FOR UPDATE"
            );
            $nextReservation->execute([$loan['book_id']]);
            $reservation = $nextReservation->fetch();
            if ($reservation) {
                $pdo->prepare("UPDATE book_copies SET status = 'reserved' WHERE id = ?")->execute([$loan['copy_id']]);
                $pdo->prepare("UPDATE reservations SET status = 'ready', ready_copy_id = ? WHERE id = ?")
                    ->execute([$loan['copy_id'], $reservation['id']]);
                $pdo->prepare("INSERT INTO notifications (user_id, message, type) VALUES (?, ?, 'reservation')")
                    ->execute([$reservation['user_id'], 'Your reserved book is ready for pickup.']);
            } else {
                $pdo->prepare("UPDATE book_copies SET status = 'available' WHERE id = ?")->execute([$loan['copy_id']]);
            }
            audit('return', 'loans', $loanId);
            $pdo->commit();
            flash('success', $lateDays > 0 ? 'Book returned. An overdue fine has been added.' : 'Book returned successfully.');
            redirect_page('circulation');
        }
        if ($action === 'reserve') {
            $bookId = (int)($_POST['book_id'] ?? 0);
            $member = $pdo->prepare('SELECT id FROM members WHERE user_id = ? AND status = \'active\' AND expiry_date >= CURDATE()');
            $member->execute([$user['id']]);
            $memberId = (int)$member->fetchColumn();
            if (!$memberId) {
                throw new RuntimeException('An active library membership is required to reserve books.');
            }
            $totalCopies = $pdo->prepare('SELECT COUNT(*) FROM book_copies WHERE book_id = ?');
            $totalCopies->execute([$bookId]);
            if ((int)$totalCopies->fetchColumn() === 0) {
                throw new RuntimeException('This title has no physical copies to reserve.');
            }
            $available = $pdo->prepare("SELECT COUNT(*) FROM book_copies WHERE book_id = ? AND status = 'available'");
            $available->execute([$bookId]);
            if ((int)$available->fetchColumn() > 0) {
                throw new RuntimeException('This title has available copies; please borrow it instead.');
            }
            $dupe = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE book_id = ? AND member_id = ? AND status IN ('waiting','ready')");
            $dupe->execute([$bookId, $memberId]);
            if ((int)$dupe->fetchColumn() > 0) {
                throw new RuntimeException('You already have an active reservation for this title.');
            }
            $pdo->prepare("INSERT INTO reservations (book_id, member_id, reserved_at, status) VALUES (?, ?, NOW(), 'waiting')")
                ->execute([$bookId, $memberId]);
            audit('reserve', 'reservations', (int)$pdo->lastInsertId());
            flash('success', 'Reservation added to the queue.');
            redirect_page('catalog');
        }
        if ($action === 'cancel_reservation') {
            $reservationId = (int)($_POST['reservation_id'] ?? 0);
            $pdo->beginTransaction();
            $query = is_staff($user)
                ? "SELECT id, book_id, status, ready_copy_id FROM reservations
                   WHERE id = ? AND status IN ('waiting','ready') FOR UPDATE"
                : "SELECT r.id, r.book_id, r.status, r.ready_copy_id FROM reservations r
                   JOIN members m ON m.id = r.member_id
                   WHERE r.id = ? AND m.user_id = ? AND r.status IN ('waiting','ready') FOR UPDATE";
            $stmt = $pdo->prepare($query);
            $stmt->execute(is_staff($user) ? [$reservationId] : [$reservationId, $user['id']]);
            $reservation = $stmt->fetch();
            if (!$reservation) {
                throw new RuntimeException('Reservation was not found or can no longer be cancelled.');
            }
            $pdo->prepare("UPDATE reservations SET status = 'cancelled', ready_copy_id = NULL WHERE id = ?")
                ->execute([$reservationId]);
            if ($reservation['status'] === 'ready' && $reservation['ready_copy_id']) {
                $next = $pdo->prepare(
                    "SELECT r.id, m.user_id FROM reservations r
                     JOIN members m ON m.id = r.member_id
                     WHERE r.book_id = ? AND r.status = 'waiting'
                     ORDER BY r.reserved_at, r.id LIMIT 1 FOR UPDATE"
                );
                $next->execute([$reservation['book_id']]);
                $nextReservation = $next->fetch();
                if ($nextReservation) {
                    $pdo->prepare("UPDATE reservations SET status = 'ready', ready_copy_id = ? WHERE id = ?")
                        ->execute([$reservation['ready_copy_id'], $nextReservation['id']]);
                    $pdo->prepare("INSERT INTO notifications (user_id, message, type) VALUES (?, ?, 'reservation')")
                        ->execute([$nextReservation['user_id'], 'A reserved book is now ready for pickup.']);
                } else {
                    $pdo->prepare("UPDATE book_copies SET status = 'available' WHERE id = ?")
                        ->execute([$reservation['ready_copy_id']]);
                }
            }
            audit('cancel reservation', 'reservations', $reservationId);
            $pdo->commit();
            flash('success', 'Reservation cancelled.');
            redirect_page('reservations');
        }
        if ($action === 'pay_fine') {
            $fineId = (int)($_POST['fine_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT f.id, f.amount, l.member_id, m.user_id FROM fines f
                JOIN loans l ON l.id = f.loan_id JOIN members m ON m.id = l.member_id WHERE f.id = ? AND f.paid = 0');
            $stmt->execute([$fineId]);
            $fine = $stmt->fetch();
            if (!$fine || (!is_staff($user) && (int)$fine['user_id'] !== (int)$user['id'])) {
                throw new RuntimeException('Unpaid fine not found.');
            }
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO payments (fine_id, amount, payment_date) VALUES (?, ?, CURDATE())')
                ->execute([$fineId, $fine['amount']]);
            $pdo->prepare('UPDATE fines SET paid = 1 WHERE id = ?')->execute([$fineId]);
            audit('pay fine', 'fines', $fineId, ['paid' => false], ['paid' => true]);
            $pdo->commit();
            flash('success', 'Payment recorded.');
            redirect_page('fines');
        }
        if ($action === 'save_book') {
            if (!is_staff($user)) {
                throw new RuntimeException('Only library staff can manage the catalog.');
            }

            $bookId = (int)($_POST['book_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? ''));
            $ebookUpload = $_FILES['ebook_pdf'] ?? null;
            $removeEbook = isset($_POST['remove_ebook']);
            if ($ebookUpload && $ebookUpload['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($ebookUpload['error'] !== UPLOAD_ERR_OK || $ebookUpload['size'] > 50 * 1024 * 1024) {
                    throw new RuntimeException('Choose a PDF smaller than 50 MB.');
                }
                $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                $mimeType = $fileInfo->file($ebookUpload['tmp_name']);
                $fileHandle = fopen($ebookUpload['tmp_name'], 'rb');
                $pdfSignature = $fileHandle ? fread($fileHandle, 5) : false;
                if ($fileHandle) {
                    fclose($fileHandle);
                }
                if ($mimeType !== 'application/pdf' || $pdfSignature !== '%PDF-') {
                    throw new RuntimeException('The e-book upload must be a valid PDF file.');
                }
            }
            $isbn = trim((string)($_POST['isbn'] ?? ''));
            $isbn = $isbn === '' ? null : $isbn;
            $publisherName = trim((string)($_POST['publisher'] ?? ''));
            $categoryName = trim((string)($_POST['category'] ?? ''));
            $authorNames = [];
            $seenAuthors = [];
            foreach (explode(',', (string)($_POST['authors'] ?? '')) as $authorName) {
                $authorName = trim($authorName);
                $authorKey = strtolower($authorName);
                if ($authorName !== '' && !isset($seenAuthors[$authorKey])) {
                    $authorNames[] = $authorName;
                    $seenAuthors[$authorKey] = true;
                }
            }
            $yearValue = trim((string)($_POST['publication_year'] ?? ''));
            $copyCount = filter_var($_POST['copy_count'] ?? null, FILTER_VALIDATE_INT);
            $shelf = trim((string)($_POST['shelf'] ?? ''));

            if ($title === '' || strlen($title) > 220 || strlen($isbn ?? '') > 20 ||
                strlen($publisherName) > 160 || strlen($categoryName) > 100 || strlen($shelf) > 60 ||
                count($authorNames) > 20 || array_filter($authorNames, static function ($name) {
                    return strlen($name) > 160;
                })) {
                throw new RuntimeException('Check the required title and maximum field lengths.');
            }
            if ($yearValue !== '' && (!ctype_digit($yearValue) || (int)$yearValue < 1000 || (int)$yearValue > (int)date('Y') + 1)) {
                throw new RuntimeException('Enter a valid publication year.');
            }
            if ($copyCount === false || $copyCount < 0 || $copyCount > 100 || ($bookId === 0 && $copyCount < 1)) {
                throw new RuntimeException('Enter a copy quantity from ' . ($bookId === 0 ? '1' : '0') . ' to 100.');
            }

            $pdo->beginTransaction();
            $bookQuery = $pdo->prepare('SELECT id,title,isbn,ebook_path FROM books WHERE id = ? FOR UPDATE');
            if ($bookId > 0) {
                $bookQuery->execute([$bookId]);
                $oldBook = $bookQuery->fetch();
                if (!$oldBook) {
                    throw new RuntimeException('The selected book no longer exists.');
                }
            } else {
                $oldBook = null;
            }
            if ($isbn !== null) {
                $duplicateIsbn = $pdo->prepare('SELECT id FROM books WHERE isbn = ? AND id <> ?');
                $duplicateIsbn->execute([$isbn, $bookId]);
                if ($duplicateIsbn->fetchColumn()) {
                    throw new RuntimeException('That ISBN is already assigned to another title.');
                }
            }

            $publisherId = null;
            if ($publisherName !== '') {
                $publisherQuery = $pdo->prepare('SELECT id FROM publishers WHERE name = ? LIMIT 1');
                $publisherQuery->execute([$publisherName]);
                $publisherId = $publisherQuery->fetchColumn();
                if (!$publisherId) {
                    $pdo->prepare('INSERT INTO publishers (name) VALUES (?)')->execute([$publisherName]);
                    $publisherId = (int)$pdo->lastInsertId();
                }
            }
            $categoryId = null;
            if ($categoryName !== '') {
                $categoryQuery = $pdo->prepare('SELECT id FROM categories WHERE name = ? LIMIT 1');
                $categoryQuery->execute([$categoryName]);
                $categoryId = $categoryQuery->fetchColumn();
                if (!$categoryId) {
                    $pdo->prepare('INSERT INTO categories (name) VALUES (?)')->execute([$categoryName]);
                    $categoryId = (int)$pdo->lastInsertId();
                }
            }

            $year = $yearValue === '' ? null : (int)$yearValue;
            if ($oldBook) {
                $pdo->prepare('UPDATE books SET title = ?, isbn = ?, publisher_id = ?, publication_year = ?, category_id = ? WHERE id = ?')
                    ->execute([$title, $isbn, $publisherId, $year, $categoryId, $bookId]);
                $pdo->prepare('DELETE FROM book_authors WHERE book_id = ?')->execute([$bookId]);
            } else {
                $pdo->prepare('INSERT INTO books (title,isbn,publisher_id,publication_year,category_id) VALUES (?,?,?,?,?)')
                    ->execute([$title, $isbn, $publisherId, $year, $categoryId]);
                $bookId = (int)$pdo->lastInsertId();
            }

            foreach ($authorNames as $authorName) {
                if ($authorName === '') {
                    continue;
                }
                $authorQuery = $pdo->prepare('SELECT id FROM authors WHERE name = ? LIMIT 1');
                $authorQuery->execute([$authorName]);
                $authorId = $authorQuery->fetchColumn();
                if (!$authorId) {
                    $pdo->prepare('INSERT INTO authors (name) VALUES (?)')->execute([$authorName]);
                    $authorId = (int)$pdo->lastInsertId();
                }
                $pdo->prepare('INSERT INTO book_authors (book_id,author_id) VALUES (?,?)')->execute([$bookId, $authorId]);
            }

            for ($copy = 0; $copy < $copyCount; $copy++) {
                $temporaryCopyNo = 'NEW-' . bin2hex(random_bytes(12));
                $pdo->prepare('INSERT INTO book_copies (book_id,copy_no,shelf) VALUES (?,?,?)')
                    ->execute([$bookId, $temporaryCopyNo, $shelf === '' ? null : $shelf]);
                $copyId = (int)$pdo->lastInsertId();
                $pdo->prepare('UPDATE book_copies SET copy_no = ? WHERE id = ?')
                    ->execute(['CL-' . $bookId . '-' . $copyId, $copyId]);
            }

            $ebookPath = $oldBook['ebook_path'] ?? null;
            if ($ebookUpload && $ebookUpload['error'] === UPLOAD_ERR_OK) {
                $ebookDirectory = private_ebook_directory();
                if (!is_dir($ebookDirectory) && !mkdir($ebookDirectory, 0700, true) && !is_dir($ebookDirectory)) {
                    throw new RuntimeException('Could not prepare private e-book storage.');
                }
                $ebookPath = bin2hex(random_bytes(32)) . '.pdf';
                $pendingEbookPath = private_ebook_file_path($ebookPath);
                if (!move_uploaded_file($ebookUpload['tmp_name'], $pendingEbookPath)) {
                    $pendingEbookPath = null;
                    throw new RuntimeException('Could not save the uploaded e-book.');
                }
            } elseif ($removeEbook) {
                $ebookPath = null;
            }
            if ($ebookPath !== ($oldBook['ebook_path'] ?? null)) {
                $pdo->prepare('UPDATE books SET ebook_path=? WHERE id=?')->execute([$ebookPath, $bookId]);
            }

            audit($oldBook ? 'update book' : 'create book', 'books', $bookId, $oldBook,
                ['title' => $title, 'isbn' => $isbn, 'copies_added' => $copyCount, 'ebook_available' => $ebookPath !== null]);
            $pdo->commit();
            $pendingEbookPath = null;
            if ($oldBook && $oldBook['ebook_path'] && $ebookPath !== $oldBook['ebook_path']) {
                $oldEbookPath = private_ebook_file_path($oldBook['ebook_path']);
                if (is_file($oldEbookPath) && !unlink($oldEbookPath)) {
                    error_log('Could not remove a replaced private library e-book file.');
                }
            }
            flash('success', $oldBook ? 'Book details updated.' : 'Book added to the catalog.');
            redirect_page('catalog');
        }
        if ($action === 'save_user' || $action === 'set_user_active') {
            if ($user['role'] !== 'admin') {
                throw new RuntimeException('Only an administrator can manage user accounts.');
            }

            if ($action === 'set_user_active') {
                $targetId = (int)($_POST['user_id'] ?? 0);
                $activate = (int)($_POST['active'] ?? 0) === 1;
                if ($targetId < 1) {
                    throw new RuntimeException('Select a valid user account.');
                }
                if (!$activate && $targetId === (int)$user['id']) {
                    throw new RuntimeException('You cannot deactivate your own account.');
                }
                $targetQuery = $pdo->prepare('SELECT u.id,u.is_active,r.name role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? FOR UPDATE');
                $pdo->beginTransaction();
                $targetQuery->execute([$targetId]);
                $target = $targetQuery->fetch();
                if (!$target) {
                    throw new RuntimeException('That user account was not found.');
                }
                if (!$activate && $target['role'] === 'admin' && (int)$target['is_active'] === 1) {
                    $activeAdmins = (int)$pdo->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='admin' AND u.is_active=1")->fetchColumn();
                    if ($activeAdmins <= 1) {
                        throw new RuntimeException('The last active admin account cannot be deactivated.');
                    }
                }
                $pdo->prepare('UPDATE users SET is_active=? WHERE id=?')->execute([$activate ? 1 : 0, $targetId]);
                audit($activate ? 'activate user' : 'deactivate user', 'users', $targetId,
                    ['is_active' => (int)$target['is_active']], ['is_active' => $activate ? 1 : 0]);
                $pdo->commit();
                flash('success', $activate ? 'User account activated.' : 'User account deactivated.');
                redirect_page('users');
            }

            $targetId = (int)($_POST['user_id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $roleId = (int)($_POST['role_id'] ?? 0);
            $password = (string)($_POST['password'] ?? '');
            if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                throw new RuntimeException('Enter a valid name and email address.');
            }
            if (($targetId === 0 && ($password === '' || strlen($password) < 10)) ||
                ($password !== '' && (strlen($password) < 10 || strlen($password) > 72))) {
                throw new RuntimeException('Passwords must be between 10 and 72 characters.');
            }
            $roleQuery = $pdo->prepare('SELECT id,name FROM roles WHERE id=?');
            $roleQuery->execute([$roleId]);
            $selectedRole = $roleQuery->fetch();
            if (!$selectedRole) {
                throw new RuntimeException('Choose a valid role.');
            }

            $pdo->beginTransaction();
            if ($targetId > 0) {
                $existingQuery = $pdo->prepare('SELECT u.id,u.name,u.email,u.role_id,u.is_active,r.name role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? FOR UPDATE');
                $existingQuery->execute([$targetId]);
                $existing = $existingQuery->fetch();
                if (!$existing) {
                    throw new RuntimeException('That user account was not found.');
                }
                if ($targetId === (int)$user['id'] && (int)$existing['role_id'] !== $roleId) {
                    throw new RuntimeException('You cannot change your own role.');
                }
                if ($existing['role'] === 'admin' && $selectedRole['name'] !== 'admin') {
                    $activeAdmins = (int)$pdo->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='admin' AND u.is_active=1")->fetchColumn();
                    if ($activeAdmins <= 1 && (int)$existing['is_active'] === 1) {
                        throw new RuntimeException('The last active admin must remain an administrator.');
                    }
                }
                if ($password !== '') {
                    $pdo->prepare('UPDATE users SET name=?,email=?,role_id=?,password=? WHERE id=?')
                        ->execute([$name, $email, $roleId, password_hash($password, PASSWORD_DEFAULT), $targetId]);
                } else {
                    $pdo->prepare('UPDATE users SET name=?,email=?,role_id=? WHERE id=?')->execute([$name, $email, $roleId, $targetId]);
                }
                $accountId = $targetId;
                audit('update user', 'users', $accountId, $existing,
                    ['name' => $name, 'email' => $email, 'role' => $selectedRole['name'], 'password_reset' => $password !== '']);
                $successMessage = $password !== '' ? 'User updated and password reset.' : 'User account updated.';
            } else {
                $pdo->prepare('INSERT INTO users (role_id,name,email,password) VALUES (?,?,?,?)')
                    ->execute([$roleId, $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                $accountId = (int)$pdo->lastInsertId();
                audit('create user', 'users', $accountId, null, ['name' => $name, 'email' => $email, 'role' => $selectedRole['name']]);
                $successMessage = 'User account created.';
            }

            if (in_array($selectedRole['name'], ['student', 'teacher'], true)) {
                $memberCheck = $pdo->prepare('SELECT id FROM members WHERE user_id=?');
                $memberCheck->execute([$accountId]);
                if (!$memberCheck->fetchColumn()) {
                    $prefix = $selectedRole['name'] === 'teacher' ? 'TCH-' : 'STU-';
                    $memberNo = $prefix . str_pad((string)$accountId, 6, '0', STR_PAD_LEFT);
                    $expiry = date('Y') . '-12-31';
                    $pdo->prepare('INSERT INTO members (user_id,member_no,expiry_date) VALUES (?,?,?)')->execute([$accountId, $memberNo, $expiry]);
                    audit('register member', 'members', (int)$pdo->lastInsertId(), null,
                        ['user_id' => $accountId, 'member_no' => $memberNo, 'expiry_date' => $expiry]);
                }
            }
            $pdo->commit();
            flash('success', $successMessage);
            redirect_page('users');
        }
        if ($action === 'save_reading_list') {
            if (!in_array($user['role'], ['teacher', 'admin'], true)) {
                throw new RuntimeException('Only teachers can create class reading lists.');
            }
            $listId = (int)($_POST['list_id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $classId = trim((string)($_POST['class_id'] ?? ''));
            if ($name === '' || strlen($name) > 160 || strlen($classId) > 80) {
                throw new RuntimeException('Enter a list name (up to 160 characters) and class (up to 80 characters).');
            }
            if ($listId > 0) {
                $listQuery = $pdo->prepare('SELECT id,name,class_id FROM reading_lists WHERE id=? AND created_by=? FOR UPDATE');
                $pdo->beginTransaction();
                $listQuery->execute([$listId, $user['id']]);
                $oldList = $listQuery->fetch();
                if (!$oldList) {
                    throw new RuntimeException('You can only edit reading lists you created.');
                }
                $pdo->prepare('UPDATE reading_lists SET name=?,class_id=? WHERE id=?')->execute([$name, $classId ?: null, $listId]);
                audit('update reading list', 'reading_lists', $listId, $oldList, ['name' => $name, 'class_id' => $classId]);
            } else {
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO reading_lists (name,created_by,class_id) VALUES (?,?,?)')
                    ->execute([$name, $user['id'], $classId ?: null]);
                $listId = (int)$pdo->lastInsertId();
                audit('create reading list', 'reading_lists', $listId, null, ['name' => $name, 'class_id' => $classId]);
            }
            $pdo->commit();
            flash('success', 'Reading list saved.');
            redirect_page('reading-lists');
        }
        if ($action === 'add_reading_list_item' || $action === 'remove_reading_list_item') {
            if (!in_array($user['role'], ['teacher', 'admin'], true)) {
                throw new RuntimeException('Only teachers can manage reading list books.');
            }
            $listId = (int)($_POST['list_id'] ?? 0);
            $bookId = (int)($_POST['book_id'] ?? 0);
            $ownerQuery = $pdo->prepare('SELECT id,name FROM reading_lists WHERE id=? AND created_by=?');
            $ownerQuery->execute([$listId, $user['id']]);
            $list = $ownerQuery->fetch();
            if (!$list || $bookId < 1) {
                throw new RuntimeException('Select one of your reading lists and a valid book.');
            }
            $bookQuery = $pdo->prepare('SELECT id,title FROM books WHERE id=?');
            $bookQuery->execute([$bookId]);
            $book = $bookQuery->fetch();
            if (!$book) {
                throw new RuntimeException('The selected book could not be found.');
            }
            if ($action === 'add_reading_list_item') {
                $pdo->prepare('INSERT IGNORE INTO reading_list_items (reading_list_id,book_id) VALUES (?,?)')->execute([$listId, $bookId]);
                audit('add book to reading list', 'reading_list_items', $listId, null, ['book_id' => $bookId, 'title' => $book['title']]);
                flash('success', 'Book added to ' . $list['name'] . '.');
            } else {
                $pdo->prepare('DELETE FROM reading_list_items WHERE reading_list_id=? AND book_id=?')->execute([$listId, $bookId]);
                audit('remove book from reading list', 'reading_list_items', $listId, ['book_id' => $bookId], null);
                flash('success', 'Book removed from the reading list.');
            }
            redirect_page('reading-lists');
        }
        if ($action === 'save_review') {
            if (!in_array($user['role'], ['teacher', 'student'], true)) {
                throw new RuntimeException('Only teachers and students can review books.');
            }
            $bookId = (int)($_POST['book_id'] ?? 0);
            $rating = filter_var($_POST['rating'] ?? null, FILTER_VALIDATE_INT);
            $reviewText = trim((string)($_POST['review_text'] ?? ''));
            if ($rating === false || $rating < 1 || $rating > 5 || strlen($reviewText) > 2000) {
                throw new RuntimeException('Choose a rating from 1 to 5 and keep your review under 2,000 characters.');
            }
            $memberQuery = $pdo->prepare('SELECT id FROM members WHERE user_id=? AND status=\'active\' AND expiry_date>=CURDATE()');
            $memberQuery->execute([$user['id']]);
            $reviewMemberId = (int)$memberQuery->fetchColumn();
            if (!$reviewMemberId) {
                throw new RuntimeException('An active library membership is required to review books.');
            }
            $bookQuery = $pdo->prepare('SELECT id,title FROM books WHERE id=?');
            $bookQuery->execute([$bookId]);
            $reviewBook = $bookQuery->fetch();
            if (!$reviewBook) {
                throw new RuntimeException('The selected book could not be found.');
            }
            if ($user['role'] === 'student') {
                $borrowed = $pdo->prepare('SELECT COUNT(*) FROM loans WHERE member_id=? AND copy_id IN (SELECT id FROM book_copies WHERE book_id=?)');
                $borrowed->execute([$reviewMemberId, $bookId]);
                if ((int)$borrowed->fetchColumn() === 0) {
                    throw new RuntimeException('Students can review a title after borrowing it.');
                }
            }
            $pdo->beginTransaction();
            $oldReviewQuery = $pdo->prepare('SELECT rating,review_text FROM reviews WHERE book_id=? AND member_id=? FOR UPDATE');
            $oldReviewQuery->execute([$bookId, $reviewMemberId]);
            $oldReview = $oldReviewQuery->fetch() ?: null;
            $pdo->prepare('INSERT INTO reviews (book_id,member_id,rating,review_text) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE rating=VALUES(rating),review_text=VALUES(review_text),created_at=CURRENT_TIMESTAMP')
                ->execute([$bookId, $reviewMemberId, $rating, $reviewText ?: null]);
            audit($oldReview ? 'update review' : 'create review', 'reviews', $bookId, $oldReview,
                ['member_id' => $reviewMemberId, 'rating' => $rating, 'review_text' => $reviewText]);
            $pdo->commit();
            flash('success', 'Your review has been saved.');
            redirect_page('reviews');
        }
        throw new RuntimeException('That action is not available.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($pendingEbookPath && is_file($pendingEbookPath)) {
            if (!unlink($pendingEbookPath)) {
                error_log('Could not remove an incomplete private library e-book upload.');
            }
        }
        flash('error', $exception instanceof PDOException ? 'The request could not be completed. Check the database configuration and try again.' : $exception->getMessage());
        redirect_page($page);
    }
}

if ($page === 'login' && $user) {
    redirect_page();
}
if ($page === 'signup' && $user) {
    redirect_page();
}
if ($page !== 'login' && $page !== 'signup') {
    $user = require_login();
}

$titles = ['dashboard' => 'Dashboard', 'catalog' => 'Book catalog', 'circulation' => 'Circulation',
    'reservations' => 'Reservations', 'fines' => 'Fines', 'members' => 'Members', 'audit' => 'Audit log', 'loans' => 'My loans', 'users' => 'User management',
    'reading-lists' => 'Reading lists', 'reviews' => 'Book reviews', 'signup' => 'Create account'];
if (!isset($titles[$page]) && $page !== 'login' && $page !== 'signup') {
    $page = 'dashboard';
}
$flashMessage = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(in_array($page, ['login', 'signup'], true) ? ($page === 'signup' ? 'Create account' : 'Sign in') : $titles[$page] . ' · ' . LIBRARY_NAME) ?></title>
    <link rel="stylesheet" href="assets/app.css">
</head>
<body class="<?= in_array($page, ['login', 'signup'], true) ? 'login-page' : '' ?>">
<?php if (in_array($page, ['login', 'signup'], true)): ?>
    <main class="login-card">
        <div class="brand-mark">CL</div>
        <p class="eyebrow">CAMPUS / SCHOOL</p>
        <h1><?= $page === 'signup' ? 'Create your account' : 'Library portal' ?></h1>
        <p class="muted"><?= $page === 'signup' ? 'Join the library to discover books and manage your borrowing.' : 'Sign in to search, borrow and manage books.' ?></p>
        <?php if ($flashMessage): ?><div class="alert <?= e($flashMessage['type']) ?>"><?= e($flashMessage['message']) ?></div><?php endif; ?>
        <?php if ($page === 'signup'): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="signup">
                <label>Full name<input type="text" name="name" maxlength="120" required autocomplete="name"></label>
                <label>Email address<input type="email" name="email" maxlength="190" required autocomplete="email"></label>
                <label>Password<input id="signupPassword" type="password" name="password" minlength="10" maxlength="72" required autocomplete="new-password" aria-describedby="passwordHint"><small id="passwordHint" class="field-hint">At least 10 characters.</small></label>
                <label>Confirm password<input id="signupPasswordConfirmation" type="password" name="password_confirmation" minlength="10" maxlength="72" required autocomplete="new-password"></label>
                <button class="button primary full" type="submit">Create student account <span>→</span></button>
            </form>
            <div class="login-note">Need a teacher or staff account? Ask a library administrator to create one.</div>
            <a class="auth-switch" href="index.php?page=login">Already have an account? Sign in</a>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="login">
                <label>Email address<input type="email" name="email" required autocomplete="username"></label>
                <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
                <button class="button primary full" type="submit">Sign in <span>→</span></button>
            </form>
            <div class="auth-switch signup-prompt">New to the library? <a href="index.php?page=signup">Create a student account</a></div>
            <div class="login-note">Teacher and staff accounts are created by a library administrator.</div>
        <?php endif; ?>
    </main>
<?php else: ?>
    <?php
    $staff = is_staff($user);
    $memberId = 0;
    if (!$staff) {
        $memberQuery = $pdo->prepare('SELECT id FROM members WHERE user_id = ?');
        $memberQuery->execute([$user['id']]);
        $memberId = (int)$memberQuery->fetchColumn();
    }
    ?>
    <div class="app-shell">
        <aside class="sidebar" id="sidebar">
            <a class="brand" href="index.php"><span class="brand-mark">CL</span><span>Campus<span class="brand-sub">LIBRARY</span></span></a>
            <div class="side-label">WORKSPACE</div>
            <nav>
                <a class="<?= $page === 'dashboard' ? 'active' : '' ?>" href="index.php?page=dashboard"><span>◫</span> Dashboard</a>
                <a class="<?= $page === 'catalog' ? 'active' : '' ?>" href="index.php?page=catalog"><span>▤</span> Catalog</a>
                <?php if ($staff): ?>
                    <a class="<?= $page === 'circulation' ? 'active' : '' ?>" href="index.php?page=circulation"><span>⇄</span> Circulation</a>
                    <a class="<?= $page === 'members' ? 'active' : '' ?>" href="index.php?page=members"><span>♙</span> Members</a>
                <?php else: ?>
                    <a class="<?= $page === 'loans' ? 'active' : '' ?>" href="index.php?page=loans"><span>⇄</span> My loans</a>
                    <a class="<?= $page === 'reading-lists' ? 'active' : '' ?>" href="index.php?page=reading-lists"><span>▤</span> Reading lists</a>
                    <a class="<?= $page === 'reviews' ? 'active' : '' ?>" href="index.php?page=reviews"><span>☆</span> Book reviews</a>
                <?php endif; ?>
                <a class="<?= $page === 'reservations' ? 'active' : '' ?>" href="index.php?page=reservations"><span>▣</span> Reservations</a>
                <a class="<?= $page === 'fines' ? 'active' : '' ?>" href="index.php?page=fines"><span>＄</span> Fines</a>
                <?php if ($user['role'] === 'admin'): ?>
                    <div class="side-label side-label-gap">ADMINISTRATION</div>
                    <a class="<?= $page === 'users' ? 'active' : '' ?>" href="index.php?page=users"><span>♙</span> User management</a>
                    <a class="<?= $page === 'audit' ? 'active' : '' ?>" href="index.php?page=audit"><span>◷</span> Audit log</a>
                <?php endif; ?>
            </nav>
            <div class="sidebar-bottom"><div class="online-dot"></div> Library is open <span>●</span></div>
        </aside>
        <div class="main-column">
            <header class="topbar">
                <button class="menu-toggle" id="menuToggle" aria-label="Toggle navigation">☰</button>
                <div class="top-search"><span>⌕</span><input id="globalSearch" type="search" placeholder="Search books, authors, ISBN..."></div>
                <div class="top-user"><div class="user-avatar"><?= e(strtoupper(substr($user['name'], 0, 1))) ?></div><div><strong><?= e($user['name']) ?></strong><small><?= e(ucfirst($user['role'])) ?></small></div></div>
                <form method="post" class="logout-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="logout"><button class="icon-button" title="Sign out">↪</button></form>
            </header>
            <main class="content">
                <?php if ($flashMessage): ?><div class="alert <?= e($flashMessage['type']) ?>"><?= e($flashMessage['message']) ?></div><?php endif; ?>
                <?php if ($page === 'dashboard'): ?>
                    <?php
                    if ($staff) {
                        $stats = [
                            ['Books in catalog', (int)$pdo->query('SELECT COUNT(*) FROM books')->fetchColumn(), 'book titles', '▤', 'blue'],
                            ['Available copies', (int)$pdo->query("SELECT COUNT(*) FROM book_copies WHERE status = 'available'")->fetchColumn(), 'ready to borrow', '✓', 'green'],
                            ['Active loans', (int)$pdo->query('SELECT COUNT(*) FROM loans WHERE return_date IS NULL')->fetchColumn(), 'currently checked out', '⇄', 'purple'],
                            ['Overdue loans', (int)$pdo->query('SELECT COUNT(*) FROM loans WHERE return_date IS NULL AND due_date < CURDATE()')->fetchColumn(), 'need attention', '◷', 'orange']
                        ];
                    } else {
                        $q = $pdo->prepare('SELECT COUNT(*) FROM loans WHERE member_id = ? AND return_date IS NULL'); $q->execute([$memberId]); $activeLoans = (int)$q->fetchColumn();
                        $q = $pdo->prepare('SELECT COUNT(*) FROM loans WHERE member_id = ? AND return_date IS NULL AND due_date < CURDATE()'); $q->execute([$memberId]); $overdue = (int)$q->fetchColumn();
                        $q = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE member_id = ? AND status IN ('waiting','ready')"); $q->execute([$memberId]); $holds = (int)$q->fetchColumn();
                        $q = $pdo->prepare('SELECT COALESCE(SUM(f.amount),0) FROM fines f JOIN loans l ON l.id=f.loan_id WHERE l.member_id=? AND f.paid=0'); $q->execute([$memberId]); $fineTotal = (float)$q->fetchColumn();
                        $stats = [['My active loans', $activeLoans, 'books checked out', '⇄', 'blue'], ['Overdue', $overdue, 'please return soon', '◷', 'orange'], ['My reservations', $holds, 'active holds', '▣', 'purple'], ['Unpaid fines', number_format($fineTotal, 0), 'local currency', '＄', 'green']];
                    }
                    ?>
                    <div class="welcome-row"><div><p class="eyebrow">FRIDAY, <?= e(strtoupper(date('j M Y'))) ?> <span class="live-dot"></span></p><h1>Welcome back, <?= e(explode(' ', $user['name'])[0]) ?></h1><p class="muted"><?= $staff ? 'Here is what is happening in your library today.' : 'Your reading journey, all in one place.' ?></p></div><?php if ($staff): ?><a class="button primary" href="index.php?page=circulation">＋ Issue a book</a><?php else: ?><a class="button primary" href="index.php?page=catalog">Explore catalog <span>→</span></a><?php endif; ?></div>
                    <section class="stats-grid"><?php foreach ($stats as $stat): ?><a class="stat-card" href="index.php?page=<?= $staff ? ($stat[0] === 'Overdue loans' ? 'circulation' : 'catalog') : ($stat[0] === 'Unpaid fines' ? 'fines' : ($stat[0] === 'My reservations' ? 'reservations' : 'loans')) ?>"><div class="stat-top"><span><?= e($stat[0]) ?></span><span class="stat-icon <?= e($stat[4]) ?>"><?= e($stat[3]) ?></span></div><strong class="stat-value"><?= e($stat[1]) ?></strong><span class="stat-caption"><?= e($stat[2]) ?></span></a><?php endforeach; ?></section>
                    <section class="dashboard-grid">
                        <div class="panel"><div class="panel-heading"><div><h2><?= $staff ? 'Overdue loans' : 'My loans' ?></h2><p><?= $staff ? 'Keep track of books that need to come back.' : 'Keep an eye on your due dates.' ?></p></div><a href="index.php?page=<?= $staff ? 'circulation' : 'catalog' ?>">View all →</a></div>
                            <?php
                            $loanSql = 'SELECT l.id, l.due_date, b.title, u.name AS member_name FROM loans l JOIN book_copies c ON c.id=l.copy_id JOIN books b ON b.id=c.book_id JOIN members m ON m.id=l.member_id JOIN users u ON u.id=m.user_id WHERE l.return_date IS NULL';
                            $loanSql .= $staff ? ' AND l.due_date < CURDATE() ORDER BY l.due_date LIMIT 6' : ' AND l.member_id = ' . (int)$memberId . ' ORDER BY l.due_date LIMIT 6';
                            $loans = $pdo->query($loanSql)->fetchAll();
                            if (!$loans): ?><div class="empty-state"><span>✦</span><strong>All caught up</strong><p>No books need your attention right now.</p></div><?php else: ?>
                                <div class="table-wrap"><table><thead><tr><th>BOOK</th><?php if ($staff): ?><th>MEMBER</th><?php endif; ?><th>DUE DATE</th><th>STATUS</th></tr></thead><tbody><?php foreach ($loans as $loan): $days = (int)$pdo->query('SELECT DATEDIFF(' . $pdo->quote($loan['due_date']) . ', CURDATE())')->fetchColumn(); ?><tr><td><strong><?= e($loan['title']) ?></strong></td><?php if ($staff): ?><td><?= e($loan['member_name']) ?></td><?php endif; ?><td><?= e(date('d M Y', strtotime($loan['due_date']))) ?></td><td><span class="badge <?= $days < 0 ? 'red' : ($days <= 3 ? 'amber' : 'green') ?>"><?= $days < 0 ? abs($days) . ' days overdue' : ($days === 0 ? 'Due today' : 'Due in ' . $days . ' days') ?></span></td></tr><?php endforeach; ?></tbody></table></div>
                            <?php endif; ?>
                        </div>
                        <div class="panel quick-panel"><div class="panel-heading"><div><h2>Quick links</h2><p>Jump back into the library.</p></div></div><a class="quick-link" href="index.php?page=catalog"><span class="quick-icon blue">⌕</span><span><strong>Find a book</strong><small>Search titles and authors</small></span><b>→</b></a><a class="quick-link" href="index.php?page=<?= $staff ? 'circulation' : 'reservations' ?>"><span class="quick-icon purple">▣</span><span><strong><?= $staff ? 'Circulation desk' : 'My reservations' ?></strong><small><?= $staff ? 'Issue or return a book' : 'Manage your place in the queue' ?></small></span><b>→</b></a><a class="quick-link" href="index.php?page=fines"><span class="quick-icon orange">＄</span><span><strong>Fines & payments</strong><small>View outstanding balances</small></span><b>→</b></a></div>
                    </section>
                    <section class="panel arrivals"><div class="panel-heading"><div><h2>Recently added</h2><p>Fresh titles on the library shelves.</p></div><a href="index.php?page=catalog">Browse catalog →</a></div><div class="book-grid"><?php foreach ($pdo->query('SELECT b.id,b.title,b.isbn, p.name publisher, COUNT(c.id) total, SUM(c.status=\'available\') available FROM books b LEFT JOIN publishers p ON p.id=b.publisher_id LEFT JOIN book_copies c ON c.book_id=b.id GROUP BY b.id ORDER BY b.created_at DESC LIMIT 4')->fetchAll() as $book): ?><a class="book-card" href="index.php?page=catalog&search=<?= urlencode($book['title']) ?>"><div class="book-cover"><?= e(strtoupper(substr($book['title'], 0, 1))) ?><span>NEW</span></div><strong><?= e($book['title']) ?></strong><small><?= e($book['publisher'] ?: 'Publisher not listed') ?></small><div class="availability"><?= (int)$book['available'] ?> of <?= (int)$book['total'] ?> available</div></a><?php endforeach; ?></div></section>
                <?php elseif ($page === 'catalog'): ?>
                    <div class="page-heading"><div><p class="eyebrow"><?= $staff ? 'LIBRARY COLLECTION' : 'DISCOVER YOUR NEXT READ' ?></p><h1>Book catalog</h1><p class="muted">Search books by title, author, ISBN or category.</p></div><?php if ($staff): ?><a class="button primary" href="index.php?page=catalog&add=1">＋ Add a title</a><?php endif; ?></div>
                    <form class="catalog-search" method="get"><input type="hidden" name="page" value="catalog"><span>⌕</span><input name="search" value="<?= e($_GET['search'] ?? '') ?>" placeholder="Try “biology”, an author, or ISBN"><button class="button primary">Search</button></form>
                    <?php
                    $search = trim((string)($_GET['search'] ?? ''));
                    $sql = 'SELECT b.id,b.title,b.isbn,b.publication_year,b.ebook_path,p.name publisher,cat.name category, COUNT(c.id) total, SUM(c.status=\'available\') available,GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR \', \') authors FROM books b LEFT JOIN publishers p ON p.id=b.publisher_id LEFT JOIN categories cat ON cat.id=b.category_id LEFT JOIN book_copies c ON c.book_id=b.id LEFT JOIN book_authors ba ON ba.book_id=b.id LEFT JOIN authors a ON a.id=ba.author_id';
                    if ($search !== '') {
                        $sql .= ' WHERE b.title LIKE ' . $pdo->quote('%' . $search . '%') . ' OR b.isbn LIKE ' . $pdo->quote('%' . $search . '%') . ' OR p.name LIKE ' . $pdo->quote('%' . $search . '%') . ' OR cat.name LIKE ' . $pdo->quote('%' . $search . '%') . ' OR a.name LIKE ' . $pdo->quote('%' . $search . '%');
                    }
                    $sql .= ' GROUP BY b.id ORDER BY b.title LIMIT 100';
                    $books = $pdo->query($sql)->fetchAll();
                    $editBook = null;
                    if ($staff && (int)($_GET['edit'] ?? 0) > 0) {
                        $editQuery = $pdo->prepare('SELECT b.id,b.title,b.isbn,b.publication_year,b.description,b.ebook_path,p.name publisher,c.name category,
                            GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR \', \') authors
                            FROM books b LEFT JOIN publishers p ON p.id=b.publisher_id
                            LEFT JOIN categories c ON c.id=b.category_id
                            LEFT JOIN book_authors ba ON ba.book_id=b.id
                            LEFT JOIN authors a ON a.id=ba.author_id
                            WHERE b.id=? GROUP BY b.id');
                        $editQuery->execute([(int)$_GET['edit']]);
                        $editBook = $editQuery->fetch() ?: null;
                    }
                    $showBookForm = $staff && (!empty($_GET['add']) || $editBook !== null);
                    ?>
                    <?php if ($showBookForm): ?>
                        <section class="panel book-form-panel">
                            <div class="panel-heading"><div><h2><?= $editBook ? 'Edit book details' : 'Add a catalog title' ?></h2><p>Book details are shared by all physical copies of a title.</p></div><a href="index.php?page=catalog">Close</a></div>
                            <form method="post" enctype="multipart/form-data" class="book-form">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="save_book">
                                <input type="hidden" name="book_id" value="<?= (int)($editBook['id'] ?? 0) ?>">
                                <label class="field-wide">Title<input name="title" maxlength="220" required value="<?= e($editBook['title'] ?? '') ?>" placeholder="Book title"></label>
                                <label>ISBN<input name="isbn" maxlength="20" value="<?= e($editBook['isbn'] ?? '') ?>" placeholder="Optional"></label>
                                <label>Publication year<input name="publication_year" type="number" min="1000" max="<?= (int)date('Y') + 1 ?>" value="<?= e($editBook['publication_year'] ?? '') ?>" placeholder="Optional"></label>
                                <label>Author(s)<input name="authors" maxlength="3200" value="<?= e($editBook['authors'] ?? '') ?>" placeholder="Separate multiple authors with commas"></label>
                                <label>Publisher<input name="publisher" maxlength="160" value="<?= e($editBook['publisher'] ?? '') ?>" placeholder="Publisher name"></label>
                                <label>Category<input name="category" maxlength="100" value="<?= e($editBook['category'] ?? '') ?>" placeholder="e.g. Science"></label>
                                <label><?= $editBook ? 'Additional copies' : 'Number of copies' ?><input name="copy_count" type="number" min="<?= $editBook ? 0 : 1 ?>" max="100" value="<?= $editBook ? 0 : 1 ?>" required></label>
                                <label>Shelf location<input name="shelf" maxlength="60" placeholder="e.g. A-12"></label>
                                <label class="field-wide">E-book PDF<input name="ebook_pdf" type="file" accept="application/pdf,.pdf"><small class="table-sub"><?= !empty($editBook['ebook_path']) ? 'A PDF is attached. Upload a replacement or leave empty to keep it.' : 'Optional PDF, maximum 50 MB.' ?></small></label>
                                <?php if (!empty($editBook['ebook_path'])): ?><label class="field-wide"><span><input type="checkbox" name="remove_ebook" value="1"> Remove attached e-book</span></label><?php endif; ?>
                                <div class="field-wide form-actions"><button class="button primary" type="submit"><?= $editBook ? 'Save changes' : 'Add title and copies' ?> <span>→</span></button><?php if ($editBook): ?><a class="button" href="index.php?page=catalog&edit=<?= (int)$editBook['id'] ?>">Reset</a><?php endif; ?></div>
                            </form>
                        </section>
                    <?php endif; ?>
                    <div class="result-count"><?= count($books) ?> title<?= count($books) === 1 ? '' : 's' ?> found</div>
                    <section class="catalog-grid"><?php foreach ($books as $book): ?><article class="catalog-card"><div class="book-cover large"><?= e(strtoupper(substr($book['title'], 0, 1))) ?></div><div class="catalog-info"><div class="tag"><?= e($book['category'] ?: 'General') ?></div><h2><?= e($book['title']) ?></h2><p><?= e($book['authors'] ?: 'Author not listed') ?></p><small>ISBN <?= e($book['isbn'] ?: '—') ?> · <?= e($book['publication_year'] ?: 'Year n/a') ?></small><div class="catalog-bottom"><span class="badge <?= (int)$book['available'] > 0 ? 'green' : 'red' ?>"><?= (int)$book['available'] > 0 ? (int)$book['available'] . ' available' : 'All copies borrowed' ?></span><?php if ($staff): ?><div class="catalog-actions"><?php if ((int)$book['available'] > 0): ?><a class="button small-button" href="index.php?page=circulation&book=<?= (int)$book['id'] ?>">Issue</a><?php endif; ?><a class="button small-button" href="index.php?page=catalog&edit=<?= (int)$book['id'] ?>">Edit</a></div><?php else: ?><div class="catalog-actions"><a class="button small-button" href="index.php?page=reviews&book=<?= (int)$book['id'] ?>">Reviews</a><?php if ((int)$book['available'] === 0): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reserve"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>"><button class="button small-button" type="submit">Reserve</button></form><?php endif; ?></div><?php endif; ?></div></div></article><?php endforeach; ?><?php if (!$books): ?><div class="empty-state panel"><span>⌕</span><strong>No matching books</strong><p>Try another title, author, ISBN or category.</p></div><?php endif; ?></section>
                <?php elseif ($page === 'circulation' && $staff): ?>
                    <div class="page-heading"><div><p class="eyebrow">LIBRARIAN DESK</p><h1>Circulation</h1><p class="muted">Issue books and process returns. Overdue fines are calculated automatically.</p></div></div>
                    <section class="panel issue-panel"><div class="panel-heading"><div><h2>Issue a book</h2><p>Membership must be active and within the borrowing limit.</p></div></div>
                        <form class="issue-form" method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="issue"><label>Member<select name="member_id" required><option value="">Choose a member</option><?php foreach ($pdo->query("SELECT m.id,m.member_no,u.name FROM members m JOIN users u ON u.id=m.user_id WHERE m.status='active' AND m.expiry_date>=CURDATE() ORDER BY u.name")->fetchAll() as $member): ?><option value="<?= (int)$member['id'] ?>"><?= e($member['name'] . ' · ' . $member['member_no']) ?></option><?php endforeach; ?></select></label><label>Available or reserved copy<select name="copy_id" required><option value="">Choose a book copy</option>                        <?php foreach ($pdo->query("SELECT c.id,c.book_id,c.copy_no,c.status,b.title FROM book_copies c JOIN books b ON b.id=c.book_id WHERE c.status IN ('available','reserved') ORDER BY b.title")->fetchAll() as $copy): ?><option value="<?= (int)$copy['id'] ?>" <?= (int)($_GET['book'] ?? 0) === (int)$copy['book_id'] ? 'selected' : '' ?>><?= e($copy['title'] . ' · ' . $copy['copy_no'] . ($copy['status'] === 'reserved' ? ' · held for reservation member' : '')) ?></option><?php endforeach; ?></select></label><button class="button primary" type="submit">Issue book →</button></form>
                    </section>
                    <section class="panel"><div class="panel-heading"><div><h2>Open loans</h2><p>Books currently checked out.</p></div><span class="badge blue"><?= (int)$pdo->query('SELECT COUNT(*) FROM loans WHERE return_date IS NULL')->fetchColumn() ?> active</span></div>
                        <?php $openLoans = $pdo->query('SELECT l.id,l.due_date,l.loan_date,b.title,c.copy_no,u.name member_name,m.member_no FROM loans l JOIN book_copies c ON c.id=l.copy_id JOIN books b ON b.id=c.book_id JOIN members m ON m.id=l.member_id JOIN users u ON u.id=m.user_id WHERE l.return_date IS NULL ORDER BY l.due_date LIMIT 100')->fetchAll(); ?>
                        <div class="table-wrap"><table><thead><tr><th>BOOK / COPY</th><th>MEMBER</th><th>ISSUED</th><th>DUE DATE</th><th>STATUS</th><th></th></tr></thead><tbody><?php foreach ($openLoans as $loan): $days = (int)$pdo->query('SELECT DATEDIFF(' . $pdo->quote($loan['due_date']) . ', CURDATE())')->fetchColumn(); ?><tr><td><strong><?= e($loan['title']) ?></strong><small class="table-sub"><?= e($loan['copy_no']) ?></small></td><td><?= e($loan['member_name']) ?><small class="table-sub"><?= e($loan['member_no']) ?></small></td><td><?= e(date('d M Y', strtotime($loan['loan_date']))) ?></td><td><?= e(date('d M Y', strtotime($loan['due_date']))) ?></td><td><span class="badge <?= $days < 0 ? 'red' : ($days <= 3 ? 'amber' : 'green') ?>"><?= $days < 0 ? abs($days) . ' days overdue' : ($days <= 3 ? 'Due soon' : 'On time') ?></span></td><td><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="return"><input type="hidden" name="loan_id" value="<?= (int)$loan['id'] ?>"><button class="button small-button" type="submit">Return</button></form></td></tr><?php endforeach; ?><?php if (!$openLoans): ?><tr><td colspan="6" class="table-empty">No books are currently checked out.</td></tr><?php endif; ?></tbody></table></div>
                    </section>
                <?php elseif ($page === 'members' && $staff): ?>
                    <div class="page-heading"><div><p class="eyebrow">LIBRARY DIRECTORY</p><h1>Members</h1><p class="muted">Membership status and contact directory.</p></div></div>
                    <section class="panel"><div class="table-wrap"><table><thead><tr><th>MEMBER</th><th>MEMBER NUMBER</th><th>ROLE</th><th>MEMBERSHIP EXPIRES</th><th>STATUS</th></tr></thead><tbody><?php foreach ($pdo->query('SELECT u.name,u.email,r.name role,m.member_no,m.expiry_date,m.status FROM members m JOIN users u ON u.id=m.user_id JOIN roles r ON r.id=u.role_id ORDER BY u.name LIMIT 100')->fetchAll() as $m): ?><tr><td><strong><?= e($m['name']) ?></strong><small class="table-sub"><?= e($m['email']) ?></small></td><td><?= e($m['member_no']) ?></td><td><?= e(ucfirst($m['role'])) ?></td><td><?= e(date('d M Y', strtotime($m['expiry_date']))) ?></td><td><span class="badge <?= $m['status'] === 'active' ? 'green' : 'red' ?>"><?= e(ucfirst($m['status'])) ?></span></td></tr><?php endforeach; ?></tbody></table></div></section>
                <?php elseif ($page === 'users' && $user['role'] === 'admin'): ?>
                    <?php
                    $editUser = null;
                    if ((int)($_GET['edit'] ?? 0) > 0) {
                        $editUserQuery = $pdo->prepare('SELECT u.id,u.name,u.email,u.role_id FROM users u WHERE u.id=?');
                        $editUserQuery->execute([(int)$_GET['edit']]);
                        $editUser = $editUserQuery->fetch() ?: null;
                    }
                    $userSearch = trim((string)($_GET['search'] ?? ''));
                    $userQuery = 'SELECT u.id,u.name,u.email,u.is_active,r.name role,m.member_no FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN members m ON m.user_id=u.id';
                    if ($userSearch !== '') {
                        $userQuery .= ' WHERE u.name LIKE ' . $pdo->quote('%' . $userSearch . '%') . ' OR u.email LIKE ' . $pdo->quote('%' . $userSearch . '%') . ' OR r.name LIKE ' . $pdo->quote('%' . $userSearch . '%') . ' OR m.member_no LIKE ' . $pdo->quote('%' . $userSearch . '%');
                    }
                    $userQuery .= ' ORDER BY u.name LIMIT 100';
                    $managedUsers = $pdo->query($userQuery)->fetchAll();
                    ?>
                    <div class="page-heading"><div><p class="eyebrow">ADMINISTRATION</p><h1>User management</h1><p class="muted">Create accounts, assign roles, reset passwords and deactivate access.</p></div><?php if (!$editUser): ?><a class="button primary" href="index.php?page=users&add=1">＋ Create user</a><?php endif; ?></div>
                    <?php if (!empty($_GET['add']) || $editUser): ?>
                        <section class="panel book-form-panel"><div class="panel-heading"><div><h2><?= $editUser ? 'Edit user account' : 'Create a user account' ?></h2><p>Student and teacher accounts automatically receive a library membership.</p></div><a href="index.php?page=users">Close</a></div>
                            <form method="post" class="book-form">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_user"><input type="hidden" name="user_id" value="<?= (int)($editUser['id'] ?? 0) ?>">
                                <label>Name<input name="name" maxlength="120" required value="<?= e($editUser['name'] ?? '') ?>" autocomplete="name"></label>
                                <label>Email<input name="email" type="email" maxlength="190" required value="<?= e($editUser['email'] ?? '') ?>" autocomplete="email"></label>
                                <label>Role<select name="role_id" required><?php foreach ($pdo->query('SELECT id,name,description FROM roles ORDER BY id')->fetchAll() as $role): ?><option value="<?= (int)$role['id'] ?>" <?= (int)($editUser['role_id'] ?? 0) === (int)$role['id'] ? 'selected' : '' ?>><?= e(ucfirst($role['name']) . ($role['description'] ? ' · ' . $role['description'] : '')) ?></option><?php endforeach; ?></select></label>
                                <label><?= $editUser ? 'New password (optional)' : 'Temporary password' ?><input name="password" type="password" minlength="10" maxlength="72" <?= $editUser ? '' : 'required' ?> autocomplete="new-password" placeholder="<?= $editUser ? 'Leave blank to keep current password' : 'At least 10 characters' ?>"></label>
                                <div class="field-wide form-actions"><button class="button primary" type="submit"><?= $editUser ? 'Save user' : 'Create user' ?> <span>→</span></button></div>
                            </form>
                        </section>
                    <?php endif; ?>
                    <section class="panel"><div class="panel-heading"><div><h2>Accounts</h2><p><?= count($managedUsers) ?> shown · maximum 100 per view</p></div><form class="inline-search" method="get"><input type="hidden" name="page" value="users"><input type="search" name="search" value="<?= e($userSearch) ?>" placeholder="Search name, email, role"><button class="button small-button">Search</button></form></div>
                        <div class="table-wrap"><table><thead><tr><th>USER</th><th>ROLE</th><th>MEMBER NUMBER</th><th>ACCOUNT</th><th>ACTIONS</th></tr></thead><tbody><?php foreach ($managedUsers as $managedUser): ?><tr><td><strong><?= e($managedUser['name']) ?></strong><small class="table-sub"><?= e($managedUser['email']) ?></small></td><td><?= e(ucfirst($managedUser['role'])) ?></td><td><?= e($managedUser['member_no'] ?: '—') ?></td><td><span class="badge <?= $managedUser['is_active'] ? 'green' : 'red' ?>"><?= $managedUser['is_active'] ? 'Active' : 'Inactive' ?></span></td><td><div class="catalog-actions"><a class="button small-button" href="index.php?page=users&edit=<?= (int)$managedUser['id'] ?>">Edit / reset password</a><?php if ((int)$managedUser['id'] !== (int)$user['id']): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="set_user_active"><input type="hidden" name="user_id" value="<?= (int)$managedUser['id'] ?>"><input type="hidden" name="active" value="<?= $managedUser['is_active'] ? 0 : 1 ?>"><button class="button small-button" type="submit"><?= $managedUser['is_active'] ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></div></td></tr><?php endforeach; ?><?php if (!$managedUsers): ?><tr><td colspan="5" class="table-empty">No matching user accounts.</td></tr><?php endif; ?></tbody></table></div>
                    </section>
                <?php elseif ($page === 'reading-lists' && in_array($user['role'], ['teacher', 'student'], true)): ?>
                    <?php
                    $editingList = null;
                    if ($user['role'] === 'teacher' && (int)($_GET['edit'] ?? 0) > 0) {
                        $editingQuery = $pdo->prepare('SELECT id,name,class_id FROM reading_lists WHERE id=? AND created_by=?');
                        $editingQuery->execute([(int)$_GET['edit'], $user['id']]);
                        $editingList = $editingQuery->fetch() ?: null;
                    }
                    $listQuery = 'SELECT rl.id,rl.name,rl.class_id,rl.created_by,u.name teacher_name,
                        (SELECT COUNT(*) FROM reading_list_items rli WHERE rli.reading_list_id=rl.id) book_count
                        FROM reading_lists rl JOIN users u ON u.id=rl.created_by';
                    if ($user['role'] === 'teacher') {
                        $listQuery .= ' WHERE rl.created_by=' . (int)$user['id'];
                    }
                    $listQuery .= ' ORDER BY rl.created_at DESC LIMIT 100';
                    $readingLists = $pdo->query($listQuery)->fetchAll();
                    ?>
                    <div class="page-heading"><div><p class="eyebrow">CURATED FOR THE CLASSROOM</p><h1>Reading lists</h1><p class="muted"><?= $user['role'] === 'teacher' ? 'Build a collection of recommended titles for your classes.' : 'Explore book lists shared by your teachers.' ?></p></div><?php if ($user['role'] === 'teacher'): ?><a class="button primary" href="index.php?page=reading-lists&add=1">＋ New reading list</a><?php endif; ?></div>
                    <?php if ($user['role'] === 'teacher' && (!empty($_GET['add']) || $editingList)): ?>
                        <section class="panel book-form-panel"><div class="panel-heading"><div><h2><?= $editingList ? 'Edit reading list' : 'Create a class reading list' ?></h2><p>Give students a clear name and class or group.</p></div><a href="index.php?page=reading-lists">Close</a></div>
                            <form method="post" class="book-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_reading_list"><input type="hidden" name="list_id" value="<?= (int)($editingList['id'] ?? 0) ?>">
                                <label>List name<input name="name" maxlength="160" required value="<?= e($editingList['name'] ?? '') ?>" placeholder="e.g. Form 3 Biology"></label>
                                <label>Class / group<input name="class_id" maxlength="80" value="<?= e($editingList['class_id'] ?? '') ?>" placeholder="e.g. Form 3A"></label>
                                <div class="field-wide form-actions"><button class="button primary" type="submit">Save reading list <span>→</span></button></div>
                            </form>
                        </section>
                    <?php endif; ?>
                    <section class="reading-list-grid">
                        <?php foreach ($readingLists as $readingList): ?>
                            <?php
                            $itemsQuery = $pdo->prepare('SELECT b.id,b.title,COUNT(c.id) copy_count,SUM(c.status=\'available\') available
                                FROM reading_list_items rli JOIN books b ON b.id=rli.book_id
                                LEFT JOIN book_copies c ON c.book_id=b.id
                                WHERE rli.reading_list_id=? GROUP BY b.id ORDER BY b.title');
                            $itemsQuery->execute([$readingList['id']]);
                            $listItems = $itemsQuery->fetchAll();
                            $canEditList = $user['role'] === 'teacher' && (int)$readingList['created_by'] === (int)$user['id'];
                            ?>
                            <article class="panel reading-list-card">
                                <div class="reading-list-header"><div class="list-icon">▤</div><div class="list-title"><span class="tag"><?= e($readingList['class_id'] ?: 'CLASS READING') ?></span><h2><?= e($readingList['name']) ?></h2><p><?= $user['role'] === 'student' ? 'Shared by ' . e($readingList['teacher_name']) : 'Your class collection' ?> · <?= (int)$readingList['book_count'] ?> book<?= (int)$readingList['book_count'] === 1 ? '' : 's' ?></p></div>
                                    <?php if ($canEditList): ?><a class="button small-button" href="index.php?page=reading-lists&edit=<?= (int)$readingList['id'] ?>">Edit list</a><?php endif; ?>
                                </div>
                                <?php if ($canEditList): ?>
                                    <form method="post" class="list-add-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_reading_list_item"><input type="hidden" name="list_id" value="<?= (int)$readingList['id'] ?>"><label class="visually-hidden" for="book-list-<?= (int)$readingList['id'] ?>">Choose book to add</label><select id="book-list-<?= (int)$readingList['id'] ?>" name="book_id" required><option value="">Add a book to this list…</option><?php foreach ($pdo->query('SELECT id,title FROM books ORDER BY title LIMIT 500')->fetchAll() as $listBook): ?><option value="<?= (int)$listBook['id'] ?>"><?= e($listBook['title']) ?></option><?php endforeach; ?></select><button class="button small-button" type="submit">Add book</button></form>
                                <?php endif; ?>
                                <?php if ($listItems): ?><ul class="reading-book-list"><?php foreach ($listItems as $listItem): ?><li><span><strong><?= e($listItem['title']) ?></strong><small><?= (int)$listItem['available'] ?> of <?= (int)$listItem['copy_count'] ?> available</small></span><div class="reading-book-actions"><a class="button small-button" href="index.php?page=catalog&search=<?= urlencode($listItem['title']) ?>">Find book</a><?php if ($canEditList): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_reading_list_item"><input type="hidden" name="list_id" value="<?= (int)$readingList['id'] ?>"><input type="hidden" name="book_id" value="<?= (int)$listItem['id'] ?>"><button class="text-button" type="submit" aria-label="Remove <?= e($listItem['title']) ?>">Remove</button></form><?php endif; ?></div></li><?php endforeach; ?></ul><?php else: ?><div class="list-empty">No books added yet.</div><?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                        <?php if (!$readingLists): ?><div class="panel empty-state"><span>▤</span><strong><?= $user['role'] === 'teacher' ? 'Start your first reading list' : 'No class lists yet' ?></strong><p><?= $user['role'] === 'teacher' ? 'Create a list and add recommended books for your students.' : 'Your teachers have not shared reading lists yet.' ?></p><?php if ($user['role'] === 'teacher'): ?><a class="button primary" href="index.php?page=reading-lists&add=1">Create a reading list</a><?php endif; ?></div><?php endif; ?>
                    </section>
                <?php elseif ($page === 'reviews' && in_array($user['role'], ['teacher', 'student'], true)): ?>
                    <?php
                    $selectedBookId = (int)($_GET['book'] ?? 0);
                    $selectedBookQuery = $pdo->prepare('SELECT id,title FROM books WHERE id=?');
                    $selectedBookQuery->execute([$selectedBookId]);
                    $selectedBook = $selectedBookQuery->fetch() ?: null;
                    $memberForReview = $pdo->prepare('SELECT id FROM members WHERE user_id=? AND status=\'active\' AND expiry_date>=CURDATE()');
                    $memberForReview->execute([$user['id']]);
                    $reviewMemberId = (int)$memberForReview->fetchColumn();
                    $canReviewBook = false;
                    $myReview = null;
                    if ($selectedBook && $reviewMemberId) {
                        $canReviewBook = $user['role'] === 'teacher';
                        if ($user['role'] === 'student') {
                            $borrowedCheck = $pdo->prepare('SELECT COUNT(*) FROM loans l JOIN book_copies c ON c.id=l.copy_id WHERE l.member_id=? AND c.book_id=?');
                            $borrowedCheck->execute([$reviewMemberId, $selectedBookId]);
                            $canReviewBook = (int)$borrowedCheck->fetchColumn() > 0;
                        }
                        $myReviewQuery = $pdo->prepare('SELECT rating,review_text FROM reviews WHERE book_id=? AND member_id=?');
                        $myReviewQuery->execute([$selectedBookId, $reviewMemberId]);
                        $myReview = $myReviewQuery->fetch() ?: null;
                    }
                    $publicReviews = [];
                    $averageRating = null;
                    if ($selectedBook) {
                        $reviewStats = $pdo->prepare('SELECT AVG(rating) average_rating,COUNT(*) review_count FROM reviews WHERE book_id=?');
                        $reviewStats->execute([$selectedBookId]);
                        $reviewSummary = $reviewStats->fetch();
                        $averageRating = $reviewSummary['average_rating'];
                        $reviewsQuery = $pdo->prepare('SELECT r.rating,r.review_text,r.created_at,u.name FROM reviews r JOIN members m ON m.id=r.member_id JOIN users u ON u.id=m.user_id WHERE r.book_id=? ORDER BY r.created_at DESC LIMIT 20');
                        $reviewsQuery->execute([$selectedBookId]);
                        $publicReviews = $reviewsQuery->fetchAll();
                    }
                    ?>
                    <div class="page-heading"><div><p class="eyebrow">READER RECOMMENDATIONS</p><h1>Book reviews</h1><p class="muted">Find reader opinions or share a thoughtful review of a book.</p></div></div>
                    <form class="catalog-search" method="get"><input type="hidden" name="page" value="reviews"><span>☆</span><select name="book" required aria-label="Choose a book to review"><option value="">Choose a book…</option><?php foreach ($pdo->query('SELECT id,title FROM books ORDER BY title LIMIT 500')->fetchAll() as $reviewBookOption): ?><option value="<?= (int)$reviewBookOption['id'] ?>" <?= $selectedBookId === (int)$reviewBookOption['id'] ? 'selected' : '' ?>><?= e($reviewBookOption['title']) ?></option><?php endforeach; ?></select><button class="button primary">View reviews</button></form>
                    <?php if ($selectedBook): ?>
                        <section class="review-layout">
                            <div class="panel review-compose"><div class="panel-heading"><div><p class="eyebrow">YOUR READING NOTES</p><h2><?= $myReview ? 'Update your review' : 'Write a review' ?></h2><p><?= $user['role'] === 'student' ? 'Student reviews are available after you have borrowed the book.' : 'Share your perspective with the school community.' ?></p></div></div>
                                <?php if ($canReviewBook): ?><form method="post" class="review-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_review"><input type="hidden" name="book_id" value="<?= $selectedBookId ?>"><label>Rating<select name="rating" required><?php for ($ratingOption = 5; $ratingOption >= 1; $ratingOption--): ?><option value="<?= $ratingOption ?>" <?= (int)($myReview['rating'] ?? 5) === $ratingOption ? 'selected' : '' ?>><?= $ratingOption ?> out of 5 stars</option><?php endfor; ?></select></label><label>Your review<textarea name="review_text" rows="5" maxlength="2000" placeholder="What did you think of this book?"><?= e($myReview['review_text'] ?? '') ?></textarea></label><div class="review-submit"><small>Up to 2,000 characters</small><button class="button primary" type="submit">Publish review →</button></div></form><?php elseif ($user['role'] === 'student'): ?><div class="empty-inline"><strong>Borrow this book to review it</strong><p>We only accept student reviews from members who have borrowed the title.</p><a href="index.php?page=catalog&search=<?= urlencode($selectedBook['title']) ?>">Find this book →</a></div><?php else: ?><div class="empty-inline"><strong>Active membership required</strong><p>Contact the library to renew your membership before reviewing.</p></div><?php endif; ?>
                            </div>
                            <div class="panel review-feed"><div class="panel-heading"><div><p class="eyebrow">COMMUNITY VOICES</p><h2><?= e($selectedBook['title']) ?></h2><p><?= $averageRating === null ? 'No reviews yet' : number_format((float)$averageRating, 1) . ' out of 5 · ' . count($publicReviews) . ' recent review(s)' ?></p></div><div class="rating-score"><?= $averageRating === null ? '—' : number_format((float)$averageRating, 1) ?><small>★ AVG</small></div></div>
                                <?php foreach ($publicReviews as $publicReview): ?><article class="review-entry"><div class="review-entry-top"><strong><?= e($publicReview['name']) ?></strong><span class="stars"><?= str_repeat('★', (int)$publicReview['rating']) ?><span><?= str_repeat('★', 5 - (int)$publicReview['rating']) ?></span></span></div><small><?= e(date('d M Y', strtotime($publicReview['created_at']))) ?></small><p><?= e($publicReview['review_text'] ?: 'Rated this book with no written comment.') ?></p></article><?php endforeach; ?>
                                <?php if (!$publicReviews): ?><div class="empty-state"><span>☆</span><strong>Be the first to review</strong><p>Your review can help a reader choose their next book.</p></div><?php endif; ?>
                            </div>
                        </section>
                    <?php else: ?>
                        <section class="panel empty-state"><span>☆</span><strong>Choose a title to get started</strong><p>Search the catalog and open its reviews, or select a book above.</p><a class="button primary" href="index.php?page=catalog">Browse catalog</a></section>
                    <?php endif; ?>
                <?php elseif ($page === 'loans' && !$staff): ?>
                    <div class="page-heading"><div><p class="eyebrow">YOUR LIBRARY ACCOUNT</p><h1>My loans</h1><p class="muted">Current checkouts and your borrowing history.</p></div></div>
                    <?php
                    $myLoans = $pdo->prepare('SELECT l.id,l.loan_date,l.due_date,l.return_date,b.title,c.copy_no FROM loans l JOIN book_copies c ON c.id=l.copy_id JOIN books b ON b.id=c.book_id JOIN members m ON m.id=l.member_id WHERE m.user_id=? ORDER BY l.return_date IS NULL DESC,l.loan_date DESC LIMIT 100');
                    $myLoans->execute([$user['id']]);
                    $myLoanRows = $myLoans->fetchAll();
                    ?>
                    <section class="panel"><div class="table-wrap"><table><thead><tr><th>BOOK / COPY</th><th>CHECKED OUT</th><th>DUE DATE</th><th>RETURNED</th><th>STATUS</th></tr></thead><tbody><?php foreach ($myLoanRows as $loan): $days = (int)$pdo->query('SELECT DATEDIFF(' . $pdo->quote($loan['due_date']) . ', CURDATE())')->fetchColumn(); ?><tr><td><strong><?= e($loan['title']) ?></strong><small class="table-sub"><?= e($loan['copy_no']) ?></small></td><td><?= e(date('d M Y', strtotime($loan['loan_date']))) ?></td><td><?= e(date('d M Y', strtotime($loan['due_date']))) ?></td><td><?= $loan['return_date'] ? e(date('d M Y', strtotime($loan['return_date']))) : '—' ?></td><td><?php if ($loan['return_date']): ?><span class="badge green">Returned</span><?php else: ?><span class="badge <?= $days < 0 ? 'red' : ($days <= 3 ? 'amber' : 'green') ?>"><?= $days < 0 ? abs($days) . ' days overdue' : ($days === 0 ? 'Due today' : 'Due in ' . $days . ' days') ?></span><?php endif; ?></td></tr><?php endforeach; ?><?php if (!$myLoanRows): ?><tr><td colspan="5" class="table-empty">No borrowing history yet. Browse the catalog to find a book.</td></tr><?php endif; ?></tbody></table></div></section>
                <?php elseif ($page === 'reservations'): ?>
                    <div class="page-heading"><div><p class="eyebrow">BOOK HOLDS</p><h1>Reservations</h1><p class="muted"><?= $staff ? 'Manage the reservation queue.' : 'Track and manage your book holds.' ?></p></div></div>
                    <?php
                    $reservationSql = "SELECT r.id,r.status,r.reserved_at,b.title,m.member_no,u.name member_name,
                        (SELECT COUNT(*) FROM reservations earlier WHERE earlier.book_id=r.book_id AND earlier.status IN ('waiting','ready')
                            AND (earlier.reserved_at<r.reserved_at OR (earlier.reserved_at=r.reserved_at AND earlier.id<=r.id))) queue_position
                        FROM reservations r JOIN books b ON b.id=r.book_id JOIN members m ON m.id=r.member_id JOIN users u ON u.id=m.user_id WHERE r.status IN ('waiting','ready')";
                    if (!$staff) $reservationSql .= ' AND m.user_id = ' . (int)$user['id'];
                    $reservationSql .= ' ORDER BY r.reserved_at LIMIT 100';
                    $reservations = $pdo->query($reservationSql)->fetchAll();
                    ?>
                    <section class="panel"><div class="table-wrap"><table><thead><tr><th>BOOK</th><?php if ($staff): ?><th>MEMBER</th><?php endif; ?><th>RESERVED</th><th>QUEUE</th><th>STATUS</th><th></th></tr></thead><tbody><?php foreach ($reservations as $r): ?><tr><td><strong><?= e($r['title']) ?></strong></td><?php if ($staff): ?><td><?= e($r['member_name']) ?><small class="table-sub"><?= e($r['member_no']) ?></small></td><?php endif; ?><td><?= e(date('d M Y', strtotime($r['reserved_at']))) ?></td><td>#<?= (int)$r['queue_position'] ?></td><td><span class="badge <?= $r['status'] === 'ready' ? 'green' : 'amber' ?>"><?= e(ucfirst($r['status'])) ?></span></td><td><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel_reservation"><input type="hidden" name="reservation_id" value="<?= (int)$r['id'] ?>"><button class="button small-button" type="submit">Cancel</button></form></td></tr><?php endforeach; ?><?php if (!$reservations): ?><tr><td colspan="6" class="table-empty">No active reservations.</td></tr><?php endif; ?></tbody></table></div></section>
                <?php elseif ($page === 'fines'): ?>
                    <div class="page-heading"><div><p class="eyebrow">ACCOUNT</p><h1>Fines & payments</h1><p class="muted">Overdue fines are charged at 100 per day, capped at 5,000.</p></div></div>
                    <?php
                    $fineSql = 'SELECT f.id,f.amount,f.reason,f.paid,l.due_date,b.title,u.name member_name FROM fines f JOIN loans l ON l.id=f.loan_id JOIN book_copies c ON c.id=l.copy_id JOIN books b ON b.id=c.book_id JOIN members m ON m.id=l.member_id JOIN users u ON u.id=m.user_id';
                    if (!$staff) $fineSql .= ' WHERE m.user_id = ' . (int)$user['id'];
                    $fineSql .= ' ORDER BY f.paid,f.id DESC LIMIT 100';
                    $fines = $pdo->query($fineSql)->fetchAll();
                    ?>
                    <section class="panel"><div class="table-wrap"><table><thead><tr><th>BOOK</th><?php if ($staff): ?><th>MEMBER</th><?php endif; ?><th>REASON</th><th>AMOUNT</th><th>STATUS</th><th></th></tr></thead><tbody><?php foreach ($fines as $fine): ?><tr><td><strong><?= e($fine['title']) ?></strong></td><?php if ($staff): ?><td><?= e($fine['member_name']) ?></td><?php endif; ?><td><?= e($fine['reason']) ?></td><td><?= number_format((float)$fine['amount'], 0) ?></td><td><span class="badge <?= $fine['paid'] ? 'green' : 'red' ?>"><?= $fine['paid'] ? 'Paid' : 'Unpaid' ?></span></td><td><?php if (!$fine['paid']): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="pay_fine"><input type="hidden" name="fine_id" value="<?= (int)$fine['id'] ?>"><button class="button small-button" type="submit"><?= $staff ? 'Record payment' : 'Pay fine' ?></button></form><?php endif; ?></td></tr><?php endforeach; ?><?php if (!$fines): ?><tr><td colspan="6" class="table-empty">No fines found. Keep up the good work!</td></tr><?php endif; ?></tbody></table></div></section>
                <?php elseif ($page === 'audit' && $user['role'] === 'admin'): ?>
                    <div class="page-heading"><div><p class="eyebrow">ADMINISTRATION</p><h1>Audit log</h1><p class="muted">Recent changes and account activity.</p></div></div>
                    <section class="panel"><div class="table-wrap"><table><thead><tr><th>TIME</th><th>USER</th><th>ACTION</th><th>TABLE</th><th>RECORD</th><th>IP ADDRESS</th></tr></thead><tbody><?php foreach ($pdo->query('SELECT a.created_at,a.action,a.table_name,a.record_id,a.ip_address,u.name FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 100')->fetchAll() as $log): ?><tr><td><?= e(date('d M Y H:i', strtotime($log['created_at']))) ?></td><td><?= e($log['name'] ?: 'System') ?></td><td><?= e($log['action']) ?></td><td><?= e($log['table_name']) ?></td><td><?= e($log['record_id'] ?? '—') ?></td><td><?= e($log['ip_address'] ?? '—') ?></td></tr><?php endforeach; ?></tbody></table></div></section>
                <?php else: ?>
                    <div class="panel empty-state"><span>♙</span><strong>This area is for library staff</strong><p>Your account does not have permission to view this page.</p><a class="button primary" href="index.php">Back to dashboard</a></div>
                <?php endif; ?>
            </main>
            <footer class="footer"><span>© <?= date('Y') ?> <?= e(LIBRARY_NAME) ?></span><span>Made for curious minds <b>✦</b></span></footer>
        </div>
    </div>
    <div class="sidebar-scrim" id="sidebarScrim"></div>
<?php endif; ?>
<script src="assets/app.js"></script>
</body>
</html>
