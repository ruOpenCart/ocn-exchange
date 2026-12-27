"""Guest checkout with a real variant and a required stock option on clean.py's disposable shop."""
from http.cookiejar import CookieJar
import json
import urllib.request as http
from urllib.parse import urlencode

from details_test import EXPORT, csv_file
from import_test import IMPORT
from layer_fixture import seed
from layers_test import FIELDS, edit
from operation_test import OP, complete, confirm, rollback


def enable(sql):
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    sql("UPDATE oc_product SET status=1, date_available=CURDATE() WHERE product_id IN (200001,300001)")
    assert not sql("SELECT value FROM oc_setting WHERE `key`='config_mail_engine'")


def checkout(base, sql, simple=False):
    """Run the storefront requests with a new guest session. No administrative API or order SQL writes."""
    store = base.split('admin/')[0]
    assert store.startswith('http://127.0.0.1:') and store != base
    guest = http.build_opener(http.ProxyHandler({}), http.HTTPCookieProcessor(CookieJar()))

    def request(route, form=None, page=False):
        body = None if form is None else urlencode(form).encode()
        with guest.open(store + 'index.php?route=' + route + '&language=en-gb', body, timeout=30) as response:
            data = response.read().decode('utf-8')
        if page:
            return data
        assert data.startswith('{'), (route, data[:250])
        result = json.loads(data)
        assert not result.get('error'), (route, result)
        return result

    previous = int(sql('SELECT COALESCE(MAX(order_id),0) FROM oc_order'))
    product, model = (200001, 'SX-1') if simple else (300001, 'VX-1')
    assert model in request(f'product/product&product_id={product}', page=True)
    assert request('checkout/cart.add', {'product_id': product, 'quantity': 1})['success']
    assert 'checkout/register' in request('checkout/checkout', page=True)
    zone = sql("SELECT zone_id FROM oc_zone WHERE country_id=222 AND status=1 ORDER BY zone_id LIMIT 1")
    details = dict(account=0, firstname='Test', lastname='Exchange', email='guest@example.invalid',
                   telephone='00000000000', address_match=0, shipping_firstname='Test', shipping_lastname='Exchange')
    for prefix in ('payment_', 'shipping_'):
        details.update({prefix + key: val for key, val in dict(address_1='1 Test Street', city='Aberdeen',
                       postcode='AB1 2AB', country_id=222, zone_id=zone).items()})
    assert request('checkout/register.save', details).get('success')
    assert 'flat' in request('checkout/shipping_method.quote')['shipping_methods']
    assert request('checkout/shipping_method.save', dict(shipping_method='flat.flat'))['success']
    assert 'cod' in request('checkout/payment_method.getMethods')['payment_methods']
    assert request('checkout/payment_method.save', dict(payment_method='cod.cod'))['success']
    assert request('checkout/payment_method.agree', dict(agree=1), page=True) == '[]'
    assert 'payment/cod' in request('checkout/confirm.confirm', page=True)
    redirect = request('extension/opencart/payment/cod.confirm')['redirect']
    assert redirect.startswith(store) and 'checkout/success' in redirect
    with guest.open(redirect, timeout=30) as response:
        assert 'Your order has been placed' in response.read().decode('utf-8')
    if simple:
        order = sql(f"""SELECT o.order_id FROM oc_order o
            JOIN oc_order_product p USING(order_id)
            JOIN oc_order_history h ON h.order_id=o.order_id AND h.order_status_id=o.order_status_id
            WHERE o.order_id>{previous} AND o.order_status_id=1 AND o.customer_id=0
            AND p.product_id={product} AND p.quantity=1""")
        assert order.isdigit()
        print('Guest COD order', order, 'simple product', product, flush=True)
        return
    order = sql(f"""SELECT o.order_id FROM oc_order o
        JOIN oc_order_product p ON o.order_id=p.order_id
        JOIN oc_order_option v ON v.order_id=o.order_id AND v.order_product_id=p.order_product_id
        JOIN oc_order_history h ON o.order_id=h.order_id AND o.order_status_id=h.order_status_id
        WHERE o.order_id>{previous} AND o.order_status_id=1 AND o.customer_id=0
        AND p.product_id=300001 AND p.master_id=200001 AND p.quantity=1
        AND v.product_option_id=500001 AND v.product_option_value_id=400001""")
    assert order.isdigit(), 'Missing order history, variant or option'
    print('Guest COD order', order, 'variant 300001 option 400001', flush=True)


def cases(api, sql, peaks, browser, base, token, demo):
    assert not demo and sql('SELECT DATABASE()') == 'exchange_lab'
    en, ru = seed(sql, 1)
    enable(sql)
    scope = dict(store_id=0, language_id=ru)
    fields = FIELDS + ['export_id']

    def plan():
        opts = dict(entity='products', ids='200001', format='csv', **scope) | {'columns[]': FIELDS}
        task = api(EXPORT + 'start', opts)
        while not task['done']:
            task = api(EXPORT + 'step', dict(job=task['job']))
        assert task['processed'] == 1
        data = csv_file(fields, [edit(1, task['job'])])
        options = dict(mode='products', **scope)
        info = api(IMPORT + 'upload', ('order.csv', data, options))
        state = api(IMPORT + 'start', dict(options, job=info['job'], revision=info['revision'],
                                          key='product_id', decimal='.') | {'mapping[]': fields})
        ref = dict(job=state['job'], revision=state['revision'])
        while not state['done']:
            state = api(IMPORT + 'step', ref)
        assert api(IMPORT + 'results', ref)['summary']['changed'] == 1
        return confirm(api, api(OP + 'preview', ref))

    def verify(parent, variant, option, changed):
        row = sql(f"""SELECT p.quantity,v.quantity,o.quantity,v.price,o.price,d.name,
            (SELECT COUNT(*) FROM oc_product_discount WHERE product_id=p.product_id)
            FROM oc_product p JOIN oc_product v ON v.master_id=p.product_id
            JOIN oc_product_option_value o ON o.product_id=p.product_id
            JOIN oc_product_description d ON d.product_id=p.product_id AND d.language_id={en}
            WHERE p.product_id=200001""")
        extra = ['115.0000','6.5000','Light 1','2'] if changed else ['120.0000','5.0000','Lamp 1','0']
        assert row.split('\t') == [str(parent), str(variant), str(option)] + extra, row

    pending = plan()
    verify(100, 30, 20, False)
    checkout(base, sql)
    verify(99, 29, 19, False)
    blocked = complete(api, pending)
    assert blocked['conflicts'] == 1 and not blocked['applied']
    verify(99, 29, 19, False)
    applied = complete(api, plan())
    assert applied['applied'] == 1 and not applied['conflicts']
    verify(90, 25, 15, True)
    pending = confirm(api, rollback(api, applied['operation']))
    checkout(base, sql)
    verify(89, 24, 14, True)
    blocked = complete(api, pending)
    assert blocked['conflicts'] == 1 and not blocked['applied']
    verify(89, 24, 14, True)
    print('Both checkouts decremented parent, variant and option. Import and rollback conflicts preserved the row.')
