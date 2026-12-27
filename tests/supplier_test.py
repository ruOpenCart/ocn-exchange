"""Supplier profiles, matching and stock protection in clean.py's disposable shop."""
from decimal import Decimal
import json
import os
from pathlib import Path
import time

from details_test import csv_file
from layers_xlsx import updated
from export_test import xlsx_rows
from import_test import IMPORT
from operation_test import OP, complete, confirm, rollback

PROFILE = 'extension/ocn_exchange/profile.'
NAME = 'Север · техника'
HEADERS = ['Артикул поставщика', 'Закупочная цена', 'Остаток', 'Категория поставщика']
MAPPING = ['supplier_sku', 'price', 'quantity', 'category']
PATHS = ['Техника > Настольные ПК', 'Техника > Ноутбуки']


def seed(sql, total):
    assert 1 <= total <= 10000 and sql('SELECT DATABASE()') == 'exchange_lab'
    scope = f'product_id BETWEEN 200001 AND {200000 + total}'
    tables = ('product', 'product_description', 'product_to_store', 'product_to_category',
              'product_code', 'product_option_value', 'product_discount')
    assert not sql(' UNION ALL '.join(f'SELECT 1 FROM oc_{t} WHERE {scope}' for t in tables) + ' LIMIT 1')
    assert not sql("SELECT 1 FROM oc_product WHERE model LIKE 'SX-%' OR master_id BETWEEN 200001 AND 210000")
    assert sql('SELECT COUNT(*) FROM oc_category_to_store WHERE store_id=0 AND category_id IN (18,20,25)') == '3'
    assert sql('SELECT COUNT(*) FROM oc_product WHERE product_id=28') == '1'
    columns = [row.split()[0] for row in sql('SHOW COLUMNS FROM oc_product').splitlines()]
    fields = ','.join(f'`{key}`' for key in columns)
    values = dict(product_id='200000+n', model="CONCAT('SX-',n)", quantity='50', price='75.0000',
                  status='0', subtract='1', master_id='0', variant="''", override="''", image="''",
                  date_added='NOW()', date_modified='NOW()')
    expressions = ','.join(values.get(key, f'p.`{key}`') for key in columns)
    digits = '(' + ' UNION ALL '.join(f'SELECT {i} AS d' for i in range(10)) + ')'
    num = '1+a.d+10*b.d+100*c.d+1000*d.d'
    sql(f"""CREATE TEMPORARY TABLE sx_rows (n INT PRIMARY KEY) ENGINE=InnoDB;
        INSERT INTO sx_rows SELECT {num} FROM {digits} a CROSS JOIN {digits} b
            CROSS JOIN {digits} c CROSS JOIN {digits} d WHERE {num}<={total};
        START TRANSACTION;
        INSERT INTO oc_product ({fields}) SELECT {expressions}
            FROM oc_product p CROSS JOIN sx_rows WHERE p.product_id=28 ORDER BY n;
        INSERT INTO oc_product_to_store (product_id,store_id) SELECT 200000+n,0 FROM sx_rows;
        INSERT INTO oc_product_to_category (product_id,category_id) SELECT 200000+n,25 FROM sx_rows;
        INSERT INTO oc_product_code (product_id,code,value) SELECT 200000+n,'SKU',CONCAT('LOCAL-',n) FROM sx_rows;
        INSERT INTO oc_product_description
            (product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword)
            SELECT 200000+n,language_id,CONCAT(IF(code='ru-ru','Техника ','Device '),n),'','',
                CONCAT('SX-',n),'','' FROM sx_rows CROSS JOIN oc_language;
        COMMIT""")


