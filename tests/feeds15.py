"""Disposable HTTPS/SFTP supplier checks: clean.py DB_BIN PHP_DIR --schedule --xml.
Install asyncssh into a test-only Python environment. No dependencies in the module.
"""
import asyncio
from contextlib import contextmanager
from decimal import Decimal
import json
import os
from pathlib import Path
import secrets
import subprocess
import threading
import time

import asyncssh
from import_test import IMPORT
from schedule_test import HOST, ROUTE, services
from supplier_test import PROFILE, MAPPING, seed


def credentials():
    os.environ.update(OCN_EXCHANGE_LAB_ORIGIN='sftp://' + HOST, OCN_EXCHANGE_LAB_USER='reader',
                      OCN_EXCHANGE_LAB_PASSWORD=secrets.token_hex(20))


@contextmanager
def sftp(tmp, files):
    root = tmp / 'feed'
    root.mkdir()
    for name, data in files.items():
        (root / name.lstrip('/')).write_bytes(data)
    key = asyncssh.generate_private_key('ssh-ed25519')
    reads = []

    class Auth(asyncssh.SSHServer):
        def password_auth_supported(self):
            return True

        def validate_password(self, user, password):
            return user == 'reader' and password == os.environ['OCN_EXCHANGE_LAB_PASSWORD']

    class Prices(asyncssh.SFTPServer):
        def open(self, path, flags, attrs):
            if path.decode() not in files or flags != asyncssh.FXF_READ:
                raise asyncssh.SFTPPermissionDenied('read only')
            reads.append(path.decode())
            return super().open(path, flags, attrs)

    loop = asyncio.new_event_loop()
    server = loop.run_until_complete(asyncssh.listen('127.0.0.1', int(os.environ['OCN_WORKER_PORT']), server_factory=Auth, server_host_keys=[key],
        sftp_factory=lambda channel: Prices(channel, chroot=os.fsencode(root)), sftp_version=3))
    thread = threading.Thread(target=loop.run_forever, daemon=True)
    thread.start()
    try:
        yield server.get_port(), key.get_fingerprint(), reads
    finally:
        loop.call_soon_threadsafe(loop.stop)
        thread.join()
        server.close()
        loop.run_until_complete(server.wait_closed())
        loop.close()


def cases(api, sql, peaks, browser, base, token, php, demo, wait=input):
    tmp = peaks.parent
    assert tmp.name.startswith('ocnx-') and Path(sql('SELECT @@datadir')).resolve() == (tmp / 'db').resolve()
    seed(sql, 2)
    language = sql("SELECT language_id FROM oc_language WHERE code='ru-ru' AND status=1")
    system = tmp / 'upload/extension/ocn_exchange/system'
    jobs = tmp / 'upload/system/storage/ocn_exchange/schedules'
    cli = php + ['-d', 'curl.cainfo=' + str(tmp/'lab.pem'), system/'schedule.php']
    columns = ['supplier_sku', 'price', 'quantity', 'supplier_category']
    files = {}
    for fmt in ('xml', 'yml'):
        yml = fmt == 'yml'
        rows = []
        for i in (1, 2):
            start = f'<offer id="00{i}">' if yml else f'<product><supplier_sku>00{i}</supplier_sku>'
            end = '<categoryId>7</categoryId></offer>' if yml else '<supplier_category>7</supplier_category></product>'
            rows.append(start + f'<price>{100+i}.20</price><quantity>{10+i}</quantity>' + end)
        data = ''.join(rows)
        files['/prices.'+fmt] = (f'<yml_catalog><shop><offers>{data}</offers></shop></yml_catalog>'
                                  if yml else f'<products>{data}</products>').encode()

    def new(profile, url, pin=''):
        info = dict(profile_id=profile, url=url, pin=pin, secret='LAB' if pin else '', interval=60, email=0)
        entries = api(ROUTE+'save', info)['schedules']
        return next(row['id'] for row in entries if row['url'] == url)

    def read(ident):
        return next(row for row in api(ROUTE+'list', {})['schedules'] if row['id'] == ident)

    def run(*args, expected=0):
        out = subprocess.run(cli + list(args), cwd=tmp, capture_output=True, timeout=120)
        print('CLI', out.returncode, out.stdout[:150], out.stderr[:150], flush=True)
        assert out.returncode == expected
        assert not list(jobs.glob('*.part'))

    with sftp(tmp, files | {'/wrong.yml': files['/prices.yml']}) as (port, pin, reads), services(tmp, system/'library/source.php', php, port) as (feed, smtp):
        feed.files.update(files)
        scheduled = {}
        for protocol in ('https', 'sftp'):
            for fmt in ('xml', 'yml'):
                markup = 25 if protocol == 'https' else 10
                settings = dict(mode='products', store_id='0', language_id=language, supplier='1', format=fmt,
                                markup=str(markup), rounding='nearest', step='1', key='supplier_sku', mapping=MAPPING,
                                encoding='UTF-8', delimiter=';', decimal='.', sheet='0', header='1', columns=columns,
                                sku_map='001=200001\n002=200002', category_map='7=18')
                profile = api(PROFILE+'save', dict(kind='import', name=protocol.upper()+' · '+fmt.upper(),
                                                   settings=json.dumps(settings)))['id']
                url = protocol+'://'+HOST+'/prices.'+fmt
                ident = new(profile, url, pin if protocol == 'sftp' else '')
                scheduled[ident] = (protocol, fmt)
                path = jobs / (ident+'.json')
                state = json.loads(path.read_bytes())
                path.write_text(json.dumps(state | {'next': int(time.time())-1}), encoding='utf8')
        run()
        reports = set()
        for ident, (protocol, fmt) in scheduled.items():
            row = read(ident)
            print(protocol, fmt, row['status'], row.get('message'), row.get('rows'), flush=True)
            assert row['status'] == 'ok' and row['rows'] == 2 and not row['issues'], row
            result = api(IMPORT+'results', dict(job=row['job'], revision=row['revision']))
            assert result['summary']['changed'] == 2
            reports.add(row['job'])
            for i, item in enumerate(result['rows'], 1):
                assert item['product_id'] == 200000+i
                assert Decimal(item['after']['price']) == (126 if protocol == 'https' else 110)+i
                assert int(item['after']['quantity']) == 10+i
        assert len(reports) == 4
        run()
        assert sorted(reads) == sorted(feed.requests) == sorted(files), (reads, feed.requests)
        bad = new(profile, 'sftp://'+HOST+'/wrong.yml', asyncssh.generate_private_key('ssh-ed25519').get_fingerprint())
        run('--run='+bad, expected=1)
        assert read(bad)['status'] == 'error' and not read(bad).get('job') and len(reads) == 2
        api(ROUTE+'delete', dict(id=bad, ocn_risk_ack='1'))
        assert sql("SELECT COUNT(*) FROM oc_product WHERE product_id IN (200001,200002) AND price=75 AND quantity=50") == '2'
        print('Four independent reports, no repeat, invalid host key rejected, catalog unchanged', flush=True)
        if demo:
            print('http://127.0.0.1:4140/admin/ (tester)', flush=True)
            wait('Stop demo')
