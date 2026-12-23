<?php

declare(strict_types=1);

// Реализация 25 внешних функций ядра по контракту вызова — для интеграционных тестов.

$GLOBALS['stand'] = (string) getenv('STAND');
ini_set('session.save_path', $GLOBALS['stand'] . '/sess');
session_start();
date_default_timezone_set((string) cfg('app.timezone', 'UTC'));

function flag(string $name): bool
{
    return is_file($GLOBALS['stand'] . '/' . $name);
}

function cfg(string $path, mixed $default = null): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require dirname(__DIR__) . '/config.php';
        if (flag('override.json')) {
            $cfg = array_replace_recursive($cfg, json_decode((string) file_get_contents($GLOBALS['stand'] . '/override.json'), true));
        }
    }
    $v = $cfg;
    foreach (explode('.', $path) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) {
            return $default;
        }
        $v = $v[$k];
    }
    return $v;
}

function db(): PDO
{
    static $pdo = null;
    if (flag('db_down')) {
        throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
    }
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . $GLOBALS['stand'] . '/stand.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 10000');
    }
    return $pdo;
}

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function fmt_dt(?string $s): string { return $s === null ? '' : date('d.m.Y H:i', (int) strtotime($s)); }
function post_str(string $k): string { return is_string($_POST[$k] ?? null) ? $_POST[$k] : ''; }
function redirect(string $to): never { header('Location: ' . $to, true, 302); exit; }
function flash_add(string $type, string $text): void { $_SESSION['flash'][] = [$type, $text]; }
function current_user(): ?array { return $_SESSION['auth'] ?? null; }

function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf_token() . '">'; }
function csrf_check(): void
{
    if (!hash_equals(csrf_token(), post_str('csrf'))) {
        http_response_code(403);
        exit('CSRF');
    }
}

function captcha_tokens(): array { return $_SESSION['captcha'] ?? []; }
function captcha_generate(): void
{
    $_SESSION['captcha'] = [];
    foreach ([1, 2, 3, 4] as $n) {
        $_SESSION['captcha'][bin2hex(random_bytes(8))] = $n;
    }
}
function captcha_html(): void
{
    $t = array_keys(captcha_tokens());
    shuffle($t);
    foreach ($t as $x) {
        echo '<input type="hidden" name="captcha[]" value="' . $x . '" data-piece="' . $_SESSION['captcha'][$x] . '">';
    }
}
function captcha_verify(?array $order): bool
{
    $map = captcha_tokens();
    $got = array_map(static fn ($t) => $map[$t] ?? 0, $order ?? []);
    captcha_generate();
    return $got === cfg('app.captcha_order');
}

function log_action(string $a, string $entity, int $id, ?array $before, ?array $after, int $uid): void
{
    if (flag('log_down')) {
        throw new PDOException('SQLSTATE[HY000]: General error: журнал недоступен');
    }
    db()->prepare('INSERT INTO action_log(created_at,action,entity,entity_id,before_json,after_json,user_id) VALUES(?,?,?,?,?,?,?)')
        ->execute([date('Y-m-d H:i:s'), $a, $entity, $id, $before === null ? null : json_encode($before), $after === null ? null : json_encode($after), $uid]);
}

function auth_attempt(string $login, string $password): array
{
    $st = db()->prepare('SELECT * FROM users WHERE login = ?');
    $st->execute([$login]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u || !password_verify($password, $u['password_hash'])) {
        return ['error' => 'Неверный логин или пароль.'];
    }
    if ((int) $u['is_locked'] === 1 && strtotime((string) $u['lock_until']) > time()) {
        return ['error' => 'Учётная запись заблокирована до ' . fmt_dt($u['lock_until']) . '.'];
    }
    return ['error' => null, 'user' => $u];
}
function auth_begin_second_factor(int $id): void { unset($_SESSION['otp']); $_SESSION['pending'] = $id; }
function auth_clear_pending(): void { unset($_SESSION['otp'], $_SESSION['pending']); }
function auth_pending_user(): ?array
{
    if (!isset($_SESSION['pending'])) {
        return null;
    }
    $st = db()->prepare('SELECT id, login, role, is_locked, lock_until, code_fail_count FROM users WHERE id = ?');
    $st->execute([$_SESSION['pending']]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function auth_issue_code(): void
{
    $code = sprintf('%06d', random_int(0, 999999));
    $hash = function_exists('code_hash') ? code_hash($code) : password_hash($code, PASSWORD_DEFAULT);
    $_SESSION['otp'] = ['hash' => $hash, 'expires' => time() + (int) cfg('security.otp_ttl', 300)];
    if (cfg('app.demo_mode') || !function_exists('code_hash')) {
        $_SESSION['otp']['code'] = $code;
    }
    file_put_contents($GLOBALS['stand'] . '/mail/' . session_id(), $code);
}
function auth_finish_login(array $user): void
{
    session_regenerate_id(true);
    db()->prepare('UPDATE users SET code_fail_count = 0, is_locked = 0, lock_until = NULL WHERE id = ?')->execute([$user['id']]);
    unset($_SESSION['pending']);
    $_SESSION['auth'] = ['id' => (int) $user['id'], 'login' => $user['login']];
    log_action('login', 'users', (int) $user['id'], null, null, (int) $user['id']);
}
function auth_lock_user(int $id): void
{
    db()->prepare('UPDATE users SET is_locked = 1, lock_until = ? WHERE id = ?')
        ->execute([date('Y-m-d H:i:s', time() + (int) cfg('security.lock_seconds', 3600)), $id]);
}
function demo_accounts(): array
{
    $known = ['teacher' => 'Teacher-2026', 'tech' => 'Tech-2026', 'admin' => 'Admin-2026'];
    $label = ['teacher' => 'Учитель', 'tech' => 'Техник', 'admin' => 'Администратор'];
    $out = [];
    foreach (db()->query("SELECT * FROM users WHERE login IN ('teacher','tech','admin') ORDER BY id") as $r) {
        $out[] = ['role' => $r['role'], 'label' => $label[$r['login']], 'login' => $r['login'], 'password' => $known[$r['login']],
            'locked' => (int) $r['is_locked'] === 1, 'lock_until' => fmt_dt($r['lock_until'])];
    }
    return $out;
}

function layout_header(string $title, string $section): void
{
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>' . e($title) . '</title></head><body class="' . e($section) . '">';
    foreach ($_SESSION['flash'] ?? [] as [$type, $text]) {
        echo '<div class="flash flash-' . e($type) . '">' . e($text) . '</div>';
    }
    unset($_SESSION['flash']);
}
function layout_footer(): void { echo '</body></html>'; }
