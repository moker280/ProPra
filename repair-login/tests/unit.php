<?php

declare(strict_types=1);

// Модульные тесты страниц: внешние функции заменены регистраторами вызовов. Запуск: php unit.php <каталог стенда>
define('UNIT', 1);
$root = $argv[1];
error_reporting(E_ALL);
date_default_timezone_set('UTC');

final class Redirect extends Exception
{
}

final class SpyPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        spy('db', [preg_match('/^(\w+)/', $query, $m) ? $m[1] : '']);
        return parent::prepare($query, $options);
    }
}

$CALLS = [];
$RET = [];
$OVR = [];
$PDO = null;
$CFG = require $root . '/config.php';

function spy(string $f, array $a, mixed $def = null): mixed
{
    global $CALLS, $RET;
    $CALLS[] = [$f, $a];
    return array_key_exists($f, $RET) ? $RET[$f] : $def;
}
function current_user(): ?array { return spy('current_user', []); }
function redirect(string $to): never { spy('redirect', [$to]); throw new Redirect($to); }
function csrf_check(): void { spy('csrf_check', []); }
function csrf_field(): string { return spy('csrf_field', [], '<input type="hidden" name="csrf" value="t">'); }
function captcha_verify(?array $order): bool { return spy('captcha_verify', [$order], true); }
function captcha_tokens(): array { return spy('captcha_tokens', [], []); }
function captcha_generate(): void { spy('captcha_generate', []); }
function captcha_html(): void { spy('captcha_html', []); }
function flash_add(string $type, string $text): void { spy('flash_add', [$type, $text]); }
function auth_attempt(string $l, string $p): array { return spy('auth_attempt', [$l, $p], ['error' => null, 'user' => ['id' => 7]]); }
function auth_begin_second_factor(int $id): void { spy('auth_begin_second_factor', [$id]); }
function auth_clear_pending(): void { spy('auth_clear_pending', []); unset($_SESSION['otp']); }
function auth_pending_user(): ?array { return spy('auth_pending_user', []); }
function auth_issue_code(): void { spy('auth_issue_code', []); $_SESSION['otp'] = otp('654321', 300); }
function auth_finish_login(array $user): void { spy('auth_finish_login', [$user]); }
function auth_lock_user(int $id): void { spy('auth_lock_user', [$id]); }
function demo_accounts(): array { return spy('demo_accounts', [], []); }
function layout_header(string $t, string $s): void { spy('layout_header', [$t, $s]); }
function layout_footer(): void { spy('layout_footer', []); }
function log_action(string $a, string $en, int $id, ?array $b, ?array $c, int $u): void { spy('log_action', [$a, $en, $id, $b, $c, $u]); }
function post_str(string $k): string { return is_string($_POST[$k] ?? null) ? $_POST[$k] : ''; }
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function fmt_dt(?string $s): string { return (string) $s; }
function cfg(string $path, mixed $default = null): mixed
{
    global $CFG, $OVR;
    if (array_key_exists($path, $OVR)) {
        return $OVR[$path];
    }
    $v = $CFG;
    foreach (explode('.', $path) as $k) {
        if (!isset($v[$k])) {
            return $default;
        }
        $v = $v[$k];
    }
    return $v;
}
function db(): PDO
{
    global $PDO;
    if ($PDO === null) {
        $PDO = new SpyPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $PDO->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, code_fail_count INTEGER, is_locked INTEGER, lock_until TEXT)');
    }
    return $PDO;
}

if (is_file($root . '/src/second_factor.php')) {
    require_once $root . '/src/second_factor.php';
}

function otp(string $code, int $ttl): array
{
    $hash = function_exists('code_hash') ? code_hash($code) : password_hash($code, PASSWORD_BCRYPT, ['cost' => 4]);
    return ['code' => $code, 'expires' => time() + $ttl, 'hash' => $hash];
}
function user(array $o = []): array
{
    return $o + ['id' => 7, 'login' => 'teacher', 'is_locked' => 0, 'lock_until' => null, 'code_fail_count' => 0];
}

