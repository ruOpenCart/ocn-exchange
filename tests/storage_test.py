"""Simulate MariaDB ER_DISK_FULL in a disposable clean.py database. No disk filling."""
from contextlib import contextmanager
from pathlib import Path
import secrets

from import_test import IMPORT, validate
from operation_test import OP, complete, confirm, rollback, step
from upgrade_test import COUNT, EXPORT, check_prices, prefix, seed


@contextmanager
def disk_full(sql, table, event, condition):
    """Fail the selected row after the statement has reached the storage engine."""
    trigger = 'ocnx_full_' + secrets.token_hex(8)
    # The MariaDB CLI used by clean.py parses DELIMITER locally.
    sql(f"""DELIMITER //
CREATE TRIGGER {trigger} AFTER {event} ON {table} FOR EACH ROW
BEGIN
    IF {condition} THEN
        SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1021, MESSAGE_TEXT='Simulated disk full';
    END IF;
END//
DELIMITER ;""")
    try:
        yield
    finally:
        sql(f'DROP TRIGGER {trigger}')


def fail(api, route, data):
    error = api(route, data, True)['error']
    assert isinstance(error, str) and error
    assert 'Simulated disk full' not in error and 'mysqli.php' not in error and 'ocn_exchange_' not in error


def cases(api, sql):
    database = Path(sql('SELECT @@datadir')).resolve()
    if sql('SELECT DATABASE()') != 'exchange_lab' or database.name != 'db' or not database.parent.name.startswith('ocnx-'):
        raise RuntimeError('Storage tests require the isolated clean.py shop')

    p = prefix(sql)
    x = p + 'ocn_exchange_'
    first = int(sql(f'SELECT COALESCE(MAX(product_id),0)+1 FROM {p}product'))
    marker = 'DISK-' + secrets.token_hex(6) + '-'
    seed(sql, p, first, marker)
    state = dict(p=p, first=first)

    # Fail the final XLSX blob, after snapshot insertion and intermediate JSON generation.
    language = sql(f'SELECT MIN(language_id) FROM {p}language')
    args = dict(entity='products', store_id=0, language_id=language, format='xlsx', model=marker)
    job = api(EXPORT + 'start', args | {'columns[]': ['product_id', 'price', 'quantity']})
    assert job['total'] == COUNT
    key = dict(job=job['job'])
    origin = " WHERE job='" + key['job'] + "'"
    with disk_full(sql, x + 'part', 'INSERT', "LEFT(NEW.payload,4)=UNHEX('504B0304')"):
        fail(api, EXPORT + 'step', key)
    assert sql(f'SELECT ready,processed,last_id FROM {x}export' + origin) == '0\t0\t0'
    for table in ('snapshot', 'part'):
        assert sql(f'SELECT COUNT(*) FROM {x}{table}' + origin) == '0'
    api(EXPORT + 'download&job=' + key['job'], None, True)
    retry = api(EXPORT + 'step', key)
    assert retry['done'] and retry['processed'] == COUNT
    assert api(EXPORT + 'step', key)['processed'] == COUNT
    assert int(sql(f'SELECT COUNT(*) FROM {x}snapshot' + origin)) == COUNT
    assert sql(f'SELECT HEX(LEFT(payload,4)) FROM {x}part' + origin) == '504B0304'

    # The first 500 input rows have already been staged when the second INSERT fails.
    body = 'ID;Price;Quantity\n' + ''.join(f'{first+i};21.9876;0\n' for i in range(COUNT))
    # Ignored record IDs are not needed for the apply test. Only preview this large file.
    large = ('staging.csv', (body + f'{first};21.9876;0\n' * 500).encode(), {})
    counts = f'SELECT (SELECT COUNT(*) FROM {x}import),(SELECT COUNT(*) FROM {x}input)'
    baseline = sql(counts)
    with disk_full(sql, x + 'input', 'INSERT', 'NEW.line=501'):
        fail(api, IMPORT + 'upload', large)
    assert sql(counts) == baseline
    restored = api(IMPORT + 'upload', large)
    assert restored['total'] == COUNT + 500
    assert int(sql(f"SELECT COUNT(*) FROM {x}input WHERE job='{restored['job']}'")) == COUNT + 501
    check_prices(sql, state, [])

    # The first page must stay committed. The second page writes products before updating the journal.
    preview = api(IMPORT + 'upload', ('apply.csv', body.encode(), {}))
    identity, result = validate(api, preview, mapping=['product_id', 'price', 'quantity'])
    assert result['summary']['changed'] == COUNT
    current = step(api, confirm(api, api(OP + 'preview', identity)))
    assert current['processed'] == current['applied'] == 100 and current['state'] == 'running'
    check_prices(sql, state, range(100))
    op = current['operation']
    scope = f" WHERE operation='{op}'"
    with disk_full(sql, x + 'journal', 'UPDATE', f"NEW.operation='{op}' AND NEW.line={COUNT + 1}"):
        fail(api, OP + 'step', dict(operation=op, processed=100))
    check_prices(sql, state, range(100))
    assert sql(f'SELECT processed,applied,state FROM {x}operation' + scope) == '100\t100\trunning'
    assert int(sql(f"SELECT COUNT(*) FROM {x}journal" + scope + " AND status='pending'")) == COUNT - 100
    done = complete(api, current)
    assert done['applied'] == COUNT and step(api, current)['applied'] == COUNT
    assert int(sql(f"SELECT COUNT(*) FROM {x}journal" + scope + " AND status='applied'")) == COUNT
    check_prices(sql, state, range(COUNT))
    undo = complete(api, confirm(api, rollback(api, op)))
    assert undo['applied'] == COUNT
    check_prices(sql, state, [])
    print('Simulated MariaDB 1021: XLSX, staged input and journal rollback, checkpoints and retries OK', flush=True)
