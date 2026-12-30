"""Offline HTTP integration with OCN Updater. Only for clean.py's disposable shop."""
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import zipfile

from check_package import check
from import_test import IMPORT, validate
from matrix import ROOT, CODE, ROUTE, CANDIDATE, baseline, digest
from upgrade_test import PROFILE, prepare, verify, verify_schema

CENTER = 'extension/ocn_updater/other/updater'
PREVIOUS = '1.7.0'
TARGET = '1.8.0'
UPDATER = Path(os.environ.get('OCN_UPDATER_ZIP', ROOT.parent / 'updater/dist/1.4.0/ocn_updater.ocmod.zip'))


def fixture(tmp):
    check(ROOT, allow_prerelease=True)
    path = tmp / CANDIDATE.name
    with zipfile.ZipFile(CANDIDATE) as src:
        manifest = json.loads(src.read('install.json'))
        version = manifest['version']
        assert manifest['ocn_schema'] == {'format': 1, 'from': [PREVIOUS], 'tables': []}
        if version.startswith(TARGET + '-'):
            # Updater rejects prereleases. Rehearse a stable release in temp storage
            # with exactly one changed field. Never replace the original build.
            old = ('"version": "' + version + '"').encode()
            new = ('"version": "' + TARGET + '"').encode()
            with zipfile.ZipFile(path, 'x') as out:
                for name in src.namelist():
                    content = src.read(name)
                    if name == 'install.json':
                        assert content.count(old) == 1
                        content = content.replace(old, new)
                        assert json.loads(content) == manifest | {'version': TARGET}
                    out.writestr(name, content, compress_type=zipfile.ZIP_DEFLATED)
            print('Temporary rehearsal ZIP, changed install.json version only:', version, '->', TARGET, flush=True)
        else:
            assert version == TARGET
            asset = ROOT / 'dist' / TARGET / CANDIDATE.name
            data = asset.read_bytes()
            assert data == CANDIDATE.read_bytes()
            assert Path(str(asset) + '.sha256').read_text().split() == [sha256(data).hexdigest(), asset.name]
            path.write_bytes(data)
            print('Frozen release ZIP', TARGET, flush=True)
    return path, sha256(path.read_bytes()).hexdigest(), version


def serve(tmp, version, path, checksum):
    url = f'https://github.com/ruOpenCart/ocn-exchange/releases/download/v{version}/{path.name}'
    metadata = dict(tag_name='v' + version, prerelease='-' in version, draft=False, assets=[dict(
        name=path.name, state='uploaded', browser_download_url=url, size=path.stat().st_size,
        digest='sha256:' + checksum)])
    (tmp / 'release.json').write_text(json.dumps(metadata), encoding='utf8')
    entry = dict(version=version, url=f'https://github.com/ruOpenCart/ocn-exchange/releases/tag/v{version}',
                 asset=url, sha256=checksum)
    (tmp / 'catalog-entry.json').write_text(json.dumps(entry), encoding='utf8')


# Intercept only Github::request in the installed temporary copy. Keep the real
# URL, release and digest checks, controller, forms, migration and recovery code.
TRANSPORT = r"""
        $dir = dirname(__DIR__, 5);
        if ($url === 'https://opencart.name/updates/v2.json' && !$file) {
            $entry = json_decode(file_get_contents($dir . '/catalog-entry.json'), true);
            $entry += ['tag'=>'v' . $entry['version'], 'from'=>['@PREVIOUS@']];
            return json_encode(['format'=>2, 'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'), 'packages'=>['ocn_exchange'=>[$entry]]]);
        }
        if ($url === 'https://opencart.name/updates/v1.json' && !$file) {
            $packages = array_fill_keys($this->sources(), ['error'=>'missing']);
            $packages['ocn_exchange'] = json_decode(file_get_contents($dir . '/catalog-entry.json'), true);
            return json_encode(['format'=>1, 'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'), 'packages'=>$packages]);
        }
        if ($url === 'https://api.github.com/repos/ruOpenCart/ocn-exchange/releases/latest' && !$file) {
            return file_get_contents($dir . '/release.json');
        }
        if ($file && $url === 'https://github.com/ruOpenCart/ocn-exchange/releases/download/v@TARGET@/ocn_exchange.ocmod.zip') {
            $data = file_get_contents($dir . '/ocn_exchange.ocmod.zip');
            if (fwrite($file, $data) === strlen($data)) return '';
        }
        throw new \RuntimeException('network');
""".replace('@TARGET@', TARGET).replace('@PREVIOUS@', PREVIOUS)


