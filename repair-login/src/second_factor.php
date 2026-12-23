<?php

declare(strict_types=1);

/** Прерывает вход: сбрасывает первый шаг, показывает сообщение и возвращает к форме пароля. */
function abort_login(string $type, string $text): never
{
    auth_clear_pending();
    flash_add($type, $text);
    redirect('/login.php');
}

/** Возвращает сотрудника на форму ввода кода с сообщением. */
function retry_code(string $type, string $text): never
{
    flash_add($type, $text);
    redirect('/verify.php');
}

/** Резервирует попытку до сверки кода; false означает, что лимит исчерпан. */
function reserve_attempt(int $userId, int $limit): bool
{
    $st = db()->prepare(
        'UPDATE users SET code_fail_count = code_fail_count + 1 WHERE id = ? AND code_fail_count < ?'
    );
    $st->execute([$userId, $limit]);

    return $st->rowCount() === 1;
}

/** Число использованных попыток по данным базы. */
function used_attempts(int $userId): int
{
    $st = db()->prepare('SELECT code_fail_count FROM users WHERE id = ?');
    $st->execute([$userId]);

    return (int) $st->fetchColumn();
}

/** Обнуляет счётчик после верного кода. */
function reset_attempts(int $userId): void
{
    db()->prepare('UPDATE users SET code_fail_count = 0 WHERE id = ?')->execute([$userId]);
}

/** Сообщает о блокировке и возвращает к форме пароля. */
function abort_locked(): never
{
    abort_login('error', 'Попытки ввода кода исчерпаны. Учётная запись заблокирована на ' . lock_minutes()
        . ' мин. Для досрочной разблокировки обратитесь к администратору.');
}

/** Текст о действующей блокировке; бессрочная показывается без даты. */
function lock_text(?string $until): string
{
    return 'Учётная запись заблокирована' . ($until === null ? '' : ' до ' . fmt_dt($until))
        . '. Для досрочной разблокировки обратитесь к администратору.';
}

/** Срок блокировки в минутах для текстов страниц. */
function lock_minutes(): int
{
    return intdiv((int) cfg('security.lock_seconds', 3600), 60);
}

/** Снимает блокировку, срок которой истёк, вместе со счётчиком; бессрочная блокировка сохраняется. */
function release_expired_lock(array $user): array
{
    $until = $user['lock_until'];
    if ((int) $user['is_locked'] !== 1 || $until === null || strtotime((string) $until) > time()) {
        return $user;
    }
    db()->prepare(
        'UPDATE users SET is_locked = 0, lock_until = NULL, code_fail_count = 0'
        . ' WHERE id = ? AND is_locked = 1 AND lock_until = ?'
    )->execute([$user['id'], $until]);

    return ['is_locked' => 0, 'lock_until' => null, 'code_fail_count' => 0] + $user;
}

/** Код хранится только в виде HMAC с ключом, поэтому сверяется быстро и не читается из сессии. */
function code_hash(string $code): string
{
    return hash_hmac('sha256', $code, (string) cfg('security.otp_key'));
}

/** Выдаёт новый код не чаще одного раза в заданный интервал. */
function resend_code(int $userId, ?array $otp): never
{
    $issued = (int) ($otp['expires'] ?? 0) - (int) cfg('security.otp_ttl', 300);
    $wait = $issued + (int) cfg('security.resend_seconds', 60) - time();
    if ($wait > 0) {
        retry_code('error', 'Новый код можно запросить через ' . $wait . ' с.');
    }
    auth_issue_code();
    log_action('code_resent', 'users', $userId, null, null, $userId);
    retry_code('info', 'Сформирован новый код. Предыдущий код больше недействителен.');
}

/** Сверяет введённый код и завершает вход. */
function check_code(array $user, ?array $otp, string $code): never
{
    if ($otp === null) {
        abort_login('error', 'Сессия входа устарела. Начните вход заново.');
    }
    if (time() > (int) $otp['expires']) {
        retry_code('error', 'Срок действия кода истёк. Получите новый код.');
    }
    if (preg_match('/^\d{6}$/D', $code) !== 1) {
        retry_code('error', 'Введите код из шести цифр.');
    }
    $userId = (int) $user['id'];
    $limit = (int) cfg('security.max_attempts', 3);
    if (!reserve_attempt($userId, $limit)) {
        auth_lock_user($userId);
        abort_locked();
    }
    if (hash_equals((string) $otp['hash'], code_hash($code))) {
        unset($_SESSION['otp']);
        reset_attempts($userId);
        auth_finish_login($user);
        flash_add('success', 'Вы успешно авторизовались.');
        redirect('/index.php');
    }
    $fails = used_attempts($userId);
    if ($fails >= $limit) {
        auth_lock_user($userId);
    }
    log_action('code_failed', 'users', $userId, null, ['fails' => $fails], $userId);
    if ($fails >= $limit) {
        abort_locked();
    }
    retry_code('error', 'Неверный код. Осталось попыток: ' . ($limit - $fails) . '.');
}

/** Понятный ответ при отказе базы данных или журнала. */
function show_unavailable(Throwable $error): void
{
    error_log($error->getMessage());
    http_response_code(503);
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Вход недоступен</title>'
        . '<h1>Вход временно недоступен</h1><p>Повторите попытку через минуту или сообщите технику.</p></html>';
}
