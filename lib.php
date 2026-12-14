<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        header('Location: index.php?page=login');
        exit;
    }
    return $user;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    if (!hash_equals(csrf_token(), (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Your session expired. Please go back and try again.');
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function audit(string $action, string $table, ?int $recordId = null, ?array $old = null, ?array $new = null): void
{
    $user = current_user();
    db()->prepare('INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address)
        VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$user['id'] ?? null, $action, $table, $recordId, $old ? json_encode($old) : null,
            $new ? json_encode($new) : null, $_SERVER['REMOTE_ADDR'] ?? null]);
}

function is_staff(array $user): bool
{
    return in_array($user['role'], ['admin', 'librarian'], true);
}

function redirect_page(string $page = 'dashboard'): void
{
    header('Location: index.php?page=' . rawurlencode($page));
    exit;
}
