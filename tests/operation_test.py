"""Stage 4. Run only from clean.py, on its disposable MariaDB fixture."""
import csv
import io
import json
import math
import statistics
import time
from concurrent.futures import ThreadPoolExecutor

from import_test import IMPORT, validate

OP = 'extension/ocn_exchange/operation.'


def upload(api, rows):
    content = ('ID;Price;Quantity\n' + rows).encode('utf-8')
    return api(IMPORT + 'upload', ('operation.csv', content, {}))


def generated(total):
    # Different prices across rows catch accidental reordering of changes.
    return ''.join(f'{pid};{pid}.1234;{10 + pid % 31}\n' for pid in range(100001, 100001 + total))


def confirm(api, plan):
    return api(OP + 'confirm', dict(operation=plan['operation'], token=plan['token'], confirm=1, ocn_risk_ack=1))


def require_ack(api, route, payload):
    # A generic error (invalid token, ACL, etc.) would not prove that Kit blocked the action.
    assert 'ocn_risk_ack' not in payload
    for data in (payload, dict(payload, ocn_risk_ack=0), dict(payload, ocn_risk_ack='yes')):
        error = api(route, data, True)['error']
        assert error in (
            'Confirm this operation after testing it on a test store.',
            'Подтвердите операцию после проверки на тестовом магазине.',
        ), error


def check_unconfirmed(api, sql, plan):
    require_ack(api, OP + 'confirm', dict(operation=plan['operation'], confirm=1, token=plan['token']))
    assert sql("SELECT state FROM oc_ocn_exchange_operation WHERE operation='" + plan['operation'] + "'") == 'preview'


def step(api, state):
    return api(OP + 'step', dict(operation=state['operation'], processed=state['processed']))


def complete(api, state):
    while state['state'] == 'running':
        result = step(api, state)
        assert state['processed'] < result['processed'] <= state['total']
        assert result['operation'] == state['operation']
        state = result
    assert state['state'] == 'done' and state['processed'] == state['total']
    assert state['applied'] + state['conflicts'] == state['total']
    return state


def rollback(api, operation, skip=0):
    return api(OP + 'preview', dict(rollback=operation, skip=skip))


def report(browser, base, token, state):
    assert state['report'] and state['operation'] in state['report']
    url = base + OP + 'report&operation=' + state['operation'] + token
    with browser.open(url) as reply:
        assert 'attachment' in reply.headers['Content-Disposition']
        raw = reply.read()
    assert raw.startswith(b'\xef\xbb\xbf')
    rows = list(csv.reader(io.StringIO(raw.decode('utf-8-sig')), delimiter=';'))
    assert len(rows) == state['processed'] + 1
    assert len(rows[0]) > 1 and all(len(row) == len(rows[0]) for row in rows)
    return rows[1:]


def links(sql):
    tables = [name for name in sql("SHOW TABLES LIKE 'oc_product%'").splitlines() if name != 'oc_product']
    assert {'oc_product_description', 'oc_product_to_category', 'oc_product_to_store'} <= set(tables)
    checksums = sql('CHECKSUM TABLE ' + ','.join(tables) + ' EXTENDED')
    assert 'NULL' not in checksums and len(checksums.splitlines()) == len(tables)
    return checksums


def verify_catalog(sql, changed, expected_links):
    # Compare all products against the original fixture, including the existing demo products.
    # date_modified may legitimately change on an update or a rollback.
    fields = [row.split()[0] for row in sql('SHOW COLUMNS FROM oc_product').splitlines()]
    unchanged = ' AND '.join('p.' + field + ' <=> b.' + field for field in fields
                             if field not in ['price', 'quantity', 'date_modified'])
    selected = 'b.product_id BETWEEN 100001 AND ' + str(100000 + changed)
    count = sql('SELECT COUNT(*) FROM oc_product p JOIN operation_baseline b USING(product_id) WHERE '
                + unchanged + ' AND p.price=IF(' + selected + ',b.product_id+0.1234,b.price)'
                + ' AND p.quantity=IF(' + selected + ',10+MOD(b.product_id,31),b.quantity)')
    assert count == sql('SELECT COUNT(*) FROM operation_baseline') == sql('SELECT COUNT(*) FROM oc_product')
    assert links(sql) == expected_links


