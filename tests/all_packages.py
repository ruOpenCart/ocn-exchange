"""All local OCN packages in the same disposable original OpenCart shop."""
import json
from pathlib import Path
from zipfile import ZipFile

OCN = Path(__file__).resolve().parents[2]
EXPECTED = set("""admin backup benefits captcha_yandex cdek collections currency_cbr
feedback filters footer language_russian menu_builder metrika pochta popular privacy
promotions quick_order restock search security seo slider theme_ai_simple updater wall yml""".split())
ROUTE = 'extension/ocn_exchange/module/exchange'


def install_neighbors(api, sql, upload, request):
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    packages = {}
    for source in OCN.glob('*/*.ocmod/install.json'):
        meta = json.loads(source.read_text('utf-8-sig'))
        name = meta['code'].removeprefix('ocn_')
        if name == 'exchange':
            continue
        path = source.parents[1] / ('dist' if name != 'backup' else '.') / (meta['code'] + '.ocmod.zip')
        with ZipFile(path) as z:
            assert json.loads(z.read('install.json'))['version'] == meta['version'], name
            assert not z.testzip()
        packages[name] = (meta, path)
    assert packages.keys() == EXPECTED, packages.keys() ^ EXPECTED
    for name in ['language_russian', *sorted(EXPECTED - {'language_russian', 'theme_ai_simple'})]:
        meta, path = packages[name]
        print('Installing', name, meta['version'], flush=True)
        upload(name, path)
        route = meta['ocn'].get('menu', {}).get('route') or {
            'language_russian': 'language/russian', 'updater': 'other/updater'}[name]
        kind, code = route.split('/')[-2:]
        assert api(f'extension/{kind}.install&extension=ocn_{name}&code={code}')['success']
    check_neighbors(sql, request)


def check_neighbors(sql, request):
    rows = sql("SELECT extension,type,code FROM oc_extension WHERE LEFT(extension,4)='ocn_' "
               "AND extension!='ocn_exchange' ORDER BY extension").splitlines()
    assert {row.split()[0][4:] for row in rows} == EXPECTED, rows
    for row in rows:
        package, kind, code = row.split()
        if kind == 'language':
            continue
        page = request(f'extension/{package}/{kind}/{code}')
        # "Warning:" also appears in editor validation strings. PHP diagnostics are checked in the log.
        assert 'common/logout' in page and '</html>' in page and 'fatal error' not in page.lower(), package
    print('All 27 neighbors registered, admin routes OK', flush=True)


def functional(peaks, browser, base, token, api, request, sql):
    from export_test import check_export
    from multistore_test import cases as stores
    check_neighbors(sql, request)
    assert sql("SELECT COUNT(DISTINCT extension) FROM oc_extension WHERE LEFT(extension,4)='ocn_'") == '28'
    assert request('common/dashboard').count('id="menu-ocn"') == 1
    check_export(api, sql, browser, base, token, peaks)
    stores(api, sql, browser, base, token)
    api('common/language.save', dict(code='ru-ru'))
    assert 'Импорт и экспорт' in request(ROUTE)
    check_export(api, sql, browser, base, token, peaks, russian=True)
    api('common/language.save', dict(code='en-gb'))
    print('Exchange with all OCN packages: RU, EN, multistore, export, import and operations OK', flush=True)
