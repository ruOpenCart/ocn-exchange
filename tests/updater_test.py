"""Offline HTTP integration with OCN Updater. Only for clean.py's disposable shop."""
from hashlib import sha256
import json
from pathlib import Path
import re
import zipfile

from check_package import check
from matrix import ROOT, CODE, ROUTE, CANDIDATE, baseline, digest
from upgrade_test import prepare, verify, verify_schema

CENTER = 'extension/ocn_updater/other/updater'
TARGET = '1.1.0'
UPDATER = ROOT.parent / 'updater/dist/ocn_updater.ocmod.zip'


def fixture(tmp):
    # The release channel accepts only stable SemVer. Never publish this test ZIP.
    check(ROOT, allow_prerelease=True)
    path = tmp / CANDIDATE.name
    with zipfile.ZipFile(CANDIDATE) as src:
        version = json.loads(src.read('install.json'))['version']
        assert version.split('-')[0] == TARGET
        if version == TARGET:
            path.write_bytes(CANDIDATE.read_bytes())
        else:
            with zipfile.ZipFile(path, 'w') as dst:
                for item in src.infolist():
                    data = src.read(item)
                    if item.filename == 'install.json':
                        assert data.count(version.encode()) == 1
                        data = data.replace(version.encode(), TARGET.encode())
                    dst.writestr(item, data)
    checksum = sha256(path.read_bytes()).hexdigest()
    print('Local release fixture', version, '=>', TARGET, checksum, flush=True)
    return version, path, checksum


def serve(tmp, version, path, checksum):
    url = f'https://github.com/ruOpenCart/ocn-exchange/releases/download/v{version}/{path.name}'
    metadata = dict(tag_name='v' + version, prerelease='-' in version, draft=False, assets=[dict(
        name=path.name, state='uploaded', browser_download_url=url, size=path.stat().st_size,
        digest='sha256:' + checksum)])
    (tmp / 'release.json').write_text(json.dumps(metadata), encoding='utf8')


# Intercept only Github::request in the installed temporary copy. Keep the real
# URL, release and digest checks, controller, forms, migration and recovery code.
TRANSPORT = r"""
        $dir = dirname(__DIR__, 5);
        if ($url === 'https://api.github.com/repos/ruOpenCart/ocn-exchange/releases/latest' && !$file) {
            return file_get_contents($dir . '/release.json');
        }
        if ($file && $url === 'https://github.com/ruOpenCart/ocn-exchange/releases/download/v1.1.0/ocn_exchange.ocmod.zip') {
            $data = file_get_contents($dir . '/ocn_exchange.ocmod.zip');
            if (fwrite($file, $data) === strlen($data)) return '';
        }
        throw new \RuntimeException('network');
"""


