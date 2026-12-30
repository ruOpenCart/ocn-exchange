"""Installed controller (HTTP disabled) and isolated transactions on the disposable lab DB."""
import json
from pathlib import Path
import subprocess
import urllib.error
import urllib.request


def test(lab):
    _, _, sql, peaks, base, _, php = lab
    assert sql("SELECT DATABASE()") == 'exchange_lab'
    assert base.startswith('http://127.0.0.1:')
    url = base.split('/admin/')[0] + '/index.php?route=extension/ocn_exchange/module/api&resource=products'
    try:
        urllib.request.urlopen(url, timeout=10)
    except urllib.error.HTTPError as response:
        assert response.code == 404 and json.load(response) == {'error': 'disabled'}
    else:
        raise AssertionError('API reachable without opt-in')
    subprocess.run(php + [str(Path(__file__).resolve().with_suffix('.php')), '--installed'],
                   cwd=peaks.parent / 'upload', check=True, timeout=45)
