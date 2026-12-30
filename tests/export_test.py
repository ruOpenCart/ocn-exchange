"""Exchange assertions for the disposable MariaDB fixture in clean.py."""
import csv
import io
import time
import zipfile
from xml.etree import ElementTree


def xlsx_rows(data):
    with zipfile.ZipFile(io.BytesIO(data)) as book:
        assert book.testzip() is None
        sheet = ElementTree.fromstring(book.read('xl/worksheets/sheet1.xml'))
        assert not sheet.findall('.//{*}f') and not sheet.findall('.//{*}hyperlink')
        strings = ElementTree.fromstring(book.read('xl/sharedStrings.xml')) if 'xl/sharedStrings.xml' in book.namelist() else []
        shared = [''.join(item.itertext()) for item in strings]
        for row in sheet.findall('.//{*}row'):
            values = []
            for cell in row.findall('{*}c'):
                value = cell.findtext('{*}v', '')
                if cell.get('t') == 's' and value:
                    value = shared[int(value)]
                values.append(''.join(cell.itertext()) if cell.get('t') == 'inlineStr' else value)
            yield values


def check_export(api, sql, browser, base, token, peaks, russian=False):
    route = 'extension/ocn_exchange/export.'
    lang = sql("SELECT language_id FROM oc_language WHERE code='en-gb'")
    opts = {'store_id': 0, 'language_id': lang, 'format': 'xlsx',
            'columns[]': ['product_id', 'sku', 'price', 'name', 'quantity', 'model']}

    def fetch(config, total):
        peaks.write_text('')
        before = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1])
        begin = time.perf_counter()
        response = api(route + 'start', config)
        assert response['total'] == total
        job = response['job']
        steps = 0
        while not response['done']:
            response = api(route + 'step', {'job': job})
            steps += 1
            assert steps <= total // 500 + 2
        ready = time.perf_counter()
        assert response['processed'] == total and job in response['download']
        with browser.open(base + route + 'download&job=' + job + token) as reply:
            assert 'attachment' in reply.headers['Content-Disposition']
            data = reply.read()
        elapsed = time.perf_counter() - ready
        queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1]) - before - 1
        peak = max(map(int, peaks.read_text().splitlines())) / 1048576
        print('%s %d rows %d steps %.3fs + %.3fs download %d bytes %.1f MiB PHP %d SQL' %
              (config['format'], total, steps, ready - begin, elapsed, len(data), peak, queries), flush=True)
        assert int(sql("SELECT COUNT(*) FROM oc_ocn_exchange_snapshot WHERE job='" + job + "'")) == total
        if config['format'] == 'xlsx':
            rows = list(xlsx_rows(data))
        else:
            assert data.count(b'\xef\xbb\xbf') == 1
            rows = list(csv.reader(io.StringIO(data.decode('utf-8-sig')), delimiter=';'))
        assert len(rows) == total + 1
        assert all(row[-1] == job for row in rows[1:])
        if total >= 1000:
            from import_test import roundtrip
            roundtrip(api, sql, peaks, config, total, data)
        return job, rows

    for fmt in ['xlsx', 'csv']:
        _, rows = fetch(dict(opts, template=1, format=fmt), 0)
        assert len(rows[0]) == 7
        if russian:
            assert rows[0][:3] == ['ID товара', 'Артикул (SKU)', 'Базовая цена']
    if russian:
        return

    # MariaDB sequence engine. Derive every required product field from a stock demo row.
    sql("CREATE TABLE fixture LIKE oc_product")
    sql("INSERT INTO fixture SELECT * FROM oc_product WHERE product_id=32")
    fields = sql('SHOW COLUMNS FROM fixture').splitlines()
    mapping = {'product_id': '100000+seq', 'master_id': '0', 'model': "CONCAT('TEST-',seq)",
               'price': 'IF(seq=1,0,123.4501)', 'quantity': 'IF(seq=1,0,7)', 'status': '1'}
    select = ','.join(mapping.get(field.split()[0], chr(96) + field.split()[0] + chr(96)) for field in fields)
    sql('INSERT INTO oc_product SELECT ' + select + ' FROM fixture CROSS JOIN seq_1_to_10000')
    sql('INSERT INTO oc_product_to_store SELECT 100000+seq, 0 FROM seq_1_to_10000')
    sql("INSERT INTO oc_product_description (product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword) "
        "SELECT 100000+seq," + lang + ",CONCAT('Item ',seq),'','','','','' FROM seq_1_to_10000")
    sql("INSERT INTO oc_product_code (product_id,code,value) VALUES (100001,'SKU','000000123456789012345678')")
    opts.update(model='TEST-')
    assert api(route + 'count', dict(opts, stock='out'))['total'] == 1
    assert api(route + 'count', dict(opts, stock='in'))['total'] == 9999
    assert api(route + 'count', dict(opts, sku='000000123456789012345678'))['total'] == 1
    assert api(route + 'count', dict(opts, name='Item 9999'))['total'] == 1
    assert api(route + 'count', dict(opts, status='0'))['total'] == 0
    sql('INSERT INTO oc_product_to_category (product_id, category_id) VALUES (100001, 26)')
    assert api(route + 'count', dict(opts, category_id=26))['total'] == 1
    assert api(route + 'count', dict(opts, category_id=20, subcategories=1))['total'] == 1
    assert api(route + 'count', dict(opts, category_id=20))['total'] == 0
    for change in [{'columns[]': ['sku']}, {'columns[]': ['product_id'] * 2}, {'ids': 'abc'}, {'store_id': -1}]:
        api(route + 'start', opts | change, True)
    api(route + 'start', dict(opts, writer='simple'), True)  # legacy XLSX limit
    fetch(opts, 10000)
    one = dict(opts, ids='100001,100002')
    job, rows = fetch(one, 2)
    assert rows[1][1:5] == ['000000123456789012345678', '0.0000', 'Item 1', '0']
    assert rows[2][2] == '123.4501'
    assert api(route + 'step', {'job': job})['processed'] == 2
    sql("UPDATE oc_ocn_exchange_export SET user_id=999 WHERE job='" + job + "'")
    api(route + 'download&job=' + job, None, True)
    api(route + 'step', {'job': job}, True)
    sql("UPDATE oc_ocn_exchange_export SET user_id=1,file_until=UTC_TIMESTAMP() WHERE job='" + job + "'")
    api(route + 'download&job=' + job, None, True)

    first = dict(opts, ids=','.join(str(i) for i in range(100001, 101001)))
    cancel = api(route + 'start', first)['job']
    assert api(route + 'step', dict(job=cancel))['processed'] == 500
    api(route + 'cancel', dict(job=cancel))
    assert sql("SELECT COUNT(*) FROM oc_ocn_exchange_snapshot WHERE job='" + cancel + "'") == '0'
    for fmt in ('xlsx', 'csv'):
        fetch(dict(first, format=fmt), 1000)
    job, rows = fetch(dict(opts, format='csv', decimal=','), 10000)
    assert rows[2][2] == '123,4501' and rows[-1][0] == '110000'
    assert [int(r[0]) for r in rows[1:]] == list(range(100001, 110001))
    sql('UPDATE oc_product SET quantity=6 WHERE product_id=100002')
    assert sql("SELECT price,quantity FROM oc_ocn_exchange_snapshot WHERE product_id=100002 AND job='" + job + "'") == '123.4501\t7'
    from import_test import cases
    cases(api, sql, browser, base, token, job)
    from operation_test import cases as test_operations
    test_operations(api, sql, browser, base, token, peaks)
    for table in ['product_description', 'product_to_store', 'product_to_category', 'product_code', 'product']:
        sql('DELETE FROM oc_' + table + ' WHERE product_id BETWEEN 100001 AND 110000')
    print('Filters, limits, ownership, cancellation, expiry and snapshots OK', flush=True)
