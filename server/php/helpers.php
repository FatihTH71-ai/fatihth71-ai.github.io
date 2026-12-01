<?php

declare(strict_types=1);

class ApiException extends RuntimeException {
    public function __construct(
        public int $status,
        public string $apiCode,
        string $message
    ) {
        parent::__construct($message);
    }
}

function uuid_v4(): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return sprintf('%s-%s-%s-%s-%s',
        substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4),
        substr($hex, 16, 4), substr($hex, 20));
}

function random_token(): string {
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function hash_token(string $token): string {
    return hash('sha256', $token);
}

function json_response(mixed $payload = null, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    if ($payload !== null) echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(int $status, string $code, string $message): never {
    throw new ApiException($status, $code, $message);
}

function json_body(): array {
    $body = json_decode(file_get_contents('php://input') ?: '[]', true);
    return is_array($body) ? $body : [];
}

function trim_text(mixed $value): string {
    return is_string($value) ? trim(preg_replace('/\s+/', ' ', $value) ?? '') : '';
}

function require_fields(array $input, array $required): void {
    foreach ($required as $field) {
        if (!array_key_exists($field, $input) || $input[$field] === null || $input[$field] === '') {
            api_error(400, 'VALIDATION_ERROR', "Missing or invalid field: {$field}");
        }
    }
}

function set_session_cookie(string $token, bool $clear = false): void {
    $config = require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
    $secure = $config['NODE_ENV'] === 'production';
    $value = $clear ? '' : $token;
    $maxAge = $clear ? 0 : 30 * 24 * 60 * 60;
    setcookie('internspace_session', $value, [
        'expires' => time() + $maxAge,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function get_session_user(): array {
    $token = $_COOKIE['internspace_session'] ?? null;
    if (!$token) api_error(401, 'AUTHENTICATION_REQUIRED', 'Please sign in to continue.');
    $pdo = db();
    $stmt = $pdo->prepare(
        "SELECT s.id AS session_id, u.id, u.name, u.email, u.role, u.is_premium, u.premium_until,
                cp.company_name, sp.university, sp.major, sp.phone, sp.portfolio_url
         FROM sessions s
         JOIN users u ON u.id = s.user_id
         LEFT JOIN company_profiles cp ON cp.user_id = u.id
         LEFT JOIN student_profiles sp ON sp.user_id = u.id
         WHERE s.token_hash = ? AND s.expires_at > NOW() AND u.status = 'active'
           AND u.email_verified_at IS NOT NULL LIMIT 1"
    );
    $stmt->execute([hash_token($token)]);
    $session = $stmt->fetch();
    if (!$session) {
        set_session_cookie('', true);
        api_error(401, 'SESSION_EXPIRED', 'Your session has expired. Please sign in again.');
    }
    $pdo->prepare('UPDATE sessions SET last_seen_at = NOW() WHERE id = ?')
        ->execute([$session['session_id']]);
    $premiumUntil = $session['premium_until'] ? new DateTimeImmutable($session['premium_until']) : null;
    $isPremium = (bool) $session['is_premium'] && $premiumUntil && $premiumUntil > new DateTimeImmutable();
    $user = [
        'id' => (string) $session['id'],
        'name' => (string) $session['name'],
        'email' => (string) $session['email'],
        'role' => (string) $session['role'],
        'isPremium' => $isPremium,
        'premiumUntil' => $premiumUntil?->format(DATE_ATOM),
    ];
    if ($session['role'] === 'company') $user['representativeName'] = (string) $session['name'];
    if ($session['company_name']) $user['companyName'] = (string) $session['company_name'];
    if ($session['university']) $user['university'] = (string) $session['university'];
    if ($session['major']) $user['major'] = (string) $session['major'];
    if ($session['phone']) $user['phone'] = (string) $session['phone'];
    if ($session['portfolio_url']) $user['portfolioUrl'] = (string) $session['portfolio_url'];
    return $user;
}

function require_role(array $user, array $roles): void {
    if (!in_array($user['role'], $roles, true)) {
        api_error(403, 'FORBIDDEN', 'You do not have permission to perform this action.');
    }
}

function create_session(string $userId): string {
    $token = random_token();
    $pdo = db();
    $pdo->prepare(
        "INSERT INTO sessions (id, user_id, token_hash, expires_at)
         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))"
    )->execute([uuid_v4(), $userId, hash_token($token)]);
    set_session_cookie($token);
    return $token;
}

function send_action_email(string $email, string $subject, string $url): void {
    $config = require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
    if ($config['SMTP_HOST'] && $config['SMTP_USER'] && $config['SMTP_PASSWORD'] && $config['SMTP_FROM']) {
        // Uses PHP's mail transport configured for the host. Configure sendmail/SMTP externally.
        $headers = [
            'From: ' . $config['SMTP_FROM'],
            'Content-Type: text/plain; charset=UTF-8',
        ];
        @mail($email, $subject, "Use this link to continue: {$url}", implode("\r\n", $headers));
        return;
    }
    if ($config['NODE_ENV'] === 'production') {
        api_error(503, 'EMAIL_UNAVAILABLE', 'Email delivery is not configured.');
    }
    error_log("[development email] {$subject} for {$email}: {$url}");
}