def timed_run(api, sql, peaks, total, source=None):
    # Separate HTTP measurements from fixture setup, report download and catalog assertions.
    kind = 'rollback' if source else 'apply'
    phases = {}

    def timed(route, params):
        begin = time.perf_counter()
        data = api(route, params)
        phases.setdefault(route, []).append(time.perf_counter() - begin)
        return data

    peaks.write_text('')
    queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1])
    begin = time.perf_counter()
    if source:
        plan = rollback(timed, source)
    else:
        identity, result = validate(timed, upload(timed, generated(total)))
        assert result['summary']['changed'] == total
        plan = timed(OP + 'preview', dict(identity, skip=0))
    assert plan['total'] == total and not plan['excluded'] and plan['type'] == kind
    assert plan['token'] and plan['stores'] and len(plan['rows']) == 20
    state = complete(timed, confirm(timed, plan))
    elapsed = time.perf_counter() - begin
    assert state['applied'] == total and not state['conflicts']
    queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1]) - queries - 1
    peak_samples = [int(value) / 1048576 for value in peaks.read_text().splitlines()]
    steps = phases[OP + 'step']
    assert len(steps) == math.ceil(total / 100)
    details = ' '.join('%s=%.3fs' % (key.rsplit('/', 1)[1], sum(times)) for key, times in phases.items())
    print('%s %d %s total %.3fs steps %d mean %.1fms p95 %.1fms peak PHP %.1f MiB SQL %d' %
          (kind.upper(), total, details, elapsed, len(steps), statistics.mean(steps) * 1000,
           sorted(steps)[math.ceil(len(steps) * .95) - 1] * 1000, max(peak_samples), queries), flush=True)
    if len(peak_samples) == sum(map(len, phases.values())):
        # The monitor writes one sample per HTTP request. Steps are the final requests.
        print('  PHP peak for write steps alone %.1f MiB' % max(peak_samples[-len(steps):]), flush=True)
    return state


def confirmation(api, sql, browser, base, token):
    identity, _ = validate(api, upload(api, '100001;15;0\n'))
    api(IMPORT + 'preview', dict(job=identity['job'], sheet=0, header=1))
    api(OP + 'preview', dict(identity, skip=0), True)

    identity, result = validate(api, upload(api, '100001;15;0\n100002;20;-1\n'))
    assert result['summary']['error'] == result['summary']['changed'] == 1
    blocked = api(OP + 'preview', dict(identity, skip=0))
    assert blocked['excluded'] == 1 and not blocked['token']
    api(OP + 'confirm', dict(operation=blocked['operation'], confirm=1, token='', ocn_risk_ack=1), True)
    plan = api(OP + 'preview', dict(identity, skip=1))
    assert plan['total'] == plan['excluded'] == 1 and plan['external'] and plan['token']
    check_unconfirmed(api, sql, plan)
    payload = dict(operation=plan['operation'], confirm=1, token=plan['token'], ocn_risk_ack=1)
    api(OP + 'confirm', payload | dict(confirm=0), True)
    api(OP + 'confirm', payload | dict(token='bad'), True)
    # A dedicated group has access to the editor but cannot apply catalog changes.
    access = ['extension/ocn_exchange/module/exchange', IMPORT[:-1], OP[:-1], 'catalog/product']
    rights = json.dumps(dict(access=access, modify=[]))
    group = int(sql(f"INSERT INTO oc_user_group SET name='Exchange audit',permission='{rights}'; SELECT LAST_INSERT_ID()"))
    sql(f'UPDATE oc_user SET user_group_id={group} WHERE user_id=1')
    try:
        api(OP + 'confirm', payload, True)
    finally:
        sql('UPDATE oc_user SET user_group_id=1 WHERE user_id=1')
        sql(f'DELETE FROM oc_user_group WHERE user_group_id={group}')
    assert sql('SELECT price FROM oc_product WHERE product_id=100001') == '0.0000'
    first = confirm(api, plan)
    again = confirm(api, plan)
    api(IMPORT + 'preview', dict(job=identity['job'], sheet=0, header=1), True)
    assert api(IMPORT + 'results', identity)['summary']['changed'] == 1
    assert first['operation'] == again['operation'] == plan['operation']
    assert first['processed'] == again['processed'] == 0
    state = complete(api, first)
    assert state['applied'] == 1
    assert sql('SELECT price FROM oc_product WHERE product_id=100001') == '15.0000'
    assert sql('SELECT price FROM oc_product WHERE product_id=100002') == '123.4501'
    assert step(api, first)['state'] == 'done'
    assert '100001' in report(browser, base, token, state)[0]
    undo = rollback(api, state['operation'])
    check_unconfirmed(api, sql, undo)
    assert sql('SELECT price FROM oc_product WHERE product_id=100001') == '15.0000'
    undo_state = complete(api, confirm(api, undo))
    assert undo_state['applied'] == 1
    assert '100001' in report(browser, base, token, undo_state)[0]
    api(OP + 'preview', dict(rollback=first['operation'], skip=1), True)


