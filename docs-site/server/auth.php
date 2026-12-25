<?php
/**
 * Session guard for the site guide.
 *
 * The built site lives in _private/, which the web server refuses to serve. Everything
 * reaches the browser through gate.php, so an unauthenticated request can never touch a
 * file - not a page, not a stylesheet, not the search index.
 */

const DOCS_SESSION           = 'cas_docs_auth';
const DOCS_COOKIE_NAME       = 'cas_docs';
const DOCS_CSRF_SESSION      = 'cas_docs_csrf';
const DOCS_SESSION_LIFETIME  = 14400; // 4 hours idle timeout
const DOCS_RL_IP_LIMIT       = 10;
const DOCS_RL_IP_WINDOW      = 900;   // 15 minutes
const DOCS_RL_USER_LIMIT     = 5;
const DOCS_RL_USER_WINDOW    = 900;   // 15 minutes

function docs_users(): array {
    $file = __DIR__ . '/users.php';
    return is_readable($file) ? require $file : [];
}

function docs_send_security_headers(): void {
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store, max-age=0, must-revalidate');
    header('Pragma: no-cache');
}

function docs_private_state_dir(string $subdir): ?string {
    $candidates = [];
    $env_dir = getenv('CAS_DOCS_STATE_DIR');
    if (is_string($env_dir) && $env_dir !== '') {
        $candidates[] = rtrim($env_dir, '/\\');
    }
    // Outside public_html on Hostinger (~/domains/crystalau.com/cas-docs-state).
    $candidates[] = dirname(__DIR__, 2) . '/cas-docs-state';
    $candidates[] = rtrim(sys_get_temp_dir(), '/\\') . '/cas-docs-state-' . substr(hash('sha256', __DIR__), 0, 16);

    foreach ($candidates as $base) {
        if ($base === '' || is_link($base)) {
            continue;
        }
        if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
            continue;
        }
        $target = $base . '/' . $subdir;
        if (is_link($target)) {
            continue;
        }
        if (!is_dir($target) && !@mkdir($target, 0700, true) && !is_dir($target)) {
            continue;
        }
        if (is_dir($target) && is_writable($target)) {
            return $target;
        }
    }
    return null;
}

function docs_hmac_key(): string {
    $file = __DIR__ . '/users.php';
    if (is_readable($file)) {
        $hash = @hash_file('sha256', $file);
        if (is_string($hash) && $hash !== '') {
            return $hash;
        }
    }
    return hash('sha256', __DIR__ . '|cas-docs');
}

function docs_client_ip(): string {
    $raw = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($raw)) {
        return '';
    }
    $ip = trim($raw);
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
}

function docs_sanitize_next($raw): string {
    if (!is_string($raw) || !preg_match('#^/(?!/)[A-Za-z0-9._/-]*$#', $raw)) {
        return '/';
    }
    if (preg_match('#^/+(?:logout|login)(?:\.php)?(?:/|$)#i', $raw)) {
        return '/';
    }
    return $raw;
}

function docs_clear_cookie(): void {
    if (headers_sent()) {
        return;
    }
    $p = session_get_cookie_params();
    setcookie(DOCS_COOKIE_NAME, '', [
        'expires'  => time() - 42000,
        'path'     => $p['path'] ?: '/',
        'domain'   => $p['domain'] ?? '',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function docs_boot(bool $start_if_anonymous = true): void {
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }
    if (!$start_if_anonymous && empty($_COOKIE[DOCS_COOKIE_NAME])) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) DOCS_SESSION_LIFETIME);

    $save_dir = docs_private_state_dir('sessions');
    if ($save_dir !== null) {
        session_save_path($save_dir);
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name(DOCS_COOKIE_NAME);
    session_start();

    if (docs_is_signed_in() && ($_SESSION['cas_guide_audience_version'] ?? null) !== 1) {
        if (!headers_sent()) {
            header('Clear-Site-Data: "cache"');
        }
        $_SESSION['cas_guide_audience_version'] = 1;
    }
}

function docs_csrf_token(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        docs_boot(true);
    }
    $token = $_SESSION[DOCS_CSRF_SESSION] ?? '';
    if (!is_string($token) || strlen($token) < 32) {
        $token = bin2hex(random_bytes(32));
        $_SESSION[DOCS_CSRF_SESSION] = $token;
    }
    return $token;
}

function docs_verify_csrf($submitted): bool {
    if (session_status() !== PHP_SESSION_ACTIVE || !is_string($submitted) || $submitted === '') {
        return false;
    }
    $expected = $_SESSION[DOCS_CSRF_SESSION] ?? '';
    return is_string($expected) && $expected !== '' && hash_equals($expected, $submitted);
}

function docs_reader(): ?string {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    $user = $_SESSION[DOCS_SESSION] ?? null;
    return is_string($user) && isset(docs_users()[$user]) ? $user : null;
}

function docs_is_signed_in(): bool {
    return docs_reader() !== null;
}

function docs_is_admin(): bool {
    return docs_reader() === 'herman';
}