/** Выполняет страницу в заданном окружении; возвращает переход, разметку, предупреждения, вызовы, счётчик. */
function page(string $file, string $method, array $post = [], array $ret = [], array $session = [], array $ovr = []): array
{
    global $root, $CALLS, $RET, $OVR;
    [$CALLS, $RET, $OVR] = [[], $ret, $ovr];
    $_SERVER['REQUEST_METHOD'] = $method;
    [$_POST, $_SESSION] = [$post, $session];
    $u = $ret['auth_pending_user'] ?? null;
    db()->exec('DELETE FROM users');
    if ($u !== null) {
        db()->prepare('INSERT INTO users VALUES(?,?,?,?)')->execute([$u['id'], $u['code_fail_count'], $u['is_locked'], $u['lock_until']]);
    }
    $CALLS = [];
    $warn = [];
    $to = null;
    set_error_handler(static function (int $n, string $m) use (&$warn): bool { $warn[] = $m; return true; });
    ob_start();
    try {
        (static function (string $f): void { require $f; })("$root/public/$file");
    } catch (Redirect $r) {
        $to = $r->getMessage();
    }
    $html = (string) ob_get_clean();
    restore_error_handler();
    $names = array_column($CALLS, 0);
    $flash = '';
    foreach ($CALLS as [$f, $a]) {
        $flash .= $f === 'flash_add' ? $a[1] : '';
    }
    $cnt = $u === null ? null : (int) db()->query('SELECT code_fail_count FROM users')->fetchColumn();
    return compact('to', 'html', 'warn', 'names', 'flash', 'cnt') + ['calls' => $CALLS];
}

/** Порядок вызовов страницы одной строкой. */
function trace(array $r): string
{
    $out = [];
    foreach ($r['calls'] as [$f, $a]) {
        $out[] = match ($f) {
            'db' => $a[0] . ' users',
            'redirect' => 'redirect(' . $a[0] . ')',
            default => $f,
        };
    }
    return implode(' → ', $out);
}

$n = $bad = 0;
function test(string $what, bool $ok, string $fact): void
{
    global $n, $bad;
    $n++;
    $bad += $ok ? 0 : 1;
    printf("%2d %s %s | %s\n", $n, $ok ? 'ПРОЙДЕН  ' : 'ЗАМЕЧАНИЕ', $what, $fact);
}
$has = static fn (array $r, string $f): int => count(array_keys($r['names'], $f, true));
$post = static fn (string $code): array => ['action' => 'code', 'code' => $code];

// Конфигурация
$c = $CFG;
$s = $c['security'];
$ok = array_diff(['db', 'app', 'security', 'pdf'], array_keys($c)) === [] && [$s['otp_ttl'], $s['max_attempts'], $s['lock_seconds']] === [300, 3, 3600];
test('config.php: четыре раздела; 300 с, 3 попытки, 3600 с', $ok, implode(',', array_keys($c)));
$off = (new DateTimeZone($c['app']['timezone']))->getOffset(new DateTimeImmutable('2026-12-20 12:00 UTC')) / 3600;
test('config.php: часовой пояс UTC+7', $off === 7, "UTC+$off");
$weak = trim($s['data_key'], '0') === '' || str_starts_with($s['api_token'], 'REPLACE');
test('config.php: ключ и токен не заглушки', !$weak, $weak ? 'заглушки приняты' : 'заданы');

// Первый шаг
$r = page('login.php', 'GET');
$r2 = page('login.php', 'GET', [], ['current_user' => ['id' => 7, 'login' => 'teacher']]);
$ok = $r['to'] === null && $has($r, 'csrf_field') === 1 && $has($r, 'captcha_generate') === 1 && str_contains($r['html'], 'name="password"') && $r2['to'] === '/index.php';
test('login.php: форма гостю, переход вошедшему', $ok, 'вошедший -> ' . $r2['to']);
$r = page('login.php', 'POST', ['login' => 'teacher', 'password' => 'x', 'captcha' => ['b', 'a']], ['captcha_verify' => false]);
test('login.php: неверная капча, пароль не проверяется', $r['to'] === '/login.php' && $has($r, 'auth_attempt') === 0 && $r['flash'] !== '', $r['flash']);
$r = page('login.php', 'POST', ['login' => 'teacher', 'password' => ['x'], 'captcha' => ['a']]);
$pw = null;
foreach ($r['calls'] as [$f, $a]) {
    $pw = $f === 'auth_attempt' ? $a[1] : $pw;
}
test('login.php: пароль передан массивом', $r['warn'] === [] && $pw !== 'Array', ($r['warn'][0] ?? 'без предупреждений') . '; пароль=' . var_export($pw, true));
$acc = [['role' => 'teacher', 'label' => 'Учитель', 'login' => 'teacher', 'password' => 'Teacher-2026', 'locked' => false, 'lock_until' => '']];
$r = page('login.php', 'GET', [], ['demo_accounts' => $acc], [], ['app.demo_mode' => false]);
test('login.php: демо-режим выключен, данные не выводятся', !str_contains($r['html'], 'Teacher-2026'), 'паролей в разметке: ' . substr_count($r['html'], 'Teacher-2026'));

