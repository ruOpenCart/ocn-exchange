"""Installed Notifications and encrypted supplier transports on the isolated demo shop."""
from hashlib import sha256
import json
import os
from pathlib import Path
import secrets
import subprocess
from feeds15 import credentials, sftp
from schedule_test import HOST, ORIGIN, services
from upgrade_test import seed


def cases(api,sql,tmp,php,upload):
    assert tmp.name.startswith('ocnx-') and sql('SELECT DATABASE()')=='exchange_lab'
    assert os.environ['OCN_SLOT']=='preview'
    archive=Path(__file__).resolve().parents[2]/'notifications/dist/ocn_notifications.ocmod.zip'
    upload('notifications',archive)
    assert api('extension/module.install&extension=ocn_notifications&code=ocn_notifications')['success']
    token=os.environ['OCN_TELEGRAM_TOKEN_0']
    identity=sha256(('99901/'+token).encode()).hexdigest()
    sql("REPLACE INTO oc_ocn_notifications_config (store_id,enabled,chat,label,locale,identity_hash,revision,retention)"
        f" VALUES (0,1,'99901','Lab','ru-ru','{identity}','{secrets.token_hex(16)}',7)")
    seed(sql,'oc_',350001,'CHANNEL-',2)
    system=tmp/'upload/extension/ocn_exchange/system'
    credentials()
    ref={}

    def send(action,**params):
        result=api('extension/ocn_exchange/import.flow',dict(payload=json.dumps(dict(action=action,**ref,**params))))
        if 'flow' in result:
            ref.update(id=result['flow']['id'],revision=result['flow']['revision'])
        return result

    def source(n):
        return dict(id=n,type='source',config=dict(format='csv'))
    graph=dict(nodes=[source('n1'),source('n2'),dict(id='n3',type='merge',config=dict(key='product_id',field='price',mode='min')),
                      dict(id='n4',type='output',config=dict(mode='prices',key='product_id',fields=['product_id','price','quantity']))],
               edges=[{'from':a,'to':b,'port':'yes'} for a,b in [('n1','n3'),('n2','n3'),('n3','n4')]])
    send('save',name='HTTPS + SFTP · Два поставщика',graph=graph)
    with sftp(tmp,{'/b.csv':b'product_id;price;quantity\n350001;15;7\n350002;18;2\n'}) as (port,pin,reads):
        with services(tmp,system/'library/source.php',php,port) as (feed,_):
            feed.notifications=[]
            feed.files['/a.csv']=b'product_id;price;quantity\n350001;12;3\n'
            send('schedule',sources={'n1':dict(url=ORIGIN+'/a.csv'),'n2':dict(url='sftp://'+HOST+'/b.csv',secret='LAB',pin=pin)},
                 interval=60,min_rows=2,notify='1')
            # Capture Telegram only in this CLI process. No Telegram token or message exits localhost.
            stub=tmp/'notify.php'
            stub.write_text(r"""<?php
namespace Opencart\System\Library\Extension\OcnNotifications;
function curl_init(string $url) {
    if (!str_ends_with($url,'/sendMessage')) throw new \RuntimeException();
    $curl = \curl_init('https://@host@/local-sink');
    \curl_setopt_array($curl,[CURLOPT_PROXY=>'',CURLOPT_CONNECT_TO=>['@host@:443:127.0.0.1:@port@']]);
    return $curl;
}
""".replace('@host@',HOST).replace('@port@',str(feed.server_port)))
            cmd=php+['-d','curl.cainfo='+str(tmp/'lab.pem'),'-d','auto_prepend_file='+str(stub),system/'schedule.php','--queue']
            for i in range(2):
                feed.fail=bool(i)
                send('enqueue')
                run=subprocess.run(cmd,cwd=tmp,capture_output=True,timeout=60)
                report=send('runs')['runs'][0]
                assert run.returncode==i and report['status']==('error' if i else 'ok'),report
                assert report['notification']=='accepted' and len(feed.notifications)==i+1,report
                text=feed.notifications[-1]['text'][0]
                assert 'OCN Exchange' in text and report['reason'] in text and '350001' not in text
                assert token not in text and 'https' not in text.lower()
                print('HTTPS + SFTP + Notifications HTTPS sink',report['status'],report['rows'],flush=True)
            assert reads==['/b.csv']
            assert sql('SELECT COUNT(*) FROM oc_product WHERE product_id IN (350001,350002) AND price=10.1234 AND quantity=7')=='2'
            send('unschedule')
    sql('UPDATE oc_ocn_notifications_config SET enabled=0 WHERE store_id=0')
