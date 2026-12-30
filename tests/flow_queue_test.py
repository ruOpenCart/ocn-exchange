"""Called inside flow_test.cases while the isolated HTTPS fixture is active."""
import json
import subprocess

from operation_test import complete, confirm, rollback
from schedule_test import ORIGIN
from supplier_test import HEADERS, MAPPING, PROFILE, csv_file


def test(lab):
    send, api, sql = lab['send'], lab['api'], lab['sql']
    files = lab['feed'].files
    cmd = lab['cli'][:-1] + ['--queue']

    def worker(expected=0):
        result = subprocess.run(cmd, cwd=lab['tmp'], capture_output=True, timeout=60)
        assert result.returncode == expected, (result.stdout[:200], result.stderr[:200])

    def create(nodes, edges):
        graph = dict(nodes=nodes, edges=[{'from': a, 'to': b} for a, b in edges])
        flow = send('save', graph=graph, name='Queue test')['flow']
        return dict(id=flow['id'], revision=flow['revision'])

    def change(action, **params):
        flow = send(action, **ref, **params)['flow']
        ref['revision'] = flow['revision']
        return flow['schedule']

    def source(node):
        return dict(id=node, type='source', config=dict(format='csv'))

    output = dict(mode='prices', fields=['product_id', 'price', 'quantity'], key='product_id')
    ref = create([source('a'), source('b'), dict(id='c', type='output', config=output)], [('a', 'c'), ('b', 'c')])
    sources = {node: dict(url=ORIGIN+'/'+node+'.csv') for node in ('a', 'b')}
    files['/a.csv'] = b'product_id;price;quantity\n100001;11;5\n'
    files['/b.csv'] = b'product_id;price;quantity\n100002;12;4\n'
    change('schedule', sources=sources, interval=60, min_rows=2)
    assert change('enqueue')['state'] == 'queued'
    assert change('pause')['state'] == 'paused'
    worker()
    assert not send('runs', **ref)['runs']
    change('resume')
    worker()
    assert send('load', **ref)['flow']['schedule']['progress'] == 100
    files['/b.csv'] = b'product_id;price;quantity\n100003;12;4\n'
    change('enqueue')
    worker(1)
    report = send('runs', **ref)
    assert report['runs'][0]['reason'] == 'task_incomplete' and report['runs'][0]['missing'] == 1, report
    assert report['analytics']['rows'] == 4 and report['analytics']['ok'] == 1
    send('delete', **ref, ocn_risk_ack='1')

    settings = dict(mode='products', store_id='0', language_id=lab['language'], supplier='1', markup='0',
                    rounding='nearest', step='1', sku_map='A=100001\nB=100002', category_map='',
                    key='supplier_sku', columns=HEADERS, mapping=MAPPING[:3]+[''], format='csv',
                    encoding='UTF-8', delimiter=';', decimal='.', sheet='0', header='1')
    profile = api(PROFILE+'save', dict(name='Queue vendor', kind='import', settings=json.dumps(settings)))['id']
    output = dict(mode='products', key='supplier_sku', profile_id=profile, fields=MAPPING[:3],
                  store_id=0, language_id=lab['language'])
    ref = create([source('a'), dict(id='c', type='output', config=output)], [('a', 'c')])
    task = dict(url=ORIGIN+'/vendor.csv', interval=60, auto_apply='1', auto_rows=2, auto_price=20, auto_stock=10)
    ack = dict(auto_ack='1', ocn_risk_ack='1')
    send('schedule', **ref, **task, error=True)
    change('schedule', **task, **ack)
    send('enqueue', **ref, error=True)
    query = 'SELECT COUNT(*) FROM oc_product WHERE product_id IN (100001,100002) AND price=10.1234 AND quantity=7'
    good = ['A', '11', '6', '']
    for action, rows, reason in [('enqueue', [good], 'task_incomplete'),
                                 ('resume', [good, ['B', '11', '0', '']], 'auto_limit'),
                                 ('resume', [good, ['B', '11', '5', '']], 'auto_done')]:
        assert sql(query) == '2'
        files['/vendor.csv'] = csv_file(HEADERS, rows)
        change(action, **ack)
        worker(0 if reason == 'auto_done' else 1)
        entry = send('runs', **ref)['runs'][0]
        assert entry['reason'] == reason, entry
    assert entry['applied'] == 2 and sql(query) == '0'
    complete(api, confirm(api, rollback(api, entry['operation'])))
    assert sql(query) == '2'
    send('delete', **ref, ocn_risk_ack='1')
    print('Flow CLI queue, coverage, limits, auto apply and rollback OK', flush=True)
