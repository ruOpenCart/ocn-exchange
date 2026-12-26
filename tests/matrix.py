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


def baseline():
    path = ROOT / 'dist/1.0.0' / CANDIDATE.name
    assert sha256(path.read_bytes()).hexdigest() == '5c66e7f2fdcfb2966499371832b720d7e28b779be26f591b62e287eff4dad0fc'
    with zipfile.ZipFile(path) as archive:
        assert json.loads(archive.read('install.json'))['version'] == '1.0.0' and not archive.testzip()
    return path


def digest(web):
    # Ignore generated data, cache, uploads, logs and other runtime storage.
    return {p.relative_to(web): sha256(p.read_bytes()).hexdigest()
            for folder in ('admin', 'catalog', 'system/engine', 'system/library', 'system/config')
            for p in (web / folder).rglob('*') if p.is_file() and p.suffix in ('.php', '.twig', '.js')}


def matrix(platform, peaks, browser, base, token, api, request, sql, upload, module, bench):
    from upgrade_test import prepare, verify
    from catalog_test import cases
    tmp = peaks.parent
    web = tmp / 'upload'
    package = web / 'extension' / CODE
    assert tmp.name.startswith('ocnx-') and (tmp / 'db').resolve() == Path(sql('SELECT @@datadir')).resolve()
    manifest = json.loads((ROOT / 'ocn_exchange.ocmod/install.json').read_bytes())
    candidate = manifest['version']
    assert candidate == '1.0.1' and '1.0.0' in manifest['ocn_schema']['from']
    checksum = sha256(CANDIDATE.read_bytes()).hexdigest()
    print(platform, 'testing', candidate, checksum, flush=True)
    with zipfile.ZipFile(CANDIDATE) as archive:
        kit_version = json.loads(archive.read('system/library/kit/kit.json'))['version']
        assert json.loads(archive.read('install.json')) == manifest and not archive.testzip()
    from platforms import activate
    activate(platform, api, sql, upload, request, browser, base)
    original = digest(web)
    bench(platform + ' baseline', 'common/dashboard')

    def installed(version):
        assert sql("SELECT version FROM oc_extension_install WHERE code='ocn_exchange'") == version
        assert sql("SELECT COUNT(*) FROM oc_event WHERE code='ocn_exchange_ocn_menu'") == '1'
        page = request(ROUTE)
        assert 'form-exchange' in page
        panel = page.split('class="ocn-version"', 1)[1].split('</table>', 1)[0]
        if version == '1.0.0':
            value = re.search(r'<td class="fw-semibold">\s*([^<]+)</td>', panel)
            assert value and value[1].strip() == version
        else:
            rows = dict(re.findall(r'<tr data-component="(\w+)">(.*?)</tr>', unescape(panel), re.S))
            assert {'module', 'kit', 'opencart', 'php'} <= rows.keys()
            assert ('theme' in rows) == (platform != 'core')
            for key, expected, repo, docs in (
                ('module', version, 'ocn-exchange', 'build/exchange'),
                ('kit', kit_version, 'ocn-kit', 'projects/ocn/kit'),
            ):
                row = rows[key]
                assert f'<strong>{expected}</strong>' in row
                assert 'data-bs-toggle="tooltip"' in row
                for url in (f'https://github.com/ruOpenCart/{repo}', f'https://opencart.name/{docs}'):
                    assert f'href="{url}" target="_blank" rel="noopener noreferrer"' in row
            assert 'OCN Kit' in rows['kit'] and 'data-ocn-version-check' in rows['module']
            assert 'data-risk=' in panel
        assert 'data-ocn-version-check' in page
        assert 'https://github.com/ruOpenCart/ocn-exchange/releases' in unescape(page)
        assert ('data-ocn-theme-version' in panel) == (platform != 'core')
        assert request(ROUTE).count('id="menu-ocn"') == 1

    def remove(ident):
        module('exchange', 'uninstall')
        assert not sql("SHOW TABLES LIKE 'oc_ocn_exchange_%'")
        assert not sql("SELECT code FROM oc_event WHERE code='ocn_exchange_ocn_menu'")
        assert not sql("SELECT code FROM oc_setting WHERE code='module_exchange'")
        assert not sql("SELECT user_group_id FROM oc_user_group WHERE permission LIKE '%ocn_exchange%'")
        for action in ('uninstall', 'delete'):
            assert api('marketplace/installer.' + action + '&extension_install_id=' + ident)['success']
        assert ROUTE not in request('common/dashboard')
        assert not package.exists() or not any(package.rglob('*.php'))

    version = '1.0.0'
    archive = baseline()
    if platform == 're' and package.is_dir():
        with zipfile.ZipFile(archive) as z:
            assert all((package / name).read_bytes() == z.read(name) for name in z.namelist())
        ident = sql("SELECT extension_install_id FROM oc_extension_install WHERE code='ocn_exchange'")
        assert ident.isdigit()
        print('Verified bundled Exchange against the published 1.0.0 ZIP', flush=True)
    else:
        ident = upload('exchange', archive)
    if not sql("SELECT extension_id FROM oc_extension WHERE extension='ocn_exchange' AND code='exchange'"):
        module('exchange', 'install')
    installed(version)
    assert api(ROUTE + '.save', dict(status=1, file_days=3, report_days=30, snapshot_days=14))['success']
    state = prepare(api, sql, version)
    # Replace files only. Uninstalling the module here would erase the data being tested.
    with zipfile.ZipFile(CANDIDATE) as z:
        assert json.loads(z.read('install.json'))['version'] == candidate
        assert all((package / name).resolve().is_relative_to(package.resolve()) for name in z.namelist())
        z.extractall(package)
    shutil.copyfile(CANDIDATE, web / 'system/storage/marketplace' / CANDIDATE.name)
    page = request(ROUTE)
    if candidate not in page or 'form-exchange' not in page:
        for log in (web / 'system/storage/logs').glob('*.log'):
            print([line[:160] for line in log.read_text(errors='replace').splitlines() if 'OCN Exchange upgrade' in line])
        raise AssertionError('Upgrade did not complete')
    installed(candidate)
    verify(api, sql, state)
    if platform == 'all':
        from all_packages import functional
        functional(peaks, browser, base, token, api, request, sql)
    remove(ident)
    print(platform, version, 'upgrade, reopen, rollback, uninstall OK', flush=True)

    ident = upload('exchange', CANDIDATE)
    module('exchange', 'install')
    installed(candidate)
    assert api(ROUTE + '.save', dict(status=1, file_days=3, report_days=30, snapshot_days=14))['success']
    bench(platform + ' + Exchange', 'common/dashboard')
    bench(platform + ' editor', ROUTE)
    cases(api, sql, peaks, browser, base, token)
    print('Exchange DB allocated bytes', sql("SELECT SUM(DATA_LENGTH+INDEX_LENGTH) FROM information_schema.TABLES "
          "WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'oc_ocn_exchange_%'"), flush=True)
    remove(ident)
    if platform == 'all':
        from all_packages import check_neighbors
        check_neighbors(sql, request)
    assert original == digest(web), 'Core file changes'
    assert sha256(CANDIDATE.read_bytes()).hexdigest() == checksum, 'Archive changed during run'
    print(platform, candidate, 'clean install, exchange, removal and core checksums OK', flush=True)
