"""Two catalog languages and two stores on clean.py's disposable OpenCart 4.1.0.4 shop."""
import csv
import io
import json
from pathlib import Path
import re

from details_test import EXPORT, FIELDS, csv_file
from import_test import IMPORT
from layer_fixture import seed
from layers_test import FIELDS as LAYER_FIELDS, edit as layer_edit
from operation_test import OP, complete, confirm, rollback

PID = 11001
MODEL = 'SCOPE-110'
STORE_URL = 'https://scope-110.invalid/'
IMAGES = [f'catalog/demo/hp_{i}.jpg' for i in (1, 2, 3)]
COLUMNS = ['product_id', *FIELDS]
EDIT = [IMAGES[2], IMAGES[1] + ' | ' + IMAGES[0], '{"1":"Светодиод"}', 'Sony',
        'Лампа 110', 'Свет и уют', 'лампа, свет', 'scope-led-ru']


def demo_csv(pid):
    return b'\xef\xbb\xbf' + csv_file(COLUMNS, [[pid, *EDIT]])


def fixture(sql):
    """Create isolated rows only. Keep the existing demo products and stores intact."""
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    en, ru = [int(sql(f"SELECT language_id FROM oc_language WHERE code='{code}' AND status=1"))
              for code in ('en-gb', 'ru-ru')]
    assert en != ru
    assert not sql(f"SELECT store_id FROM oc_store WHERE url='{STORE_URL}' OR name='OCN North'")
    assert not sql(f"SELECT product_id FROM oc_product WHERE product_id={PID} OR model='{MODEL}'")
    for table in ('product_description', 'product_image', 'product_attribute', 'product_to_store'):
        assert not sql(f'SELECT product_id FROM oc_{table} WHERE product_id={PID}')
    assert not sql(f"SELECT seo_url_id FROM oc_seo_url WHERE (`key`='product_id' AND `value`='{PID}') "
                   "OR keyword LIKE 'scope-%'")
    assert sql('SELECT product_id FROM oc_product WHERE product_id=28') == '28'
    htc, sony = [int(sql(f"SELECT manufacturer_id FROM oc_manufacturer WHERE name='{name}'"))
                 for name in ('HTC', 'Sony')]
    fields = [row.split()[0] for row in sql('SHOW COLUMNS FROM oc_product').splitlines()]
    overrides = dict(product_id=str(PID), master_id='0', model=f"'{MODEL}'", image=f"'{IMAGES[0]}'",
                     manufacturer_id=str(htc), status='0')
    select = ','.join(overrides.get(name, f'`{name}`') for name in fields)
    shop = int(sql(f"""START TRANSACTION;
        INSERT INTO oc_store SET name='OCN North',url='{STORE_URL}';
        SET @north=LAST_INSERT_ID();
        INSERT INTO oc_manufacturer_to_store (manufacturer_id,store_id) VALUES ({htc},@north),({sony},@north);
        INSERT INTO oc_product SELECT {select} FROM oc_product WHERE product_id=28;
        INSERT INTO oc_product_to_store (product_id,store_id) VALUES ({PID},0),({PID},@north);
        INSERT INTO oc_product_description (product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword)
            VALUES ({PID},{en},'Scope EN','','','Title EN','Description EN','Keywords EN'),
                   ({PID},{ru},'Scope RU','','','Title RU','Description RU','Keywords RU');
        INSERT INTO oc_product_image (product_id,image,sort_order)
            VALUES ({PID},'{IMAGES[1]}',3),({PID},'{IMAGES[2]}',9);
        INSERT INTO oc_product_attribute (product_id,attribute_id,language_id,text)
            VALUES ({PID},1,{en},'A EN'),({PID},2,{en},'B EN'),({PID},1,{ru},'A RU'),({PID},2,{ru},'B RU');
        INSERT INTO oc_seo_url (store_id,language_id,`key`,`value`,keyword,sort_order)
            VALUES (0,{en},'product_id','{PID}','scope-home-en',1),(0,{ru},'product_id','{PID}','scope-home-ru',2),
                   (@north,{en},'product_id','{PID}','scope-north-en',3),(@north,{ru},'product_id','{PID}','scope-north-ru',4);
        COMMIT; SELECT @north"""))
    assert shop > 0
    return shop, ru, en, PID


