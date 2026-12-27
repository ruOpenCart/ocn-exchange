"""HTTP XML/YML round trip. Run only via clean.py --xml on its disposable shop."""
from decimal import Decimal
import json
import os
from pathlib import Path
from time import perf_counter
from xml.etree import ElementTree as ET

from import_test import IMPORT, validate
from operation_test import OP, complete, confirm, rollback
from supplier_test import PROFILE, seed

EXPORT = 'extension/ocn_exchange/export.'
COLUMNS = ['product_id', 'price', 'quantity']


def supplier(api, language, fmt):
    body = (b'<products><product><supplier_sku>001</supplier_sku><price>100.20</price>'
            b'<quantity>12</quantity></product></products>' if fmt == 'xml' else
            b'<yml_catalog><shop><offers><offer id="001"><price>100.20</price>'
            b'<quantity>12</quantity></offer></offers></shop></yml_catalog>')
    scope = dict(mode='products', language_id=language, store_id='0', supplier='1')
    preview = api(IMPORT + 'upload', ('supplier.' + fmt, body, scope))
    mapping = preview['mapping']
    assert mapping == ['supplier_sku', 'price', 'quantity'], preview
    settings = dict(scope, format=fmt, columns=preview['columns'], mapping=mapping,
                    key='supplier_sku', markup='25', rounding='nearest', step='1',
                    sku_map='001=200001', category_map='', sheet='0', header='1',
                    encoding='UTF-8', delimiter=';', decimal='.')
    saved = dict(kind='import', name='Supplier ' + fmt, settings=settings)
    profile = api(PROFILE + 'save', dict(saved, settings=json.dumps(settings)))['id']
    assert dict(saved, id=profile) in api(PROFILE + 'list', {})['profiles']
    config = dict(scope, job=preview['job'], revision=preview['revision'], profile_id=profile,
                  key='supplier_sku', decimal='.')
    state = api(IMPORT + 'start', config | {'mapping[]': mapping})
    ref = dict(job=state['job'], revision=state['revision'])
    assert api(IMPORT + 'step', ref)['done']
    row, = api(IMPORT + 'results', ref)['rows']
    assert row['product_id'] == 200001 and Decimal(row['after']['price']) == 125, row
    print(fmt, 'supplier profile, external SKU and markup OK', flush=True)


def cases(api, sql, peaks, browser, base, token, demo):
    assert peaks.parent.name.startswith('ocnx-') and Path(sql('SELECT @@datadir')).resolve() == (peaks.parent / 'db').resolve()
    total = 2 if demo else int(os.getenv('OCN_COUNT', '10000'))
    seed(sql, total)
    language = sql("SELECT language_id FROM oc_language WHERE code='ru-ru' AND status=1")
    assert language.isdigit()

    def verify(changed=False):
        expected = ('price=product_id-200000+100.1234 AND quantity=10+MOD(product_id,31)'
                    if changed else 'price=75 AND quantity=50')
        count = sql(f'SELECT COUNT(*) FROM oc_product WHERE product_id BETWEEN 200001 AND {200000+total} AND {expected}')
        assert int(count) == total, (changed, count)

    for fmt in ('xml', 'yml'):
        peaks.write_text('')
        options = dict(entity='products', language_id=language, store_id='0', model='SX-', format=fmt)
        start = perf_counter()
        state = api(EXPORT + 'start', options | {'columns[]': COLUMNS})
        assert state['total'] == total
        job = state['job']
        while not state['done']:
            previous = state['processed']
            state = api(EXPORT + 'step', dict(job=job))
            assert state['processed'] > previous
        ready = perf_counter()
        with browser.open(base + EXPORT + 'download&job=' + job + token) as response:
            assert response.headers.get_content_type() == 'application/xml'
            assert '.' + fmt in response.headers['Content-Disposition']
            data = response.read()
        downloaded = perf_counter()
        root = ET.fromstring(data)
        assert root.tag == ('products' if fmt == 'xml' else 'yml_catalog')
        rows = root.findall('product' if fmt == 'xml' else 'shop/offers/offer')
        assert len(rows) == total
        for i, row in enumerate(rows, 1):
            pid = 200000 + i
            assert row.findtext('product_id') == str(pid) and row.findtext('export_id') == job
            if fmt == 'yml':
                assert row.get('id') == str(pid)
            assert Decimal(row.findtext('price')) == 75 and row.findtext('quantity') == '50'
            row.find('price').text = f'{100+i}.1234'
            row.find('quantity').text = str(10 + pid % 31)
        edited = ET.tostring(root, encoding='utf-8', xml_declaration=True)
        if demo:
            folder = Path(__file__).resolve().parents[1] / 'dist'
            (folder / ('original15.' + fmt)).write_bytes(data)
            (folder / ('edited15.' + fmt)).write_bytes(edited)
            continue

        times = dict(export=ready-start, download=downloaded-ready)

        def timed(label, action):
            before = perf_counter()
            result = action()
            times[label] = perf_counter() - before
            print(fmt, label, '%.3fs' % times[label], flush=True)
            return result

        preview = timed('upload', lambda: api(IMPORT + 'upload', ('edited.' + fmt, edited, {})))
        assert preview['total'] == total and len(preview['rows']) == min(total, 20)
        assert list(filter(None, preview['mapping'])) == COLUMNS + ['export_id'], preview['mapping']
        ref, report = timed('check', lambda: validate(api, preview))
        assert report['summary']['changed'] == total and not report['external'], report['summary']
        plan = timed('plan', lambda: api(OP + 'preview', ref))
        assert plan['total'] == total and not plan['excluded']
        verify()
        applied = timed('apply', lambda: complete(api, confirm(api, plan)))
        assert applied['applied'] == total and not applied['conflicts']
        verify(True)
        undo = timed('rollback', lambda: complete(api, confirm(api, rollback(api, applied['operation']))))
        assert undo['applied'] == total and not undo['conflicts']
        verify()
        print(fmt, total, 'export bytes', len(data), 'upload bytes', len(edited),
              {k: round(v, 3) for k, v in times.items()}, 'peak PHP MiB',
              max(map(int, peaks.read_text().splitlines())) / 1048576, flush=True)

    if not demo:
        for fmt in ('xml', 'yml'):
            supplier(api, language, fmt)
        verify()
