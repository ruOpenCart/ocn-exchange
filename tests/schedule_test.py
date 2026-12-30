"""Disposable HTTPS feed, SMTP sink and CLI integration for clean.py --schedule."""
from contextlib import contextmanager
from decimal import Decimal
from email import policy
from email.parser import BytesParser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import re
from socketserver import StreamRequestHandler, ThreadingTCPServer
import ssl
import subprocess as sp
from threading import Event, Thread
import time

from details_test import csv_file
from export_test import xlsx_rows
from import_test import IMPORT
from layers_xlsx import updated
from supplier_test import HEADERS, MAPPING, NAME, PATHS, PROFILE, seed

ROUTE = 'extension/ocn_exchange/schedule.'
HOST = '93.184.216.34'
ORIGIN = 'https://' + HOST


def certificate(tmp, php, host=HOST):
    # Trust a one-day certificate only inside the disposable PHP processes.
    (tmp / 'lab.cnf').write_text(f"""[ req ]
distinguished_name = dn
[ dn ]
[ lab ]
basicConstraints = critical,CA:TRUE
subjectAltName = IP:{host}
""")
    issue = """
    $opts = ['config'=>'lab.cnf', 'private_key_bits'=>2048, 'digest_alg'=>'sha256'];
    $key = openssl_pkey_new($opts);
    $req = openssl_csr_new(['commonName'=>'OCN temporary test'], $key, $opts);
    $cert = openssl_csr_sign($req, null, $key, 1, $opts + ['x509_extensions'=>'lab'], 1);
    if (!openssl_x509_export_to_file($cert, 'lab.pem') ||
        !openssl_pkey_export_to_file($key, 'lab.key', null, $opts)) exit(1);
    """
    sp.run(php + ['-r', issue], check=True, cwd=tmp, timeout=30)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(tmp / 'lab.pem', tmp / 'lab.key')
    return context


class Feed(BaseHTTPRequestHandler):
    def do_POST(self):
        if self.path != '/local-sink' or not hasattr(self.server,'notifications'):
            return self.send_error(404)
        from urllib.parse import parse_qs
        data=parse_qs(self.rfile.read(int(self.headers['Content-Length'])).decode())
        self.server.notifications.append(data)
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b'{"ok":true,"result":{"message_id":7,"chat":{"id":99901}}}')

    def log_message(self, *args):
        pass

    def do_GET(self):
        if self.headers.get('Host') != HOST or self.path not in self.server.files:
            return self.send_error(404)
        self.server.requests.append(self.path)
        self.server.arrived.set()
        if not self.server.release.wait(15) or self.server.fail:
            return self.send_error(503)
        data = self.server.files[self.path]
        self.send_response(200)
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)


class Sink(StreamRequestHandler):
    def handle(self):
        # No relaying or external calls. Accept the stock OpenCart SMTP dialog.
        self.connection.settimeout(8)
        self.wfile.write(b'220 local\r\n')
        for prefix, code in [(b'EHLO', 250), (b'AUTH LOGIN', 334), (b'', 334), (b'', 235),
                             (b'MAIL FROM:', 250), (b'RCPT TO:', 250), (b'DATA', 354)]:
            line = self.rfile.readline(4096)
            if not line or not line.startswith(prefix):
                return
            if prefix == b'RCPT TO:' and b'alerts@example.invalid' not in line:
                return
            self.wfile.write(f'{code} OK\r\n'.encode())
        message = bytearray()
        while len(message) < 65536:
            line = self.rfile.readline(4096)
            if not line:
                return
            if line == b'.\r\n':
                self.server.messages.append(bytes(message))
                self.wfile.write(b'250 OK\r\n')
                if self.rfile.readline(4096).startswith(b'QUIT'):
                    self.wfile.write(b'221 OK\r\n')
                return
            message += line


