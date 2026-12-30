"""In-place Exchange upgrade assertions. Use only in a disposable clean.py shop."""
import json
import re
import secrets

from import_test import IMPORT, validate
from operation_test import OP, complete, confirm, require_ack, rollback, step

MODULE = 'extension/ocn_exchange/module/exchange'
EXPORT = 'extension/ocn_exchange/export.'
PROFILE = 'extension/ocn_exchange/profile.'
RETENTION = dict(status=1, file_days=9, report_days=48, snapshot_days=17)
COUNT = 102  # one completed operation, plus 101 rows paused after the first 100


def prefix(sql):
    suffix = 'ocn_exchange_operation'
    table = sql("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() "
                f"AND RIGHT(TABLE_NAME,{len(suffix)})='{suffix}'")
    assert re.fullmatch(r'[A-Za-z0-9_]*' + suffix, table), 'Expected one Exchange installation'
    return table[:-len(suffix)]


def seed(sql, p, first, marker, count=COUNT):
    # The stock demo catalog may have been removed. Generate independent products
    # without cloning a real product or assuming a particular default language.
    numbers = (f'SELECT seq-1 AS n FROM seq_1_to_{count}' if count in (10000,40000,50000,100000) else
               ' UNION ALL '.join(f'SELECT {i} AS n' for i in range(count)))
    expressions = {
        'product_id': f'{first}+n', 'model': f"CONCAT('{marker}',n)",
        'price': '10.1234', 'quantity': '7', 'master_id': '0', 'status': '0', 'subtract': '1'
    }
    fields = sql("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS "
                 f"WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{p}product' "
                 "AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION")
    for field in fields.splitlines():
        key, kind = field.split('\t')
        assert re.fullmatch('[a-zA-Z0-9_]+', key)
        default = {
            'date': 'CURRENT_DATE', 'datetime': 'UTC_TIMESTAMP()', 'timestamp': 'UTC_TIMESTAMP()',
            'int': '0', 'tinyint': '0', 'smallint': '0', 'bigint': '0', 'decimal': '0',
            'float': '0', 'double': '0', 'json': "'{}'"
        }.get(kind, "''")
        expressions.setdefault(key, default)
    names = ','.join(f'`{key}`' for key in expressions)
    sql(f"INSERT INTO {p}product ({names}) SELECT {','.join(expressions.values())} FROM ({numbers}) fixture")
    scope = f'product_id BETWEEN {first} AND {first + count - 1}'
    sql(f"INSERT INTO {p}product_to_store (product_id,store_id) SELECT product_id,0 FROM {p}product WHERE {scope}")
    sql(f"INSERT INTO {p}product_description (product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword) "
        f"SELECT product_id,language_id,model,'','',model,'','' FROM {p}product CROSS JOIN {p}language WHERE {scope}")
    sql(f"INSERT INTO {p}product_code (product_id,code,value) "
        f"SELECT product_id,'SKU',CONCAT('00',model) FROM {p}product WHERE {scope}")
    # These versions do not write settings history themselves. Seed Kit's shared history for two packages.
    for package in ('ocn_exchange', 'ocn_slider'):
        sql(f"INSERT INTO {p}ocn_settings_history (package,scope,category,author,created,payload) "
            f"VALUES ('{package}','{marker}','test','fixture',UTC_TIMESTAMP(),'{{}}')")


def kit(sql, state):
    history = sql(f"SELECT record_id,package,scope,category,author,created,payload "
                  f"FROM {state['p']}ocn_settings_history WHERE scope='{state['marker']}' ORDER BY record_id")
    assert len(history.splitlines()) == 2
    return history


def export(api, state):
    args = dict(state['options'])
    args['columns[]'] = args.pop('columns')
    if state['profile']:
        args['profile_id'] = state['profile']['id']
    job = api(EXPORT + 'start', args)
    assert job['total'] == COUNT
    done = api(EXPORT + 'step', dict(job=job['job']))
    assert done['done'] and done['processed'] == COUNT
    return job['job']


def snapshot(sql, state):
    rows = sql("SELECT product_id,model,sku,price,quantity "
               f"FROM {state['p']}ocn_exchange_snapshot WHERE job='{state['export']}' ORDER BY product_id")
    expected = [f"{state['first']+i}\t{state['marker']}{i}\t00{state['marker']}{i}\t10.1234\t7" for i in range(COUNT)]
    assert rows.splitlines() == expected, 'Original product snapshot changed'
    parts = sql(f"SELECT seq,SHA2(payload,256) FROM {state['p']}ocn_exchange_part "
                f"WHERE job='{state['export']}' ORDER BY seq")
    assert parts and 'NULL' not in parts
    return parts


