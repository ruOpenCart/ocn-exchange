"""Independent product families for the disposable Exchange 1.2 shops."""


def seed(sql, count):
    """Add count parents, their variants and option values. Return the EN and RU language IDs."""
    assert type(count) is int and 1 <= count <= 10000
    assert sql('SELECT DATABASE()') == 'exchange_lab'
    en, ru = [int(sql(f"SELECT language_id FROM oc_language WHERE code='{code}' AND status=1"))
              for code in ('en-gb', 'ru-ru')]
    assert en != ru
    assert sql('SELECT product_id FROM oc_product WHERE product_id=28') == '28'
    assert sql('SELECT option_value_id FROM oc_option_value WHERE option_id=1 AND option_value_id=31') == '31'
    ids = f'(product_id BETWEEN 200001 AND {200000 + count} OR product_id BETWEEN 300001 AND {300000 + count})'
    checks = [f'SELECT 1 FROM oc_{table} WHERE {ids}' for table in (
        'product', 'product_description', 'product_to_store', 'product_option', 'product_option_value',
        'product_discount', 'product_attribute', 'product_image', 'product_code', 'product_to_category')]
    checks += [
        "SELECT 1 FROM oc_product WHERE model LIKE 'LX-%' OR model LIKE 'VX-%'",
        f'SELECT 1 FROM oc_product WHERE master_id BETWEEN 200001 AND {200000 + count}',
        f'SELECT 1 FROM oc_product_option WHERE product_option_id BETWEEN 500001 AND {500000 + count}',
        f'SELECT 1 FROM oc_product_option_value WHERE product_option_value_id BETWEEN 400001 AND {400000 + count}',
        f"SELECT 1 FROM oc_seo_url WHERE `key`='product_id' AND (CAST(`value` AS UNSIGNED) BETWEEN 200001 AND {200000 + count}"
        f' OR CAST(`value` AS UNSIGNED) BETWEEN 300001 AND {300000 + count})']
    assert not sql(' UNION ALL '.join(checks) + ' LIMIT 1'), 'Fixture IDs or models already in use'

    fields = [row.split()[0] for row in sql('SHOW COLUMNS FROM oc_product').splitlines()]
    columns = ','.join(f'`{key}`' for key in fields)

    def products(child):
        group = 'CAST(500000+n AS CHAR)'
        overrides = dict(
            product_id='300000+n' if child else '200000+n', master_id='200000+n' if child else '0',
            model="CONCAT('VX-',n)" if child else "CONCAT('LX-',n)", image="''",
            quantity='30' if child else '100', price='120.0000' if child else '100.0000',
            subtract='1', status='0', manufacturer_id='0', date_added='NOW()', date_modified='NOW()',
            variant=f'JSON_OBJECT({group},CAST(400000+n AS CHAR))' if child else "''",
            override=f"JSON_OBJECT('model','1','price','1','variant',JSON_OBJECT({group},'1'))" if child else "''")
        values = ','.join(overrides.get(key, f'p.`{key}`') for key in fields)
        return f"""INSERT INTO oc_product ({columns}) SELECT {values}
            FROM oc_product p CROSS JOIN lx_numbers WHERE p.product_id=28 ORDER BY n"""

    # Four decimal digits fit the 10k fixture in one statement on MySQL and MariaDB.
    digits = '(' + ' UNION ALL '.join(f'SELECT {i} AS d' for i in range(10)) + ')'
    number = '1+a.d+10*b.d+100*c.d+1000*d.d'
    sql(f"""CREATE TEMPORARY TABLE lx_numbers (n INT PRIMARY KEY) ENGINE=InnoDB;
        INSERT INTO lx_numbers SELECT {number} FROM {digits} a CROSS JOIN {digits} b
            CROSS JOIN {digits} c CROSS JOIN {digits} d WHERE {number}<={count};
        START TRANSACTION;
        {products(False)};
        {products(True)};
        INSERT INTO oc_product_to_store (product_id,store_id)
            SELECT product_id,0 FROM oc_product WHERE {ids};
        INSERT INTO oc_product_description (product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword)
            SELECT product_id,language_id,CONCAT(label,MOD(product_id,100000)),'','',
                CONCAT(label,MOD(product_id,100000)),'','' FROM oc_product
            CROSS JOIN (SELECT {en} AS language_id, 'Lamp ' AS label UNION ALL SELECT {ru},'Лампа ') langs
            WHERE {ids};
        INSERT INTO oc_product_option (product_option_id,product_id,option_id,`value`,required)
            SELECT 500000+n,200000+n,1,'',1 FROM lx_numbers;
        INSERT INTO oc_product_option_value
            (product_option_value_id,product_option_id,product_id,option_id,option_value_id,quantity,subtract,
             price,price_prefix,points,points_prefix,weight,weight_prefix)
            SELECT 400000+n,500000+n,200000+n,1,31,20,1,5.0000,'+',0,'+',0,'+' FROM lx_numbers;
        COMMIT""")
    assert int(sql(f"""SELECT COUNT(*) FROM oc_product p JOIN oc_product v ON v.product_id=p.product_id+100000
        AND v.master_id=p.product_id JOIN oc_product_option_value o ON o.product_id=p.product_id
        AND o.product_option_value_id=p.product_id+200000
        WHERE p.product_id BETWEEN 200001 AND {200000 + count}""")) == count
    return en, ru
