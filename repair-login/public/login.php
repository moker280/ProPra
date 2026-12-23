<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/second_factor.php';

set_exception_handler('show_unavailable');

if (current_user()) {
    redirect('/index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $_SESSION['last_login'] = mb_substr(post_str('login'), 0, 64);
    $place = $_POST['captcha'] ?? null;
    if (!captcha_verify(is_array($place) ? $place : null)) {
        flash_add('error', 'Изображение собрано неверно или устарело. Задание обновлено — попробуйте ещё раз.');
        redirect('/login.php');
    }
    $result = auth_attempt(post_str('login'), post_str('password'));
    if ($result['error'] !== null) {
        flash_add('error', $result['error']);
        redirect('/login.php');
    }
    auth_begin_second_factor((int) $result['user']['id']);
    redirect('/verify.php');
}

if (auth_pending_user() !== null) {
    redirect('/verify.php');
}
if (captcha_tokens() === []) {
    captcha_generate();
}

layout_header('Вход', 'guest');
?>
<div class="auth-wrap">
    <div class="card auth-card">
        <h1>Вход в систему ремонта ПК</h1>
        <p class="muted">Этап 1 из 2: логин, пароль и сборка изображения. Далее откроется страница ввода кода.</p>
        <form method="post" action="/login.php">
            <?= csrf_field() ?>
            <div class="form-row">
                <label for="login">Логин</label>
                <input type="text" id="login" name="login" required maxlength="64" autocomplete="username"
                       value="<?= e((string) ($_SESSION['last_login'] ?? '')) ?>" autofocus>
            </div>
            <div class="form-row">
                <label for="password">Пароль</label>
                <input type="password" id="password" name="password" required autocomplete="current-password">
            </div>
            <?php captcha_html() ?>
            <div class="form-actions">
                <button class="btn" type="submit">Продолжить</button>
                <a class="btn-link" href="/register.php">Регистрация</a>
            </div>
        </form>
    </div>
</div>
<?php
if (cfg('app.demo_mode')) {
    require dirname(__DIR__) . '/views/demo_panel.php';
}
layout_footer();
