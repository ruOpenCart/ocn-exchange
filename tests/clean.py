"""Windows integration test. Run from the package directory with a local MariaDB or MySQL 8 bin path."""
import html
import os
from getpass import getpass
from http.cookiejar import CookieJar
import json
from pathlib import Path
import re
import secrets
import socket
from statistics import median
import subprocess as sp
import sys
import tempfile
import time
import urllib.request as http
from urllib.error import HTTPError
from urllib.parse import urlencode
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PLATFORM = next((p.split('=', 1)[1] for p in sys.argv if p.startswith('--matrix=')), '')
if PLATFORM:
    assert PLATFORM in ('core', 'ai', 're', 'all')
    sys.argv.remove('--matrix=' + PLATFORM)
CALC = next((p for p in sys.argv if p.startswith('--calc=')), '')
if CALC:
    sys.argv.remove(CALC)
    CALC = Path(CALC.split('=', 1)[1]).resolve()
ACCEPTANCE = '--acceptance' in sys.argv
if ACCEPTANCE:
    sys.argv.remove('--acceptance')
SCOPE = '--scope' in sys.argv
UPDATER = '--updater' in sys.argv
XML = '--xml' in sys.argv
for option in ('--scope', '--updater', '--xml'):
    if option in sys.argv:
        sys.argv.remove(option)
SUPPLIER = '--supplier' in sys.argv
if SUPPLIER:
    sys.argv.remove('--supplier')
SCHEDULE = '--schedule' in sys.argv
if SCHEDULE:
    sys.argv.remove('--schedule')
ORDER12 = '--order12' in sys.argv
if ORDER12:
    sys.argv.remove('--order12')
FLOW = '--flow' in sys.argv
if FLOW:
    sys.argv.remove('--flow')
LAYERS = '--layers' in sys.argv
if LAYERS:
    sys.argv.remove('--layers')
DETAILS = '--details' in sys.argv
if DETAILS:
    sys.argv.remove('--details')
CATALOG = '--catalog' in sys.argv
if CATALOG:
    sys.argv.remove('--catalog')
DEMO = '--demo' in sys.argv
if DEMO:
    sys.argv.remove('--demo')
BIN = Path(sys.argv[1]).resolve()
PHP = ['php', '-d', 'extension=zip', '-d', 'memory_limit=128M']
if len(sys.argv) > 2:
    php_dir = Path(sys.argv[2]).resolve()
    PHP = [php_dir / 'php.exe', '-n', '-d', 'extension_dir=' + str(php_dir / 'ext'), '-d', 'memory_limit=128M']
    for ext in ('mbstring', 'mysqli', 'gd', 'openssl', 'curl', 'fileinfo', 'zip'):
        if (php_dir / 'ext' / ('php_' + ext + '.dll')).exists():
            PHP.extend(['-d', 'extension=' + ext])
SMOKE = os.getenv('OCN_FLOW_SMOKE') == '1'
if SMOKE and (PLATFORM or UPDATER or DEMO or FLOW or SCHEDULE or SUPPLIER or ORDER12 or LAYERS or SCOPE or CALC or CATALOG or DETAILS or ACCEPTANCE):
    raise ValueError('OCN_FLOW_SMOKE is a separate check, optionally with --xml')
LAYERS = FLOW or LAYERS or ORDER12 or SUPPLIER or SCHEDULE or XML
if LAYERS or UPDATER:
    PHP += ['-d', 'upload_max_filesize=8M', '-d', 'post_max_size=10M']
if FLOW and os.getenv('OCN_FLOW_SCALE'):
    PHP += ['-d', 'max_execution_time=300']
ROUTE = 'extension/ocn_exchange/module/exchange'
SECRET = secrets.token_hex(9)
if DEMO:
    SECRET = os.getenv('OCN_TEST_LOGIN') or getpass('Temporary password for tester (8-20 letters and digits): ')
    if not re.fullmatch('[A-Za-z0-9]{8,20}', SECRET):
        raise ValueError('Use 8-20 ASCII letters or digits')
DBKEY = secrets.token_hex(14)