// Второй шаг
$r = page('verify.php', 'GET');
test('verify.php: переход без первого шага', $r['to'] === '/login.php' && $has($r, 'auth_issue_code') === 0, $r['flash']);
$ok = true;
foreach ([['12345', 300], ['абвгде', 300], ['', 300], ['123456', -1]] as [$code, $ttl]) {
    $r = page('verify.php', 'POST', $post($code), ['auth_pending_user' => user()], ['otp' => otp('123456', $ttl)]);
    $ok = $ok && $r['to'] === '/verify.php' && $r['cnt'] === 0 && $has($r, 'auth_finish_login') === 0;
}
test('verify.php: неверный формат, просроченный код', $ok, $r['flash']);
$r = page('verify.php', 'GET', [], ['auth_pending_user' => user(['login' => '<script>alert(1)</script>'])]);
test('verify.php: логин с тегом script экранирован', !str_contains($r['html'], '<script>') && str_contains($r['html'], '&lt;script&gt;'), 'тегов script: ' . substr_count($r['html'], '<script>'));
$old = user(['is_locked' => 1, 'lock_until' => '2026-12-01 10:00:00', 'code_fail_count' => 3]);
$r = page('verify.php', 'POST', $post('123456'), ['auth_pending_user' => $old], ['otp' => otp('123456', 300)]);
$r2 = page('verify.php', 'POST', $post('000000'), ['auth_pending_user' => $old], ['otp' => otp('123456', 300)]);
test('verify.php: срок блокировки истёк, вход продолжается', $has($r, 'auth_finish_login') === 1 && $r2['cnt'] === 1, $r['flash'] . ' / ' . $r2['flash']);
$r = page('verify.php', 'POST', $post('123456'), ['auth_pending_user' => user(['code_fail_count' => 3])], ['otp' => otp('123456', 300)]);
test('verify.php: счётчик равен лимиту, верный код отклонён', $has($r, 'auth_finish_login') === 0, $r['flash']);
$r = page('verify.php', 'POST', $post('000000'), ['auth_pending_user' => user(['code_fail_count' => 4])], ['otp' => otp('123456', 300)], ['security.max_attempts' => 5, 'security.lock_seconds' => 600]);
test('verify.php: 5 попыток и 600 с, текст по настройкам', !str_contains($r['flash'], 'Три') && !str_contains($r['flash'], '60 мин'), $r['flash']);
$r = page('verify.php', 'POST', $post("123456\n"), ['auth_pending_user' => user()], ['otp' => otp('123456', 300)]);
test('verify.php: код с переводом строки', $r['cnt'] === 0 && $has($r, 'auth_finish_login') === 0, "счётчик {$r['cnt']}; {$r['flash']}");

if (($argv[2] ?? '') === 'trace') {
    $login = ['login' => 'teacher', 'password' => 'x', 'captcha' => ['a']];
    $o = static fn (): array => ['otp' => otp('123456', 300)];
    $u = static fn (int $k): array => ['auth_pending_user' => user(['code_fail_count' => $k])];
    echo "первый шаг, успех: ", trace(page('login.php', 'POST', $login)), "\n";
    echo "форма входа при начатом входе: ", trace(page('login.php', 'GET', [], $u(0))), "\n";
    echo "второй шаг, верный код: ", trace(page('verify.php', 'POST', $post('123456'), $u(0), $o())), "\n";
    echo "второй шаг, третий неверный код: ", trace(page('verify.php', 'POST', $post('000000'), $u(2), $o())), "\n";
    echo "второй шаг, лимит исчерпан, верный код: ", trace(page('verify.php', 'POST', $post('123456'), $u(3), $o())), "\n";
    echo "запрос нового кода: ", trace(page('verify.php', 'POST', ['action' => 'resend'], $u(0), $o())), "\n";
}
printf("Итого модульных: %d, пройдено %d, замечаний %d\n", $n, $n - $bad, $bad);
