"""Exchange 1.1 product details on the disposable OpenCart 4.1.0.4 shop (clean.py --details)."""
import csv
import io
import json
import math
import os
import time

from export_test import xlsx_rows
from import_test import IMPORT, checksum
from operation_test import OP, complete, confirm, rollback

EXPORT = 'extension/ocn_exchange/export.'
FIELDS = ['image', 'images', 'attributes', 'manufacturer', 'meta_title', 'meta_description',
          'meta_keyword', 'seo_keyword']


def csv_file(columns, rows):
    stream = io.StringIO()
    writer = csv.writer(stream, delimiter=';')
    writer.writerow(columns)
    writer.writerows(rows)
    return stream.getvalue().encode('utf-8')


def cases(api, sql, peaks, browser, base, token):
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    total = int(os.environ.get('OCN_COUNT', '10000'))
    assert 1 <= total <= 10000
    language = int(sql("SELECT language_id FROM oc_language WHERE code='en-gb'"))
    scope = dict(mode='products', language_id=language, store_id=0)
    assert sql("SELECT COUNT(*) FROM oc_product WHERE model LIKE 'DX-%'") == '0'
    assert sql("SELECT COUNT(*) FROM oc_manufacturer m JOIN oc_manufacturer_to_store s USING(manufacturer_id) "
               "WHERE s.store_id=0 AND m.name IN ('HTC','Sony')") == '2'
    assert sql(f"SELECT COUNT(*) FROM oc_attribute_description WHERE language_id={language} AND attribute_id IN (1,2)") == '2'
    images = [f'catalog/demo/hp_{n}.jpg' for n in (1, 2, 3)]
    assert all((peaks.parent / 'upload/image' / image).is_file() for image in images)

    def fields(i, changed=False):
        tag = ('b' if changed else 'a') + str(i)
        main, one, two = reversed(images) if changed else images
        attributes = json.dumps({'1': tag, '2': str(i)}, separators=(',', ':'))
        return [main, one + ' | ' + two, attributes, 'Sony' if changed else 'HTC',
                'T' + tag, 'D' + tag, 'K' + tag, 'dx-' + tag]

    def check(data, columns, count, expected=None, fmt='csv', call=api, own=False):
        upload = call(IMPORT + 'upload', ('fields.' + fmt, data, scope))
        assert upload['total'] == count, upload['total']
        if own:
            assert upload['mapping'] == columns, (upload['columns'], upload['mapping'])
        config = dict(scope, job=upload['job'], revision=upload['revision'], decimal='.',
                      key='product_id' if 'product_id' in columns else 'model')
        state = call(IMPORT + 'start', config | {'mapping[]': columns})
        identity = dict(job=state['job'], revision=state['revision'])
        while not state['done']:
            previous = state['processed']
            state = call(IMPORT + 'step', identity)
            assert state['processed'] > previous
        result = call(IMPORT + 'results', identity)
        assert sum(result['summary'].values()) == count
        if expected:
            assert result['summary'][expected] == count, (expected, result['summary'], result['rows'][:1])
        return identity, result

    def run(label, columns=None, records=None, undo=None):
        data = csv_file(columns, records) if undo is None else b''
        samples = {}

        def timed(route, payload):
            start = time.perf_counter()
            response = api(route, payload)
            samples.setdefault(route, []).append(time.perf_counter() - start)
            return response

        peaks.write_text('')
        queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1])
        start = time.perf_counter()
        if undo is None:
            identity, result = check(data, columns, total, 'new' if label == 'create' else 'changed', call=timed)
            assert all(key in result['rows'][0]['after'] for key in FIELDS), result['rows'][0]
            plan = timed(OP + 'preview', identity)
        else:
            plan = rollback(timed, undo)
        assert plan['total'] == total and not plan['excluded'] and plan['token'], plan['rows'][:1]
        state = complete(timed, confirm(timed, plan))
        elapsed = time.perf_counter() - start
        assert state['applied'] == total and not state['conflicts'], state
        queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1]) - queries - 1
        phases = ' '.join('%s=%.3fs' % (k.rsplit('/', 1)[1], sum(v)) for k, v in samples.items())
        steps = samples[OP + 'step']
        memory = max(map(int, peaks.read_text().splitlines())) / 1048576
        print('DETAILS %s %d CSV %d bytes %s total %.3fs steps %d p95 %.1fms PHP peak %.1f MiB SQL %d' %
              (label, total, len(data), phases, elapsed, len(steps),
               sorted(steps)[math.ceil(.95 * len(steps)) - 1] * 1000, memory, queries), flush=True)
        return state['operation']

    def verify(changed=False, first_quantity=8):
        # Compare the actual relationships and their order, not just the summary returned by the API.
        rows = sql(f"""SELECT p.product_id,p.model,d.name,p.price,p.quantity,p.status,p.image,
            g.images,a.attrs,m.name,d.meta_title,d.meta_description,d.meta_keyword,u.keyword
            FROM oc_product p JOIN oc_product_description d ON d.product_id=p.product_id AND d.language_id={language}
            JOIN oc_product_to_store s ON s.product_id=p.product_id AND s.store_id=0
            JOIN oc_manufacturer m ON m.manufacturer_id=p.manufacturer_id
            JOIN (SELECT product_id,GROUP_CONCAT(image ORDER BY sort_order,product_image_id SEPARATOR ' | ') images
                  FROM oc_product_image GROUP BY product_id) g ON g.product_id=p.product_id
            JOIN (SELECT product_id,GROUP_CONCAT(CONCAT(attribute_id,':',text) ORDER BY attribute_id) attrs
                  FROM oc_product_attribute WHERE language_id={language} GROUP BY product_id) a ON a.product_id=p.product_id
            JOIN oc_seo_url u ON CAST(u.value AS UNSIGNED)=p.product_id AND u.`key`='product_id'
                 AND u.language_id={language} AND u.store_id=0
            WHERE p.model LIKE 'DX-%'""").splitlines()
        assert len(rows) == total, len(rows)
        ids = {}
        for row in rows:
            pid, model, *actual = row.split('\t')
            i = int(model[3:])
            assert 1 <= i <= total and i not in ids
            ids[i] = pid
            expected = fields(i, changed)
            expected[2] = ','.join(f'{key}:{value}' for key, value in json.loads(expected[2]).items())
            quantity = str(first_quantity) if i == 1 else '8'
            assert actual == [f'N{i}', '7.5000', quantity, '0', *expected], (model, actual, expected)
        return ids

    ids_range = range(1, total + 1)
    run('create', ['model', 'name', 'price', 'quantity', *FIELDS],
        ([f'DX-{i}', f'N{i}', '7.5', 8, *fields(i)] for i in ids_range))
    ids = verify()
    updated = run('update', ['model', *FIELDS], ([f'DX-{i}', *fields(i, True)] for i in ids_range))
    assert verify(True) == ids
    run('rollback', undo=updated)
    assert verify() == ids
    print('All product fields, two attributes, ordered gallery and SEO URLs verified after each phase', flush=True)

    def digest():
        return checksum(sql), sql('CHECKSUM TABLE oc_seo_url EXTENDED')

    before = digest()
    # Keep XLSX below the package cell limit even on the 10,000-product fixture.
    columns = ['product_id', *FIELDS]
    for fmt in ('xlsx', 'csv'):
        size = 1000 if fmt == 'xlsx' else total
        peaks.write_text('')
        download = validation = 0
        for offset in range(0, total, size):
            sample = {ids[i]: i for i in range(offset + 1, min(total, offset + size) + 1)}
            filters = dict(ids=','.join(sample)) if fmt == 'xlsx' else dict(model='DX-')
            start = time.perf_counter()
            config = dict(entity='products', language_id=language, store_id=0, format=fmt, **filters)
            state = api(EXPORT + 'start', config | {'columns[]': columns})
            job = state['job']
            while not state['done']:
                state = api(EXPORT + 'step', dict(job=job))
            with browser.open(base + EXPORT + 'download&job=' + job + token, timeout=20) as reply:
                data = reply.read()
            split = time.perf_counter()
            rows = list(xlsx_rows(data)) if fmt == 'xlsx' else list(csv.reader(io.StringIO(data.decode('utf-8-sig')), delimiter=';'))
            assert len(rows) == len(sample) + 1 and {r[0] for r in rows[1:]} == set(sample)
            for pid, *values, source in rows[1:]:
                expected = fields(sample[pid])
                assert source == job and json.loads(values[2]) == json.loads(expected[2])
                assert values[:2] == expected[:2] and values[3:] == expected[3:], values
            check(data, columns + ['export_id'], len(sample), 'unchanged', fmt, own=True)
            print('Validated', fmt, offset + len(sample), 'rows', flush=True)
            download += split - start
            validation += time.perf_counter() - split
        peak = max(map(int, peaks.read_text().splitlines())) / 1048576
        print('DETAILS %s %d in %d files export %.3fs roundtrip %.3fs unchanged PHP peak %.1f MiB' %
              (fmt, total, math.ceil(total / size), download, validation, peak), flush=True)

    pid = ids[1]
    for key, value in [('image', 'catalog/demo/missing-dx.jpg'), ('image', 'https://example.invalid/image.jpg'),
                       ('image', 'catalog/../config.php'), ('images', images[1] + ' | catalog/demo/missing-dx.jpg'),
                       ('attributes', '{bad'), ('attributes', '{"2147483647":"missing"}'),
                       ('manufacturer', 'DX Unknown'), ('seo_keyword', 'https://example.invalid/dx'),
                       ('seo_keyword', 'htc-touch-hd')]:
        mapping = ['product_id', key]
        identity, result = check(csv_file(mapping, [[pid, value]]), mapping, 1)
        row = result['rows'][0]
        assert row['status'] in ('error', 'conflict') and row['reason'], (key, value, row)
        route = IMPORT + 'report&job=' + identity['job'] + '&revision=' + identity['revision']
        with browser.open(base + route + token, timeout=20) as reply:
            report = list(csv.reader(io.StringIO(reply.read().decode('utf-8-sig')), delimiter=';'))
        assert len(report) == 2 and report[1][1] == pid and row['reason'] in report[1][-1], report
    assert before == digest()
    print('Missing references, invalid paths, malformed attributes, SEO collision and CSV diagnostics OK', flush=True)

    # Empty cells must leave all existing details intact, including the gallery and URL.
    mapping = ['product_id', 'quantity', *FIELDS]
    identity, _ = check(csv_file(mapping, [[pid, 9, *([''] * len(FIELDS))]]), mapping, 1, 'changed')
    with browser.open(base + IMPORT + 'report&job=' + identity['job'] + '&revision=' + identity['revision'] + token, timeout=20) as reply:
        report = list(csv.reader(io.StringIO(reply.read().decode('utf-8-sig')), delimiter=';'))
    assert len(report[1][-3].split(' | ')) == len(FIELDS), report
    if total >= 2:
        keys = ['product_id', 'seo_keyword']
        check(csv_file(keys, [[pid, 'dx-duplicate'], [ids[2], 'dx-duplicate']]), keys, 2, 'conflict')
    change = complete(api, confirm(api, api(OP + 'preview', identity)))
    assert change['applied'] == 1 and verify(first_quantity=9) == ids
    assert complete(api, confirm(api, rollback(api, change['operation'])))['applied'] == 1
    assert verify() == ids

    # Simulate a manual edit between confirmation and writing the first batch.
    mapping = ['product_id', 'meta_title', 'manufacturer']
    identity, _ = check(csv_file(mapping, [[pid, 'From file', 'Sony']]), mapping, 1, 'changed')
    pending = confirm(api, api(OP + 'preview', identity))
    where = f'product_id={pid} AND language_id={language}'
    sql(f"UPDATE oc_product_description SET meta_title='From editor' WHERE {where}")
    conflict = complete(api, pending)
    assert conflict['conflicts'] == 1 and conflict['applied'] == 0
    assert sql(f"SELECT meta_title FROM oc_product_description WHERE {where}") == 'From editor'
    assert sql(f"SELECT name FROM oc_product JOIN oc_manufacturer USING(manufacturer_id) WHERE product_id={pid}") == 'HTC'
    # The last CSV is the original snapshot. An unchanged cell is skipped, an edited cell must conflict.
    check(data, columns + ['export_id'], len(sample), 'unchanged', own=True)
    stale = next(r for r in rows[1:] if r[0] == pid)
    stale[columns.index('meta_title')] = 'From stale file'
    check(csv_file(rows[0], [stale]), columns + ['export_id'], 1, 'conflict', own=True)
    assert sql(f"SELECT meta_title FROM oc_product_description WHERE {where}") == 'From editor'
    print('Empty cells, concurrent edit and stale export protection OK', flush=True)