def cleanup(sql, shop, ru, en, pid):
    """Remove the dedicated 4140 demonstration records after undoing the operation."""
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    assert pid == PID and type(shop) is int and shop > 0
    assert sql(f"SELECT url FROM oc_store WHERE store_id={shop} AND name='OCN North'") == STORE_URL
    assert sql(f"SELECT model FROM oc_product WHERE product_id={PID} AND status=0") == MODEL
    stores = sql(f"SELECT store_id FROM oc_product_to_store WHERE product_id={PID} ORDER BY store_id")
    assert stores.splitlines() == ['0', str(shop)]
    assert sql(f"SELECT product_id FROM oc_product_to_store WHERE store_id={shop}") == str(PID)
    assert sql(f"SELECT keyword FROM oc_seo_url WHERE `key`='product_id' AND `value`='{PID}' ORDER BY keyword").splitlines() == [
        'scope-home-en', 'scope-home-ru', 'scope-north-en', 'scope-north-ru']
    assert sql(f'SELECT COUNT(*) FROM oc_product_image WHERE product_id={PID}') == '2'
    assert sql(f'SELECT COUNT(*) FROM oc_product_attribute WHERE product_id={PID}') == '4'
    assert set(sql(f'SELECT language_id FROM oc_product_description WHERE product_id={PID}').splitlines()) == {str(en), str(ru)}
    sql(f"""START TRANSACTION;
        DELETE FROM oc_seo_url WHERE `key`='product_id' AND `value`='{PID}' AND keyword LIKE 'scope-%';
        DELETE FROM oc_product_image WHERE product_id={PID};
        DELETE FROM oc_product_attribute WHERE product_id={PID};
        DELETE FROM oc_product_description WHERE product_id={PID};
        DELETE FROM oc_product_to_store WHERE product_id={PID};
        DELETE FROM oc_product WHERE product_id={PID} AND model='{MODEL}';
        DELETE FROM oc_manufacturer_to_store WHERE store_id={shop}
            AND manufacturer_id IN (SELECT manufacturer_id FROM oc_manufacturer WHERE name IN ('HTC','Sony'));
        DELETE FROM oc_store WHERE store_id={shop} AND url='{STORE_URL}';
        COMMIT""")


def observer(sql, peaks, ru):
    """A separate connection must see committed data inside the event handler."""
    tmp = peaks.parent
    assert tmp.name.startswith('ocnx-') and (tmp / 'db').resolve() == Path(sql('SELECT @@datadir')).resolve()
    target = tmp / 'upload/extension/ocn_exchange/admin/controller/labobserver.php'
    assert target.resolve().is_relative_to(tmp.resolve()) and not target.exists()
    target.write_text(r"""<?php
namespace Opencart\Admin\Controller\Extension\OcnExchange;
class Labobserver extends \Opencart\System\Engine\Controller {
    public function index(string $operation, string $kind, array $ids): void {
        $reader = new \mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
        $reader->set_charset('utf8mb4');
        $title = $reader->query("SELECT meta_title FROM oc_product_description WHERE product_id=11001 AND language_id=LANG")
            ->fetch_row()[0];
        file_put_contents(dirname(DIR_EXTENSION, 2) . '/events.log', json_encode([$operation,$kind,$ids,$title]) . PHP_EOL, FILE_APPEND);
    }
}
""".replace('=LANG', '=' + str(ru)), encoding='utf8')
    sql("""INSERT INTO oc_event SET code='exchange_scope_lab',description='Test observer',
        `trigger`='admin/extension/ocn_exchange/products/after',
        `action`='extension/ocn_exchange/labobserver',status=1,sort_order=0""")
    return tmp / 'events.log'


