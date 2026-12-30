"""OCN_FLOW_SCALE=1 clean.py --flow. Only the private disposable MariaDB shop."""
import csv
import io
import json
import time
from upgrade_test import seed


def cases(api, request, sql, peaks, base, secret, php):
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    route = 'extension/ocn_exchange/import.flow'
    language = sql("SELECT language_id FROM oc_language WHERE code='en-gb'")
    fields = ['product_id', 'price', 'quantity']

    def measure(label, data, binary=True):
        start = time.perf_counter()
        out = request(route, data, True) if binary else api(route, data)
        if binary and out.startswith(b'{'):
            print(json.loads(out),flush=True)
            for log in (peaks.parent/'upload/system/storage/logs').glob('*.log'):
                for line in log.read_text(errors='replace').splitlines():
                    if 'OCN Exchange flow failure' in line:
                        print(line,flush=True)
        elapsed = time.perf_counter() - start
        peak = int(peaks.read_text().splitlines()[-1]) / 1048576
        print(count, label, round(elapsed, 3), 's', peak, 'MiB', flush=True)
        return out

    def payload(nodes, edges):
        graph = dict(nodes=[dict(id=f'n{i}', type=k, config=c) for i, (k,c) in enumerate(nodes, 1)],
                     edges=[{'from':f'n{x}', 'to':f'n{y}'} for x,y in edges])
        return dict(payload=json.dumps(dict(action='run',graph=graph)))

    old = 0
    for count in [10000, 50000, 100000]:
        seed(sql, 'oc_', 100001+old, f'SCALE{count}-', count-old)
        old = count
        target = ('output', dict(mode='file', fields=fields, format='json'))
        formula = ('formula', dict(field='price', op='percent', value='25'))
        params = payload([('source', dict(format='catalog', store_id=0, language_id=language)),
                          ('filter',dict(field='product_id',op='gt',value='100000')), formula, target],
                         [(1,2),(2,3),(3,4)])
        body = measure('catalog JSON',params)
        assert body.startswith(b'['), body[:300]
        rows = json.loads(body)
        assert len(rows) == count, len(rows)
        for i,row in enumerate(rows,100001):
            assert int(row['product_id'])==i and str(row['price'])=='12.6543' and int(row['quantity'])==7, row
        del rows, body

        def feed(parity):
            return b'product_id;price;quantity\n'+b''.join(
                f'{100001+i};{20 if i%2==parity else 30};{5+parity}\n'.encode() for i in range(count))
        src = ('source',dict(format='csv'))
        merge = ('merge',dict(key='product_id', field='price',mode='min'))
        target[1]['format']='csv'
        params = payload([src,src,merge,formula,target],[(1,3),(2,3),(3,4),(4,5)])
        first,second = feed(0),feed(1)
        data = ('first.csv',first,params,{'file_n2':second})
        body = measure('merge CSV',data)
        reader = csv.reader(io.StringIO(body.decode('utf-8-sig')),delimiter=';')
        assert next(reader)==fields, body[:300]
        seen=0
        for i,row in enumerate(reader):
            assert row==[str(100001+i),'25',str(5+i%2)],row
            seen+=1
        assert seen==count
        target[1].update(mode='prices',key='product_id',language_id=language,store_id=0)
        params = payload([src,src,merge,formula,target],[(1,3),(2,3),(3,4),(4,5)])
        checked = measure('merge + DB dry run',('first.csv',first,params,{'file_n2':second}),False)
        assert checked['rows']==count and checked['issues']==0, (checked['rows'],checked['issues'])
        assert sql('SELECT COUNT(*) FROM oc_product WHERE product_id>=100001 AND price=10.1234 AND quantity=7')==str(count)
        print('Verified',count,'catalog, merge and dry run without product changes',flush=True)