def cases(peaks, browser, base, token, api, request, sql, upload, module):
    tmp = peaks.parent
    assert tmp.name.startswith('ocnx-') and (tmp / 'db').resolve() == Path(sql('SELECT @@datadir')).resolve()
    assert sql('SELECT DATABASE()') == 'exchange_lab' and base.startswith('http://127.0.0.1:')
    web = tmp / 'upload'
    original = digest(web)
    old = baseline('1.0.1')
    version, new, checksum = fixture(tmp)
    assert sha256(UPDATER.read_bytes()).hexdigest() == Path(str(UPDATER) + '.sha256').read_text().split()[0]
    upload('exchange', old)
    module('exchange', 'install')
    assert 'form-exchange' in request(ROUTE)
    state = prepare(api, sql, '1.0.1')
    upload('updater', UPDATER)
    assert api('extension/other.install&extension=ocn_updater&code=updater')['success']
    source = web / 'extension/ocn_updater/system/library/github.php'
    assert source.resolve().is_relative_to(web.resolve()) and not source.is_symlink()
    original_php = source.read_bytes()
    marker = b'private function request(string $url, $file = null): string {'
    assert original_php.count(marker) == 1
    print('OCN Updater', json.loads((source.parents[2] / 'install.json').read_bytes())['version'], flush=True)

    def row(page):
        item = re.search(r'<tr [^>]*data-component="ocn_exchange"[^>]*>(.*?)</tr>', page, re.S)
        assert item, 'No Exchange row in Update Center'
        return item[1]

    def post(action, page='', confirmed=True):
        data = dict(code=CODE)
        if action != 'refresh':
            form = re.search(fr'<form [^>]*data-action="{action}"[^>]*>(.*?)</form>', row(page), re.S)
            assert form, 'Missing action ' + action
            data['revision'] = re.search(r'name="revision" value="([a-f0-9]{64})"', form[1])[1]
            if confirmed and action != 'preview':
                data['confirm'] = 1
        response = request(CENTER + '.' + action, data)
        notices = re.findall(r'<div class="alert alert-(?:success|danger)" role="alert">([^<>]+)</div>', response)
        print('Updater', action, notices, flush=True)
        return response

    def installed(path, expected):
        assert sql("SELECT version FROM oc_extension_install WHERE code='ocn_exchange' AND status=1") == expected
        assert sql("SELECT value FROM oc_setting WHERE store_id=0 AND `key`='config_maintenance'") == '0'
        assert (web / 'system/storage/marketplace' / path.name).read_bytes() == path.read_bytes()
        package = web / 'extension' / CODE
        with zipfile.ZipFile(path) as z:
            assert {p.relative_to(package).as_posix() for p in package.rglob('*') if p.is_file()} == set(z.namelist())
            assert all((package / name).read_bytes() == z.read(name) for name in z.namelist())
        assert not sql("SELECT code FROM oc_ocn_snapshots WHERE slot='pending'")

    def unchanged():
        installed(old, '1.0.1')
        assert not sql("SHOW TABLES LIKE 'oc_ocn_exchange_details'")
        assert not sql("SHOW COLUMNS FROM oc_ocn_exchange_result LIKE 'seo_key'")
        assert not sql("SELECT code FROM oc_ocn_snapshots WHERE code='ocn_exchange'")

    def upgrade(page):
        preview = post('preview', page)
        assert all(field in row(preview) for field in ('oc_ocn_exchange_details', 'seo_key', 'by_seo', 'by_product'))
        unchanged()
        assert 'data-action="update"' in row(post('update', preview, confirmed=False))
        unchanged()
        applied = post('update', preview)
        installed(new, TARGET)
        # Prove that Updater itself performed the migration before Exchange opens.
        verify_schema(sql, 'oc_')
        assert sql("SELECT previous FROM oc_ocn_snapshots WHERE code='ocn_exchange' AND slot='last'") == '1.0.1'
        assert 'data-action="restore"' in row(applied)
        return applied

    try:
        source.write_bytes(original_php.replace(marker, marker + TRANSPORT.encode()))
        if version != TARGET:
            serve(tmp, version, CANDIDATE, sha256(CANDIDATE.read_bytes()).hexdigest())
            assert 'data-action="preview"' not in row(post('refresh'))
            assert json.loads(sql("SELECT report FROM oc_ocn_releases WHERE code='ocn_exchange'"))['error'] == 'missing'
        serve(tmp, TARGET, new, checksum)
        page = post('refresh')
        assert TARGET in row(page)
        # A damaged asset must fail before the schema or package is changed.
        pristine = new.read_bytes()
        new.write_bytes(pristine[:-1])
        rejected = post('preview', page)
        assert 'archive could not be verified' in rejected and 'data-action="update"' not in row(rejected)
        new.write_bytes(pristine)
        unchanged()
        applied = upgrade(page)
        assert TARGET in request(ROUTE)
        restored = post('restore', applied)
        unchanged()
        assert '1.0.1' in request(ROUTE) and 'data-action="restore"' not in row(restored)
        applied = upgrade(post('refresh'))
        assert TARGET in request(ROUTE)
        verify(api, sql, state)
        # A real snapshot in the new table must block destructive package rollback.
        export = 'extension/ocn_exchange/export.'
        args = dict(entity='products', language_id=state['options']['language_id'], store_id=0,
                    ids=str(state['first']), format='csv')
        job = api(export + 'start', args | {'columns[]': ['product_id', 'meta_title']})['job']
        assert api(export + 'step', dict(job=job))['done']
        assert sql('SELECT COUNT(*) FROM oc_ocn_exchange_details') == '1'
        assert 'Rollback blocked' in post('restore', applied)
        installed(new, TARGET)
        assert sql('SELECT COUNT(*) FROM oc_ocn_exchange_details') == '1'
        assert sha256(new.read_bytes()).hexdigest() == checksum
    finally:
        source.write_bytes(original_php)
    assert original == digest(web)
    print('Updater HTTP preview, digest, confirmation, schema, restore, reapply and rollback protection OK', flush=True)
