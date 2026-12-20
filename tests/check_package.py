"""Check a local stable build against the package tree, without extracting the ZIP."""
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import zipfile


def check(root):
    source = root / 'ocn_exchange.ocmod'
    archive = root / 'dist/ocn_exchange.ocmod.zip'
    expected = {p.relative_to(source).as_posix(): p for p in source.rglob('*') if p.is_file()}
    for name in ('LICENSE', 'LICENSE.ru.txt'):
        expected['system/library/licenses/' + name] = root / name
    with zipfile.ZipFile(archive) as z:
        names = z.namelist()
        assert z.testzip() is None
        assert len(set(n.casefold() for n in names)) == len(names)
        assert set(names) == set(expected), set(names) ^ set(expected)
        manifest = json.loads(z.read('install.json'))
        assert manifest['code'] == 'ocn_exchange'
        assert re.fullmatch(r'(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)', manifest['version'])
        assert manifest['ocn']['release'] == {'repository': 'ruOpenCart/ocn-exchange', 'asset': archive.name}
        for name in names:
            path = PurePosixPath(name)
            assert not path.is_absolute() and '..' not in path.parts and '\\' not in name
            assert name == 'install.json' or name.startswith(('admin/', 'system/library/'))
            assert not set(path.parts) & {'vendor', '.git', 'tests', 'storage'}
            assert z.read(name) == expected[name].read_bytes(), name
        lock = json.loads(z.read('system/library/kit/kit.json'))
        assert lock['package'] == manifest['code']
        for name, digest in lock['files'].items():
            assert hashlib.sha256(z.read(name).replace(b'\r\n', b'\n')).hexdigest() == digest, name
        for dependency in ('simplexlsx', 'simplexlsxgen'):
            assert z.read('system/library/exchange/deps/' + dependency + '-license.md').strip()
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    print(manifest['version'], len(names), 'entries', archive.stat().st_size, 'bytes', digest)


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Assertions required')
    check(Path(__file__).resolve().parents[1])