function docs_log_auth_event(string $event, string $detail = ''): void {
    $dir = docs_private_state_dir('logs');
    if ($dir === null) {
        return;
    }
    $file = $dir . '/auth.log';
    $safe_event  = preg_replace('/[^A-Za-z0-9_.-]/', '_', $event);
    $safe_detail = preg_replace('/[\r\n]+/', ' ', trim($detail));
    $line = gmdate('Y-m-d\TH:i:s\Z') . ' ' . $safe_event . ($safe_detail !== '' ? ' ' . $safe_detail : '') . "\n";
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    @chmod($file, 0600);
}

function docs_rl_path(string $bucket, string $subject): ?string {
    $subject = strtolower(trim($subject));
    if ($subject === '') {
        return null;
    }
    $dir = docs_private_state_dir('ratelimit');
    if ($dir === null) {
        return null;
    }
    $hash = hash_hmac('sha256', $bucket . '|' . $subject, docs_hmac_key());
    return $dir . '/' . $hash . '.json';
}

function docs_rl_prune($raw, int $window, int $now): array {
    if (!is_array($raw)) {
        return [];
    }
    $cutoff = $now - $window;
    $upper  = $now + 60;
    $out    = [];
    foreach ($raw as $ts) {
        if (is_int($ts) && $ts >= $cutoff && $ts <= $upper) {
            $out[] = $ts;
        }
    }
    return $out;
}

function docs_rl_is_limited(string $bucket, string $subject, int $limit, int $window, ?int $now = null): bool {
    $path = docs_rl_path($bucket, $subject);
    if ($path === null || !is_file($path)) {
        return false;
    }
    $now = $now ?? time();
    $fh  = @fopen($path, 'rb');
    if ($fh === false) {
        return false;
    }
    $events = [];
    if (@flock($fh, LOCK_SH)) {
        $raw = stream_get_contents($fh);
        @flock($fh, LOCK_UN);
        if (is_string($raw) && $raw !== '') {
            $events = docs_rl_prune(json_decode($raw, true), $window, $now);
        }
    }
    fclose($fh);
    return count($events) >= $limit;
}

function docs_rl_record(string $bucket, string $subject, int $window, ?int $now = null): int {
    $path = docs_rl_path($bucket, $subject);
    if ($path === null) {
        return 0;
    }
    $now = $now ?? time();
    $fh  = @fopen($path, 'c+b');
    if ($fh === false) {
        return 0;
    }
    $count = 0;
    if (@flock($fh, LOCK_EX)) {
        $raw    = stream_get_contents($fh);
        $events = docs_rl_prune(is_string($raw) && $raw !== '' ? json_decode($raw, true) : [], $window, $now);
        $events[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($events));
        fflush($fh);
        @flock($fh, LOCK_UN);
        $count = count($events);
    }
    fclose($fh);
    @chmod($path, 0600);
    return $count;
}

function docs_rl_clear(string $bucket, string $subject): void {
    $path = docs_rl_path($bucket, $subject);
    if ($path !== null && is_file($path)) {
        @unlink($path);
    }
}

function docs_login_rate_limited(string $user, ?int $now = null): ?string {
    $ip = docs_client_ip();
    if ($ip !== '' && docs_rl_is_limited('ip', $ip, DOCS_RL_IP_LIMIT, DOCS_RL_IP_WINDOW, $now)) {
        return 'ip';
    }
    $normalized = strtolower(trim($user));
    if ($normalized !== '' && docs_rl_is_limited('user', $normalized, DOCS_RL_USER_LIMIT, DOCS_RL_USER_WINDOW, $now)) {
        return 'account';
    }
    return null;
}

function docs_record_login_failure(string $user, ?int $now = null): void {
    $ip = docs_client_ip();
    if ($ip !== '') {
        docs_rl_record('ip', $ip, DOCS_RL_IP_WINDOW, $now);
    }
    $normalized = strtolower(trim($user));
    if ($normalized !== '') {
        docs_rl_record('user', $normalized, DOCS_RL_USER_WINDOW, $now);
    }
}

function docs_sign_in(string $user, string $password): bool {
    $normalized = strtolower(trim($user));
    $users      = docs_users();
    $hash       = $users[$normalized] ?? null;

    /* Verify against a dummy hash when the username is unknown, so a wrong username and a
       wrong password take the same time to reject. */
    if ($hash === null) {
        password_verify($password, '$2y$12$usqRUCJlSJ8ChTMV2wBd1uEHZ7ynW1sk3iX0ByQrPCcqLZTFrHnBC');
        return false;
    }

    if (!password_verify($password, $hash)) {
        return false;
    }

    session_regenerate_id(true);
    $_SESSION[DOCS_SESSION]                 = $normalized;
    $_SESSION[DOCS_CSRF_SESSION]            = bin2hex(random_bytes(32));
    $_SESSION['cas_guide_audience_version'] = 1;
    docs_rl_clear('user', $normalized);
    if (!headers_sent()) {
        header('Clear-Site-Data: "cache"');
    }
    return true;
}

function docs_sign_out(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            docs_clear_cookie();
        }

        session_destroy();
        return;
    }

    if (!empty($_COOKIE[DOCS_COOKIE_NAME])) {
        docs_clear_cookie();
    }
}