def cases(api, sql, peaks, browser, base, token, upload):
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    if not sql("SELECT language_id FROM oc_language WHERE code='ru-ru'"):
        package = Path(__file__).resolve().parents[2] / 'language/dist/ocn_language_russian.ocmod.zip'
        upload('language_russian', package)
        assert api('extension/language.install&extension=ocn_language_russian&code=russian')['success']
    assert all((peaks.parent / 'upload/image' / image).is_file() for image in IMAGES)
    shop, ru, en, pid = fixture(sql)
    print(f'SCOPE product {pid}, stores 0/{shop}, languages en-gb {en}/ru-ru {ru}', flush=True)

    def check(columns, values, expected='changed', store=shop, language=ru):
        options = dict(mode='products', store_id=store, language_id=language)
        data = csv_file(columns, [values])
        source = api(IMPORT + 'upload', ('scope.csv', data, options))
        assert source['total'] == 1
        state = api(IMPORT + 'start', dict(options, job=source['job'], revision=source['revision'],
                                            key='product_id', decimal='.') | {'mapping[]': columns})
        identity = dict(job=state['job'], revision=state['revision'])
        assert api(IMPORT + 'step', identity)['done']
        result = api(IMPORT + 'results', identity)
        assert result['summary'][expected] == 1, (expected, result['rows'])
        return identity

    def export(store, language, product=pid, columns=COLUMNS):
        options = dict(entity='products', store_id=store, language_id=language, ids=str(product), format='csv')
        source = api(EXPORT + 'start', options | {'columns[]': columns})
        job = source['job']
        assert source['total'] == 1 and api(EXPORT + 'step', dict(job=job))['done']
        with browser.open(base + EXPORT + 'download&job=' + job + token, timeout=20) as response:
            rows = list(csv.reader(io.StringIO(response.read().decode('utf-8-sig')), delimiter=';'))
        assert len(rows) == 2 and rows[1][0] == str(product) and rows[1][-1] == job, rows
        return job, rows[1][1:-1]

    def fingerprint():
        # Compare raw IDs and sort orders too, since the export contains only display values.
        return sql(f"""SELECT image,manufacturer_id,price,quantity FROM oc_product WHERE product_id={pid};
            SELECT * FROM oc_product_image WHERE product_id={pid} ORDER BY product_image_id;
            SELECT * FROM oc_product_attribute WHERE product_id={pid} ORDER BY language_id,attribute_id;
            SELECT * FROM oc_product_description WHERE product_id={pid} ORDER BY language_id;
            SELECT * FROM oc_product_to_store WHERE product_id={pid} ORDER BY store_id;
            SELECT * FROM oc_seo_url WHERE `key`='product_id' AND `value`='{pid}' ORDER BY seo_url_id""")

    def verify(edited):
        # Images and manufacturer are global. Descriptions/attributes follow the language
        # across both stores. Only the selected store-language pair owns the new URL.
        for store, label in [(0, 'home'), (shop, 'north')]:
            for language, code in [(en, 'EN'), (ru, 'RU')]:
                _, fields = export(store, language)
                main, gallery, attrs, manufacturer, *meta, keyword = fields
                changed = edited and language == ru
                assert main == (IMAGES[2] if edited else IMAGES[0])
                assert gallery == (EDIT[1] if edited else ' | '.join(IMAGES[1:])), gallery
                assert manufacturer == ('Sony' if edited else 'HTC')
                assert json.loads(attrs) == {'1': 'Светодиод' if changed else 'A ' + code, '2': 'B ' + code}, attrs
                assert meta == (EDIT[4:7] if changed else [name + ' ' + code for name in ('Title', 'Description', 'Keywords')]), meta
                assert keyword == (EDIT[7] if changed and store == shop else f'scope-{label}-{code.lower()}'), keyword

    def execute(plan):
        assert plan['total'] == 1 and not plan['excluded'] and plan['token'], plan['rows']
        assert {int(re.search(r'\(#(\d+)\)$', name)[1]) for name in plan['stores']} == {0, shop}
        state = complete(api, confirm(api, plan))
        assert state['applied'] == 1 and not state['conflicts'], state
        return state['operation']

    events = observer(sql, peaks, ru)
    original = fingerprint()
    verify(False)
    source, _ = export(shop, ru)
    mapping, edit = [*COLUMNS, 'export_id'], [pid, *EDIT, source]
    check(mapping, edit, 'conflict', store=0)
    check(mapping, edit, 'conflict', language=en)
    check(['product_id', 'manufacturer'], [pid, 'Apple'], 'error')
    # A different store may use the same slug. Another language in this store
    # must not reserve that slug for a different entity.
    check(['product_id', 'seo_keyword'], [pid, 'scope-home-en'])
    sql(f"""INSERT INTO oc_seo_url (store_id,language_id,`key`,`value`,keyword,sort_order)
            VALUES ({shop},{en},'category_id','20','scope-reserved',1)""")
    check(['product_id', 'seo_keyword'], [pid, 'scope-reserved'], 'conflict')
    assert original == fingerprint()
    print('SCOPE snapshot store/language mismatch, manufacturer availability and SEO collisions OK', flush=True)

    plan = api(OP + 'preview', check(mapping, edit))
    assert original == fingerprint()
    assert not events.exists()
    applied = execute(plan)
    verify(True)
    reverted = execute(rollback(api, applied))
    verify(False)
    assert original == fingerprint()
    print('SCOPE all 8 fields verified across four store/language pairs, exact rollback OK', flush=True)

    # The selected manufacturer is withdrawn after confirmation. No field on
    # this row may be written, even though all other references remain valid.
    pending = confirm(api, api(OP + 'preview', check(mapping, edit)))
    sony = int(sql("SELECT manufacturer_id FROM oc_manufacturer WHERE name='Sony'"))
    sql(f'DELETE FROM oc_manufacturer_to_store WHERE manufacturer_id={sony} AND store_id={shop}')
    result = complete(api, pending)
    assert result['conflicts'] == 1 and not result['applied'], result
    assert [json.loads(line) for line in events.read_text().splitlines()] == [
        [applied, 'apply', [pid], EDIT[4]], [reverted, 'rollback', [pid], 'Title RU']]
    print('SCOPE post-commit observer verified both writes and no event on conflict', flush=True)
    assert original == fingerprint()
    sql(f"DELETE FROM oc_seo_url WHERE store_id={shop} AND language_id={en} AND keyword='scope-reserved'")
    sql("DELETE FROM oc_event WHERE code='exchange_scope_lab'")
    layers(api, sql, shop, ru, en, check, export, execute)
    cleanup(sql, shop, ru, en, pid)
    assert not sql(f'SELECT product_id FROM oc_product WHERE product_id={pid}')
    assert not sql(f'SELECT store_id FROM oc_store WHERE store_id={shop}')
    print('SCOPE manufacturer binding race blocked the entire row, fixture removed OK', flush=True)


