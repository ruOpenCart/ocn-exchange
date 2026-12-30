"""Exercise the installed ZIP through authenticated admin requests on the isolated shop."""
from contextlib import ExitStack
import json
import os
import subprocess
import time
from upgrade_test import seed


def cases(api, request, sql, peaks, base, secret, php):
    route = 'extension/ocn_exchange/import.flow'
    page = 'extension/ocn_exchange/module/exchange'
    assert 'id="flow-root"' in request(page)
    flags = dict(status='1',file_days=1,report_days=30,snapshot_days=14,api_form='1',
                 api_status='1',api_products_read='1',api_products_write='1')
    api(page+'.save', flags, True)
    api(page+'.save', dict(flags,api_ack='1'))
    assert sql("SELECT value FROM oc_setting WHERE `key`='module_ocn_exchange_api_products_write'") == '1'
    api(page+'.save', dict(flags,api_status='0',api_products_write='0',api_products_read='0'))
    language = sql("SELECT language_id FROM oc_language WHERE code='en-gb'")
    output = dict(mode='prices', fields=['product_id', 'price', 'quantity'], key='product_id',
                  store_id=0, language_id=language)
    graph = dict(nodes=[dict(id='n1', type='source', config=dict(format='csv')),
                        dict(id='n2', type='formula', config=dict(field='price', op='percent', value='25')),
                        dict(id='n3', type='output', config=output)],
                 edges=[dict(**{'from': 'n1'}, to='n2'), dict(**{'from': 'n2'}, to='n3')])

    def send(action, file=None, error=False, binary=False, **kwargs):
        data = dict(payload=json.dumps(dict(action=action, **kwargs)))
        if file:
            data = ('test.csv', file, data)
        if binary:
            return request(route, data, True)
        return api(route, data, error)

    assert send('preview', graph=graph)['trace']['n2']['rows'][0]['price'] == '125'
    send('run', graph=graph, error=True)
    name = 'Flow <A> & B'
    flow = send('save', graph=graph, name=name)['flow']
    ref = dict(id=flow['id'], revision=flow['revision'])
    assert send('list')['flows'][0]['name'] == name
    send('save', graph=graph, name=name, **ref)
    send('save', graph=graph, name=name, error=True, **ref)
    assert len(send('history', **ref)['history']) == 2
    ref['revision'] += 1
    assert send('load', **ref, version=1)['flow']['graph'] == graph
    send('schedule', **ref, url='http://localhost/private.csv', interval=60, error=True)
    seed(sql, 'oc_', 100001, 'FLOW-', 10000)
    data = b'product_id;price;quantity\n' + b''.join(f'{100001+i};20;5\n'.encode() for i in range(10000))
    assert send('preview', data, graph=graph, sample=50)['rows'] == 50
    start = time.perf_counter()
    result = send('run', data, **ref)
    print('DB dry run', result['rows'], result['issues'], round(time.perf_counter()-start, 3), flush=True)
    assert result['rows'] == 10000 and result['issues'] == 0
    assert send('runs', **ref)['runs'][0]['job'] == result['job']
    assert sql('SELECT COUNT(*) FROM oc_product WHERE product_id>=100001 AND price=10.1234 AND quantity=7') == '10000'
    from operation_test import OP, check_unconfirmed, complete, confirm, rollback
    single = b'product_id;price;quantity\n100001;20;5\n'
    checked = send('run', single, **ref)
    plan = api(OP+'preview', dict(job=checked['job'], revision=checked['revision'], skip=0))
    check_unconfirmed(api, sql, plan)
    state = complete(api, confirm(api, plan))
    assert sql('SELECT price FROM oc_product WHERE product_id=100001') == '25.0000'
    undo = rollback(api, state['operation'])
    complete(api, confirm(api, undo))
    assert sql('SELECT price FROM oc_product WHERE product_id=100001') == '10.1234'
    print('Flow apply and rollback OK', flush=True)
    from schedule_test import ORIGIN, services
    tmp = peaks.parent
    system = tmp/'upload/extension/ocn_exchange/system'
    with ExitStack() as stack:
        port = None
        if os.getenv('OCN_FLOW_SFTP'):
            from feeds15 import credentials, sftp, HOST
            credentials()
            port, pin, reads = stack.enter_context(sftp(tmp, {'/flow.csv':single}))
        feed, _ = stack.enter_context(services(tmp, system/'library/source.php', php, port))
        feed.files['/flow.csv'] = single
        scheduled = send('schedule', **ref, url=ORIGIN+'/flow.csv', interval=60)['flow']
        ref['revision'] = scheduled['revision']
        cli = php + ['-d', 'curl.cainfo='+str(tmp/'lab.pem'), system/'schedule.php', '--run='+ref['id']]
        run = subprocess.run(cli, cwd=tmp, capture_output=True, timeout=45)
        assert run.returncode == 0, (run.stdout[:200],run.stderr[:200])
        entry = send('runs', **ref)['runs'][0]
        assert entry['source']=='schedule' and entry['status']=='ok' and entry['rows']==1
        assert feed.requests == ['/flow.csv']
        assert sql('SELECT price FROM oc_product WHERE product_id=100001') == '10.1234'
        ref['revision'] = send('unschedule', **ref)['flow']['revision']
        print('Flow HTTPS CLI dry run OK', flush=True)
        if port:
            for fingerprint, expected in [(pin,0),('A'*43,1)]:
                task = send('schedule', **ref, url='sftp://'+HOST+'/flow.csv', secret='LAB',
                            pin=fingerprint, interval=60)['flow']
                ref['revision'] = task['revision']
                run = subprocess.run(cli, cwd=tmp, capture_output=True, timeout=45)
                assert run.returncode == expected, (run.stdout[:200],run.stderr[:200])
                assert reads == ['/flow.csv']
                entry = send('runs', **ref)['runs'][0]
                assert entry['status'] == ('error' if expected else 'ok')
                ref['revision'] = send('unschedule', **ref)['flow']['revision']
            print('Flow SFTP CLI and pin mismatch OK', flush=True)
        import flow_queue_test
        flow_queue_test.test(locals())
    output.update(mode='file', format='csv')

    import api_test
    api_test.test((api, request, sql, peaks, base, secret, php))
    for count in ([100] if os.getenv('OCN_FLOW_QUICK') else [10000, 50000, 100000]):
        data = b'product_id;price;quantity\n' + b''.join(f'{i+1};20;5\n'.encode() for i in range(count))
        start = time.perf_counter()
        body = send('run', data, binary=True, graph=graph)
        print('HTTP CSV', count, len(body), round(time.perf_counter()-start, 3), flush=True)
        assert len(body.splitlines()) == count+1 and b'25' in body.splitlines()[1], body[:140]
    send('delete', **ref, error=True)
    if not os.getenv('OCN_FLOW_UI'):
        assert not send('delete', **ref, ocn_risk_ack='1')['flows']
    import supplier_test as supplier
    supplier.seed(sql, 1)
    settings = dict(mode='products', store_id='0', language_id=language, supplier='1', markup='25',
                    rounding='nearest', step='1', sku_map='EXT-001=200001', category_map='Laptops=18',
                    key='supplier_sku', columns=supplier.HEADERS, mapping=supplier.MAPPING, format='csv',
                    encoding='UTF-8', delimiter=';', decimal='.', sheet='0', header='1')
    profile = api(supplier.PROFILE+'save', dict(name='Flow Vendor', kind='import',
                  settings=json.dumps(settings, ensure_ascii=False)))['id']
    output.update(mode='products', key='supplier_sku', profile_id=profile, fields=supplier.MAPPING)
    graph['nodes'].pop(1)
    graph['edges'] = [{'from':'n1','to':'n3'}]
    file = supplier.csv_file(supplier.HEADERS, [['EXT-001', '100', '8', 'Laptops']])
    result = send('run', file, graph=graph)
    assert result['rows'] == 1 and result['issues'] == 0
    assert sql('SELECT price FROM oc_product WHERE product_id=200001') == '75.0000'
    print('Flow HTTP + supplier OK', flush=True)
    if os.getenv('OCN_FLOW_UI'):
        for lang in ('ru-ru', 'en-gb'):
            sql("UPDATE oc_setting SET value='" + lang + "' WHERE `key`='config_language_admin'")
            subprocess.run(['node', os.path.join(os.path.dirname(__file__), 'flow_ui.cjs')],
                           env=dict(os.environ, TEST_URL=base.split('index.php')[0], LAB_PASS=secret, LAB_LANG=lang), check=True)
        send('delete', **ref, ocn_risk_ack='1')
