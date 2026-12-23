"""Сборка испытательного стенда: файлы модуля + реализация ядра. Запуск: python3 build.py <репозиторий> <каталог>"""
import os
import shutil
import sys

INDEX = """<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
$u = current_user();
echo $u === null ? 'гость' : 'вошёл: ' . e($u['login']);
"""
BOOT = """<?php

declare(strict_types=1);

if (!defined('UNIT')) {
    require __DIR__ . '/core.php';
}
"""


def build(repo, dst):
    shutil.rmtree(dst, ignore_errors=True)
    for d in ('public', 'src', 'views'):
        if os.path.isdir(f'{repo}/{d}'):
            shutil.copytree(f'{repo}/{d}', f'{dst}/{d}')
        os.makedirs(f'{dst}/{d}', exist_ok=True)
    shutil.copy(f'{repo}/config.php', dst)
    shutil.copy(f'{repo}/tests/core.php', f'{dst}/src/core.php')
    open(f'{dst}/src/bootstrap.php', 'w', encoding='utf-8').write(BOOT)
    open(f'{dst}/public/index.php', 'w', encoding='utf-8').write(INDEX)


if __name__ == '__main__':
    build(sys.argv[1], sys.argv[2])
