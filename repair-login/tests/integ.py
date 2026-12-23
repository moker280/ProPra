"""Интеграционные тесты и замеры через HTTP. Запуск: python3 integ.py <репозиторий> <каталог> <php> [perf]"""
import http.client, json, os, re, shutil, sqlite3, statistics as st, subprocess, sys, threading, time, urllib.parse

import bcrypt

from build import build

REPO, DIR, PHP = sys.argv[1:4]
PORT = 18080
FAST = os.path.exists(f'{REPO}/src/second_factor.php') and 'resend_seconds' in open(f'{REPO}/config.php', encoding='utf-8').read()
USERS = [('teacher', 'Teacher-2026', 'teacher'), ('tech', 'Tech-2026', 'tech'), ('admin', 'Admin-2026', 'admin')]
USERS += [(f'teacher{i}', f'Teacher-{i}', 'teacher') for i in range(1, 11)]
HASH = {}


def reset(override=None):
    for d in ('sess', 'mail'):
        shutil.rmtree(f'{DIR}/{d}', ignore_errors=True)
        os.makedirs(f'{DIR}/{d}')
    for f in ('db_down', 'log_down', 'override.json', 'stand.sqlite', 'stand.sqlite-wal', 'stand.sqlite-shm'):
        if os.path.exists(f'{DIR}/{f}'):
            os.remove(f'{DIR}/{f}')
    if override:
        json.dump(override, open(f'{DIR}/override.json', 'w'))
    c = sqlite3.connect(f'{DIR}/stand.sqlite')
    c.execute('PRAGMA journal_mode=WAL')
    c.executescript('''CREATE TABLE users(id INTEGER PRIMARY KEY, login TEXT UNIQUE, password_hash TEXT, role TEXT,
        is_locked INTEGER DEFAULT 0, lock_until TEXT, code_fail_count INTEGER DEFAULT 0);
        CREATE TABLE action_log(id INTEGER PRIMARY KEY, created_at TEXT, action TEXT, entity TEXT, entity_id INTEGER,
        before_json TEXT, after_json TEXT, user_id INTEGER);''')
    for login, pw, role in USERS:
        HASH.setdefault(login, bcrypt.hashpw(pw.encode(), bcrypt.gensalt(10)).decode().replace('$2b$', '$2y$'))
        c.execute('INSERT INTO users(login,password_hash,role) VALUES(?,?,?)', (login, HASH[login], role))
    c.commit()
    c.close()


def sql(q, *a):
    c = sqlite3.connect(f'{DIR}/stand.sqlite', timeout=10)
    r = c.execute(q, a).fetchall()
    c.commit()
    c.close()
    return r


class Client:
    def __init__(self):
        self.jar = {}
        self.html = ''
        self.n = 0

    def req(self, method, path, form=None):
        h = {'Cookie': '; '.join(f'{k}={v}' for k, v in self.jar.items())}
        body = None
        if form is not None:
            body = urllib.parse.urlencode(form, doseq=True)
            h['Content-Type'] = 'application/x-www-form-urlencoded'
        c = http.client.HTTPConnection('127.0.0.1', PORT, timeout=60)
        t = time.perf_counter()
        c.request(method, path, body, h)
        r = c.getresponse()
        self.html = r.read().decode('utf-8', 'replace')
        self.ms = (time.perf_counter() - t) * 1000
        for k, v in r.getheaders():
            if k.lower() == 'set-cookie':
                n, x = v.split(';')[0].split('=', 1)
                self.jar[n] = x
        c.close()
        self.code, self.to = r.status, r.getheader('Location')
        self.n += 1
        return self

    def csrf(self):
        return re.search(r'name="csrf" value="(\w+)"', self.html).group(1)

    def flash(self):
        return ' | '.join(re.findall(r'class="flash[^>]*>([^<]*)<', self.html))

    def pieces(self, good=True):
        p = re.findall(r'name="captcha\[\]" value="(\w+)" data-piece="(\d)"', self.html)
        p.sort(key=lambda x: int(x[1]), reverse=not good)
        return [x[0] for x in p]

    def step1(self, login='teacher', pw='Teacher-2026', captcha=True):
        self.req('GET', '/login.php')
        return self.req('POST', '/login.php', {'csrf': self.csrf(), 'login': login, 'password': pw, 'captcha[]': self.pieces(captcha)})

    def open2(self):
        return self.req('GET', '/verify.php')

    def mail(self):
        return open(f"{DIR}/mail/{self.jar['PHPSESSID']}").read()

    def act(self, action, code=None, token=None):
        f = {'csrf': token or self.csrf(), 'action': action}
        if code is not None:
            f['code'] = code
        return self.req('POST', '/verify.php', f)

    def wrong(self):
        good = self.mail()
        return '000000' if good != '000000' else '111111'