def check_prices(sql, state, changed):
    first = state['first']
    data = sql(f"SELECT product_id,price,quantity FROM {state['p']}product "
               f"WHERE product_id BETWEEN {first} AND {first+COUNT-1} ORDER BY product_id")
    expected = [str(first+i) + ('\t21.9876\t0' if i in changed else '\t10.1234\t7') for i in range(COUNT)]
    assert data.splitlines() == expected, 'Unexpected price or stock after upgrade checkpoint'


def plan(api, state, indexes, original=False, pending=False):
    price, quantity = ('10.1234', '7') if original else ('21.9876', '0')
    data = 'ID;Price;Quantity;Export ID\n'
    data += ''.join(f"{state['first']+i};{price};{quantity};{state['export']}\n" for i in indexes)
    preview = api(IMPORT + 'upload', ('upgrade.csv', data.encode('utf-8'), {}))
    identity, results = validate(api, preview, mapping=['product_id', 'price', 'quantity', 'export_id'])
    assert not results['external'] and results['summary']['unchanged' if original else 'changed'] == len(indexes)
    if original:
        return
    preview = api(OP + 'preview', dict(identity, skip=0))
    assert preview['total'] == len(indexes) and not preview['excluded']
    if pending:
        return dict(operation=preview['operation'], token=preview['token'], **identity)
    return confirm(api, preview)


def history(api, state):
    rows = {row['operation']: row for row in api(OP + 'history', dict(page=1))['rows']}
    finished, partial = rows[state['finished']], rows[state['paused']]
    assert finished['state'] == 'done' and finished['applied'] == 1 and finished['can_rollback']
    assert partial['state'] == 'paused' and partial['processed'] == partial['applied'] == 100
    fields = ('operation', 'type', 'total', 'processed', 'operator', 'format', 'created', 'expires')
    return [{key: row[key] for key in fields} for row in (finished, partial)]


def prepare(api, sql, version):
    """Call after enabling the old package, before replacing any extension files."""
    version = str(version)
    modern = ('1.1.0', '1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.6.0', '1.7.0')
    assert version in ('1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-rc.1', '1.0.0-rc.2', '1.0.0', '1.0.1', *modern), version
    p = prefix(sql)
    if version in modern:
        verify_schema(sql, p)
    else:
        assert not sql(f"SHOW TABLES LIKE '{p}ocn_exchange_details'")
        assert not sql(f"SHOW COLUMNS FROM {p}ocn_exchange_result LIKE 'seo_key'")
    first = int(sql(f'SELECT COALESCE(MAX(product_id),0)+1 FROM {p}product'))
    language = sql(f'SELECT MIN(language_id) FROM {p}language')
    marker = 'UPGR-' + secrets.token_hex(6) + '-'
    assert api(MODULE + '.save', RETENTION)['success']
    seed(sql, p, first, marker)
    options = dict(entity='products', model=marker, store_id='0', language_id=language, format='csv',
                   columns=['product_id', 'model', 'sku', 'price', 'quantity'])
    state = dict(version=version, p=p, first=first, marker=marker, options=options, profile=None)
    if version != '1.0.0-beta.1':
        name = 'Upgrade ' + marker
        saved = api(PROFILE + 'save', dict(kind='export', name=name, settings=json.dumps(options)))
        state['profile'] = dict(id=saved['id'], name=name, kind='export', settings=options)
        assert state['profile'] in saved['profiles']
    state['kit'] = kit(sql, state)
    state['export'] = export(api, state)
    state['parts'] = snapshot(sql, state)
    state['pending'] = plan(api, state, [0], pending=True)
    state['finished'] = complete(api, plan(api, state, [0]))['operation']
    running = step(api, plan(api, state, range(1, COUNT)))
    assert running['state'] == 'running' and running['processed'] == 100
    state['paused'] = api(OP + 'pause', dict(operation=running['operation']))['operation']
    state['history'] = history(api, state)
    check_prices(sql, state, range(101))
    print('Before upgrade', version, 'unconfirmed plan, completed 1, paused 100/101, snapshot and Kit history ready', flush=True)
    return state