def journal_failure(api, sql):
    identity, _ = validate(api, upload(api, '100010;150;12\n100011;150;12\n'))
    state = confirm(api, api(OP + 'preview', identity))
    op = state['operation']
    sql("CREATE TRIGGER fixture_fail BEFORE UPDATE ON oc_ocn_exchange_journal FOR EACH ROW "
        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Deliberate test failure'")
    try:
        api(OP + 'step', dict(operation=op, processed=0), True)
    finally:
        sql('DROP TRIGGER fixture_fail')
    assert sql("SELECT COUNT(*) FROM oc_product WHERE product_id IN (100010,100011) AND price=123.4501 AND quantity=7") == '2'
    assert sql("SELECT processed FROM oc_ocn_exchange_operation WHERE operation='" + op + "'") == '0'
    assert sql("SELECT COUNT(*) FROM oc_ocn_exchange_journal WHERE operation='" + op + "' AND status='pending'") == '2'
    assert complete(api, state)['applied'] == 2
    assert complete(api, confirm(api, rollback(api, op)))['applied'] == 2
    print('Failed journal write rolls back both products and checkpoint, retry OK', flush=True)


def recovery(api, sql, expected_links):
    identity, _ = validate(api, upload(api, generated(251)))
    plan = api(OP + 'preview', dict(identity, skip=0))
    initial = confirm(api, plan)
    key = dict(operation=initial['operation'])
    step(api, initial)  # Simulate losing the HTTP response after the first commit.
    history = api(OP + 'history', dict(page=1))
    saved = [item for item in history['rows'] if item['operation'] == key['operation']]
    assert len(saved) == 1 and saved[0]['processed'] == 100
    retried = step(api, initial)
    assert retried['processed'] == retried['applied'] == 100
    paused = api(OP + 'pause', key)
    assert paused['state'] == 'paused' and step(api, paused)['processed'] == 100
    verify_catalog(sql, 100, expected_links)
    resumed = api(OP + 'resume', key)
    assert resumed['state'] == 'running' and step(api, resumed)['processed'] == 200
    require_ack(api, OP + 'cancel', key)
    assert sql("SELECT state FROM oc_ocn_exchange_operation WHERE operation='" + key['operation'] + "'") == 'running'
    stopped = api(OP + 'cancel', key | dict(ocn_risk_ack=1))
    assert stopped['state'] == 'cancelled' and stopped['can_rollback']
    assert step(api, stopped)['processed'] == 200
    verify_catalog(sql, 200, expected_links)
    undo = rollback(api, stopped['operation'])
    assert undo['total'] == 200
    assert complete(api, confirm(api, undo))['applied'] == 200


def sale(api, sql, browser, base, token):
    identity, _ = validate(api, upload(api, '100006;42.50;10\n100007;;10\n100008;;10\n100009;12.50;\n'))
    plan = api(OP + 'preview', dict(identity, skip=0))
    state = confirm(api, plan)
    # Synchronize with a separate connection that holds the product lock, like the order model.
    def order():
        sql("START TRANSACTION; UPDATE oc_product SET quantity=quantity-1 WHERE product_id IN (100006,100009); "
            "SELECT GET_LOCK('exchange_order',0); SELECT SLEEP(1); COMMIT; SELECT RELEASE_LOCK('exchange_order')")

    with ThreadPoolExecutor(max_workers=1) as pool:
        future = pool.submit(order)
        for _ in range(30):
            if sql("SELECT IS_USED_LOCK('exchange_order')") != 'NULL':
                break
            time.sleep(.01)
        else:
            raise AssertionError('Order transaction was not observed')
        start = time.perf_counter()
        state = complete(api, state)
        elapsed = time.perf_counter() - start
        future.result()
    assert state['conflicts'] == 1 and state['applied'] == 3
    assert sql('SELECT price,quantity FROM oc_product WHERE product_id=100006') == '123.4501\t6'
    assert sql('SELECT price,quantity FROM oc_product WHERE product_id=100009') == '12.5000\t6'
    assert sql('SELECT COUNT(*) FROM oc_product WHERE product_id IN (100007,100008) AND quantity=10') == '2'
    assert any('100006' in row for row in report(browser, base, token, state))
    sql('UPDATE oc_product SET quantity=quantity-1 WHERE product_id=100007')
    preview = rollback(api, state['operation'])
    assert not preview['token'] and preview['excluded'] >= 1
    undo = rollback(api, state['operation'], skip=1)
    assert undo['total'] == 2
    assert complete(api, confirm(api, undo))['applied'] == 2
    assert sql('SELECT price,quantity FROM oc_product WHERE product_id=100009') == '123.4501\t6'
    assert sql('SELECT quantity FROM oc_product WHERE product_id=100007') == '9'
    assert sql('SELECT quantity FROM oc_product WHERE product_id=100008') == '7'
    print('Concurrent order, conflict report and safe rollback OK (%.3fs with 1s order lock)' % elapsed, flush=True)


def cases(api, sql, browser, base, token, peaks):
    sql('CREATE TABLE operation_baseline LIKE oc_product')
    sql('INSERT INTO operation_baseline SELECT * FROM oc_product')
    expected_links = links(sql)
    confirmation(api, sql, browser, base, token)
    journal_failure(api, sql)
    verify_catalog(sql, 0, expected_links)
    recovery(api, sql, expected_links)
    verify_catalog(sql, 0, expected_links)
    print('Stale plan, confirmation, skip, retry, history, pause, resume, cancel and partial rollback OK', flush=True)
    for total in (1000, 10000):
        state = timed_run(api, sql, peaks, total)
        verify_catalog(sql, total, expected_links)
        timed_run(api, sql, peaks, total, state['operation'])
        verify_catalog(sql, 0, expected_links)
        print('All %d prices and quantities, other fields and related tables verified after apply and rollback' % total, flush=True)
    sale(api, sql, browser, base, token)
    assert links(sql) == expected_links
