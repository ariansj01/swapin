"""Only a new, loopback-bound database with tmpfs storage, no app credentials."""
import os, secrets, subprocess, time
from pathlib import Path

docker = os.environ.get('DOCKER_BIN','docker')
php = os.environ.get('PHP_BIN','php')
name = 'listing-fixture-'+secrets.token_hex(6)
env = dict(os.environ, MARIADB_DATABASE='listing_fixture', MARIADB_USER='fixture',
           MARIADB_PASSWORD=secrets.token_hex(24), MARIADB_RANDOM_ROOT_PASSWORD='1',
           LISTING_FIXTURE_HOST=name)
args = [php]
if os.name == 'nt':
    args += ['-n','-d','extension_dir='+str(Path(php).parent/'ext'),'-d','extension=pdo_mysql']
args += ['-d','display_errors=0','-d','log_errors=0','tests/listing-amount.php']

def container(*cmd):
    return subprocess.check_output([docker,*cmd],text=True,env=env).strip()

container('run','--rm','-d','--name',name,'--hostname',name,'--log-driver=none',
          '--tmpfs','/var/lib/mysql','-p','127.0.0.1::3306','-e','MARIADB_DATABASE','-e','MARIADB_USER',
          '-e','MARIADB_PASSWORD','-e','MARIADB_RANDOM_ROOT_PASSWORD','mariadb:11.4')
try:
    env['LISTING_FIXTURE_PORT'] = container('port',name,'3306/tcp').split(':')[-1]
    for _ in range(90):
        if not subprocess.call([docker,'exec',name,'healthcheck.sh','--connect','--innodb_initialized'],
                               stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL):
            break
        time.sleep(1)
    else:
        raise RuntimeError('Isolated MariaDB unavailable')
    subprocess.run(args,env=env,check=True)
finally:
    container('stop','-t','2',name)
