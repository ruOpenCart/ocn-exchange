"""Read-only import checks on the disposable clean.py installation."""
import csv
import io
import time
import zipfile

IMPORT = 'extension/ocn_exchange/import.'


def checksum(sql):
    names = sql("SHOW TABLES LIKE 'oc_product%'").splitlines()
    assert 'oc_product' in names
    digest = sql('CHECKSUM TABLE ' + ','.join(names) + ' EXTENDED')
    assert 'NULL' not in digest
    return digest


def validate(api, preview, key='product_id', decimal='.', mapping=None):
    options = dict(job=preview['job'], revision=preview['revision'], key=key, decimal=decimal)
    options['mapping[]'] = mapping or preview['mapping']
    state = api(IMPORT + 'start', options)
    identity = dict(job=state['job'], revision=state['revision'])
    while not state['done']:
        next_state = api(IMPORT + 'step', identity)
        assert next_state['processed'] > state['processed']
        state = next_state
    return identity, api(IMPORT + 'results', identity)


def roundtrip(api, sql, peaks, config, total, data):
    before = checksum(sql)
    peaks.write_text('')
    queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1])
    start = time.perf_counter()
    fmt = config['format']
    preview = api(IMPORT + 'upload', ('test.' + fmt, data, {}))
    split = time.perf_counter()
    assert preview['total'] == total and len(preview['rows']) == 20
    identity, result = validate(api, preview, decimal=config.get('decimal', '.'))
    end = time.perf_counter()
    queries = int(sql("SHOW GLOBAL STATUS LIKE 'Questions'").split()[-1]) - queries - 1
    peak = max(map(int, peaks.read_text().splitlines())) / 1048576
    print('IMPORT %s %d preview %.3f check %.3f total %.3f PHP %.1f MiB SQL %d' %
          (fmt, total, split-start, end-split, end-start, peak, queries), flush=True)
    assert result['summary']['unchanged'] == total and not result['external'], result['summary']
    assert len(result['rows']) == 50 and result['pages'] == total // 50
    assert api(IMPORT + 'results', identity | dict(page=2))['rows'][0]['number'] == 52
    assert api(IMPORT + 'step', identity)['done']
    assert checksum(sql) == before
    if fmt == 'xlsx':
        multisheet(api, data)


def multisheet(api, data):
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        parts = {name: archive.read(name) for name in archive.namelist()}

    def workbook():
        stream = io.BytesIO()
        with zipfile.ZipFile(stream, 'w', compression=zipfile.ZIP_DEFLATED) as out:
            for name, content in parts.items():
                out.writestr(name, content)
        return 'book.xlsx', stream.getvalue(), {}

    parts['xl/workbook.xml'] = parts['xl/workbook.xml'].replace(
        b'</sheets>', b'<sheet name="Offers" sheetId="2" r:id="offers"/></sheets>')
    parts['xl/_rels/workbook.xml.rels'] = parts['xl/_rels/workbook.xml.rels'].replace(
        b'</Relationships>', b'<Relationship Id="offers" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>')
    parts['[Content_Types].xml'] = parts['[Content_Types].xml'].replace(
        b'</Types>', b'<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>')
    parts['xl/worksheets/sheet2.xml'] = (
        b'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        b'<row r="2"><c r="A2" t="inlineStr"><is><t>ID</t></is></c><c r="B2" t="inlineStr"><is><t>Price</t></is></c></row>'
        b'<row r="4"><c r="A4"><v>100001</v></c><c r="B4"><v>99.1234</v></c></row></sheetData></worksheet>')
    first = api(IMPORT + 'upload', workbook())
    assert first['sheets'][1] == 'Offers'
    second = api(IMPORT + 'preview', dict(job=first['job'], sheet=1, header=2))
    _, result = validate(api, second)
    assert result['rows'][0]['number'] == 4 and result['rows'][0]['after']['price'] == '99.1234'
    parts['xl/worksheets/sheet2.xml'] = parts['xl/worksheets/sheet2.xml'].replace(b'<v>99', b'<f>42</f><v>99')
    api(IMPORT + 'upload', workbook(), True)


def cases(api, sql, browser, base, token, export):
    def upload(text, **params):
        return api(IMPORT + 'upload', ('test.csv', text.encode('utf8'), params))

    sql("INSERT INTO oc_product_code (product_id,code,value) VALUES (100004,'SKU','DOUBLE'),(100005,'SKU','DOUBLE')")
    before = checksum(sql)
    _, result = validate(api, upload('SKU;Quantity\nDOUBLE;1\n'), 'sku')
    assert result['summary']['conflict'] == 1
    preview = api(IMPORT + 'upload', ('text.csv', 'Модель\tЦена\nTEST-1\t0,99\n'.encode('cp1251'),
                                      {'delimiter': 'tab', 'encoding': 'Windows-1251'}))
    _, result = validate(api, preview, 'model', ',')
    assert result['rows'][0]['after']['price'] == '0.9900'
    source = 'ID;Price;Quantity;Export ID\n100002;99.50;7;' + export + '\n'
    preview = upload(source)
    identity, result = validate(api, preview)
    row = result['rows'][0]
    assert row['status'] == 'changed' and row['after'] == dict(price='99.5000', quantity='6')
    _, result = validate(api, upload(source.replace(';7;', ';0;')))
    assert result['summary']['conflict'] == 1
    api(IMPORT + 'start', dict(identity, key='product_id') | {'mapping[]': ['product_id', 'price', 'price', '']}, True)
    preview = upload('notes\nАртикул;Новая цена;Остаток\n000000123456789012345678;12,1234;0\n', header=2)
    assert preview['mapping'] == ['sku', '', 'quantity']
    _, result = validate(api, preview, 'sku', ',', ['sku', 'price', 'quantity'])
    assert result['rows'][0]['after']['price'] == '12.1234' and result['external'] == 1
    _, result = validate(api, upload('Model;Quantity\nTEST-2;0\n'), 'model')
    assert result['rows'][0]['after']['quantity'] == '0'
    preview = upload('ID;Price;Quantity\n100001;;\n100002;0;0\n100003;1.12345;1\n100004;9;-1\n999999;;3\n')
    identity, result = validate(api, preview)
    assert result['summary'] == dict(changed=1, unchanged=1, error=3, skipped=0, conflict=0)
    assert len(api(IMPORT + 'results', identity | dict(status='error'))['rows']) == 3
    with browser.open(base + IMPORT + 'report&job=' + identity['job'] + '&revision=' + identity['revision'] + token) as reply:
        report = list(csv.reader(io.StringIO(reply.read().decode('utf-8-sig')), delimiter=';'))
        assert len(report) == 6 and report[2][4] == '0.0000'
    api(IMPORT + 'preview', dict(job=identity['job'], sheet=0, header=1))
    api(IMPORT + 'results', identity, True)
    text = 'ID;Price\n' + ''.join(f'{i};12\n' for i in range(100001, 100252)) + '100001;20\n'
    identity, result = validate(api, upload(text))
    assert result['summary']['conflict'] == 2 and result['summary']['changed'] == 250
    sql("UPDATE oc_ocn_exchange_import SET user_id=999 WHERE job='" + identity['job'] + "'")
    api(IMPORT + 'results', identity, True)
    api(IMPORT + 'upload', ('bad.xlsx', b'not a zip', {}), True)
    assert checksum(sql) == before
    print('Dry run, mapping, stock race, cross-page duplicates, report and catalog checksums OK', flush=True)