def run(args, **options):
    result = sp.run(args, capture_output=True, **options)
    output = (result.stdout + result.stderr).decode('utf8', 'replace')
    if result.returncode:
        raise RuntimeError(output.replace(SECRET, '*').replace(DBKEY, '*')[:700])
    return output.strip()


def test(tmp):
    archive = tmp / 'core.zip'
    if PLATFORM == 're':
        from platforms import re_archive
        archive = re_archive()
    else:
        run(['git', '-C', ROOT.parent.parent, 'archive', '--format=zip', '-o', archive, '4.1.0.4', 'upload'])
    with zipfile.ZipFile(archive) as z:
        z.extractall(tmp)
    web = tmp / 'upload'
    for directory in (web, web / 'admin'):
        (directory / 'config.php').touch(exist_ok=False)

    dbdir = tmp / 'db'
    dbport = int(os.environ['OCN_DB_PORT'])
    print(os.environ['OCN_PROJECT'], os.environ['OCN_TARGET'], 'http://127.0.0.1:' + os.environ['OCN_HTTP_PORT'], flush=True)
    mysql = not (BIN / 'mariadbd.exe').exists()
    if mysql:
        binary = BIN / 'mysqld.exe'
        server_args = [binary, '--no-defaults', '--basedir=' + str(BIN.parent), '--datadir=' + str(dbdir)]
        run(server_args + ['--initialize-insecure'], cwd=tmp)
        init = tmp / 'init.sql'
        init.write_text("ALTER USER 'root'@'localhost' IDENTIFIED BY '" + DBKEY + "';")
        server_args += ['--mysqlx=OFF', '--init-file=' + str(init), '--secure-file-priv=NULL']
        options = tmp / 'client.ini'
        options.write_text('[client]\npassword=' + DBKEY + '\n')
        client = [BIN / 'mysql.exe', '--defaults-file=' + str(options)]
    else:
        run([BIN / 'mariadb-install-db.exe', '--datadir=' + str(dbdir), '--password=' + DBKEY], cwd=tmp)
        server_args = [BIN / 'mariadbd.exe', '--no-defaults', '--datadir=' + str(dbdir)]
        client = [BIN / 'mariadb.exe', '--no-defaults', '-p' + DBKEY]
    db = sp.Popen(server_args + ['--bind-address=127.0.0.1', '--port=' + str(dbport), '--console'],
                  cwd=tmp, stdout=sp.DEVNULL, stderr=sp.DEVNULL)
    client += ['-h127.0.0.1', '-P' + str(dbport), '-uroot', '-BN', '--default-character-set=utf8mb4']

    def sql(statement):
        return run(client + ['-e', statement], cwd=tmp)

    if os.getenv('OCN_CHANNEL_TEST'):
        os.environ['OCN_TELEGRAM_TOKEN_0']='90001:'+secrets.token_hex(20)
    server = None
    try:
        for _ in range(60):
            if db.poll() is not None:
                raise RuntimeError('Test database stopped')
            try:
                if Path(sql('SELECT @@datadir')).resolve() == dbdir.resolve():
                    break
            except RuntimeError:
                time.sleep(.2)
        else:
            raise RuntimeError('Cannot verify isolated datadir')
        sql('CREATE DATABASE exchange_lab CHARACTER SET utf8mb4')
        client.append('exchange_lab')
        http_port = int(os.environ['OCN_HTTP_PORT'])
        addr = '127.0.0.1:' + str(http_port)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', http_port))
        base = 'http://' + addr + '/'
        extra = ['--language', 'ru-ru', '--demo', '1', '--copy', 'all', '--install', 'default', '--seo_url', '0'] if PLATFORM == 're' else []
        result = run(PHP + ['cli_install.php', 'install', '--username', 'tester', '--password', SECRET,
                            '--email', 'test@example.invalid', '--http_server', base, '--db_hostname', '127.0.0.1',
                            '--db_port', str(dbport), '--db_username', 'root', '--db_password', DBKEY,
                            '--db_database', 'exchange_lab', '--db_prefix', 'oc_'] + extra, cwd=web / 'install')
        if 'SUCCESS!' not in result:
            raise RuntimeError(result.replace(SECRET, '*').replace(DBKEY, '*')[:500])
        print('Clean install', sql('SELECT VERSION()'), 'PHP', run(PHP + ['-r', 'echo PHP_VERSION;']), flush=True)
        monitor = tmp / 'peak.php'
        monitor.write_text("""<?php
if (str_starts_with($_GET['route'] ?? '', 'extension/ocn_exchange/')) {
    register_shutdown_function(static function () {
        $e = error_get_last();
        if ($e && $e['type'] === E_ERROR) file_put_contents(__DIR__.'/fatal.log', basename($e['file']).' '.$e['line'].' '.substr($e['message'],0,80));
        file_put_contents(__DIR__.'/peak.log', memory_get_peak_usage(true).PHP_EOL, FILE_APPEND);
    });
}
""")
        if SCHEDULE and XML:
            from feeds15 import credentials
            credentials()
        tls = ['-d', 'curl.cainfo=' + str(tmp / 'lab.pem')] if SCHEDULE else []
        server = sp.Popen(PHP + tls + ['-d', 'auto_prepend_file=' + str(monitor), '-S', addr, '-t', str(web)], cwd=web, stdout=sp.DEVNULL, stderr=sp.DEVNULL)
        time.sleep(.5)
        assert server.poll() is None
        exercise(base + 'admin/index.php?route=', sql, tmp / 'peak.log')
        if PLATFORM and sys.platform == 'win32':
            import ctypes
            counters = (ctypes.c_size_t * 12)()
            assert ctypes.windll.psapi.GetProcessMemoryInfo(ctypes.c_void_p(int(server._handle)), counters, ctypes.sizeof(counters))
            print('Server peak working set %.1f MiB' % (counters[8 // ctypes.sizeof(ctypes.c_size_t)] / 1048576), flush=True)
        expected = []
        for log in (web / 'system/storage/logs').glob('*.log'):
            for line in log.read_text(errors='replace').splitlines():
                injected = re.search(r'OCN Exchange (step|import upload|operation step): Exception mysqli\.php:\d+', line)
                if injected:
                    expected.append(injected[1])
                elif SCHEDULE and log.name == 'ocn_exchange.log':
                    continue  # Failure notifications are checked by schedule_test.
                elif line.strip():
                    raise RuntimeError('Check OpenCart log: ' + re.sub(r'\?.*', '', line[:300]))
        allowed = ['step', 'import upload', 'operation step'] if ACCEPTANCE else (
            [] if SMOKE or DEMO or LAYERS or SCOPE or UPDATER or DETAILS or CATALOG or PLATFORM in ('core', 'ai', 're') or CALC else ['operation step'])
        assert sorted(expected) == sorted(allowed), ('Unexpected SQL failures', expected)
    finally:
        if (tmp/'fatal.log').exists():
            print('PHP fatal', (tmp/'fatal.log').read_text(errors='replace'), flush=True)
        if server:
            server.terminate()
            server.wait()
        if db.poll() is None:
            try:
                sql('SHUTDOWN')
                db.wait(timeout=10)
            except (RuntimeError, sp.TimeoutExpired):
                db.terminate()
                db.wait()


def exercise(base, sql, peaks):
    browser = http.build_opener(http.ProxyHandler({}), http.HTTPCookieProcessor(CookieJar()))
    token = ''

    def request(route, data=None, binary=False):
        url = base + route + token
        headers = {}
        if isinstance(data, (Path, tuple)):
            boundary = secrets.token_hex()
            headers['Content-Type'] = 'multipart/form-data; boundary=' + boundary
            name, content, options = (data.name, data.read_bytes(), {}) if isinstance(data, Path) else data[:3]
            extra = data[3] if isinstance(data, tuple) and len(data)>3 else {}
            field = 'file_n1' if route == 'extension/ocn_exchange/import.flow' and 'payload' in options else 'file'
            params = ''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'
                             for k, v in options.items())
            data = (params + f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{name}"\r\n'
                    'Content-Type: application/octet-stream\r\n\r\n').encode() + content
            for key, value in extra.items():
                data += (f'\r\n--{boundary}\r\nContent-Disposition: form-data; name="{key}"; filename="second.csv"\r\n'
                         'Content-Type: application/octet-stream\r\n\r\n').encode() + value
            data += f'\r\n--{boundary}--\r\n'.encode()
        elif data is not None:
            data = urlencode(data, doseq=True).encode()
        # Installing a full language pack is a separate, long-running setup request.
        timeout = 320 if FLOW and os.getenv('OCN_FLOW_SCALE') else 120 if FLOW or route.startswith(('extension/language.install&', 'extension/ocn_exchange/schedule.run')) else 20
        with browser.open(http.Request(url, data, headers), timeout=timeout) as reply:
            return reply.read() if binary else reply.read().decode('utf-8')

    def api(route, data=None, error=False):
        raw = request(route, data)
        try:
            obj = json.loads(raw)
        except ValueError:
            raise RuntimeError(re.sub(r'[\w]{16,}', '*', raw[:450])) from None
        assert bool(obj.get('error')) == error, str(obj.get('error'))
        return obj

    login = re.search(r'login_token=(\w+)', request('common/login'))[1]
    target = api('common/login.login&login_token=' + login, dict(username='tester', password=SECRET))['redirect']
    token = '&user_token=' + re.search(r'user_token=(\w+)', target)[1]

    def upload(name, archive):
        assert api('marketplace/installer.upload', archive)['success']
        ident = int(sql("SELECT extension_install_id FROM oc_extension_install WHERE code='ocn_" + name + "'"))
        route = 'marketplace/installer.install&extension_install_id=' + str(ident)
        for _ in range(30):
            obj = api(route)
            if obj.get('success'):
                return str(ident)
            route = html.unescape(obj['next']).split('route=')[1].split('&user_token=')[0] + '&extension_install_id=' + str(ident)
            if '&page=' in obj['next']:
                route += '&page=' + str(int(obj['next'].split('&page=')[1]))
        raise RuntimeError('Too many installer steps')

    def module(name, action):
        assert api('extension/module.' + action + '&extension=ocn_' + name + '&code=' + name)['success']

    def bench(label, route):
        samples = []
        for i in range(22):
            if i == 2:
                before = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1])
            start = time.perf_counter()
            page = request(route)
            assert 'common/logout' in page and 'Fatal error' not in page
            if i >= 2:
                samples.append((time.perf_counter() - start) * 1000)
        queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1]) - before - 1
        print(label, 'median %.1f ms p95 %.1f ms SQL %.1f' % (median(samples), sorted(samples)[18], queries / 20), flush=True)
        return page

    if DEMO or (LAYERS and not PLATFORM and not SMOKE):
        upload('exchange', ROOT / 'dist/ocn_exchange.ocmod.zip')
        module('exchange', 'install')
        upload('language_russian', ROOT.parent / 'language/dist/ocn_language_russian.ocmod.zip')
        assert api('extension/language.install&extension=ocn_language_russian&code=russian')['success']
        sql("UPDATE oc_setting SET value='ru-ru' WHERE `key`='config_language_admin'")
        assert api(ROUTE + '.save', dict(status=1, file_days=1, report_days=30, snapshot_days=14))['success']
        if FLOW:
            if os.getenv('OCN_FLOW_SCALE'):
                from flow_scale import cases
            else:
                from flow_test import cases
            cases(api, request, sql, peaks, base, SECRET, PHP)
            return
        if SCHEDULE:
            if XML:
                from feeds15 import cases as schedule
            else:
                from schedule_test import cases as schedule
            schedule(api, sql, peaks, browser, base, token, PHP, DEMO, input)
            return
        if LAYERS:
            if XML:
                from xml_test import cases
            elif SUPPLIER:
                from supplier_test import cases
            elif ORDER12:
                from order12 import cases
            else:
                from layers_test import cases
            cases(api, sql, peaks, browser, base, token, DEMO)
            if not DEMO:
                return
        if os.getenv('OCN_CHANNEL_TEST'):
            from channels18 import cases as channels
            channels(api,sql,peaks.parent,PHP,upload)
        if os.getenv('OCN_PREVIEW_PRODUCTS') == '10000':
            from upgrade_test import seed
            assert DEMO and os.environ['OCN_SLOT'] == 'preview' and sql('SELECT DATABASE()') == 'exchange_lab'
            seed(sql, 'oc_', 100001, 'TEST-', 10000)
            print('Ready: 10000 products TEST-', flush=True)
            stop = Path(tempfile.gettempdir()) / (os.environ['OCN_PROJECT'] + '.stop')
            for _ in range(1800):
                if stop.exists():
                    stop.unlink()
                    break
                time.sleep(1)
            return
        print(base.split('index.php')[0], flush=True)
        input('Press Enter to stop and remove the temporary shop. ')
        return

    if SMOKE:
        upload('exchange', ROOT / 'dist/ocn_exchange.ocmod.zip')
        module('exchange', 'install')
        assert api(ROUTE + '.save', dict(status=1, file_days=1, report_days=30, snapshot_days=14))['success']
        from flow_accept import smoke
        smoke(api, request, sql)
        if os.getenv('OCN_TLS_TEST'):
            from https18 import cases as tls_cases
            tls_cases(api, sql, peaks.parent, PHP)
        if XML:
            from multistore_test import cases as multistore
            multistore(api, sql, browser, base, token, xml=True)
        module('exchange', 'uninstall')
        assert not sql("SHOW TABLES LIKE 'oc_ocn_exchange_%'")
        return
    if UPDATER:
        from updater_test import cases as updater
        updater(peaks, browser, base, token, api, request, sql, upload, module)
        return
    if PLATFORM:
        from matrix import matrix
        matrix(PLATFORM, peaks, browser, base, token, api, request, sql, upload, module, bench, PHP if SCHEDULE else None, XML)
        return

    bench('core', 'common/dashboard')
    ident = upload('exchange', ROOT / 'dist/ocn_exchange.ocmod.zip')
    module('exchange', 'install')
    page = bench('exchange', 'common/dashboard')
    assert 'menu-ocn' in page and ROUTE in page
    page = bench('settings', ROUTE)
    assert 'file_days' in page and 'InnoDB' in page and 'SimpleXLSX' in page
    assert 'Retention periods' in page and 'Server checks' in page
    assert json.loads((ROOT / 'ocn_exchange.ocmod/install.json').read_bytes())['version'] in page and '4.1.0.4' in page
    assert 'text-bg-danger' not in page
    assert 'file_days' in request(ROUTE) and 'form-exchange' not in request(ROUTE + '.uninstall')
    assert sql("SELECT COUNT(*) FROM oc_event WHERE code='ocn_exchange_ocn_menu'") == '1'
    settings = dict(status=1, file_days=7, report_days=60, snapshot_days=21)
    assert api(ROUTE + '.save', settings)['success']
    assert 'file_days' in api(ROUTE + '.save', dict(settings, file_days=31), True)['error']
    api(ROUTE + '.save', None, True)
    assert 'value="7"' in request(ROUTE)
    sql("INSERT INTO oc_user_group SET user_group_id=99, name='Lab', permission='{}'")
    sql("UPDATE oc_user SET user_group_id=99 WHERE user_id=1")
    for route, data in [(ROUTE, None), (ROUTE + '.save', dict(settings, file_days=8))]:
        try:
            request(route, data)
            raise AssertionError('Missing permission check')
        except HTTPError as error:
            assert error.code == 401
    assert ROUTE not in request('common/dashboard')
    sql("UPDATE oc_user_group SET permission='" + json.dumps(dict(access=[ROUTE], modify=[])) + "' WHERE user_group_id=99")
    readonly = html.unescape(request(ROUTE))
    assert '<fieldset disabled' in readonly and 'form-exchange-export' not in readonly
    for url in ('https://github.com/ruOpenCart/ocn-exchange', 'https://github.com/ruOpenCart/ocn-kit',
                'https://opencart.name/build/exchange', 'https://opencart.name/projects/ocn/kit'):
        assert f'href="{url}" target="_blank" rel="noopener noreferrer"' in readonly
    api(ROUTE + '.release', dict(action='apply', version='1.0.1'), True)
    sql("UPDATE oc_user_group SET permission='" + json.dumps(dict(access=[ROUTE, 'extension/ocn_exchange/export'], modify=[])) + "' WHERE user_group_id=99")
    api('extension/ocn_exchange/export.count', dict(language_id=1), True)
    assert 'form-exchange-import' not in request(ROUTE)
    api(ROUTE + '.save', dict(settings, file_days=9), True)
    sql("UPDATE oc_user SET user_group_id=1 WHERE user_id=1")
    assert sql("SELECT value FROM oc_setting WHERE `key`='module_exchange_file_days'") == '7'
    print('Settings and permissions OK', flush=True)
    if SCOPE:
        from scope_test import cases as scope
        scope(api, sql, peaks, browser, base, token, upload)
        return
    if DETAILS:
        from details_test import cases as details
        details(api, sql, peaks, browser, base, token)
        return
    if CALC:
        from calc_test import cases as calc
        calc(api, sql, browser, base, token, CALC)
        return
    if ACCEPTANCE:
        from multistore_test import cases as stores
        from storage_test import cases as storage
        stores(api, sql, browser, base, token)
        storage(api, sql)
        return
    from catalog_test import cases
    if CATALOG:
        cases(api, sql, peaks, browser, base, token)
        return
    from export_test import check_export
    check_export(api, sql, browser, base, token, peaks)
    cases(api, sql, peaks, browser, base, token)
    slider = upload('slider', ROOT.parent / 'slider/dist/ocn_slider.ocmod.zip')
    module('slider', 'install')
    page = bench('both', 'common/dashboard')
    assert page.count('id="menu-ocn"') == 1 and ROUTE in page and 'extension/ocn_slider/module/slider' in page
    bench('settings with slider', ROUTE)
    sql("INSERT INTO oc_ocn_settings_history (package,scope,category,author,created,payload) VALUES "
        "('ocn_slider','lab','test','fixture',NOW(),'{}'),('ocn_exchange','lab','test','fixture',NOW(),'{}')")
    module('exchange', 'uninstall')
    assert not sql("SHOW TABLES LIKE 'oc_ocn_exchange_%'")
    assert sql("SELECT package FROM oc_ocn_settings_history WHERE scope='lab'") == 'ocn_slider'
    assert sql("SELECT COUNT(*) FROM oc_setting WHERE code='module_exchange'") == '0'
    assert sql("SELECT COUNT(*) FROM oc_event WHERE code='ocn_exchange_ocn_menu'") == '0'
    assert sql("SELECT COUNT(*) FROM oc_user_group WHERE permission LIKE '%ocn_exchange%'") == '0'
    assert api('marketplace/installer.uninstall&extension_install_id=' + ident)['success']
    page = request('common/dashboard')
    assert ROUTE not in page and 'extension/ocn_slider/module/slider' in page
    assert api('marketplace/installer.install&extension_install_id=' + ident)['next']
    assert api('marketplace/installer.xml&extension_install_id=' + ident)['success']
    module('exchange', 'install')
    assert sql("SELECT value FROM oc_setting WHERE `key`='module_exchange_file_days'") == '1'
    module('slider', 'uninstall')
    assert api('marketplace/installer.uninstall&extension_install_id=' + slider)['success']
    assert 'form-exchange' in request(ROUTE)
    assert sql("SELECT COUNT(*) FROM oc_event WHERE code='ocn_exchange_ocn_menu'") == '1'
    print('Uninstall, reinstall and coexistence OK')
    upload('language_russian', ROOT.parent / 'language/dist/ocn_language_russian.ocmod.zip')
    assert api('extension/language.install&extension=ocn_language_russian&code=russian')['success']
    api('common/language.save', dict(code='ru-ru'))
    page = request(ROUTE)
    assert 'Сроки хранения' in page and 'Проверка сервера' in page and 'Импорт и экспорт' in page
    assert 'сохранены' in api(ROUTE + '.save', settings)['success']
    check_export(api, sql, browser, base, token, peaks, russian=True)
    print('RU and EN OK')


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Assertions required')
    with tempfile.TemporaryDirectory(prefix='ocnx-') as location:
        try:
            test(Path(location))
        finally:
            # Windows occasionally holds an InnoDB file briefly after process exit.
            import shutil
            folder = Path(location).resolve()
            assert folder.parent == Path(tempfile.gettempdir()).resolve() and folder.name.startswith('ocnx-')
            for retry in range(8):
                try:
                    shutil.rmtree(folder)
                    break
                except FileNotFoundError:
                    break
                except PermissionError:
                    if retry==7:
                        raise
                    time.sleep(.25 * (retry + 1))