@contextmanager
def services(tmp, source, php, ssh_port=None):
    assert tmp.name.startswith('ocnx-') and tmp.resolve() in source.resolve().parents
    original = source.read_bytes()
    with ThreadingHTTPServer(('127.0.0.1', int(os.environ['OCN_HTTPS_PORT'])), Feed) as feed, ThreadingTCPServer(('127.0.0.1', int(os.environ['OCN_SMTP_PORT'])), Sink) as smtp:
        feed.socket = certificate(tmp, php).wrap_socket(feed.socket, server_side=True)
        feed.files, feed.requests, smtp.messages = {}, [], []
        feed.fail = False
        feed.arrived, feed.release = Event(), Event()
        feed.release.set()
        # Keep URL validation, TLS, hostname verification and transfer limits.
        # Redirect the single fixture address at the socket layer only.
        marker = b"CURLOPT_PROXY => '',"
        assert original.count(marker) == 1
        routes = [f'{HOST}:443:127.0.0.1:{feed.server_port}']
        if ssh_port:
            routes.append(f'{HOST}:22:127.0.0.1:{ssh_port}')
        connect = f" CURLOPT_CONNECT_TO => {routes!r},"
        threads = [Thread(target=s.serve_forever, daemon=True) for s in (feed, smtp)]
        for thread in threads:
            thread.start()
        try:
            source.write_bytes(original.replace(marker, marker + connect.encode()))
            yield feed, smtp
        finally:
            feed.release.set()
            source.write_bytes(original)
            for server in (feed, smtp):
                server.shutdown()
            for thread in threads:
                thread.join()


