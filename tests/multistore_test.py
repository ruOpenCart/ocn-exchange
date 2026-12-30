"""Two stores and two catalog languages in clean.py's disposable original OpenCart shop."""
import csv
from html import escape
import io
import json
import re
from urllib.parse import urlencode
from xml.etree import ElementTree as ET

from import_test import IMPORT
from operation_test import OP, complete, confirm, rollback

EXPORT = 'extension/ocn_exchange/export.'


def cases(api, sql, browser, base, token, xml=False):
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    first = int(sql("SELECT language_id FROM oc_language WHERE code='en-gb'"))
    assert not sql("SELECT language_id FROM oc_language WHERE code='fr-ca'")
    second = int(sql("INSERT INTO oc_language SET name='MS French',code='fr-ca',locale='fr_CA.UTF-8',"
                     "extension='',status=1,sort_order=42; SELECT LAST_INSERT_ID()"))
    shop = int(sql("INSERT INTO oc_store SET name='MS North',url='https://north.invalid/'; SELECT LAST_INSERT_ID()"))
    assert first != second and shop > 0
    others = {int(i) for i in sql('SELECT language_id FROM oc_language WHERE status=1').splitlines()} - {first, second}

    def check(mode, columns, records, store=shop, language=second, expected='changed'):
        scope = dict(mode=mode, store_id=store, language_id=language)
        stream = io.StringIO()
        csv.writer(stream, delimiter=';').writerows([columns, *records])
        upload = api(IMPORT + 'upload', ('multistore.csv', stream.getvalue().encode('utf-8'), scope))
        key = 'category_id' if mode == 'categories' else 'product_id' if 'product_id' in columns else 'model'
        state = api(IMPORT + 'start', dict(scope, job=upload['job'], revision=upload['revision'], key=key,
                                          decimal='.') | {'mapping[]': columns})
        identity = dict(job=state['job'], revision=state['revision'])
        assert api(IMPORT + 'step', identity)['done']
        result = api(IMPORT + 'results', identity)
        assert result['summary'][expected] == len(records), (mode, expected, result['rows'])
        return identity

    def preview(identity, stores, count=1):
        plan = api(OP + 'preview', identity)
        assert plan['total'] == count and plan['token'] and not plan['excluded'], plan['rows']
        actual = {int(re.search(r'\(#(\d+)\)$', title)[1]) for title in plan['stores']}
        assert actual == stores, (actual, stores)
        return plan

    def apply(plan):
        result = complete(api, confirm(api, plan))
        assert result['applied'] == plan['total'] and not result['conflicts']
        return result

    def download(options, columns, expected):
        assert api(EXPORT + 'count', options)['total'] == expected
        job = api(EXPORT + 'start', dict(options, format='csv') | {'columns[]': columns})['job']
        state = api(EXPORT + 'step', dict(job=job))
        assert state['done'] and state['processed'] == expected
        with browser.open(base + EXPORT + 'download&job=' + job + token, timeout=20) as response:
            assert 'attachment' in response.headers['Content-Disposition']
            data = response.read().decode('utf-8-sig')
        rows = list(csv.reader(io.StringIO(data), delimiter=';'))[1:]
        assert len(rows) == expected
        return job, rows

    def stores(entity, ident):
        return {int(value) for value in sql(
            f'SELECT store_id FROM oc_{entity}_to_store WHERE {entity}_id={ident}').splitlines()}

    def names(entity, ident):
        pairs = sql(f'SELECT language_id,name FROM oc_{entity}_description WHERE {entity}_id={ident}')
        return {int(key): value for key, value in (pair.split('\t', 1) for pair in pairs.splitlines())}

    # Create a private branch, then share only its root with the default store.
    root, leaf = 'MS Racine', 'MS Feuille'
    path = root + ' > ' + leaf
    tree = check('categories', ['category_path'], [[path], [root]], expected='new')
    assert not apply(preview(tree, {shop}, 2))['can_rollback']
    parent, child = [int(sql(f"SELECT category_id FROM oc_category_description WHERE name='{name}' "
                             f"AND language_id={second}")) for name in (root, leaf)]
    assert stores('category', child) == stores('category', parent) == {shop}
    sql(f'INSERT INTO oc_category_to_store (category_id,store_id) VALUES ({parent},0)')
    sql(f"UPDATE oc_category_description SET name='MS Root' WHERE category_id={parent} AND language_id={first}")
    categories = dict(entity='categories', store_id=shop, language_id=second, ids=f'{parent},{child}')
    fields = ['category_id', 'category_path']
    tree_job, rows = download(categories, fields, 2)
    assert dict(rows) == {str(parent): root, str(child): path}
    assert download(dict(categories, store_id=0, language_id=first), fields, 1)[1] == [[str(parent), 'MS Root']]
    check('categories', ['category_id', 'name'], [[child, 'MS Outside']], store=0, expected='error')
    renamed = check('categories', ['category_id', 'name'], [[parent, 'MS Tronc']])
    cat_op = apply(preview(renamed, {0, shop}))
    extra_categories = dict.fromkeys(others, root)
    assert names('category', parent) == {first: 'MS Root', second: 'MS Tronc'} | extra_categories
    assert dict(download(categories, fields, 2)[1])[str(child)] == 'MS Tronc > ' + leaf
    apply(rollback(api, cat_op['operation']))
    assert names('category', parent) == {first: 'MS Root', second: root} | extra_categories

    columns = ['model', 'name', 'price', 'quantity', 'category', 'status']
    shared, private, home = 'MS-RC-BOTH', 'MS-RC-NORTH', 'MS-RC-HOME'
    create = check('products', columns, [[shared, 'MS Commun', '12.3456', 6, root, 1],
                                         [private, 'MS Nord', '0', 0, path, '']], expected='new')
    assert not apply(preview(create, {shop}, 2))['can_rollback']
    local = check('products', columns, [[home, 'MS Home', '4', 5, parent, 1]], 0, first, 'new')
    apply(preview(local, {0}))
    both, north, main = [int(sql(f"SELECT product_id FROM oc_product WHERE model='{model}'"))
                         for model in (shared, private, home)]
    assert stores('product', both) == stores('product', north) == {shop}
    assert stores('product', main) == {0}
    extra_products = dict.fromkeys(others, 'MS Commun')
    assert names('product', both) == {first: 'MS Commun', second: 'MS Commun'} | extra_products
    sql(f'INSERT INTO oc_product_to_store (product_id,store_id) VALUES ({both},0)')
    sql(f"UPDATE oc_product_description SET name='MS Shared' WHERE product_id={both} AND language_id={first}")
    products = dict(entity='products', model='MS-RC-', language_id=second, store_id=shop)
    fields = ['product_id', 'name', 'price', 'quantity', 'status']
    source, rows = download(products, fields, 2)
    assert {r[0]: r[1:] for r in rows} == {
        str(both): ['MS Commun', '12.3456', '6', '1', source], str(north): ['MS Nord', '0.0000', '0', '0', source]}
    original = dict(products, language_id=first, store_id=0)
    assert {r[1] for r in download(original, fields, 2)[1]} == {'MS Shared', 'MS Home'}
    for filters, total in [({'name': 'MS Shared'}, 0), ({'language_id': first, 'name': 'MS Shared'}, 1),
                           ({'category_id': parent}, 1), ({'category_id': parent, 'subcategories': 1}, 2),
                           ({'stock': 'out', 'status': 0}, 1), ({'ids': main}, 0), ({'store_id': 0, 'ids': north}, 0)]:
        assert api(EXPORT + 'count', products | filters)['total'] == total, filters
    check('products', ['model', 'name'], [[private, 'MS Outside']], store=0, expected='error')
    check('products', ['model', 'category'], [[home, child]], store=0, expected='error')
    for store_id, language_id, expected in [(shop,second,{str(both):'MS Commun',str(north):'MS Nord'}),
                                               (0,first,{str(both):'MS Shared',str(main):'MS Home'})]:
        graph = dict(nodes=[dict(id='src',type='source',config=dict(format='catalog',store_id=store_id,language_id=language_id)),
                            dict(id='filter',type='filter',config=dict(field='model',op='contains',value='MS-RC-')),
                            dict(id='end',type='output',config=dict(mode='file',format='json',fields=['product_id','name']))],
                     edges=[{'from':'src','to':'filter'},{'from':'filter','to':'end'}])
        body = urlencode(dict(payload=json.dumps(dict(action='run',graph=graph)))).encode()
        with browser.open(base+'extension/ocn_exchange/import.flow'+token,body,timeout=60) as response:
            data=json.load(response)
        assert {str(r['product_id']):r['name'] for r in data}==expected, data
    print('Flow catalog JSON: store isolation and language OK',flush=True)
    # Use a separate flow output for the private store and for the shared SKU.
    def flow_check(product, title, store, lang, expected):
        cols = ['product_id', 'name', 'price', 'quantity']
        config = dict(mode='products', key='product_id', fields=cols, store_id=store, language_id=lang)
        graph = dict(nodes=[dict(id='n1', type='source', config=dict(format='csv')),
                            dict(id='n2', type='formula', config=dict(field='price', op='percent', value='25')),
                            dict(id='n3', type='output', config=config)],
                     edges=[{'from':'n1','to':'n2'}, {'from':'n2','to':'n3'}])
        body = (';'.join(cols)+f'\n{product};{title};20;9\n').encode()
        result = api('extension/ocn_exchange/import.flow',
                     ('stores.csv', body, dict(payload=json.dumps(dict(action='run', graph=graph)))))
        ref = dict(job=result['job'], revision=result['revision'])
        summary = api(IMPORT+'results', ref)['summary']
        assert summary[expected]==1, summary
        return ref

    flow_check(north, 'MS Outside', 0, first, 'error')
    assert names('product', north)[second] == 'MS Nord'
    before = names('product', both)
    flow_ref = flow_check(both, 'MS Vérifié', shop, second, 'changed')
    assert names('product', both)==before
    flow_state = apply(preview(flow_ref, {0, shop}))
    assert names('product', both)==before | {second:'MS Vérifié'}
    assert sql(f'SELECT price,quantity FROM oc_product WHERE product_id={both}')=='25.0000\t9'
    apply(rollback(api, flow_state['operation']))
    assert names('product', both)==before
    assert sql(f'SELECT price,quantity FROM oc_product WHERE product_id={both}')=='12.3456\t6'
    print('Flow two stores, private rejection, language isolation, shared price + stock, rollback OK', flush=True)
    # Product-category links are global. The private category must only appear in its own store.
    link = check('products', ['model', 'category'], [[shared, child]])
    linked = apply(preview(link, {0, shop}))
    assert api(EXPORT + 'count', dict(original, category_id=child))['total'] == 0
    assert api(EXPORT + 'count', dict(products, category_id=child))['total'] == 2
    selection = ['product_id', 'category']
    tagged, north_rows = download(dict(products, ids=both), selection, 1)
    assert set(north_rows[0][1].split(' | ')) == {root, leaf}
    assert download(dict(original, ids=both), selection, 1)[1][0][1] == 'MS Root'
    apply(rollback(api, linked['operation']))
    assert sql(f'SELECT category_id FROM oc_product_to_category WHERE product_id={both}') == str(parent)
    print('Multistore creation, private and shared visibility, localized paths and filters OK', flush=True)

    # The snapshot belongs to a single store and language even when the product belongs to both.
    fields = ['product_id', 'name', 'price', 'quantity', 'export_id']
    edit = [[both, 'MS Modifié', '15.1250', 0, source]]
    check('products', fields, edit, store=0, expected='conflict')
    check('products', fields, edit, language=first, expected='conflict')
    plan = preview(check('products', fields, edit), {0, shop})

    def verify(title, price, quantity):
        assert stores('product', both) == {0, shop}
        assert names('product', both) == {first: 'MS Shared', second: title} | extra_products
        assert sql(f'SELECT price,quantity FROM oc_product WHERE product_id={both}') == f'{price}\t{quantity}'
        assert sql(f'SELECT category_id FROM oc_product_to_category WHERE product_id={both}') == str(parent)

    # Remove write rights between preview and confirmation. Restore the test account even on failure.
    group = int(sql('SELECT user_group_id FROM oc_user WHERE user_id=1'))
    access = ['extension/ocn_exchange/module/exchange', EXPORT[:-1], IMPORT[:-1], OP[:-1], 'catalog/product']
    rights = json.dumps(dict(access=access, modify=[IMPORT[:-1]]))
    restricted = int(sql(f"INSERT INTO oc_user_group SET name='MS audit',permission='{rights}'; SELECT LAST_INSERT_ID()"))
    try:
        sql(f'UPDATE oc_user SET user_group_id={restricted} WHERE user_id=1')
        assert api(EXPORT + 'count', products)['total'] == 2
        api(EXPORT + 'count', categories, True)
        api(EXPORT + 'count', dict(products, category_id=child), True)
        api(EXPORT + 'start', dict(products, format='csv') | {'columns[]': selection}, True)
        api(EXPORT + 'download&job=' + tree_job, None, True)
        api(EXPORT + 'download&job=' + tagged, None, True)
        api(OP + 'confirm', dict(operation=plan['operation'], token=plan['token'], confirm=1, ocn_risk_ack=1), True)
    finally:
        sql(f'UPDATE oc_user SET user_group_id={group} WHERE user_id=1')
        sql(f'DELETE FROM oc_user_group WHERE user_group_id={restricted}')
    verify('MS Commun', '12.3456', 6)
    state = apply(plan)
    verify('MS Modifié', '15.1250', 0)
    for opts, title in [(original, 'MS Shared'), (products, 'MS Modifié')]:
        row = download(dict(opts, ids=both), ['name', 'price', 'quantity', 'product_id'], 1)[1][0]
        assert row[:3] == [title, '15.1250', '0']
    apply(rollback(api, state['operation']))
    verify('MS Commun', '12.3456', 6)

    # Changing just the store binding invalidates the entire row, including price, stock and name.
    pending = confirm(api, preview(check('products', fields, edit), {0, shop}))
    sql(f'DELETE FROM oc_product_to_store WHERE product_id={both} AND store_id=0')
    try:
        result = complete(api, pending)
        assert result['conflicts'] == 1 and not result['applied']
        assert stores('product', both) == {shop}
    finally:
        sql(f'INSERT INTO oc_product_to_store (product_id,store_id) VALUES ({both},0)')
    verify('MS Commun', '12.3456', 6)
    print('Multistore permissions, snapshot scope, shared stock, localized edit, rollback and binding race OK', flush=True)
    if not xml:
        return

    def document(fmt, options, fields, expected):
        job = api(EXPORT + 'start', dict(options, format=fmt) | {'columns[]': fields})['job']
        state = api(EXPORT + 'step', dict(job=job))
        assert state['done'] and state['processed'] == len(expected)
        with browser.open(base + EXPORT + 'download&job=' + job + token, timeout=20) as response:
            assert response.headers.get_content_type() == 'application/xml'
            root = ET.fromstring(response.read())
        categories = options['entity'] == 'categories'
        records = root.findall('category' if categories else 'product' if fmt == 'xml' else 'shop/offers/offer')
        assert len(records) == len(expected)
        assert {int(r.findtext(fields[0])): r.findtext(fields[1]) for r in records} == expected
        if not categories:
            assert all(r.findtext('export_id') == job for r in records)
        return root, records

    document('xml', categories, ['category_id', 'category_path'], {parent: root, child: path})
    document('xml', dict(categories, store_id=0, language_id=first), ['category_id', 'category_path'], {parent: 'MS Root'})
    api(EXPORT + 'start', dict(categories, format='yml') | {'columns[]': ['category_id']}, True)
    for fmt in ('xml', 'yml'):
        columns = ['product_id', 'name', 'price', 'quantity']
        document(fmt, original, columns, {both: 'MS Shared', main: 'MS Home'})
        tree, records = document(fmt, products, columns, {both: 'MS Commun', north: 'MS Nord'})
        title = 'MS Édité & <test> ' + fmt
        record = next(r for r in records if int(r.findtext('product_id')) == both)
        record.find('name').text = title
        record.find('price').text = '15.1250'
        record.find('quantity').text = '0'
        payload = ET.tostring(tree, encoding='utf-8', xml_declaration=True)

        def compare(store, language):
            scope = dict(mode='products', store_id=store, language_id=language)
            data = api(IMPORT + 'upload', ('multi.' + fmt, payload, scope))
            assert data['mapping'] == ([''] if fmt == 'yml' else []) + columns + ['export_id']
            begin = dict(scope, job=data['job'], revision=data['revision'], key='product_id', decimal='.')
            info = api(IMPORT + 'start', begin | {'mapping[]': data['mapping']})
            ref = dict(job=info['job'], revision=info['revision'])
            assert api(IMPORT + 'step', ref)['done']
            return ref, api(IMPORT + 'results', ref)['summary']

        for wrong in ((0, second), (shop, first)):
            _, summary = compare(*wrong)
            assert summary['changed'] == 0 and summary['conflict'] >= 1, summary
        ref, summary = compare(shop, second)
        assert summary['changed'] == summary['unchanged'] == 1, summary
        state = apply(preview(ref, {0, shop}))
        verify(escape(title), '15.1250', 0)
        document(fmt, products, columns, {both: title, north: 'MS Nord'})
        apply(rollback(api, state['operation']))
        verify('MS Commun', '12.3456', 6)
        print(fmt, 'multistore filters, scope, localized name and global price/quantity rollback OK', flush=True)