def cases(peaks, browser, base, token, api, request, sql, upload, module):
    tmp = peaks.parent
    assert tmp.name.startswith('ocnx-') and (tmp / 'db').resolve() == Path(sql('SELECT @@datadir')).resolve()
    assert sql('SELECT DATABASE()') == 'exchange_lab' and base.startswith('http://127.0.0.1:')
    web = tmp / 'upload'
    original = digest(web)
    old = baseline(PREVIOUS)
    new, checksum, version = fixture(tmp)
    assert sha256(UPDATER.read_bytes()).hexdigest() == Path(str(UPDATER) + '.sha256').read_text().split()[0]
    upload('exchange', old)
    module('exchange', 'install')
    assert 'form-exchange' in request(ROUTE)
    state = prepare(api, sql, PREVIOUS)
    # Check a supplier profile through a package restore and a second update.
    rules = dict(mode='products', store_id='0', language_id=state['options']['language_id'],
                 supplier='1', markup='25', rounding='nearest', step='1',
                 sku_map=f"EXT={state['first']}", category_map='Test=18',
                 key='supplier_sku', columns=['External', 'Cost'], mapping=['supplier_sku', 'price'],
                 format='csv', encoding='UTF-8', delimiter=';', decimal='.', sheet='0', header='1')
    saved = api(PROFILE + 'save', dict(kind='import', name='Supplier', settings=json.dumps(rules)))
    supplier = dict(id=saved['id'], kind='import', name='Supplier', settings=rules)
    assert supplier in api(PROFILE + 'list', {})['profiles']
    route = 'extension/ocn_exchange/schedule'
    panel = 'id="schedule-panel"'
    assert panel in request(ROUTE)
    config = dict(profile_id=saved['id'], url='https://93.184.216.34/feed.csv', interval=60)
    task, = api(route + '.save', config)['schedules']
    assert task['enabled'] and task['status'] == 'waiting' and task['next']
    flow = 'extension/ocn_exchange/import.flow'
    old_graph = dict(nodes=[dict(id='n1',type='source',config=dict(format='csv')),
                            dict(id='n2',type='output',config=dict(mode='file',format='csv',fields=['price']))],
                     edges=[{'from':'n1','to':'n2'}])
    def graph_call(action, **values):
        return api(flow, dict(payload=json.dumps(dict(action=action, **values))))
    prior = graph_call('save',name='Exchange 1.7 retained',graph=old_graph)['flow']
    assert not sql("SHOW TABLES LIKE 'oc_ocn_exchange_api_%'")
    upload('updater', UPDATER)
    assert api('extension/other.install&extension=ocn_updater&code=updater')['success']
    source = web / 'extension/ocn_updater/system/library/github.php'
    assert source.resolve().is_relative_to(web.resolve()) and not source.is_symlink()
    original_php = source.read_bytes()
    marker = b'private function request(string $url, $file = null): string {'
    if marker not in original_php:
        marker = b"private function request(string $url, $file = null, array $cached = [], string &$etag = ''): string {"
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
        installed(old, PREVIOUS)
        verify_schema(sql, 'oc_')
        assert not sql("SELECT code FROM oc_ocn_snapshots WHERE code='ocn_exchange'")

    def upgrade(page):
        preview = post('preview', page)
        assert 'data-action="update"' in row(preview)
        unchanged()
        preview = post('update', preview, confirmed=False)
        assert 'data-action="update"' in row(preview)
        unchanged()
        applied = post('update', preview)
        installed(new, TARGET)
        # 1.8 creates API tables on first admin open. Verify all 1.7 tables first.
        verify_schema(sql, 'oc_')
        assert sql("SELECT previous FROM oc_ocn_snapshots WHERE code='ocn_exchange' AND slot='last'") == PREVIOUS
        assert 'data-action="restore"' in row(applied)
        return applied

    exports = {}

    def formats(updated):
        assert panel in request(ROUTE)
        assert api(route + '.list', {})['schedules'] == [task]
        export = 'extension/ocn_exchange/export.'
        assert 'id="exchange-writer"' in request(ROUTE)
        page = request(ROUTE)
        assert 'id="flow-root"' in page and ('name="api_form"' in page) == updated
        assert graph_call('load',id=prior['id'])['flow']['graph']==old_graph
        assert len(sql("SHOW TABLES LIKE 'oc_ocn_exchange_api_%'").splitlines())==3
        if updated:
            from flow_accept import smoke
            smoke(api, request, sql, state['first'], rollback_check=False)
        with browser.open(base + IMPORT + 'template&mode=products&format=xlsx&book=1' + token) as response:
            from io import BytesIO
            with zipfile.ZipFile(BytesIO(response.read())) as workbook:
                assert 'xl/worksheets/sheet2.xml' in workbook.namelist()
        for fmt in ('xml', 'yml'):
            options = dict(entity='products', language_id=rules['language_id'], store_id=0,
                           ids=str(state['first']), format=fmt)
            options['columns[]'] = ['product_id', 'price', 'quantity']
            job = api(export + 'start', options)['job']
            assert api(export + 'step', dict(job=job))['done']
            with browser.open(base + export + 'download&job=' + job + token) as response:
                assert response.headers.get_content_type() == 'application/xml'
                payload = response.read()
            assert job.encode() in payload
            for content in (payload, exports.get(fmt) if updated else None):
                if content:
                    preview = api(IMPORT + 'upload', ('sample.' + fmt, content, {}))
                    assert preview['total'] == 1 and int(preview['header']) == 1
                    for action in ('preview', 'start'):
                        api(IMPORT + action, dict(job=preview['job'], revision=preview['revision'],
                                                  mode='categories', header=1, sheet=0), True)
                    _, report = validate(api, preview)
                    assert not report['external'] and report['summary']['unchanged'] == 1
            exports[fmt] = payload
        print('XML/YML', 'round trip OK' if updated else 'round trip after restore OK', flush=True)

    try:
        source.write_bytes(original_php.replace(marker, marker + TRANSPORT.encode()))
        serve(tmp, version if version != TARGET else TARGET + '-beta.1', CANDIDATE, sha256(CANDIDATE.read_bytes()).hexdigest())
        assert 'data-action="preview"' not in row(post('refresh'))
        assert not sql("SELECT report FROM oc_ocn_releases WHERE code='ocn_exchange'")
        print('Prerelease rejected:', version if version != TARGET else TARGET + '-beta.1', flush=True)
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
        # The failed archive check invalidates the old revision in Updater 1.4.
        applied = upgrade(post('refresh'))
        assert TARGET in request(ROUTE)
        assert supplier in api(PROFILE + 'list', {})['profiles']
        formats(True)
        restored = post('restore', applied)
        unchanged()
        assert PREVIOUS in request(ROUTE) and 'data-action="restore"' not in row(restored)
        assert supplier in api(PROFILE + 'list', {})['profiles']
        formats(False)
        applied = upgrade(post('refresh'))
        formats(True)
        print('Schedule retained through package restore and update', flush=True)
        assert supplier in api(PROFILE + 'list', {})['profiles']
        assert TARGET in request(ROUTE)
        verify(api, sql, state)
        # Preserve a 1.2-style export across a second package restore.
        export = 'extension/ocn_exchange/export.'
        args = dict(entity='products', language_id=state['options']['language_id'], store_id=0,
                    ids=str(state['first']), format='csv')
        job = api(export + 'start', args | {'columns[]': ['product_id', 'options', 'variants', 'discounts', 'specials', 'translations']})['job']
        assert api(export + 'step', dict(job=job))['done']
        snapshot = f"SELECT SHA2(payload,256) FROM oc_ocn_exchange_details WHERE job='{job}'"
        fingerprint = sql(snapshot)
        assert re.fullmatch('[0-9a-f]{64}', fingerprint)
        post('restore', applied)
        installed(old, PREVIOUS)
        formats(False)
        assert sql(snapshot) == fingerprint
        assert supplier in api(PROFILE + 'list', {})['profiles']
        print('Supplier profile, mappings and pricing rules retained across restore and reapply', flush=True)
        assert sha256(new.read_bytes()).hexdigest() == checksum
        if version == TARGET:
            assert new.read_bytes() == CANDIDATE.read_bytes() == (ROOT / 'dist' / TARGET / new.name).read_bytes()
    finally:
        source.write_bytes(original_php)
    assert original == digest(web)
    print('Updater HTTP prerelease rejection, preview, digest, confirmation, schema, restore, reapply and snapshot retention OK', flush=True)