N = BAD = 0


def test(what, ok, fact):
    global N, BAD
    N += 1
    BAD += not ok
    print(f"{N:2d} {'ПРОЙДЕН  ' if ok else 'ЗАМЕЧАНИЕ'} {what} | {fact}")


def scenarios():
    # 1. Вход двумя шагами; повторная отправка формы
    reset()
    c = Client()
    a = c.step1().to
    c.open2()
    b = c.act('code', c.mail()).to
    c.req('GET', b)
    logins = sql("SELECT count(*) FROM action_log WHERE action='login'")[0][0]
    ok, page = a == '/verify.php' and b == '/index.php' and logins == 1, c.html
    c.req('POST', '/verify.php', {'action': 'code', 'code': '123456', 'csrf': 'x'})
    test('вход двумя шагами; повторная отправка формы', ok and 'вошёл: teacher' in page and c.to == '/index.php', f'{a} -> {b}; {page}; повтор -> {c.to}')
    # 2. Подделанный запрос
    reset()
    c = Client()
    c.req('GET', '/login.php')
    c.req('POST', '/login.php', {'csrf': 'x', 'login': 'teacher', 'password': 'Teacher-2026', 'captcha[]': c.pieces()})
    test('запрос без верного CSRF-токена', c.code == 403, f'HTTP {c.code}')
    # 3. Три неверных кода, третий в новой сессии
    reset()
    c = Client()
    c.step1()
    for _ in range(2):
        c.open2()
        c.act('code', c.wrong())
    c = Client()
    c.step1()
    c.open2()
    c.act('code', c.wrong())
    u = sql('SELECT is_locked, code_fail_count FROM users WHERE id=1')[0]
    logn = sql("SELECT count(*) FROM action_log WHERE action='code_failed'")[0][0]
    c = Client()
    c.step1()
    c.req('GET', c.to)
    test('три неверных кода, третий в новой сессии', u == (1, 3) and logn == 3 and 'заблокирован' in c.flash(), f'(блокировка, счётчик)={u}, записей {logn}; {c.flash()}')
    shown = re.search(r'до (\d\d\.\d\d\.\d{4} \d\d:\d\d)', c.flash())
    # 4. Получение нового кода
    reset()
    c = Client()
    c.step1()
    c.open2()
    old = c.mail()
    if FAST:
        s = f"{DIR}/sess/sess_{c.jar['PHPSESSID']}"
        x = re.sub(r'"expires";i:(\d+)', lambda m: f'"expires";i:{int(m.group(1)) - 61}', open(s).read())
        open(s, 'w').write(x)
    c.act('resend')
    c.open2()
    new = c.mail()
    c.act('code', old)
    o1 = c.to
    c.open2()
    c.act('code', new)
    test('получение нового кода', o1 == '/verify.php' and c.to == '/index.php' and old != new, f'прежний -> {o1}, новый -> {c.to}')
    # 5. Обновление страницы кода; потеря сессии
    reset()
    c = Client()
    c.step1()
    c.open2()
    m1 = c.mail()
    c.open2()
    same = c.mail() == m1
    t = c.csrf()
    os.remove(f"{DIR}/sess/sess_{c.jar['PHPSESSID']}")
    c.act('code', m1, t)
    c.req('GET', c.to)
    test('обновление страницы кода; потеря сессии', same and 'заново' in c.flash(), f"код {'прежний' if same else 'сменился'}; {c.flash()}")
    # 6. Срок блокировки на экране
    p = lambda v: time.mktime(time.strptime(v, '%d.%m.%Y %H:%M'))
    local = time.strftime('%d.%m.%Y %H:%M', time.gmtime(time.time() + 8 * 3600))
    d = round((p(shown.group(1)) - p(local)) / 3600, 1)
    test('срок блокировки по местному времени', abs(d) < 0.1, f'на экране {shown.group(1)}, местное {local}, разница {d} ч')
    # 7. Частота выдачи кода
    reset()
    c = Client()
    c.step1()
    c.open2()
    tok = c.csrf()
    codes = {c.mail()}
    for _ in range(30):
        c.act('resend', token=tok)
        codes.add(c.mail())
    n = sql('SELECT count(*) FROM action_log')[0][0]
    test('30 запросов нового кода подряд', len(codes) <= 2, f'новых кодов: {len(codes) - 1}, записей в журнале: {n}')
    # 8. Параллельные неверные коды из десяти сессий
    res = []
    for _ in range(10):
        reset()
        cs = [Client() for _ in range(10)]
        for x in cs:
            x.step1()
            x.open2()
        toks = [(x, x.csrf(), x.wrong()) for x in cs]
        ev = threading.Barrier(10)

        def go(x, t, w):
            ev.wait()
            x.act('code', w, t)
        th = [threading.Thread(target=go, args=a) for a in toks]
        [t.start() for t in th]
        [t.join() for t in th]
        checked = sql("SELECT count(*) FROM action_log WHERE action='code_failed'")[0][0]
        fails, locked = sql('SELECT code_fail_count, is_locked FROM users WHERE id=1')[0]
        res.append((checked, fails, locked))
    test('10 параллельных неверных кодов', all(r == (3, 3, 1) for r in res), f'(проверено, счётчик, блокировка): {res}; без блокировки серий: {sum(r[2] == 0 for r in res)}')
    # 9. Отказ журнала
    reset()
    c = Client()
    c.step1()
    c.open2()
    tok = c.csrf()
    open(f'{DIR}/log_down', 'w').close()
    codes = []
    for _ in range(5):
        c.act('code', c.wrong(), tok)
        codes.append(c.code)
    u = sql('SELECT is_locked, code_fail_count FROM users WHERE id=1')[0]
    os.remove(f'{DIR}/log_down')
    after = ''
    if u[0] == 0:
        c.act('code', c.mail(), tok)
        after = f'; верный код после {u[1]} неудач -> {c.to}'
    test('отказ журнала при неверных кодах', u[0] == 1 and u[1] == 3, f'ответы {codes}; блокировка {u[0]}, счётчик {u[1]}{after}')
    # 10. Отказ СУБД
    out = []
    for step in (1, 2):
        reset()
        c = Client()
        if step == 1:
            c.req('GET', '/login.php')
            f = {'csrf': c.csrf(), 'login': 'teacher', 'password': 'Teacher-2026', 'captcha[]': c.pieces()}
            open(f'{DIR}/db_down', 'w').close()
            c.req('POST', '/login.php', f)
        else:
            c.step1()
            c.open2()
            t, m = c.csrf(), c.mail()
            open(f'{DIR}/db_down', 'w').close()
            c.act('code', m, t)
        os.remove(f'{DIR}/db_down')
        out.append((c.code, len(c.html), 'недоступен' in c.html))
    test('отказ СУБД на первом и втором шагах', all(o[0] == 503 and o[2] for o in out), f'(ответ, байт, сообщение): {out}')
    # 11. Вход по данным страниц
    reset()
    c = Client()
    c.req('GET', '/login.php')
    m = re.findall(r'(\w+)/([\w-]+-2026)', c.html)
    who = None
    if m:
        lg, pw = m[-1]
        c.req('POST', '/login.php', {'csrf': c.csrf(), 'login': lg, 'password': pw, 'captcha[]': c.pieces()})
        c.open2()
        g = re.search(r'Демо-код: <b>(\d{6})</b>', c.html)
        if g:
            c.act('code', g.group(1))
            k = c.n
            c.req('GET', c.to)
            who = f'{c.html}, запросов: {k}'
    test('вход постороннего по данным страниц', who is None, who or f'учётных данных на странице: {len(m)}, вход не выполнен')
    # 12. Вторая вкладка
    reset()
    c = Client()
    c.step1()
    c.open2()
    t, m = c.csrf(), c.mail()
    c.req('GET', '/login.php')
    c.act('code', m, t)
    c.req('GET', c.to)
    test('форма входа во второй вкладке', c.html.startswith('вошёл'), c.flash() or c.html)
    print(f'Итого интеграционных: {N}, пройдено {N - BAD}, замечаний {BAD}')