def layers(api, sql, shop, ru, en, check, export, execute):
    """The parent is shared. Its variant is initially available only in the home store."""
    assert seed(sql, 1) == (en, ru)
    parent, child = 200001, 300001
    columns = [*LAYER_FIELDS, 'export_id']
    sql(f'INSERT INTO oc_product_to_store (product_id,store_id) VALUES ({parent},{shop})')

    def read(store, language):
        source, fields = export(store, language, parent, LAYER_FIELDS)
        return source, [int(fields[0]), *map(json.loads, fields[1:])]

    def verify(edited, visible):
        for store in (0, shop):
            for language in (ru, en):
                _, (qty, options, variants, discounts, specials, translations) = read(store, language)
                assert qty == (90 if edited else 100)
                assert options == {'400001': {'quantity': 15 if edited else 20, 'price_prefix': '+',
                                             'price': '6.5000' if edited else '5.0000'}}, options
                if store == shop and not visible:
                    assert variants == {}, variants
                else:
                    assert variants == {'300001': {'quantity': 25 if edited else 30,
                                                   'price': '115.0000' if edited else '120.0000'}}, variants
                for rows, price, minimum in [(discounts, '80.0000', 3), (specials, '89.9000', 1)]:
                    if edited:
                        assert len(rows) == 1 and rows[0]['price'] == price and rows[0]['quantity'] == minimum
                    else:
                        assert rows == []
                assert translations['en-gb']['name'] == ('Light 1' if edited else 'Lamp 1')
                assert translations['ru-ru']['name'] == ('Свет 1' if edited else 'Лампа 1')

    verify(False, False)
    source, _ = read(shop, ru)
    check(columns, layer_edit(1, source), 'error')
    sql(f'INSERT INTO oc_product_to_store (product_id,store_id) VALUES ({child},{shop})')
    check(columns, layer_edit(1, source), 'conflict')
    source, _ = read(shop, ru)
    row = layer_edit(1, source)
    check(columns, row, 'conflict', store=0)
    check(columns, row, 'conflict', language=en)
    plan = api(OP + 'preview', check(columns, row))
    verify(False, True)
    applied = execute(plan)
    verify(True, True)
    execute(rollback(api, applied))
    verify(False, True)
    print('SCOPE 1.2 hidden variant rejected, store/language snapshots, global offers, stock and translations OK', flush=True)

    pending = confirm(api, api(OP + 'preview', check(columns, row)))
    sql(f'DELETE FROM oc_product_to_store WHERE product_id={child} AND store_id={shop}')
    result = complete(api, pending)
    assert result['conflicts'] == 1 and not result['applied'], result
    verify(False, False)
    sql(f'DELETE FROM oc_product_to_store WHERE product_id={parent} AND store_id={shop}')
    print('SCOPE 1.2 removal of variant from selected store blocked the entire pending row OK', flush=True)
