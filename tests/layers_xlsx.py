"""Exercise the production workbook limits without changing the module."""
import io
import time
import zipfile
from xml.sax.saxutils import escape

from details_test import EXPORT
from operation_test import OP, complete, confirm, rollback


def updated(book, rows):
    # Edit the exported sheet, retaining its workbook metadata and header.
    out = io.BytesIO()
    with zipfile.ZipFile(io.BytesIO(book)) as src, zipfile.ZipFile(out, 'w') as dest:
        for item in src.infolist():
            content = src.read(item)
            if item.filename == 'xl/worksheets/sheet1.xml':
                start, rest = content.decode().split('</row>', 1)
                tail = rest.split('</sheetData>', 1)[1]
                cells = []
                for n, row in enumerate(rows, 2):
                    cells.append(f'<row r="{n}">')
                    for col, val in zip('ABCDEFGH'[:len(row)], row, strict=True):
                        ref = f'{col}{n}'
                        if isinstance(val, int):
                            cells.append(f'<c r="{ref}"><v>{val}</v></c>')
                        else:
                            cells.append(f'<c r="{ref}" t="inlineStr"><is><t>{escape(val)}</t></is></c>')
                    cells.append('</row>')
                content = start + '</row>' + ''.join(cells) + '</sheetData>' + tail
            dest.writestr(item, content)
    return out.getvalue()


def benchmark(api, sql, peaks, total, config, fields, export, check, edit, verify):
    assert total == 10000
    error = api(EXPORT+'start', config | {'columns[]': fields, 'format':'xlsx'}, True)
    print('Single XLSX rejected:', error['error'], flush=True)
    sql("UPDATE oc_product SET model=CONCAT('LX-',FLOOR((product_id-200001)/2500),'-',product_id) WHERE product_id BETWEEN 200001 AND 210000")
    times = {}
    def measure(key, fn):
        t = time.perf_counter()
        result = fn()
        times[key] = times.get(key, 0) + time.perf_counter() - t
        return result

    operations = []
    sent = received = 0
    for part in range(4):
        source, book, rows = measure('export', lambda: export('xlsx', model=f'LX-{part}-', expected=2500))
        ids = list(range(1 + part * 2500, 1 + (part + 1) * 2500))
        assert all(int(row[0]) == 200000+i and row[-1] == source for row, i in zip(rows[1:], ids, strict=True))
        data = updated(book, (edit(i,source) for i in ids))
        sent += len(book)
        received += len(data)
        ref = measure('check', lambda: check(data,2500,'changed','xlsx'))
        plan = measure('plan', lambda: api(OP+'preview',ref))
        assert plan['total']==2500 and not plan['excluded']
        state = measure('apply', lambda: complete(api,confirm(api,plan)))
        assert state['applied']==2500 and not state['conflicts']
        operations.append(state['operation'])
        print('XLSX applied', (part+1)*2500, times, flush=True)
    verify(True)
    for operation in reversed(operations):
        undo = measure('rollback',lambda: complete(api,confirm(api,rollback(api,operation))))
        assert undo['applied']==2500 and not undo['conflicts']
    verify(False)
    print('XLSX verified 10000', times, 'out/in', sent, received, 'peak MiB',
          max(map(int,peaks.read_text().splitlines()))/1048576, flush=True)
