"""Run with python -B tests/linux14.py. Local images only, internal network, no host ports."""
from hashlib import sha256
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess as sp
from tempfile import TemporaryDirectory

ROOT = Path(__file__).resolve().parents[1]
PROJECT = 'ocnx14' + secrets.token_hex(6)
LABEL = 'label=com.docker.compose.project=' + PROJECT

# The CLI and the web-side fixture run as www-data on the same private storage.
# BusyBox uses its own libc. Copy these files from a local Alpine image without
# installing cron on the host or changing the shared PHP image.
SETUP = r"""
set -eu
cd /tmp
mkdir /tmp/shop /tmp/lab
chown www-data:www-data /tmp/shop /tmp/lab
mkdir /etc/crontabs
echo '* * * * * /bin/sh /fixtures/run.sh > /tmp/lab/cron.out 2>&1' > /etc/crontabs/www-data
chmod 600 /etc/crontabs/www-data
exec /cron/ld-musl-*.so.1 /cron/busybox crond -f -c /etc/crontabs -L /tmp/cron.log -l 7
"""

PREP = r"""
set -eu
umask 077
command -v flock
command -v openssl
cd /tmp/shop
php -r '$z=new ZipArchive(); if($z->open("/fixtures/shop.zip")!==true||!$z->extractTo("."))exit(1);'
touch upload/config.php upload/admin/config.php
cd upload/install
php cli_install.php install --username tester --password "$LAB_PASSWORD" --email alerts@example.invalid \
    --http_server http://localhost/ --db_hostname db --db_port 3306 --db_username tester \
    --db_password "$LAB_PASSWORD" --db_database exchange_lab --db_prefix oc_ >/tmp/lab/install.log || true
if ! grep -q 'SUCCESS!' /tmp/lab/install.log; then
    sed "s/$LAB_PASSWORD/*/g" /tmp/lab/install.log | head -c 1100
    exit 1
fi
cd ..
php -r '$z=new ZipArchive(); if($z->open("/fixtures/exchange.zip")!==true||!$z->extractTo("extension/ocn_exchange"))exit(1);'
cd /tmp/lab
openssl req -newkey rsa:2048 -x509 -days 1 -nodes -subj /CN=fixture -addext subjectAltName=IP:93.184.216.34 \
    -keyout server.key -out server.pem 2>cert.log || { cat cert.log; exit 1; }
printf 'HTTP/1.0 503 Unavailable\r\nContent-Type: text/plain\r\n\r\nUnavailable\n' >missing.csv
printf 'HTTP/1.0 200 OK\r\nContent-Type: text/csv\r\n\r\nExternal;Cost;Stock\nEXT-001;101.20;11\n' >prices.csv
php -d zend.assertions=1 -d assert.exception=1 /fixtures/seed.php
"""

