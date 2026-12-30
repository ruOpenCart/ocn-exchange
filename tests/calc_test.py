"""Real XLSX edit in an isolated LibreOffice Calc process and HTTP round trip."""
from pathlib import Path
import subprocess
import tempfile

from import_test import IMPORT, validate
from operation_test import OP, complete, confirm, rollback
from upgrade_test import EXPORT, seed

COUNT = 10000


def cases(api, sql, browser, base, token, program):
    first = int(sql('SELECT MAX(product_id)+1 FROM oc_product'))
    seed(sql, 'oc_', first, 'CALC-RC-', COUNT)
    sku = '000000123456789012345678'
    sql(f"UPDATE oc_product_code SET value='{sku}' WHERE product_id={first} AND code='SKU'")
    lang = sql("SELECT language_id FROM oc_language WHERE code='en-gb'")
    opts = dict(model='CALC-RC-', store_id=0, language_id=lang, format='xlsx')
    columns = ['product_id', 'sku', 'price', 'quantity', 'name']
    job = api(EXPORT + 'start', opts | {'columns[]': columns})['job']
    state = api(EXPORT + 'step', dict(job=job))
    while not state['done']:
        state = api(EXPORT + 'step', dict(job=job))
    assert state['total'] == COUNT
    with tempfile.TemporaryDirectory(prefix='ocnx-calc-') as tmp:
        folder = Path(tmp)
        with browser.open(base + EXPORT + 'download&job=' + job + token) as reply:
            (folder / 'export.xlsx').write_bytes(reply.read())
        subprocess.run([program / 'python.exe', Path(__file__).with_name('calc_edit.py'), folder],
                       check=True, timeout=90)
        edited = (folder / 'edited.xlsx').read_bytes()
    upload = api(IMPORT + 'upload', ('edited.xlsx', edited, {}))
    assert upload['rows'][0]['cells'][1] == sku
    identity, results = validate(api, upload)
    assert not results['external'] and results['summary']['changed'] == 1
    assert results['summary']['unchanged'] == COUNT - 1
    plan = api(OP + 'preview', dict(identity, skip=0))
    assert plan['total'] == 1 and not plan['excluded']
    applied = complete(api, confirm(api, plan))
    assert applied['applied'] == 1
    query = f'SELECT price,quantity FROM oc_product WHERE product_id={first}'
    assert sql(query) == '19.9876\t0'
    assert complete(api, confirm(api, rollback(api, applied['operation'])))['applied'] == 1
    assert sql(query) == '10.1234\t7'
    print('LibreOffice Calc: XLSX export, 24-digit SKU, 4 decimals, zero, 9999 unchanged, apply and rollback OK', flush=True)
