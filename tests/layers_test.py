"""End-to-end layered stock, offers and translations using one row per parent."""
import csv
import io
import json
import os
import time
from pathlib import Path

from details_test import EXPORT, csv_file
from export_test import xlsx_rows
from import_test import IMPORT
from operation_test import OP, complete, confirm, rollback
from layer_fixture import seed

FIELDS = ['product_id', 'quantity', 'options', 'variants', 'discounts', 'specials', 'translations']


def edit(i, source):
    def encode(obj):
        return json.dumps(obj, ensure_ascii=False, separators=(',', ':'))
    return [200000+i, 90, encode({400000+i: dict(quantity=15, price='6.50')}),
            encode({300000+i: dict(quantity=25, price='115.00')}),
            encode([dict(customer_group_id=1, quantity=3, price='80.00')]),
            encode([dict(customer_group_id=1, price='89.90')]),
            encode({'ru-ru': dict(name=f'Свет {i}'), 'en-gb': dict(name=f'Light {i}')}), source]


def cases(api, sql, peaks, browser, base, token, demo):
    total = 2 if demo else int(os.getenv('OCN_COUNT', '10000'))
    assert 1 <= total <= 10000 and sql('SELECT DATABASE()') == 'exchange_lab'
    en, ru = seed(sql, total)
    print('Layered products', total, 'variants', total, 'languages', en, ru, flush=True)
    scope = dict(store_id=0, language_id=ru)
    config = dict(entity='products', model='LX-', **scope)
    columns = FIELDS + ['export_id']
    assert api(EXPORT+'count', config)['total'] == 0
    assert api(EXPORT+'count', config | {'columns[]': FIELDS})['total'] == total

    def export(fmt, sample=False, expected=total, **filters):
        opts = config | {'columns[]': FIELDS, 'format': fmt}
        opts.update(filters)
        if sample:
            opts['ids'] = '200001'
        task = api(EXPORT+'start', opts)
        job = task['job']
        while not task['done']:
            task = api(EXPORT+'step', dict(job=job))
        with browser.open(base + EXPORT + 'download&job=' + job + token, timeout=20) as response:
            data = response.read()
        rows = list(csv.reader(io.StringIO(data.decode('utf-8-sig')), delimiter=';')) if fmt == 'csv' else list(xlsx_rows(data))
        assert len(rows) == (2 if sample else expected+1) and rows[1][-1] == job
        return job, data, rows

    def check(data, count, status, fmt='csv', fields=columns):
        options = dict(mode='products', **scope)
        info = api(IMPORT+'upload', ('layers.' + fmt, data, options))
        assert info['total'] == count and info['mapping'] == fields, info['mapping']
        state = api(IMPORT+'start', options | {'mapping[]': fields, 'key':'product_id', 'decimal':'.',
                                                'job':info['job'], 'revision':info['revision']})
        ref = dict(job=state['job'], revision=state['revision'])
        while not state['done']:
            state = api(IMPORT+'step', ref)
        report = api(IMPORT+'results', ref)
        assert report['summary'][status] == count, (status, report['summary'], report['rows'][0])
        return ref

    def verify(changed):
        parent, option, variant = (90,15,25) if changed else (100,20,30)
        ru_name, en_name = ('Свет','Light') if changed else ('Лампа','Lamp')
        result = sql(f"""SELECT COUNT(*) FROM oc_product p
            JOIN oc_product c ON c.master_id=p.product_id AND c.product_id=p.product_id+100000
            JOIN oc_product_option_value v ON v.product_id=p.product_id AND v.product_option_value_id=p.product_id+200000
            JOIN oc_product_description r ON r.product_id=p.product_id AND r.language_id={ru}
            JOIN oc_product_description e ON e.product_id=p.product_id AND e.language_id={en}
            WHERE p.model LIKE 'LX-%' AND p.quantity={parent} AND c.quantity={variant} AND v.quantity={option}
            AND c.price={115 if changed else 120} AND v.price={6.5 if changed else 5} AND p.price=100
            AND r.name=CONCAT('{ru_name} ',p.product_id-200000) AND e.name=CONCAT('{en_name} ',p.product_id-200000)""")
        assert int(result) == total, result
        for flag, amount, qty in [(0,80,3),(1,89.9,1)]:
            result = sql(f"""SELECT COUNT(DISTINCT product_id) FROM oc_product_discount WHERE product_id BETWEEN 200001 AND 210000
                AND special={flag} AND price={amount} AND quantity={qty} AND customer_group_id=1""")
            assert int(result) == (total if changed else 0), result
        assert int(sql("SELECT COUNT(*) FROM oc_product_discount WHERE product_id BETWEEN 200001 AND 210000")) == (total*2 if changed else 0)

    verify(False)
    peaks.write_text('')
    if not demo and os.getenv("OCN_LAYERS_XLSX") == "1":
        from layers_xlsx import benchmark
        benchmark(api, sql, peaks, total, config, FIELDS, export, check, edit, verify)
        return
    start = time.perf_counter()
    source, original, rows = export('csv')
    elapsed = time.perf_counter()-start
    print('CSV export %.3fs %d bytes' % (elapsed, len(original)), flush=True)
    assert all(int(row[0]) == 200000+i and row[-1] == source for i,row in enumerate(rows[1:],1))
    data = csv_file(columns, (edit(i, source) for i in range(1,total+1)))
    if demo:
        out = Path(__file__).resolve().parents[1] / 'dist'
        (out/'layers12.csv').write_bytes(b'\xef\xbb\xbf'+data)
        (out/'layers12-original.csv').write_bytes(original)
        return
    start = time.perf_counter()
    ref = check(data,total,'changed')
    split = time.perf_counter()
    plan = api(OP+'preview',ref)
    assert plan['total'] == total and not plan['excluded']
    ready = time.perf_counter()
    verify(False)
    begin = time.perf_counter()
    state = complete(api,confirm(api,plan))
    assert state['applied'] == total and state['conflicts'] == 0
    print('CSV %d bytes check %.3fs plan %.3fs apply %.3fs' % (len(data),split-start,ready-split,time.perf_counter()-begin),flush=True)
    verify(True)
    _, book, _ = export('xlsx', True)
    check(book,1,'unchanged','xlsx')
    start = time.perf_counter()
    undo = complete(api,confirm(api,rollback(api,state['operation'])))
    assert undo['applied'] == total and not undo['conflicts']
    print('Rollback %.3fs peak %.1f MiB' % (time.perf_counter()-start,max(map(int,peaks.read_text().splitlines()))/1048576),flush=True)
    verify(False)
    print('All parent, option, variant, offer and translated values verified',flush=True)
    one = edit(1,source)
    for col, value in [(2,'{"99999":{"quantity":5}}'), (3,'{"300001":{"quantity":-1}}'),
                       (4,'[{"price":"9","customer_group_id":9999}]'),
                       (5,'[{"price":"101","type":"P","customer_group_id":1}]'),
                       (6,'{"xx-xx":{"name":"test"}}'), (7,'')]:
        bad = one.copy()
        bad[col] = value
        check(csv_file(columns,[bad]),1,'skipped' if col==7 else 'error')
    for table, condition in [('product','product_id=200001'),('product','product_id=300001'),
                             ('product_option_value','product_option_value_id=400001')]:
        single = csv_file(columns,[one])
        pending = confirm(api,api(OP+'preview',check(single,1,'changed')))
        sql(f'UPDATE oc_{table} SET quantity=quantity-1 WHERE {condition}')
        conflict = complete(api,pending)
        assert conflict['conflicts']==1 and not conflict['applied']
        check(single,1,'conflict')
        sql(f'UPDATE oc_{table} SET quantity=quantity+1 WHERE {condition}')
        verify(False)
    print('Invalid input, stale export and three concurrent stock changes blocked',flush=True)
    applied = complete(api,confirm(api,api(OP+'preview',check(data,total,'changed'))))
    assert applied['applied'] == total
    pending = confirm(api,rollback(api,applied['operation']))
    sql('UPDATE oc_product_option_value SET quantity=14 WHERE product_option_value_id=400001')
    undo = complete(api,pending)
    assert undo['conflicts']==1 and undo['applied']==total-1, undo
    assert int(sql('SELECT quantity FROM oc_product_option_value WHERE product_option_value_id=400001'))==14
    assert int(sql('SELECT quantity FROM oc_product WHERE product_id=200001'))==90
    assert int(sql('SELECT quantity FROM oc_product WHERE product_id=300001'))==25
    assert int(sql('SELECT COUNT(*) FROM oc_product_discount WHERE product_id BETWEEN 200001 AND 210000'))==2
    print('Rollback preserved concurrent stock and skipped the entire affected product',flush=True)