SEED = r"""<?php
use Opencart\Admin\Model\Extension\OcnExchange\Module as Models;
require '/tmp/shop/upload/config.php';
require DIR_SYSTEM.'startup.php';
$loader=new Opencart\System\Engine\Autoloader();
$loader->register('Opencart\System', DIR_SYSTEM);
$loader->register('Opencart\Admin\Model\Extension\OcnExchange', DIR_EXTENSION.'ocn_exchange/admin/model/');
$registry=new Opencart\System\Engine\Registry();
$db=new Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
assert(DB_DATABASE==='exchange_lab' && DB_HOSTNAME==='db');
$registry->set('db',$db);
$config=new Opencart\System\Engine\Config();
$registry->set('config',$config);
$config->set('module_exchange_status',1);
$registry->set('language',new Opencart\System\Library\Language('en-gb'));
$registry->set('user',new class {
    public function getId(): int { return 1; }
    public function hasPermission(string $type,string $route): bool { return true; }
});
(new Models\ImportJob($registry))->install();
$profiles=new Models\Profile($registry);
$profiles->install();
foreach (['status'=>1,'file_days'=>1,'report_days'=>30] as $key=>$value) {
    $db->query("INSERT INTO oc_setting SET store_id=0,code='module_exchange', " .
               chr(96)."key".chr(96)."='module_exchange_$key',value='$value',serialized=0");
}
$perms=['access'=>['catalog/product','extension/ocn_exchange/module/exchange','extension/ocn_exchange/import',
    'extension/ocn_exchange/profile','extension/ocn_exchange/schedule'],
    'modify'=>['extension/ocn_exchange/import','extension/ocn_exchange/schedule']];
$db->query("UPDATE oc_user_group SET permission='".$db->escape(json_encode($perms))."' WHERE user_group_id=1");
$db->query("UPDATE oc_product SET price=75,quantity=50 WHERE product_id=28");
$en=$db->query("SELECT language_id FROM oc_language WHERE code='en-gb'")->row['language_id'];
$id=$profiles->save(0,'Linux test','import',[
    'supplier'=>'1','mode'=>'products','store_id'=>'0','language_id'=>(string)$en,
    'markup'=>'25','rounding'=>'nearest','step'=>'1','key'=>'supplier_sku',
    'columns'=>['External','Cost','Stock'],'mapping'=>['supplier_sku','price','quantity'],
    'sku_map'=>'EXT-001=28','category_map'=>'','format'=>'csv','encoding'=>'UTF-8',
    'delimiter'=>';','decimal'=>'.','sheet'=>'0','header'=>'1'
]);
// Route just the test origin to a loopback TLS socket, leaving validation and TLS intact.
$source=DIR_EXTENSION.'ocn_exchange/system/library/source.php';
$marker="CURLOPT_PROXY => '',";
$replacement=$marker." CURLOPT_CONNECT_TO => ['93.184.216.34:443:127.0.0.1:9443'],";
$content=str_replace($marker,$replacement,file_get_contents($source),$count);
assert($count===1);
file_put_contents($source,$content);
$schedule=new Models\Schedule($registry);
foreach (['prices','missing'] as $path) {
    $schedule->manage('save',['profile_id'=>$id,'url'=>"https://93.184.216.34/$path.csv",'interval'=>'15']);
}
$dir=DIR_STORAGE.'ocn_exchange/schedules/';
assert((fileperms($dir)&0777)===0700);
foreach(glob($dir.'*.json') as $path) {
    $row=json_decode(file_get_contents($path),true);
    $row['next']=time()-1;
    file_put_contents($path,json_encode($row));
}
echo 'Scheduled two jobs, PHP '.PHP_VERSION.' DB '.$db->query('SELECT VERSION() AS v')->row['v'].PHP_EOL;
"""

RUN = r"""
set -eu
umask 077
cd /tmp/lab
test -f ready || exit 0
test ! -f started || exit 0
id > started
test "$(id -u)" = 33
date -u
php=/usr/local/bin/php
worker=/tmp/shop/upload/extension/ocn_exchange/system/schedule.php
store=/tmp/shop/upload/system/storage/ocn_exchange/schedules
# An overlapping launch must fail before it downloads anything.
flock "$store/worker.lock" "$php" "$worker" && exit 3 || test "$?" = 2
# One job succeeds, one intentionally fails, and the immediate repeat is a no-op.
"$php" -d curl.cainfo=/tmp/lab/server.pem "$worker" && exit 4 || test "$?" = 1
"$php" -d curl.cainfo=/tmp/lab/server.pem "$worker" > skipped
test ! -s skipped
"$php" -d zend.assertions=1 -d assert.exception=1 /fixtures/check.php
touch passed
"""

CHECK = r"""<?php
require '/tmp/shop/upload/config.php';
require DIR_SYSTEM.'startup.php';
$loader=new Opencart\System\Engine\Autoloader();
$loader->register('Opencart\System', DIR_SYSTEM);
$db=new Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$dir=DIR_STORAGE.'ocn_exchange/schedules/';
$files=glob($dir.'*.json');
assert(count($files)===2 && !glob($dir.'*.part') && !glob($dir.'*.tmp'));
$reasons=[];
foreach ($files as $file) {
    assert(fileowner($file)===33 && (fileperms($file)&0077)===0);
    $row=json_decode(file_get_contents($file),true);
    $reasons[]=$row['reason'];
    assert($row['last'] > 0 && $row['next'] > time());
    if ($row['status']==='error') {
        $log=file_get_contents(DIR_LOGS.'ocn_exchange.log');
        assert(str_contains($log,$row['id'].' source_failed') && !str_contains($log,'93.184.'));
    } else {
        assert($row['rows']===1 && !$row['issues']);
        $result=$db->query("SELECT product_id,status,comparison FROM oc_ocn_exchange_result")->rows;
        assert(count($result)===1 && $result[0]['product_id']==28 && $result[0]['status']==='changed');
        $next=json_decode($result[0]['comparison'],true)['after'];
        assert($next['quantity']==11 && $next['price']==127);
    }
}
sort($reasons);
assert($reasons===['source_failed','task_done']);
$product=$db->query("SELECT price,quantity FROM oc_product WHERE product_id=28")->row;
assert($product['price']==75 && $product['quantity']==50);
echo "Verified permissions 0700/0600, lock, TLS, log, no early replay, product 28 unchanged 75/50, preview 127/11\n";
"""

