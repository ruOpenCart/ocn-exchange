"""Real loopback TLS and PHP-CGI, no certificate exceptions or changes to Exchange."""
from hashlib import sha256
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import http.client
import json
import os
from pathlib import Path
import secrets
import ssl
import subprocess
from threading import Thread
from urllib.parse import urlsplit
from schedule_test import certificate
from upgrade_test import seed


def cases(api, sql, tmp, php):
    assert tmp.name.startswith('ocnx-') and sql('SELECT DATABASE()')=='exchange_lab'
    web = tmp/'upload'
    cgi = Path(php[0]).with_name('php-cgi.exe')
    assert cgi.is_absolute() and cgi.is_file()
    key = secrets.token_hex(32)
    port = int(os.environ['OCN_HTTPS_PORT'])
    seed(sql,'oc_',450001,'TLS-',1)
    settings = dict(status=1,file_days=1,report_days=30,snapshot_days=14,api_form=1,api_status=1,
                    api_products_read=1,api_products_write=1,api_ack=1)
    route='extension/ocn_exchange/module/exchange.save'
    assert api(route,settings)['success']

    class Gateway(BaseHTTPRequestHandler):
        def log_message(self,*args):
            pass

        def do_GET(self):
            if not self.path.startswith('/index.php?route=extension/ocn_exchange/module/api&'):
                return self.send_error(404)
            size=int(self.headers.get('Content-Length','0'))
            if not 0<=size<=4096:
                return self.send_error(413)
            data=self.rfile.read(size)
            # The assigned TLS socket maps to canonical HTTPS/443 inside CGI.
            env=dict(os.environ, OCN_EXCHANGE_API_SHA256=sha256(key.encode()).hexdigest(),
                     REDIRECT_STATUS='200',SERVER_PROTOCOL='HTTP/1.1',GATEWAY_INTERFACE='CGI/1.1',
                     SCRIPT_FILENAME=str(web/'index.php'), SCRIPT_NAME='/index.php', DOCUMENT_ROOT=str(web),
                     SERVER_NAME='127.0.0.1',HTTP_HOST='127.0.0.1',REMOTE_ADDR='127.0.0.1',SERVER_PORT='443',
                     HTTPS='on',REQUEST_METHOD=self.command,REQUEST_URI=self.path,QUERY_STRING=urlsplit(self.path).query,
                     HTTP_AUTHORIZATION=self.headers.get('Authorization',''),CONTENT_LENGTH=str(size),
                     CONTENT_TYPE=self.headers.get('Content-Type',''),HTTP_IDEMPOTENCY_KEY=self.headers.get('Idempotency-Key',''))
            result=subprocess.run([cgi,*php[1:]],input=data,capture_output=True,cwd=web,env=env,timeout=30)
            head,_,body=result.stdout.partition(b'\r\n\r\n')
            status=200
            for line in head.splitlines():
                if line.lower().startswith(b'status:'):
                    status=int(line.split()[1])
            if result.returncode or b'application/json' not in head or b'no-store' not in head:
                return self.send_error(502)
            self.send_response(status)
            self.send_header('Content-Type','application/json')
            self.end_headers()
            self.wfile.write(body)
        do_POST=do_GET

    with ThreadingHTTPServer(('127.0.0.1',port),Gateway) as server:
        server.socket=certificate(tmp,php,'127.0.0.1').wrap_socket(server.socket, server_side=True)
        trusted=ssl.create_default_context(cafile=str(tmp/'lab.pem'))
        worker=Thread(target=server.serve_forever,daemon=True)
        worker.start()

        def call(expected=200, query='products&after=450000', data=None, nonce=None, auth=True):
            client=http.client.HTTPSConnection('127.0.0.1',port,context=trusted,timeout=35)
            headers={'Content-Type':'application/json'}
            if auth:
                headers['Authorization']='Bearer '+key
            if nonce:
                headers['Idempotency-Key']=nonce
            try:
                client.request('POST' if data else 'GET','/index.php?route=extension/ocn_exchange/module/api&resource='+query,
                               json.dumps(data) if data else None,headers)
                res=client.getresponse()
                assert res.status==expected,(query,res.status,expected)
                return json.load(res)
            finally:
                client.close()

        try:
            try:
                bad=http.client.HTTPSConnection('127.0.0.1',port,timeout=10)
                try:
                    bad.connect()
                finally:
                    bad.close()
                raise AssertionError('untrusted certificate accepted')
            except ssl.SSLCertVerificationError:
                pass
            call(401,auth=False)
            call(403,'customers')
            call(403,'orders')
            assert api(route,dict(settings,api_orders_read=1,api_customers_read=1))['success']
            for resource in ['orders','customers']:
                assert 'items' in call(200,resource)
                call(403,resource+'&action=update',dict(confirm=True))
            product,=call()['items']
            assert product['product_id']==450001
            body=dict(product_id=450001,price='21.2500',quantity=6,confirm=True,revision=product['revision'])
            change='products&action=update'
            nonce=secrets.token_hex(16)
            update=call(200,change,body,nonce)
            assert call(200,change,body,nonce)['replayed']
            call(409,change,body,secrets.token_hex(16))
            check='SELECT price,quantity FROM oc_product WHERE product_id=450001'
            assert sql(check)=='21.2500\t6'
            call(200,change,dict(body,price='10.1234',quantity=7,revision=update['revision']),secrets.token_hex(16))
            assert sql(check)=='10.1234\t7'
            delta='products&action=changes'
            page=call(200,delta,dict(checkpoint=''))
            assert page['items'] and page['checkpoint']
            call(200,delta,dict(checkpoint=page['checkpoint']))
            assert api(route,dict(settings,api_status=0,api_products_read=0,api_products_write=0))['success']
            call(404)
            print('TLS CGI OK untrusted cert rejected, 401/403, orders/customers read only, product read, write, retry, 409, restore, checkpoint, disable',flush=True)
        finally:
            server.shutdown()
            worker.join()