def cases(api, sql, peaks, browser, base, token, demo):
    assert peaks.parent.name.startswith('ocnx-') and Path(sql('SELECT @@datadir')).resolve() == (peaks.parent / 'db').resolve()
    total = 2 if demo else int(os.getenv('OCN_COUNT', '10000'))
    seed(sql, total)
    language = sql("SELECT language_id FROM oc_language WHERE code='ru-ru' AND status=1")
    assert language.isdigit()
    scope = dict(mode='products', store_id='0', language_id=language)
    rules = dict(supplier='1', markup='25', rounding='nearest', step='1',
                 sku_map='\n'.join(f'EXT-{i:03d}={200000+i}' for i in range(1, total+1)),
                 category_map=f'{PATHS[1]}=18\n{PATHS[0]}=20')
    settings = dict(scope, **rules, key='supplier_sku', columns=HEADERS, mapping=MAPPING,
                    format='csv', encoding='UTF-8', delimiter=';', decimal='.', sheet='0', header='1')
    profile = api(PROFILE+'save', dict(name=NAME, kind='import', settings=json.dumps(settings, ensure_ascii=False)))['id']
    saved = next(item for item in api(PROFILE+'list', {})['profiles'] if item['id'] == profile)
    assert saved['name'] == NAME and saved['kind'] == 'import'
    for key, value in settings.items():
        assert saved['settings'][key] == value, key

    def record(i):
        return [f'EXT-{i:03d}', f'{100+i}.20', 10+i, PATHS[i % 2]]

    def file(rows):
        return b'\xef\xbb\xbf' + csv_file(HEADERS, rows)

    data = file(record(i) for i in range(1, total+1))
    print('Supplier profile', NAME, 'saved and reloaded,', total, 'products, CSV', len(data), 'bytes', flush=True)
    if demo:
        (Path(__file__).resolve().parents[1] / 'dist/supplier13.csv').write_bytes(data)
        return

    def verify(changed=False, first_stock=50):
        # Independent SQL DECIMAL arithmetic, old links preserved, no internal SKU substitutions.
        n = '(p.product_id-200000)'
        price = f'ROUND((100.20+{n})*1.25,0)' if changed else '75.0000'
        stock = f'10+{n}' if changed else f'IF(p.product_id=200001,{first_stock},50)'
        cats = f"IF(MOD({n},2)=1,'18,25','20,25')" if changed else "'25'"
        where = f'product_id BETWEEN 200001 AND {200000+total}'
        matches = sql(f"""SELECT COUNT(*) FROM oc_product p JOIN
            (SELECT product_id,GROUP_CONCAT(category_id ORDER BY category_id) cats
             FROM oc_product_to_category WHERE {where} GROUP BY product_id) c USING(product_id)
            JOIN (SELECT product_id,GROUP_CONCAT(value) sku FROM oc_product_code
             WHERE {where} AND code='SKU' GROUP BY product_id) s USING(product_id)
            WHERE p.price={price} AND p.quantity={stock} AND c.cats={cats}
            AND p.model=CONCAT('SX-',{n}) AND s.sku=CONCAT('LOCAL-',{n}) AND p.status=0""")
        assert int(matches) == total, (changed, first_stock, matches, total)

    def upload(content):
        preview = api(IMPORT+'upload', ('supplier13.csv', content, dict(scope, supplier='1')))
        assert preview['columns'] == HEADERS and preview['mapping'] == MAPPING, preview['mapping']
        return dict(job=preview['job'], revision=preview['revision'])

    def check(preview, expected, count, inline=None, store='0'):
        config = dict(scope | {'store_id': store}, **preview, decimal='.', key='supplier_sku', supplier='1')
        config.update(dict(profile_id=profile) if inline is None else inline)
        state = api(IMPORT+'start', config | {'mapping[]': MAPPING})
        ref = dict(job=state['job'], revision=state['revision'])
        while not state['done']:
            previous = state['processed']
            state = api(IMPORT+'step', ref)
            assert state['processed'] > previous
        result = api(IMPORT+'results', ref)
        assert result['summary'][expected] == count and sum(result['summary'].values()) == count, (
            expected, result['summary'], result['rows'][:1])
        return ref, result['rows'][0]

    verify()
    if os.getenv('OCN_SUPPLIER_XLSX') == '1':
        with browser.open(base + IMPORT + 'template&mode=products&supplier=1&format=xlsx' + token) as response:
            book = response.read()
        header, = xlsx_rows(book)
        assert len(header) == 4
        workbook_settings = dict(settings, format='xlsx', columns=header)
        profile = api(PROFILE+'save', dict(name=NAME+' XLSX', kind='import',
                      settings=json.dumps(workbook_settings, ensure_ascii=False)))['id']
        operations = []
        times = {}
        def timed(label, fn):
            start = time.perf_counter()
            result = fn()
            times[label] = times.get(label, 0) + time.perf_counter() - start
            return result
        peaks.write_text('')
        size = 0
        for offset in range(0, total, 5000):
            count = min(5000, total-offset)
            sample = updated(book, (record(i+1) for i in range(offset, offset+count)))
            size += len(sample)
            preview = timed('upload', lambda: api(IMPORT+'upload', ('supplier.xlsx', sample, dict(scope, supplier='1'))))
            assert preview['mapping'] == MAPPING and preview['total'] == count
            ref, first = timed('check', lambda: check(dict(job=preview['job'], revision=preview['revision']), 'changed', count))
            assert first['product_id'] == 200001+offset
            plan = timed('plan', lambda: api(OP+'preview', ref))
            assert plan['total'] == count and not plan['excluded']
            applied = timed('apply', lambda: complete(api, confirm(api, plan)))
            assert applied['applied'] == count and not applied['conflicts']
            operations.append(applied['operation'])
            print('Applied XLSX', offset+count, times, flush=True)
        verify(True)
        for operation in reversed(operations):
            undo = timed('rollback', lambda: complete(api, confirm(api, rollback(api, operation))))
            assert undo['applied'] == undo['total'] and not undo['conflicts']
        verify()
        print('SUPPLIER XLSX', total, size, times, 'peak MiB',
              max(map(int, peaks.read_text().splitlines()))/1048576, flush=True)
        return
    peaks.write_text('')
    t0 = time.perf_counter()
    preview = upload(data)
    t1 = time.perf_counter()
    ref, first = check(preview, 'changed', total)
    t2 = time.perf_counter()
    assert first['product_id'] == 200001 and Decimal(first['after']['price']) == 127, first
    plan = api(OP+'preview', ref)
    t3 = time.perf_counter()
    assert plan['total'] == total and not plan['excluded'] and plan['token']
    verify()
    start = time.perf_counter()
    applied = complete(api, confirm(api, plan))
    elapsed = time.perf_counter() - start
    assert applied['applied'] == total and not applied['conflicts']
    verify(True)
    print('SUPPLIER CSV upload %.3fs check %.3fs plan %.3fs apply %.3fs' % (t1-t0, t2-t1, t3-t2, elapsed), flush=True)
    start = time.perf_counter()
    undo = complete(api, confirm(api, rollback(api, applied['operation'])))
    elapsed = time.perf_counter() - start
    assert undo['applied'] == total and not undo['conflicts']
    verify()
    print('SUPPLIER rollback %.3fs peak %.1f MiB, all rows verified' %
          (elapsed, max(map(int, peaks.read_text().splitlines()))/1048576), flush=True)

    with browser.open(base + IMPORT + 'template&mode=products&supplier=1&format=xlsx' + token) as response:
        book = response.read()
    header, = xlsx_rows(book)
    assert len(header) == 4
    sample = updated(book, [record(1)])
    loaded = api(IMPORT+'upload', ('supplier.xlsx', sample, dict(scope, supplier='1')))
    assert loaded['mapping'] == MAPPING, loaded
    ident, row = check(dict(job=loaded['job'], revision=loaded['revision']), 'changed', 1, rules)
    assert Decimal(row['after']['price']) == 127
    print('Supplier XLSX template, mapping and comparison OK', flush=True)
    one = record(1)
    plain = api(IMPORT+'upload', ('ordinary.csv', file([one]), scope))
    assert plain['mapping'][0:2] == ['', ''] and not plain['mapping'][3]
    # A saved profile may not silently use altered pricing or another scope.
    for changes in [dict(markup='50'), dict(store_id='1')]:
        args = dict(scope, **upload(file([one])), key='supplier_sku', supplier='1', profile_id=profile)
        api(IMPORT+'start', args | changes | {'mapping[]': MAPPING}, True)
    for overrides in [dict(sku_map='X=1\nX=2'), dict(category_map='A>B=18\nA > B=20'), dict(step='0')]:
        api(PROFILE+'save', dict(name='Invalid', kind='import', settings=json.dumps(settings | overrides)), True)
    check(upload(file([one, one])), 'conflict', 2)
    for col, invalid in [(0, 'UNKNOWN'), (0, 'LOCAL-1'), (0, '200001'), (1, '-1'), (3, 'Other > Ноутбуки'), (3, '18')]:
        bad = one.copy()
        bad[col] = invalid
        check(upload(file([bad])), 'error', 1)
    single = file([one])
    if os.getenv('OCN_SUPPLIER_ACCEPT') == '1':
        from order12 import checkout, enable
        assert total >= 2
        def save(name, config):
            return api(PROFILE+'save', dict(name=name, kind='import', settings=json.dumps(config)))['id']

        def apply(ref):
            return complete(api, confirm(api, api(OP+'preview', ref)))

        def inspect(product, price, stock, categories):
            actual = sql(f"""SELECT price,quantity,(SELECT GROUP_CONCAT(category_id ORDER BY category_id)
                FROM oc_product_to_category WHERE product_id={product}) FROM oc_product WHERE product_id={product}""")
            assert actual.split() == [price, str(stock), categories], actual

        south = settings | dict(markup='10', rounding='down', step='5', sku_map='EXT-001=200002',
                                category_map=f'{PATHS[1]}=20')
        other = save('South', south)
        assert other != profile
        ref_a, a = check(upload(single), 'changed', 1)
        ref_b, b = check(upload(single), 'changed', 1, dict(profile_id=other))
        assert a['product_id'] == 200001 and Decimal(a['after']['price']) == 127
        assert b['product_id'] == 200002 and Decimal(b['after']['price']) == 110
        check(upload(file([record(2)])), 'error', 1, dict(profile_id=other))
        for ref in (ref_b, ref_a):
            result = apply(ref)
            assert result['applied'] == 1
        inspect(200001, '127.0000', 11, '18,25')
        inspect(200002, '110.0000', 11, '20,25')
        undo = complete(api, confirm(api, rollback(api, result['operation'])))
        assert undo['applied'] == 1
        inspect(200001, '75.0000', 50, '25')
        inspect(200002, '110.0000', 11, '20,25')
        remaining = api(PROFILE+'delete', dict(id=other, ocn_risk_ack=1))['profiles']
        assert not any(p['id'] == other for p in remaining) and saved in remaining
        print('Two independent suppliers, same SKU and path, reverse apply, isolated rollback and deletion OK', flush=True)

        store = sql("INSERT INTO oc_store SET name='South',url='https://south.invalid/'; SELECT LAST_INSERT_ID()")
        sql(f"INSERT INTO oc_product_to_store VALUES (200001,{store});"
            f"INSERT INTO oc_category_to_store (category_id,store_id) VALUES (25,{store})")
        local = save('Branch', settings | dict(store_id=store))
        def branch(status):
            preview = api(IMPORT+'upload', ('branch.csv', single, scope | dict(store_id=store, supplier='1')))
            ref = dict(job=preview['job'], revision=preview['revision'])
            return check(ref, status, 1, dict(profile_id=local), store)[0]
        branch('error')
        sql(f"INSERT INTO oc_category_to_store (category_id,store_id) VALUES (18,{store})")
        sql(f"DELETE FROM oc_product_to_store WHERE store_id={store} AND product_id=200001")
        branch('error')
        sql(f"INSERT INTO oc_product_to_store (product_id,store_id) VALUES (200001,{store})")
        result = apply(branch('changed'))
        assert result['applied'] == 1
        inspect(200001, '127.0000', 11, '18,25')
        assert sql('SELECT GROUP_CONCAT(store_id ORDER BY store_id) FROM oc_product_to_store WHERE product_id=200001') == '0,'+store
        assert complete(api, confirm(api, rollback(api, result['operation'])))['applied'] == 1
        inspect(200001, '75.0000', 50, '25')
        print('Store-specific category and product restrictions, global price, membership and undo OK', flush=True)

        enable(sql)
        def plan():
            ref, _ = check(upload(single), 'changed', 1)
            return confirm(api, api(OP+'preview', ref))
        pending = plan()
        checkout(base, sql, simple=True)
        assert complete(api, pending)['conflicts'] == 1
        inspect(200001, '75.0000', 49, '25')
        applied = complete(api, plan())
        assert applied['applied'] == 1
        pending = confirm(api, rollback(api, applied['operation']))
        checkout(base, sql, simple=True)
        assert complete(api, pending)['conflicts'] == 1
        inspect(200001, '127.0000', 10, '18,25')
        print('Two storefront orders protected against pending supplier write and rollback', flush=True)
        return
    fractional = file([[one[0], '101.10', one[2], one[3]]])
    for rounding, price in [('down', '126.25'), ('up', '126.50'), ('nearest', '126.50')]:
        _, row = check(upload(fractional), 'changed', 1, dict(rules, rounding=rounding, step='0.25'))
        assert Decimal(row['after']['price']) == Decimal(price), row
    ref, _ = check(upload(single), 'changed', 1)
    pending = confirm(api, api(OP+'preview', ref))
    sql('UPDATE oc_product SET quantity=quantity-1 WHERE product_id=200001')
    result = complete(api, pending)
    assert result['conflicts'] == 1 and not result['applied']
    verify(first_stock=49)
    print('SUPPLIER duplicates, unknown keys, bad prices, category paths, rounding and concurrent stock OK', flush=True)
