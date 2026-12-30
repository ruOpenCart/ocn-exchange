"""Small installed-package acceptance test for each isolated platform and Updater."""
import json
from operation_test import OP, complete, confirm, rollback

ROUTE = 'extension/ocn_exchange/import.flow'


def smoke(api, request, sql, product=None, rollback_check=True):
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    assert 'id="flow-root"' in request('extension/ocn_exchange/module/exchange')
    if product is None:
        from upgrade_test import seed
        product = 350001
        seed(sql, 'oc_', product, 'FLOW-SMOKE-', 1)
    query = f'SELECT price,quantity FROM oc_product WHERE product_id={product}'
    original = sql(query)
    assert original
    graph = dict(nodes=[dict(id='n1', type='source', config=dict(format='csv')),
                        dict(id='n2', type='formula', config=dict(field='price', op='percent', value='25')),
                        dict(id='n3', type='output', config=dict(mode='prices', key='product_id',
                             fields=['product_id','price','quantity']))],
                 edges=[{'from':'n1','to':'n2'}, {'from':'n2','to':'n3'}])
    file = f'product_id;price;quantity\n{product};20;5\n'.encode()

    def call(action, **values):
        fields = dict(payload=json.dumps(dict(action=action, **values)))
        return api(ROUTE, ('flow.csv', file, fields) if action in ('preview','run') else fields)

    assert sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() "
               "AND TABLE_NAME IN ('oc_ocn_exchange_api_sync','oc_ocn_exchange_api_seen','oc_ocn_exchange_api_write') "
               "AND ENGINE='InnoDB'") == '3'
    assert not sql("SELECT value FROM oc_setting WHERE `key`='module_ocn_exchange_api_status' AND value='1'")
    modern = json.loads(json.dumps(graph))
    modern['nodes'][0]['config'] = dict(format='json')
    modern['nodes'][1].update(type='currency', config=dict(field='price',value='1.25',to='',**{'from':''}))
    payload = dict(payload=json.dumps(dict(action='preview',graph=modern)))
    rows = json.dumps([dict(product_id=product,price='20',quantity=5)]).encode()
    trace = api(ROUTE, ('price.json',rows,payload))['trace']
    assert trace['n3']['rows'][0]['price']=='25' and trace['n3']['origins']==['n1:1']
    name = 'OCN Flow matrix'
    previous = [f for f in call('list')['flows'] if f['name']==name]
    if previous:
        assert not rollback_check and call('load',id=previous[0]['id'])['flow']['graph']==graph
        saved = previous[0]
    else:
        saved = call('save',name=name,graph=graph)['flow']
    ref = dict(id=saved['id'],revision=saved['revision'])
    assert call('preview',graph=graph)['trace']['n2']['rows'][0]['price']=='25'
    result = call('run',**ref)
    assert not result['issues'] and result['rows']==1
    assert len(call('runs',**ref)['runs'])==1+len(previous)
    assert sql(query)==original
    if rollback_check:
        plan = api(OP+'preview',dict(job=result['job'],revision=result['revision'],skip=0))
        state = complete(api,confirm(api,plan))
        assert sql(query)=='25.0000\t5'
        complete(api,confirm(api,rollback(api,state['operation'])))
        assert sql(query)==original
    print('Flow OK', 'apply + rollback' if rollback_check else 'dry run', 'prior runs',len(previous),flush=True)