def verify_schema(sql, p):
    """The editor migration and a clean install must produce the same additions."""
    tables = p + 'ocn_exchange_'
    assert sql("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() "
               f"AND TABLE_NAME='{tables}details'") == 'InnoDB'
    for table, index, columns in [('details', 'by_product', 'job,product_id'), ('result', 'by_seo', 'job,seo_key')]:
        assert sql("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS "
                   f"WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{tables}{table}' AND INDEX_NAME='{index}'") == columns
    assert sql(f"SELECT COUNT(payload) FROM {tables}details") == '0'
    assert sql(f"SELECT COUNT(seo_key) FROM {tables}result") == '0'


def verify(api, sql, state):
    """Call in the same clean shop after upgrade and the editor's migration hook."""
    p = state['p']
    verify_schema(sql, p)
    settings = sql(f"SELECT `key`,value FROM {p}setting WHERE code='module_exchange' AND store_id=0")
    values = dict(line.split('\t', 1) for line in settings.splitlines())
    assert all(values.get('module_exchange_' + key) == str(val) for key, val in RETENTION.items())
    assert kit(sql, state) == state['kit']
    assert history(api, state) == state['history']
    assert snapshot(sql, state) == state['parts']
    check_prices(sql, state, range(101))
    if state['profile']:
        assert state['profile'] in api(PROFILE + 'list', {})['profiles']
    # Loading the unchanged original file must not overwrite the newer values.
    plan(api, state, range(COUNT), original=True)
    check_prices(sql, state, range(101))
    resumed = api(OP + 'resume', dict(operation=state['paused']))
    assert resumed['state'] == 'running' and resumed['processed'] == 100
    assert complete(api, resumed)['applied'] == COUNT - 1
    check_prices(sql, state, range(COUNT))

    def require_confirmation(plan):
        require_ack(api, OP + 'confirm', dict(operation=plan['operation'], token=plan['token'], confirm=1))
        assert sql(f"SELECT state FROM {p}ocn_exchange_operation WHERE operation='{plan['operation']}'") == 'preview'

    for operation, expected in [(state['paused'], COUNT - 1), (state['finished'], 1)]:
        undo = rollback(api, operation)
        assert undo['total'] == expected and not undo['excluded']
        require_confirmation(undo)
        assert complete(api, confirm(api, undo))['applied'] == expected
        check_prices(sql, state, [0] if expected > 1 else [])
    # Return to the pending plan's exact original prices and quantities before confirmation.
    pending = state['pending']
    identity = dict(job=pending['job'], revision=pending['revision'])
    assert api(IMPORT + 'results', identity)['summary']['changed'] == 1
    require_confirmation(pending)
    api(OP + 'confirm', dict(operation=pending['operation'], token='invalid', confirm=1, ocn_risk_ack=1), True)
    check_prices(sql, state, [])
    completed = complete(api, confirm(api, pending))
    assert completed['applied'] == 1
    check_prices(sql, state, [0])
    assert complete(api, confirm(api, rollback(api, pending['operation'])))['applied'] == 1
    check_prices(sql, state, [])

    # Expiry must hide the operation and deny direct report/step requests even before the next cleanup.
    expired = state['finished']
    sql(f"UPDATE {p}ocn_exchange_operation SET expires=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE operation='{expired}'")
    visible = {item['operation'] for item in api(OP + 'history', dict(page=1))['rows']}
    assert expired not in visible and state['paused'] in visible
    api(OP + 'report&operation=' + expired, None, True)
    api(OP + 'step', dict(operation=expired, processed=1), True)
    api(OP + 'preview', dict(rollback=expired, skip=0), True)
    assert sql(f"SELECT COUNT(*) FROM {p}ocn_exchange_journal WHERE operation='{expired}'") == '0'
    assert sql(f"SELECT COUNT(*) FROM {p}ocn_exchange_operation WHERE operation='{expired}'") == '0'
    check_prices(sql, state, [])
    assert snapshot(sql, state) == state['parts']
    assert export(api, state) != state['export']
    assert kit(sql, state) == state['kit']
    print('After upgrade', state['version'], 'pending confirmation, history, expiry, resume, rollback, snapshots, settings, Kit OK',
          'including saved profile' if state['profile'] else '', flush=True)