def cases(api, sql, peaks, browser, base, token, php, demo, wait=input):
    tmp = peaks.parent
    assert tmp.name.startswith('ocnx-') and Path(sql('SELECT @@datadir')).resolve() == (tmp / 'db').resolve()
    web = tmp / 'upload'
    system = web / 'extension/ocn_exchange/system'
    storage = web / 'system/storage'
    total = 2 if demo else int(os.getenv('OCN_COUNT', '10000'))
    seed(sql, total)
    language = sql("SELECT language_id FROM oc_language WHERE code='ru-ru' AND status=1")
    assert language.isdigit()
    settings = dict(mode='products', store_id='0', language_id=language, supplier='1', markup='25',
                    rounding='nearest', step='1', key='supplier_sku', mapping=MAPPING, encoding='UTF-8',
                    delimiter=';', decimal='.', sheet='0', header='1',
                    sku_map='\n'.join(f'EXT-{i:03d}={200000+i}' for i in range(1, total+1)),
                    category_map=f'{PATHS[1]}=18\n{PATHS[0]}=20')

    def record(i):
        return [f'EXT-{i:03d}', f'{100+i}.20', 10+i, PATHS[i % 2]]

    def save(name, fmt, columns):
        profile = dict(settings, format=fmt, columns=columns)
        return api(PROFILE+'save', dict(name=name, kind='import', settings=json.dumps(profile)))['id']

    def item(identifier):
        return next(row for row in api(ROUTE+'list', {})['schedules'] if row['id'] == identifier)

    def validate(identifier, count, offset):
        row = item(identifier)
        assert row['status'] == 'ok' and row['rows'] == count and not row['issues'], row
        ref = dict(job=row['job'], revision=row['revision'])
        result = api(IMPORT+'results', ref)
        assert result['summary']['changed'] == count and sum(result['summary'].values()) == count
        first = result['rows'][0]
        assert first['product_id'] == 200001+offset and Decimal(first['after']['price']) == 127+offset*5//4
        assert re.fullmatch('[0-9a-f]{32}', row['job'])
        assert sql(f"SELECT COUNT(*) FROM oc_ocn_exchange_result WHERE job='{row['job']}' "
                   f"AND product_id=200000+{offset}+line-1 AND status='changed'") == str(count)
        assert sql(f"""SELECT COUNT(*) FROM oc_product p WHERE p.product_id BETWEEN 200001 AND {200000+total}
                AND p.quantity=50 AND p.price=75 AND p.status=0 AND
                (SELECT GROUP_CONCAT(category_id) FROM oc_product_to_category WHERE product_id=p.product_id)='25'
                AND (SELECT value FROM oc_product_code WHERE product_id=p.product_id AND code='SKU')
                    =CONCAT('LOCAL-',p.product_id-200000)""") == str(total)

    monitor = tmp / 'cli-monitor.php'
    monitor.write_text("""<?php
register_shutdown_function(static function () {
    file_put_contents(__DIR__.'/cli-memory', memory_get_peak_usage(true));
});
""")
    cli = php + ['-d', 'curl.cainfo='+str(tmp/'lab.pem'), '-d', 'auto_prepend_file='+str(monitor),
                 system/'schedule.php']

    def worker(ident=None, expected=0):
        t = time.perf_counter()
        out = sp.run(cli + ([f'--run={ident}'] if ident else []), capture_output=True, cwd=tmp, timeout=180)
        elapsed = time.perf_counter()-t
        assert out.returncode == expected, (out.returncode, out.stdout[:240], out.stderr[:240])
        return elapsed, int((tmp/'cli-memory').read_text())/1048576

    with services(tmp, system/'library/source.php', php) as (feed, smtp):
        csv = b'\xef\xbb\xbf' + csv_file(HEADERS, (record(i) for i in range(1, total+1)))
        feed.files['/prices.csv'] = csv
        profile = save(NAME, 'csv', HEADERS)
        config = dict(profile_id=profile, url=ORIGIN+'/prices.csv', secret='', pin='', interval=60, email=1)
        assert profile in [p['id'] for p in api(ROUTE+'list', {})['profiles']]
        for changes in [dict(interval=1), dict(url='http://example.org/prices.csv'),
                        dict(url='https://127.0.0.1/prices.csv'), dict(url='https://user:pass@example.org/x.csv')]:
            api(ROUTE+'save', config | changes, True)
        mail = dict(email='alerts@example.invalid', mail_engine='smtp', mail_smtp_hostname='127.0.0.1',
                    mail_smtp_port=smtp.server_address[1], mail_smtp_timeout=5, mail_smtp_username='fixture',
                    mail_smtp_password='fixture')
        for key, value in mail.items():
            sql(f"DELETE FROM oc_setting WHERE store_id=0 AND `key`='config_{key}'; "
                f"INSERT INTO oc_setting SET store_id=0,code='config',`key`='config_{key}',value='{value}',serialized=0")
        first, = api(ROUTE+'save', config)['schedules']
        ident = first['id']
        assert first['enabled'] and first['status'] == 'waiting' and first['next']
        assert 'auto_apply' not in first  # Legacy tasks remain review-only.
        def branch():
            assert total >= 2
            store = sql("INSERT INTO oc_store SET name='South',url='https://south.invalid/'; SELECT LAST_INSERT_ID()")
            sql(f"INSERT INTO oc_product_to_store (product_id,store_id) VALUES (200001,{store});"
                f"INSERT INTO oc_category_to_store (category_id,store_id) VALUES (25,{store}),(18,{store}),(20,{store})")
            local = dict(settings, store_id=store, format='csv', columns=HEADERS, markup='10',
                         rounding='down', step='5', sku_map='EXT-001=200001\nEXT-002=200002')
            saved = api(PROFILE+'save', dict(name='Юг · второй магазин', kind='import', settings=json.dumps(local)))['id']
            feed.files['/south.csv'] = b'\xef\xbb\xbf' + csv_file(HEADERS, [record(1), record(2)])
            jobs = api(ROUTE+'save', config | dict(profile_id=saved, url=ORIGIN+'/south.csv', email=0))['schedules']
            return store, next(j['id'] for j in jobs if j['url'].endswith('/south.csv'))

        if demo:
            branch()
            print('Local TLS test feed', config['url'], 'failure URL', ORIGIN+'/missing.csv', flush=True)
            print('http://127.0.0.1:' + os.environ['OCN_HTTP_PORT'] + '/admin/', flush=True)
            wait('Press Enter to stop and remove the temporary shop. ')
            return

        worker()
        assert not feed.requests and not smtp.messages
        # The CLI must respect the store's maintenance switch even on a forced run.
        maintenance = "store_id=0 AND code='config' AND `key`='config_maintenance'"
        assert sql(f"SELECT value FROM oc_setting WHERE {maintenance}") == '0'
        sql(f"UPDATE oc_setting SET value=1 WHERE {maintenance}")
        try:
            worker(ident)
            api(ROUTE+'run', dict(id=ident), True)
            assert not feed.requests and item(ident)['status'] == 'waiting'
        finally:
            sql(f"UPDATE oc_setting SET value=0 WHERE {maintenance}")
        schedule = storage / 'ocn_exchange/schedules' / f'{ident}.json'
        assert schedule.resolve().parent == (storage/'ocn_exchange/schedules').resolve()
        state = json.loads(schedule.read_bytes())
        assert state['next'] > time.time()
        schedule.write_text(json.dumps(state | {'next': int(time.time())-1}), encoding='utf8')
        elapsed, memory = worker()
        assert feed.requests == ['/prices.csv']
        validate(ident, total, 0)
        print(f'SCHEDULE CSV {total} rows {len(csv)} bytes CLI {elapsed:.3f}s peak {memory:.1f} MiB', flush=True)
        worker()
        assert len(feed.requests) == 1 and not smtp.messages
        assert not next(x for x in api(ROUTE+'toggle', dict(id=ident))['schedules'] if x['id'] == ident)['enabled']
        worker(ident)
        api(ROUTE+'run', dict(id=ident), True)
        assert len(feed.requests) == 1
        api(ROUTE+'toggle', dict(id=ident))

        # The first process holds the real lock inside a stalled HTTPS fetch.
        feed.fail = True
        feed.release.clear()
        feed.arrived.clear()
        with sp.Popen(cli + [f'--run={ident}'], cwd=tmp, stdout=sp.PIPE, stderr=sp.PIPE) as pending:
            try:
                assert feed.arrived.wait(10), 'CLI did not reach local TLS feed'
                worker(ident, expected=2)
                api(ROUTE+'run', dict(id=ident), True)
                assert len(feed.requests) == 2
            finally:
                feed.release.set()
                out, err = pending.communicate(timeout=40)
            assert pending.returncode == 1, (pending.returncode, out[:240], err[:240])
        failed = item(ident)
        assert failed['status'] == 'error' and failed['message'] and not failed.get('job'), failed
        assert not list(schedule.parent.glob('*.part'))
        log = (storage/'logs/ocn_exchange.log').read_text(encoding='utf8')
        assert ident in log and 'source_failed' in log and ORIGIN not in log
        assert len(smtp.messages) == 1 and not failed.get('mail_failed')
        message = BytesParser(policy=policy.default).parsebytes(smtp.messages[0])
        body = message.get_body(('plain',)).get_content()
        assert ident in body and NAME in body and ORIGIN not in body and 'source_failed' in body
        feed.fail = False
        print('SCHEDULE no early rerun, overlap blocked, HTTP 503, error log and SMTP alert OK', flush=True)

        with browser.open(base + IMPORT + 'template&mode=products&supplier=1&format=xlsx' + token) as response:
            book = response.read()
        header, = xlsx_rows(book)
        xprofile = save(NAME + ' XLSX', 'xlsx', header)
        result = api(ROUTE+'save', config | dict(profile_id=xprofile, url=ORIGIN+'/prices.xlsx'))
        xident, = [x['id'] for x in result['schedules'] if x['id'] != ident]
        elapsed = memory = size = 0
        for offset in range(0, total, 5000):
            count = min(5000, total-offset)
            feed.files['/prices.xlsx'] = updated(book, (record(i+1) for i in range(offset, offset+count)))
            size += len(feed.files['/prices.xlsx'])
            seconds, peak = worker(xident)
            elapsed += seconds
            memory = max(memory, peak)
            validate(xident, count, offset)
        print(f'SCHEDULE XLSX {total} rows {size} bytes CLI {elapsed:.3f}s peak {memory:.1f} MiB', flush=True)
        # A profile removed by the owner must not trigger another download.
        assert len(smtp.messages) == 1
        requests = list(feed.requests)
        api(PROFILE+'delete', dict(id=xprofile, ocn_risk_ack=1))
        worker(xident, expected=1)
        disabled = item(xident)
        assert disabled['status'] == 'error' and not disabled['enabled'] and not disabled.get('job')
        assert feed.requests == requests and len(smtp.messages) == 2
        # Recover an interrupted task under the global lock, only once.
        partial = schedule.parent / ('a'*32 + '.part')
        partial.write_bytes(b'partial')
        state = json.loads(schedule.read_bytes())
        schedule.write_text(json.dumps(state | {'reason': 'task_interrupted'}), encoding='utf8')
        worker(expected=1)
        assert not partial.exists() and item(ident)['reason'] == 'task_stopped'
        worker()
        assert len(smtp.messages) == 3 and feed.requests == requests
        # A disabled owner cannot issue requests using the store's credentials.
        owner = int(state['owner'])
        sql(f'UPDATE oc_user SET status=0 WHERE user_id={owner}')
        try:
            worker(ident, expected=1)
        finally:
            sql(f'UPDATE oc_user SET status=1 WHERE user_id={owner}')
        assert not item(ident)['enabled'] and feed.requests == requests
        print('SCHEDULE interrupted run recovery, orphan cleanup and disabled owner OK', flush=True)
        api(ROUTE+'delete', dict(id=ident), True)
        for key in (ident, xident):
            api(ROUTE+'delete', dict(id=key, ocn_risk_ack=1))
        assert not api(ROUTE+'list', {})['schedules']
        assert len(smtp.messages) == 4
        store, task = branch()

        def verify_scope(changed):
            worker(task, expected=1 if changed < 2 else 0)
            row = item(task)
            assert row['issues'] == 2-changed and row['rows'] == 2
            assert row['status'] == ('ok' if changed == 2 else 'error')
            ref = dict(job=row['job'], revision=row['revision'])
            checked = api(IMPORT+'results', dict(ref, review=1))
            snapshot = checked['review']
            assert str(snapshot['store_id']) == store and snapshot['markup'] == '10'
            assert snapshot['rounding'] == 'down' and snapshot['step'] == '5'
            assert snapshot['sku_map'].splitlines() == ['EXT-001=200001','EXT-002=200002']
            assert checked['summary']['changed'] == changed and checked['summary']['error'] == 2-changed
            for line in checked['rows']:
                if line['status'] == 'changed':
                    assert Decimal(line['after']['price']) == 110
                else:
                    assert line['status'] == 'error' and line['reason']
            if changed == 1:
                from operation_test import OP
                blocked = api(OP+'preview', dict(ref, skip=0))
                assert blocked['excluded'] == 1 and not blocked['token']
                accepted = api(OP+'preview', dict(ref, skip=1))
                assert accepted['total'] == accepted['excluded'] == 1 and accepted['token']
                assert accepted['rows'][0]['product_id'] == 200001
            assert sql("SELECT COUNT(*) FROM oc_product WHERE product_id IN (200001,200002) AND price=75 AND quantity=50") == '2'

        verify_scope(1)
        sql(f'DELETE FROM oc_category_to_store WHERE store_id={store} AND category_id=18')
        verify_scope(0)
        sql(f'INSERT INTO oc_category_to_store (category_id,store_id) VALUES (18,{store});'
            f'INSERT INTO oc_product_to_store (product_id,store_id) VALUES (200002,{store})')
        verify_scope(2)
        # Reviewing an old job must never substitute current defaults or newer profile settings.
        previous = item(task)
        previous_ref = dict(job=previous['job'], revision=previous['revision'], review=1)
        saved = next(p for p in api(PROFILE+'list', {})['profiles'] if p['name'] == 'Юг · второй магазин')
        revised = saved['settings'] | dict(markup='35', store_id='0')
        api(PROFILE+'save', dict(id=saved['id'], name=saved['name'], kind='import',
                                 settings=json.dumps(revised), ocn_risk_ack=1))
        retained = api(IMPORT+'results', previous_ref)['review']
        assert str(retained['store_id']) == store and retained['markup'] == '10'
        print('SCHEDULE review preserved its original store and markup after profile edit', flush=True)
        assert len(smtp.messages) == 4
        api(ROUTE+'delete', dict(id=task, ocn_risk_ack=1))
        print('SCHEDULE second store: product and category restrictions, independent pricing and no writes OK', flush=True)

        from operation_test import OP, complete, confirm, rollback
        ack = dict(auto_ack=1, ocn_risk_ack=1)
        options = config | dict(auto_apply=1, auto_rows=1, auto_price=20, auto_stock=5, email=0)
        api(ROUTE+'save', options | ack, True)  # Category mapping is never eligible.
        safe = settings | dict(format='csv', columns=HEADERS, mapping=MAPPING[:3]+[''], markup='0')
        name = 'Auto stock'
        pid = api(PROFILE+'save', dict(name=name, kind='import', settings=json.dumps(safe)))['id']
        options['profile_id'] = pid
        for invalid in [{}, dict(auto_ack=1), dict(ocn_risk_ack=1), ack | dict(auto_rows=101),
                        ack | dict(auto_price=51), ack | dict(auto_stock=0)]:
            api(ROUTE+'save', options | invalid, True)
        automatic, = api(ROUTE+'save', options | ack)['schedules']
        key = automatic['id']
        assert automatic['auto_apply'] and 'fingerprint' not in automatic
        api(ROUTE+'run', dict(id=key), True)

        def prices(*rows):
            feed.files['/prices.csv'] = b'\xef\xbb\xbf' + csv_file(HEADERS, rows)

        unchanged = 'SELECT COUNT(*) FROM oc_product WHERE product_id IN (200001,200002) AND price=75 AND quantity=50'
        good = ['EXT-001', '90', '45', '']
        for batch in [(['EXT-001', '91', '45', ''],), (['EXT-001', '90', '44', ''],),
                      (good, ['EXT-002', '80', '48', ''])]:
            prices(*batch)
            worker(key, expected=1)
            blocked = item(key)
            assert not blocked['enabled'] and blocked['reason'] == 'auto_limit', blocked
            assert sql(unchanged) == '2'
            api(ROUTE+'toggle', dict(id=key), True)
            api(ROUTE+'toggle', dict(id=key, **ack))
        prices(good)
        worker(key)
        done = item(key)
        assert done['reason'] == 'auto_done' and done['applied'] == 1, done
        assert sql('SELECT COUNT(*) FROM oc_product WHERE product_id=200001 AND price=90 AND quantity=45') == '1'
        assert any(r['operation'] == done['operation'] and r['can_rollback'] for r in api(OP+'history', dict(page=1))['rows'])
        worker(key)
        assert item(key)['reason'] == 'auto_unchanged'
        assert complete(api, confirm(api, rollback(api, done['operation'])))['applied'] == 1
        assert sql(unchanged) == '2'

        # Simulate a late quantity conflict after preview, then fail the journal after the product updates.
        pair = api(ROUTE+'save', options | ack | dict(auto_rows=2))['schedules']
        pair_id, = [entry['id'] for entry in pair if entry['id'] != key]
        prices(good, ['EXT-002', '80', '48', ''])
        faults = [
            ("BEFORE UPDATE ON oc_ocn_exchange_import FOR EACH ROW "
             "UPDATE oc_product SET quantity=49 WHERE product_id=200002 AND NEW.phase='submitted'", 'auto_conflict'),
            ("BEFORE UPDATE ON oc_ocn_exchange_journal FOR EACH ROW "
             "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Deliberate test failure'", 'task_failed'),
        ]
        for fault, reason in faults:
            sql('CREATE TRIGGER schedule_fault ' + fault)
            try:
                worker(pair_id, expected=1)
            finally:
                sql('DROP TRIGGER schedule_fault')
            blocked = item(pair_id)
            assert not blocked['enabled'] and blocked['reason'] == reason, blocked
            job = blocked['job']
            assert sql(unchanged) == '2'
            assert sql(f"SELECT phase FROM oc_ocn_exchange_import WHERE job='{job}'") == 'ready'
            assert sql(f"SELECT state FROM oc_ocn_exchange_operation WHERE source_id='{job}'") == 'preview'
            assert sql("SELECT COUNT(*) FROM oc_ocn_exchange_journal JOIN oc_ocn_exchange_operation USING(operation) "
                       f"WHERE source_id='{job}' AND status='pending'") == '2'
            api(ROUTE+'toggle', dict(id=pair_id, **ack))
        api(ROUTE+'delete', dict(id=pair_id, ocn_risk_ack=1))
        print('SCHEDULE late conflict and journal failure roll back the entire batch and confirmation OK', flush=True)

        group = int(sql(f'SELECT user_group_id FROM oc_user WHERE user_id={owner}'))
        where = f'WHERE user_group_id={group}'
        original = sql('SELECT HEX(permission) FROM oc_user_group '+where)
        permissions = json.loads(bytes.fromhex(original))
        permissions['modify'].remove('catalog/product')
        reduced = json.dumps(permissions).encode().hex()
        requests = list(feed.requests)
        try:
            sql(f"UPDATE oc_user_group SET permission=UNHEX('{reduced}') {where}")
            worker(key, expected=1)
        finally:
            sql(f"UPDATE oc_user_group SET permission=UNHEX('{original}') {where}")
        assert item(key)['reason'] == 'error_permission' and feed.requests == requests
        api(ROUTE+'toggle', dict(id=key, **ack))
        api(PROFILE+'save', dict(id=pid, name=name, kind='import', settings=json.dumps(safe | dict(markup='1')), ocn_risk_ack=1))
        worker(key, expected=1)
        assert item(key)['reason'] == 'auto_profile' and feed.requests == requests
        api(ROUTE+'delete', dict(id=key, ocn_risk_ack=1))
        print('SCHEDULE automatic thresholds, consent, history, rollback, permissions and profile pinning OK', flush=True)