def perf(n=60):
    out = {}

    def run(name, prep, act, k=n):
        ms = []
        for i in range(k + 3):
            c = Client()
            prep(c)
            act(c)
            if i >= 3:
                ms.append(c.ms)
        ms.sort()
        out[name] = (st.median(ms), ms[int(len(ms) * .95) - 1])

    def zero(c=None):
        sql('UPDATE users SET code_fail_count=0, is_locked=0, lock_until=NULL')
    reset()
    run('S1 форма входа', lambda c: None, lambda c: c.req('GET', '/login.php'))
    run('S2 первый шаг, успех', lambda c: None, lambda c: c.step1())
    run('S3 первый шаг, капча неверна', lambda c: None, lambda c: c.step1(captcha=False))
    run('S4 форма кода, выдача кода', lambda c: c.step1(), lambda c: c.open2())
    run('S5 второй шаг, успех', lambda c: (zero(), c.step1(), c.open2()), lambda c: c.act('code', c.mail()))
    run('S6 второй шаг, неверный код', lambda c: (zero(), c.step1(), c.open2()), lambda c: c.act('code', c.wrong()))
    run('S7 третий неверный код, блокировка', lambda c: (zero(), c.step1(), c.open2(), sql('UPDATE users SET code_fail_count=2')), lambda c: c.act('code', c.wrong()))
    for k, (m, p) in out.items():
        print(f'{k:<40} медиана {m:7.1f} мс   95 % {p:7.1f} мс')

    def full(i):
        c = Client()
        c.step1(f'teacher{i}', f'Teacher-{i}')
        c.open2()
        c.act('code', c.mail())
        assert c.to == '/index.php', (c.to, c.html[:200])
    tt = []
    for _ in range(5):
        zero()
        th = [threading.Thread(target=full, args=(i,)) for i in range(1, 11)]
        t = time.perf_counter()
        [x.start() for x in th]
        [x.join() for x in th]
        tt.append(time.perf_counter() - t)
    print(f'10 одновременных полных входов: {st.median(tt):.2f} с; {10 / st.median(tt):.1f} входов/с')


build(REPO, f'{DIR}/site')
reset()
env = dict(os.environ, STAND=DIR, PHP_CLI_SERVER_WORKERS='10')
srv = subprocess.Popen([PHP, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', f'error_log={DIR}/php.log',
                        '-d', 'opcache.enable_cli=1', '-S', f'127.0.0.1:{PORT}', '-t', f'{DIR}/site/public'],
                       env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
try:
    for _ in range(50):
        try:
            http.client.HTTPConnection('127.0.0.1', PORT, timeout=1).connect()
            break
        except OSError:
            time.sleep(.1)
    perf() if len(sys.argv) > 4 else scenarios()
finally:
    os.killpg(srv.pid, 15)
    srv.wait()
