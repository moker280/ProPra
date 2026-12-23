<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/second_factor.php';

set_exception_handler('show_unavailable');

if (current_user()) {
    redirect('/index.php');
}

$user = auth_pending_user();
if ($user === null) {
    abort_login('info', 'Начните вход заново: этап ввода кода доступен только после проверки пароля.');
}
$user = release_expired_lock($user);
if ((int) $user['is_locked'] === 1) {
    abort_login('error', lock_text($user['lock_until']));
}

$otp = $_SESSION['otp'] ?? null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    match (post_str('action')) {
        'back' => abort_login('info', 'Вход отменён. Введите логин и пароль.'),
        'resend' => resend_code((int) $user['id'], $otp),
        'code' => check_code($user, $otp, post_str('code')),
        default => redirect('/verify.php'),
    };
}

if ($otp === null) {
    auth_issue_code();
    $otp = $_SESSION['otp'];
}
$limit = (int) cfg('security.max_attempts', 3);
$attemptsLeft = max(0, $limit - (int) $user['code_fail_count']);

layout_header('Подтверждение входа', 'guest');
?>
<div class="auth-wrap">
    <div class="card auth-card">
        <h1>Подтверждение входа</h1>
        <p class="muted">
            Этап 2 из 2 для учётной записи <b><?= e($user['login']) ?></b>.
            Введите шестизначный код из письма, отправленного на почту сотрудника.
        </p>
        <?php if (cfg('app.demo_mode')) : ?>
            <div class="demo-code">Демо-код: <b><?= e((string) $otp['code']) ?></b></div>
        <?php endif; ?>
        <p>Срок действия кода:
            <span class="countdown" data-countdown
                  data-expires="<?= (int) $otp['expires'] ?>" data-now="<?= time() ?>"></span>
        </p>
        <p class="muted">
            Осталось попыток ввода: <?= $attemptsLeft ?> из <?= $limit ?>.
            После исчерпания попыток учётная запись блокируется на <?= lock_minutes() ?> мин.
        </p>
        <form method="post" action="/verify.php" data-code-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="code">
            <div class="form-row">
                <label for="code">Одноразовый код</label>
                <input class="code-input" type="text" id="code" name="code" required maxlength="6"
                       inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" autofocus>
            </div>
            <p class="captcha-hint hidden" data-expired-hint>Код истёк. Нажмите «Получить новый код».</p>
            <div class="form-actions">
                <button class="btn" type="submit">Войти</button>
            </div>
        </form>
        <div class="form-actions">
            <form method="post" action="/verify.php" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="resend">
                <button class="btn btn-secondary" type="submit">Получить новый код</button>
            </form>
            <form method="post" action="/verify.php" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="back">
                <button class="btn btn-secondary" type="submit">Назад к вводу пароля</button>
            </form>
        </div>
    </div>
</div>
<?php
layout_footer();