VERIFY = r"""
set -eu
cd /tmp/lab
touch ready
for i in $(seq 1 80); do
    if test -e passed; then break; fi
    if test -f started && test "$i" -gt 20 && grep -Eq 'Fatal|Assertion|Uncaught' cron.out; then break; fi
    sleep 1
done
cat /tmp/cron.log
cat started cron.out
test -e passed
"""

def run(tmp):
    compose = ['docker', 'compose', '-p', PROJECT, '-f', str(tmp / 'compose.json')]
    env = dict(os.environ, LAB_PASSWORD=secrets.token_hex(9))
    def docker(*args, timeout=100):
        sp.run(compose + list(args), env=env, check=True, timeout=timeout)

    db = dict(image='mariadb:10.11', environment={
        'MARIADB_DATABASE':'exchange_lab','MARIADB_USER':'tester',
        'MARIADB_PASSWORD':'$LAB_PASSWORD','MARIADB_RANDOM_ROOT_PASSWORD':'yes'},
        tmpfs=['/var/lib/mysql'],healthcheck={'test':['CMD','healthcheck.sh','--connect','--innodb_initialized'],
                                             'interval':'2s','timeout':'5s','retries':30})
    alpine = dict(image='alpine:latest',volumes=['cron:/cron'],
                  command=['sh','-ec','cp /bin/busybox /lib/ld-musl-*.so.1 /cron/'])
    shop = dict(image='ocn-php:8.4',volumes=['cron:/cron:ro','./fixtures:/fixtures:ro'],
                environment=['LAB_PASSWORD'],entrypoint=['/bin/sh','/fixtures/setup.sh'],
                depends_on={'db':{'condition':'service_healthy'}, 'clock':{'condition':'service_completed_successfully'}})
    spec = {'services':dict(db=db,clock=alpine,shop=shop),'volumes':{'cron':{}},'networks':{'default':{'internal':True}}}
    (tmp/'compose.json').write_text(json.dumps(spec))
    files=tmp/'fixtures'
    files.mkdir()
    for name, text in {'setup.sh':SETUP,'prepare.sh':PREP,'seed.php':SEED,'check.php':CHECK,
                       'run.sh':RUN,'verify.sh':VERIFY}.items():
        (files/name).write_text(text,encoding='utf8',newline='\n')
    sp.run(['git','-C',ROOT.parent.parent,'archive','--format=zip','-o',files/'shop.zip','4.1.0.4','upload'],check=True)
    archive=files/'exchange.zip'
    shutil.copyfile(ROOT/'dist/ocn_exchange.ocmod.zip',archive)
    print(PROJECT,sha256(archive.read_bytes()).hexdigest(),flush=True)
    try:
        docker('up','--pull','never','--no-build','-d')
        docker('exec','-T','--user','www-data','shop','sh','/fixtures/prepare.sh')
        docker('exec','-T','--user','www-data','-d','shop','sh','-ec',
               'cd /tmp/lab && exec openssl s_server -quiet -accept 127.0.0.1:9443 -cert server.pem -key server.key -HTTP')
        docker('exec','-T','--user','www-data','shop','sh','/fixtures/verify.sh')
    finally:
        docker('down','-v','--timeout','3')
        for args in (['ps','-a'],['network','ls'],['volume','ls']):
            assert not sp.check_output(['docker',*args,'--filter',LABEL,'-q']).strip()
        print(PROJECT,'removed, no containers, networks or volumes left',flush=True)


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Assertions required')
    with TemporaryDirectory(prefix='linux14-',dir=ROOT/'dist') as folder:
        run(Path(folder))
