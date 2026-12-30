"""Run from clean.py only. All writes target its disposable copy of the shop."""
from hashlib import sha256
from html import unescape
import json
from pathlib import Path
import re
import shutil
import zipfile

ROOT = Path(__file__).resolve().parents[1]
ROUTE = 'extension/ocn_exchange/module/exchange'
CODE = 'ocn_exchange'
CANDIDATE = ROOT / 'dist/ocn_exchange.ocmod.zip'


def baseline(version):
    digests = {
        '1.7.0': '32c50a07926ca8642223c93efdcb22fde891740ffd70fb51468c63b60fada71b',
        '1.6.0': '8ac843df7ec218f77d6b91ded80991538334221db3c450e054c355a6661adbd2',
        '1.5.0': '58903b5e39e4a779d859c8e625f80ebfcca8b7bf7fe0b467130f1d1bfee8e489',
        '1.4.0': '9668ed94e050b113cce5433c33933459fcf45439eaa436a5058551ecb14196c7',
        '1.0.0': '5c66e7f2fdcfb2966499371832b720d7e28b779be26f591b62e287eff4dad0fc',
        '1.3.0': '60852abe4ce987aff12097e6c914454d83e2eed33d864bdec709476b9cc1888f',
        '1.2.0': '7cea331b2f1e25cfac0a5a5cffbde1fb598a3513e317cce8839a5266cfada356',
        '1.1.0': '89c7a87f2737e6097cf36960342bb9a0ba192ff87776a282b72ab1fd3c5269d9',
        '1.0.1': 'e14de013516cbde2b476cc48aa6047387e6f187829fb875894af091773f9bdf2',
    }
    path = ROOT / 'dist' / version / CANDIDATE.name
    assert sha256(path.read_bytes()).hexdigest() == digests[version]
    with zipfile.ZipFile(path) as archive:
        assert json.loads(archive.read('install.json'))['version'] == version and not archive.testzip()
    return path


def digest(web):
    # Ignore generated data, cache, uploads, logs and other runtime storage.
    return {p.relative_to(web): sha256(p.read_bytes()).hexdigest()
            for folder in ('admin', 'catalog', 'system/engine', 'system/library', 'system/config')
            for p in (web / folder).rglob('*') if p.is_file() and p.suffix in ('.php', '.twig', '.js')}


