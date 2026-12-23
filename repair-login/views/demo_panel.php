<?php

declare(strict_types=1);

$demoAccounts = demo_accounts();
?>
<?php if ($demoAccounts !== []) : ?>
    <div class="demo-panel">
        <div class="demo-panel-head">
            <span class="demo-panel-title">Тестовые данные</span>
            <span class="demo-panel-note">учебный стенд · значения из базы данных</span>
        </div>
        <ul class="demo-list">
            <?php foreach ($demoAccounts as $account) : ?>
                <li class="demo-item">
                    <span class="demo-dot demo-dot-<?= e($account['role']) ?>"></span>
                    <span class="demo-cred">
                        <?= e($account['label']) ?>:
                        <?= e($account['login']) ?>/<?= e($account['password'] ?? '••••••') ?>
                    </span>
                    <?php if ($account['locked']) : ?>
                        <span class="demo-state">заблокирован до <?= e($account['lock_until']) ?></span>
                    <?php elseif ($account['password'] === null) : ?>
                        <span class="demo-state">пароль изменён вне системы</span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($demoAccounts !== []) : ?>
    <?php $demoJson = json_encode($demoAccounts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); ?>
    <div class="demo-fab" role="group" data-demo-accounts="<?= e($demoJson) ?>"
         aria-label="Автозаполнение тестовой учётной записи">
        <p class="demo-fab-status hidden" data-demo-status></p>
        <div class="demo-fab-buttons">
            <?php foreach ($demoAccounts as $account) : ?>
                <button type="button" class="btn btn-small demo-btn demo-btn-<?= e($account['role']) ?>"
                        data-demo-role="<?= e($account['role']) ?>"
                    <?= ($account['password'] === null || $account['locked']) ? 'disabled' : '' ?>>
                    <?= e($account['label']) ?>
                </button>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
