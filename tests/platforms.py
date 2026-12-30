"""Verify the storefront served by clean.py's disposable OpenCart instance."""
import json
from pathlib import Path
from urllib.parse import urljoin, urlsplit
from zipfile import ZipFile


OCN = Path(__file__).resolve().parents[2]
THEME = 'ocn_theme_ai_simple'
ASSET = 'extension/ocn_theme_ai_simple/catalog/view/javascript/appearance.js'


def re_archive():
    import os
    edition = os.getenv('OCN_RE', 'RE1')
    assert edition in ('RE1', 'RE2', 'RE2-local', 'RE3-preview', 'RE5', 'RE6-preview', 'RE6')
    return OCN / f're/dist/opencart-4.1.0.4.{edition}.zip'


def activate(platform, api, sql, upload, request, browser, base):
    """Enable AI Simple on the original only. RE must supply its own active theme."""
    if platform == 'all':
        from all_packages import install_neighbors
        activate('ai', api, sql, upload, request, browser, base)
        install_neighbors(api, sql, upload, request)
        return
    assert platform in ('core', 'ai', 're')
    assert urlsplit(base).hostname == '127.0.0.1'

    def setting(key):
        return sql(f"SELECT value FROM oc_setting WHERE store_id=0 AND `key`='{key}'")

    def installed(extension, kind, code):
        return sql(f"SELECT COUNT(*) FROM oc_extension WHERE extension='{extension}' "
                   f"AND type='{kind}' AND code='{code}'") == '1'

    def storefront():
        with browser.open(urljoin(base, '/index.php?route=common/home'), timeout=30) as reply:
            assert reply.status == 200
            page = reply.read().decode('utf-8')
        assert '</html>' in page and 'Fatal error' not in page
        return page

    if platform == 'core':
        assert setting('config_theme') == 'basic' and setting('theme_basic_status') == '1'
        assert not installed(THEME, 'theme', 'ai_simple')
        page = storefront()
        assert 'catalog/view/javascript/common.js' in page and ASSET not in page
        print('Verified original OpenCart storefront with Basic', flush=True)
        return

    if platform == 'ai':
        archive = OCN / 'theme/dist/ocn_theme_ai_simple.ocmod.zip'
        with ZipFile(archive) as z:
            manifest = json.loads(z.read('install.json'))
        assert setting('config_theme') == 'basic' and not installed(THEME, 'theme', 'ai_simple')
        upload('theme_ai_simple', archive)
        assert api('extension/theme.install&extension=ocn_theme_ai_simple&code=ai_simple')['success']
        assert api('extension/ocn_theme_ai_simple/theme/ai_simple.save&store_id=0',
                   dict(theme_default=1, theme_ai_simple_status=1))['success']
    else:
        # The RE installer queues OCN Admin until the first authenticated dashboard visit.
        assert 'common/logout' in request('common/dashboard')
        assert not setting('ocn_install_queue'), 'Russian Edition first-login setup is incomplete'
        assert installed('ocn_admin', 'other', 'admin')
        assert installed('ocn_language_russian', 'language', 'russian')
        assert setting('config_language_admin') == setting('config_language_catalog') == 'ru-ru'
        with ZipFile(re_archive()) as z:
            manifest = json.loads(z.read('upload/extension/ocn_theme_ai_simple/install.json'))

    assert manifest['code'] == THEME
    assert installed(THEME, 'theme', 'ai_simple')
    assert sql(f"SELECT version FROM oc_extension_install WHERE code='{THEME}' AND status=1") == manifest['version']
    assert setting('config_theme') == 'ai_simple' and setting('theme_ai_simple_status') == '1'
    assert sql(f"SELECT action FROM oc_startup WHERE code='{THEME}' AND status=1") == f'catalog/extension/{THEME}/startup/plain'
    page = storefront()
    assert 'id="ocn-appearance"' in page and ASSET in page, 'AI Simple header not rendered'
    with browser.open(urljoin(base, '/' + ASSET), timeout=10) as reply:
        assert reply.status == 200 and 'javascript' in reply.headers.get_content_type() and reply.read()
    print(platform, 'verified active AI Simple storefront', manifest['version'], flush=True)
