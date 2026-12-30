"""Full catalog smoke and load tests for the isolated clean.py installation."""
import csv
import io
import json
import math
from export_test import xlsx_rows
import os
import statistics
import time

from import_test import IMPORT
from operation_test import OP, check_unconfirmed, complete, confirm, require_ack, rollback


def cases(api, sql, peaks, browser, base, token):
    total = int(os.environ.get('OCN_COUNT', '10000'))
    assert 1 <= total <= 100000
    language = int(sql("SELECT language_id FROM oc_language WHERE code=(SELECT value FROM oc_setting WHERE store_id=0 AND `key`='config_language_catalog')"))
    root = 'OCNX root'
    branch = root + ' > OCNX branch'
    path = branch + ' > OCNX leaf'

    def check(call, mode, columns, body):
        text = ';'.join(columns) + '\n' + body
        preview = call(IMPORT + 'upload', ('catalog.csv', text.encode('utf-8'), {'mode': mode}))
        config = dict(job=preview['job'], revision=preview['revision'], key='model', decimal='.',
                      mode=mode, language_id=language, store_id=0)
        state = call(IMPORT + 'start', config | {'mapping[]': columns})
        identity = dict(job=state['job'], revision=state['revision'])
        while not state['done']:
            next_page = call(IMPORT + 'step', identity)
            assert next_page['processed'] > state['processed']
            state = next_page
        return identity, call(IMPORT + 'results', identity)

    def run(label, count, columns=None, body=None, undo=None):
        samples = {}

        def timed(route, data):
            start = time.perf_counter()
            response = api(route, data)
            samples.setdefault(route, []).append(time.perf_counter() - start)
            return response

        peaks.write_text('')
        queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1])
        start = time.perf_counter()
        if undo:
            plan = rollback(timed, undo)
        else:
            mode = 'categories' if label == 'tree' else 'products'
            identity, result = check(timed, mode, columns, body)
            expected = 'changed' if label == 'update' else 'new'
            assert result['summary'][expected] == count, (label, result['summary'], result['rows'][:1])
            plan = timed(OP + 'preview', dict(identity, skip=0))
        assert plan['total'] == count and not plan['excluded'] and plan['token'], (
            label, plan['total'], plan['excluded'], plan['rows'][:1])
        state = complete(timed, confirm(timed, plan))
        elapsed = time.perf_counter() - start
        assert state['applied'] == count and not state['conflicts'], (label, state['applied'], state['conflicts'])
        queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1]) - queries - 1
        memory = [int(value) / 1048576 for value in peaks.read_text().splitlines()]
        steps = samples[OP + 'step']
        phases = ' '.join('%s=%.3fs' % (key.rsplit('/', 1)[1], sum(times)) for key, times in samples.items())
        print('CATALOG %s %d %s total %.3fs steps %d mean %.1fms p95 %.1fms PHP peak %.1f MiB '
              'write peak %.1f MiB SQL %d' %
              (label, count, phases, elapsed, len(steps), statistics.mean(steps) * 1000,
               sorted(steps)[math.ceil(.95 * len(steps)) - 1] * 1000, max(memory),
               max(memory[-len(steps):]), queries), flush=True)
        return state

    run('tree', 3, ['category_path'], f'{path}\n{branch}\n{root}\n')
    ids = []
    for name in (root, 'OCNX branch', 'OCNX leaf'):
        category = int(sql(f"SELECT category_id FROM oc_category_description WHERE language_id={language} AND name='{name}'"))
        assert int(sql(f'SELECT parent_id FROM oc_category WHERE category_id={category}')) == (ids[-1] if ids else 0)
        ids.append(category)
        assert sql(f'SELECT path_id FROM oc_category_path WHERE category_id={category} ORDER BY level').splitlines() == list(map(str, ids))
    _, invalid = check(api, 'categories', ['category_id', 'parent_id'], f'{ids[0]};{ids[-1]}\n')
    assert invalid['summary']['error'] == 1, invalid['summary']
    assert sql(f'SELECT parent_id FROM oc_category WHERE category_id={ids[0]}') == '0'
    print('Child-first tree, parent chain and cycle rejection OK', flush=True)

    def download(route, fmt):
        with browser.open(base + route + token) as response:
            data = response.read()
        if fmt == 'xlsx':
            return data, list(xlsx_rows(data))
        return data, list(csv.reader(io.StringIO(data.decode('utf-8-sig')), delimiter=';'))

    def export(entity, columns, fmt, **filters):
        opts = dict(entity=entity, format=fmt, language_id=language, store_id=0, **filters)
        route = 'extension/ocn_exchange/export.'
        job = api(route + 'start', opts | {'columns[]': columns})
        while not job['done']:
            job = api(route + 'step', dict(job=job['job']))
        return download(route + 'download&job=' + job['job'], fmt)

    def compare(mode, book, fmt, profile=0, mismatch=False):
        upload = api(IMPORT + 'upload', ('roundtrip.' + fmt, book, dict(mode=mode)))
        config = dict(job=upload['job'], revision=upload['revision'], key='product_id', decimal='.',
                      language_id=language, store_id=0, mode=mode, profile_id=profile)
        assert all(upload['mapping']), upload['mapping']
        state = api(IMPORT + 'start', config | {'mapping[]': upload['mapping']}, mismatch)
        if mismatch:
            return
        identity = dict(job=state['job'], revision=state['revision'])
        assert api(IMPORT + 'step', identity)['done']
        return api(IMPORT + 'results', identity)['summary']

    profile = 'extension/ocn_exchange/profile.'
    original_profiles = api(profile + 'list', {})['profiles']

    def protected_profile(action, data):
        before = api(profile + 'list', {})['profiles']
        require_ack(api, profile + action, data)
        assert api(profile + 'list', {})['profiles'] == before
        api(profile + action, dict(data, ocn_risk_ack=1))

    columns = ['category_id', 'category_path', 'name', 'parent_id', 'parent_path', 'status']
    opts = dict(entity='categories', format='csv', columns=columns, category_id=str(ids[0]), subcategories='1')
    config = dict(kind='export', name='Tree', settings=json.dumps(opts))
    saved = api(profile + 'save', config)['id']
    protected_profile('save', dict(config, id=saved, name='Tree A'))
    api(profile + 'save', dict(config, settings=json.dumps(dict(opts, token='forbidden'))), True)
    assert any(item['id'] == saved and item['name'] == 'Tree A' for item in api(profile + 'list', {})['profiles'])
    for fmt in ('csv', 'xlsx'):
        for mode, width in (('categories', 6), ('products', 21)):
            _, template = download(IMPORT + 'template&mode=' + mode + '&format=' + fmt, fmt)
            assert len(template) == 1 and len(template[0]) == width, template
        book, tree = export('categories', columns, fmt, category_id=ids[0], subcategories=1, profile_id=saved)
        assert len(tree) == 4 and tree[-1][1] == path and tree[-1][4] == branch, tree
        assert compare('categories', book, fmt)['unchanged'] == 3
    import zipfile
    both, _ = download(IMPORT + 'template&mode=products&format=xlsx&book=1', 'xlsx')
    with zipfile.ZipFile(io.BytesIO(both)) as workbook:
        assert b'Prices' in workbook.read('xl/workbook.xml')
        assert 'xl/worksheets/sheet2.xml' in workbook.namelist()
    protected_profile('delete', dict(id=saved))
    assert api(profile + 'list', {})['profiles'] == original_profiles
    headers = dict(mode='categories', format='xlsx', columns=tree[0], mapping=columns)
    saved = api(profile + 'save', dict(kind='import', name='Map', settings=json.dumps(headers)))['id']
    assert compare('categories', book, 'xlsx', saved)['unchanged'] == 3
    headers['columns'][0] = 'Other'
    protected_profile('save', dict(id=saved, kind='import', name='Map', settings=json.dumps(headers)))
    compare('categories', book, 'xlsx', saved, True)
    protected_profile('delete', dict(id=saved))
    assert api(profile + 'list', {})['profiles'] == original_profiles
    print('Profile CRUD, changed headers, XLSX/CSV templates and category export/import OK', flush=True)

    def submit(identity):
        plan = api(OP + 'preview', dict(identity, skip=0))
        assert plan['token'], plan['rows']
        check_unconfirmed(api, sql, plan)
        return complete(api, confirm(api, plan))

    move, result = check(api, 'categories', ['category_id', 'parent_id', 'name'], f'{ids[1]};0;Moved\n')
    assert result['summary']['changed'] == 1
    moved = submit(move)
    leaf = f'SELECT path_id FROM oc_category_path WHERE category_id={ids[2]} ORDER BY level'
    assert sql(leaf).splitlines() == list(map(str, ids[1:]))
    assert submit(dict(rollback=moved['operation']))['applied'] == 1
    assert sql(leaf).splitlines() == list(map(str, ids))
    # Ensure that another import cannot silently take over a parent between preview and write.
    race, _ = check(api, 'categories', ['category_path'], 'Other > Child\nOther\n')
    pending = api(OP + 'preview', race)
    other, _ = check(api, 'categories', ['category_path'], 'Other\n')
    assert submit(other)['applied'] == 1
    assert complete(api, confirm(api, pending))['conflicts'] == 2
    assert sql("SELECT COUNT(*) FROM oc_category_description WHERE name='Child'") == '0'
    print('Subtree move, rollback and concurrent parent creation OK', flush=True)

    def verify(updated=False):
        # Recompute each expected field from the sequence, not the order of generated product IDs.
        title = 'Updated' if updated else 'Original'
        fraction = '0.8765' if updated else '0.1234'
        delta = 100 if updated else 0
        assert int(sql("SELECT COUNT(*) FROM oc_product WHERE model LIKE 'OCNX-%'")) == total
        actual = sql(f"""SELECT COUNT(*), COUNT(DISTINCT p.product_id), COUNT(DISTINCT p.seq)
            FROM (SELECT product_id, model, price, quantity, status, CAST(SUBSTRING(model,6) AS UNSIGNED) AS seq
                  FROM oc_product WHERE model LIKE 'OCNX-%') p
            JOIN oc_product_description d ON d.product_id=p.product_id AND d.language_id={language}
            JOIN oc_product_code s ON s.product_id=p.product_id AND s.code='SKU'
            JOIN oc_product_to_category c ON c.product_id=p.product_id AND c.category_id={ids[-1]}
            JOIN oc_product_to_store st ON st.product_id=p.product_id AND st.store_id=0
            WHERE p.seq BETWEEN 1 AND {total} AND p.model=CONCAT('OCNX-',p.seq)
            AND p.price=p.seq+{fraction} AND p.quantity=p.seq+{delta} AND p.status=0
            AND d.name=CONCAT('{title} ', p.seq) AND s.value=LPAD(p.seq, 12, '0')""")
        assert list(map(int, actual.split())) == [total] * 3, actual

    records = ''.join(f'OCNX-{i};{i:012d};Original {i};{i}.1234;{i};{path}\n' for i in range(1, total + 1))
    created = run('create', total, ['model', 'sku', 'name', 'price', 'quantity', 'category'], records)
    assert not created['can_rollback']
    verify()
    relations = 'CHECKSUM TABLE oc_product_to_category,oc_product_to_store,oc_product_code EXTENDED'
    before = sql(relations)
    assert 'NULL' not in before
    edits = ''.join(f'OCNX-{i};Updated {i};{i}.8765;{i+100};\n' for i in range(1, total + 1))
    updated = run('update', total, ['model', 'name', 'price', 'quantity', 'category'], edits)
    verify(True)
    assert sql(relations) == before
    run('rollback', total, undo=updated['operation'])
    verify()
    assert sql(relations) == before
    product = sql("SELECT product_id FROM oc_product WHERE model='OCNX-1'")
    sql("INSERT INTO oc_download SET download_id=90001, filename='demo.bin',mask='demo',date_added=NOW()")
    linked = run('update', 1, ['model','downloads'], 'OCNX-1;[90001]\n')
    lookup = f'SELECT COUNT(*) FROM oc_product_to_download WHERE product_id={product} AND download_id=90001'
    assert sql(lookup) == '1'
    run('rollback', 1, undo=linked['operation'])
    assert sql(lookup) == '0'
    print('Download assignment and rollback OK', flush=True)
    _, invalid = check(api, 'products', ['model', 'name', 'price', 'quantity', 'sku'],
                       'NoName;;5;2;A1\nNoPrice;A;;2;A2\nCollision;A;1;2;000000000001\n'
                       'NewA;A;1;2;DUPE\nNewB;B;1;2;DUPE\n')
    assert invalid['summary']['error'] == 2 and invalid['summary']['conflict'] == 3, invalid['summary']
    _, bad = check(api, 'products', ['model', 'category'], 'OCNX-1;Unknown > Child\n')
    assert bad['summary']['error'] == 1
    link, _ = check(api, 'products', ['model', 'category', 'status'], f'OCNX-1;{ids[0]};1\n')
    change = submit(link)
    assert change['applied'] == 1
    assert sql(f'SELECT status FROM oc_product WHERE product_id={product}') == '1'
    assert sql(f'SELECT COUNT(*) FROM oc_product_to_category WHERE product_id={product}') == '2'
    assert submit(dict(rollback=change['operation']))['applied'] == 1
    assert sql(f'SELECT status FROM oc_product WHERE product_id={product}') == '0'
    assert sql(f'SELECT category_id FROM oc_product_to_category WHERE product_id={product}') == str(ids[-1])
    print('Mandatory fields, second-key conflicts, category ID, status and link rollback OK', flush=True)
    sql(f"INSERT INTO oc_product_to_category SET product_id={product},category_id={ids[0]}")
    columns = ['product_id', 'model', 'sku', 'name', 'category', 'price', 'quantity', 'status']
    for fmt in ('xlsx', 'csv'):
        book, rows = export('products', columns, fmt, ids=product)
        assert len(rows) == 2 and ' | ' in rows[1][4]
        assert compare('products', book, fmt)['unchanged'] == 1
    sql(f"UPDATE oc_product_description SET name='Newer' WHERE product_id={product}")
    assert compare('products', book, 'csv')['unchanged'] == 1
    assert compare('products', book.replace(b'Original 1', b'Edited'), 'csv')['conflict'] == 1
    print('Multicategory product roundtrip and stale name protection OK', flush=True)
    print('All %d catalog products checked after creation, update and rollback, links preserved' % total, flush=True)
    # Restore the small fixture before the unrelated language installer clones every translation.
    sql("CREATE TABLE catalog_fixture_ids (PRIMARY KEY(product_id)) AS SELECT product_id FROM oc_product WHERE model LIKE 'OCNX-%'")
    for table in ('product_to_category', 'product_to_store', 'product_code', 'product_description', 'product'):
        sql('DELETE t FROM oc_' + table + ' t JOIN catalog_fixture_ids f ON f.product_id=t.product_id')