def matrix(platform, peaks, browser, base, token, api, request, sql, upload, module, bench, schedule_php=None, xml=False):
    from upgrade_test import prepare, verify, verify_schema
    from catalog_test import cases
    tmp = peaks.parent
    web = tmp / 'upload'
    package = web / 'extension' / CODE
    assert tmp.name.startswith('ocnx-') and (tmp / 'db').resolve() == Path(sql('SELECT @@datadir')).resolve()
    manifest = json.loads((ROOT / 'ocn_exchange.ocmod/install.json').read_bytes())
    candidate = manifest['version']
    version = '1.7.0'
    assert candidate.split('-', 1)[0] == '1.8.0' and version in manifest['ocn_schema']['from']
    checksum = sha256(CANDIDATE.read_bytes()).hexdigest()
    print(platform, 'testing', candidate, checksum, flush=True)
    with zipfile.ZipFile(CANDIDATE) as archive:
        kits = {candidate: json.loads(archive.read('system/library/kit/kit.json'))['version']}
        assert json.loads(archive.read('install.json')) == manifest and not archive.testzip()
    archive = baseline(version)
    with zipfile.ZipFile(archive) as z:
        kits[version] = json.loads(z.read('system/library/kit/kit.json'))['version']
    from platforms import activate
    activate(platform, api, sql, upload, request, browser, base)
    original = digest(web)
    bench(platform + ' baseline', 'common/dashboard')

    def installed(version, locale=None):
        assert sql("SELECT version FROM oc_extension_install WHERE code='ocn_exchange'") == version
        assert sql("SELECT COUNT(*) FROM oc_event WHERE code='ocn_exchange_ocn_menu'") == '1'
        page = request(ROUTE)
        assert 'form-exchange' in page
        panel = page.split('class="ocn-version"', 1)[1].split('</table>', 1)[0]
        if locale:
            label, warning = ('Документация', 'Вы используете это ПО на свой страх и риск. Автор не несёт никакой ответственности') if locale == 'ru-ru' else (
                'Documentation', 'You use this software at your own risk. The author accepts no liability whatsoever.')
            assert label in panel and warning in unescape(page), locale
            assert '<option value="xml">XML</option>' in page and '<option value="yml">YML</option>' in page
        if version == '1.0.0':
            value = re.search(r'<td class="fw-semibold">\s*([^<]+)</td>', panel)
            assert value and value[1].strip() == version
        else:
            rows = dict(re.findall(r'<tr data-component="(\w+)">(.*?)</tr>', unescape(panel), re.S))
            assert {'module', 'kit', 'opencart', 'php'} <= rows.keys()
            assert ('theme' in rows) == (platform != 'core')
            for key, expected, repo, docs in (
                ('module', version, 'ocn-exchange', 'build/exchange'),
                ('kit', kits[version], 'ocn-kit', 'projects/ocn/kit'),
            ):
                row = rows[key]
                assert f'<strong>{expected}</strong>' in row
                assert 'data-bs-toggle="tooltip"' in row
                for url in (f'https://github.com/ruOpenCart/{repo}', f'https://opencart.name/{docs}'):
                    assert f'href="{url}" target="_blank" rel="noopener noreferrer"' in row
            assert 'OCN Kit' in rows['kit'] and 'data-ocn-version-check' in rows['module']
            assert ('<small>' in rows['module'].split('</td>', 1)[0]) == ('-' in version)
            assert 'data-risk=' in panel
        assert 'data-ocn-version-check' in page
        assert 'https://github.com/ruOpenCart/ocn-exchange/releases' in unescape(page)
        assert ('data-ocn-theme-version' in panel) == (platform != 'core')
        assert request(ROUTE).count('id="menu-ocn"') == 1

    def remove(ident):
        if platform == 're':
            assert api('extension/module.uninstall&extension=ocn_exchange&code=exchange',
                       dict(ocn_risk_ack=1, ocn_keep=0))['success']
        else:
            module('exchange', 'uninstall')
        assert not sql("SHOW TABLES LIKE 'oc_ocn_exchange_%'")
        assert not sql("SELECT code FROM oc_event WHERE code='ocn_exchange_ocn_menu'")
        assert not sql("SELECT code FROM oc_setting WHERE code='module_exchange'")
        assert not sql("SELECT user_group_id FROM oc_user_group WHERE permission LIKE '%ocn_exchange%'")
        for action in ('uninstall', 'delete'):
            assert api('marketplace/installer.' + action + '&extension_install_id=' + ident,
                       dict(ocn_risk_ack=1, ocn_keep=0) if platform == 're' else None)['success']
        assert ROUTE not in request('common/dashboard')
        assert not package.exists() or not any(package.rglob('*.php'))

    def replace_files(path, expected):
        # Keep the existing installation, settings and journals on both upgrade hops.
        with zipfile.ZipFile(path) as z:
            assert json.loads(z.read('install.json'))['version'] == expected
            assert all((package / name).resolve().is_relative_to(package.resolve()) for name in z.namelist())
            z.extractall(package)
        shutil.copyfile(path, web / 'system/storage/marketplace' / path.name)
        page = request(ROUTE)
        if expected not in page or 'form-exchange' not in page:
            for log in (web / 'system/storage/logs').glob('*.log'):
                print([line[:160] for line in log.read_text(errors='replace').splitlines() if 'OCN Exchange upgrade' in line])
            raise AssertionError('Upgrade did not complete')
        installed(expected)

    if platform == 're' and package.is_dir():
        bundled = json.loads((package / 'install.json').read_bytes())['version']
        with zipfile.ZipFile(baseline(bundled)) as z:
            kits[bundled] = json.loads(z.read('system/library/kit/kit.json'))['version']
            assert all((package / name).read_bytes() == z.read(name) for name in z.namelist())
        ident = sql("SELECT extension_install_id FROM oc_extension_install WHERE code='ocn_exchange'")
        assert ident.isdigit()
        if not sql("SELECT extension_id FROM oc_extension WHERE extension='ocn_exchange' AND code='exchange'"):
            module('exchange', 'install')
        installed(bundled)
        if bundled != version:
            replace_files(archive, version)
        print('Verified bundled Exchange', bundled, 'baseline', version, flush=True)
    else:
        ident = upload('exchange', archive)
        module('exchange', 'install')
        installed(version)
    assert api(ROUTE + '.save', dict(status=1, file_days=3, report_days=30, snapshot_days=14))['success']
    state = prepare(api, sql, version)
    replace_files(CANDIDATE, candidate)
    verify(api, sql, state)
    if platform == 'all':
        from all_packages import functional
        functional(peaks, browser, base, token, api, request, sql)
    remove(ident)
    print(platform, version, 'upgrade, reopen, rollback, uninstall OK', flush=True)

    ident = upload('exchange', CANDIDATE)
    module('exchange', 'install')
    installed(candidate)
    verify_schema(sql, 'oc_')
    assert api(ROUTE + '.save', dict(status=1, file_days=3, report_days=30, snapshot_days=14))['success']
    from flow_accept import smoke
    smoke(api, request, sql)
    bench(platform + ' + Exchange', 'common/dashboard')
    bench(platform + ' editor', ROUTE)
    cases(api, sql, peaks, browser, base, token)
    if platform in ('ai', 're'):
        if platform == 'ai':
            upload('language_russian', ROOT.parent / 'language/dist/ocn_language_russian.ocmod.zip')
            assert api('extension/language.install&extension=ocn_language_russian&code=russian')['success']
        else:
            print('RE languages before bilingual test', sql("SELECT code,status FROM oc_language"), flush=True)
            if not sql("SELECT language_id FROM oc_language WHERE code='en-gb'"):
                sql("INSERT INTO oc_language (name,code,locale,extension,sort_order,status) VALUES ('English','en-gb','en_GB.UTF-8','',2,1)")
            else:
                sql("UPDATE oc_language SET status=1 WHERE code='en-gb'")
        import os
        if xml:
            from multistore_test import cases as multistore
            from xml_test import cases as scenario
            language = sql("SELECT value FROM oc_setting WHERE store_id=0 AND `key`='config_language_admin'")
            try:
                for locale in ('en-gb', 'ru-ru'):
                    sql(f"UPDATE oc_setting SET value='{locale}' WHERE store_id=0 AND `key`='config_language_admin'")
                    installed(candidate, locale)
                    print(platform, locale, 'format options, version links and risk warning OK', flush=True)
            finally:
                sql(f"UPDATE oc_setting SET value='{language}' WHERE store_id=0 AND `key`='config_language_admin'")
            multistore(api, sql, browser, base, token, xml=True)
            scenario(api, sql, peaks, browser, base, token, False)
        elif schedule_php:
            from schedule_test import cases as schedule
            schedule(api, sql, peaks, browser, base, token, schedule_php, False)
        else:
            if os.getenv('OCN_SUPPLIER_MATRIX') == '1':
                from supplier_test import cases as scenario
            else:
                from layers_test import cases as scenario
            scenario(api, sql, peaks, browser, base, token, False)
    print('Exchange DB allocated bytes', sql("SELECT SUM(DATA_LENGTH+INDEX_LENGTH) FROM information_schema.TABLES "
          "WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'oc_ocn_exchange_%'"), flush=True)
    remove(ident)
    if platform == 'all':
        from all_packages import check_neighbors
        check_neighbors(sql, request)
    assert original == digest(web), 'Core file changes'
    assert sha256(CANDIDATE.read_bytes()).hexdigest() == checksum, 'Archive changed during run'
    print(platform, candidate, 'clean install, exchange, removal and core checksums OK', flush=True)
