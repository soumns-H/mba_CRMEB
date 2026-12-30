"""Run on the development machine: python deploy/backend/build.py"""
from pathlib import Path
import re
import argparse
import shutil
import subprocess
import tempfile
import zipfile

root = Path(__file__).resolve().parents[2]
src = root / 'backend'
parser = argparse.ArgumentParser()
parser.add_argument('--vendor-from', type=Path, help='Reuse a trusted production install with the same composer.lock')
args = parser.parse_args()
release = root / 'releases'
release.mkdir(exist_ok=True)
openssl_fix = ['app/auth/Support/KeyStore.php', 'config/auth-openssl.cnf']
patch = [
    *openssl_fix,
    'app/AppService.php', 'app/auth/Support/BootCheck.php',
    'app/auth/Support/KeyRegistry.php',
    'app/auth/Support/Permissions.php', 'config/jwt.php', 'check-auth.php',
]


def package(name, entries, required=patch):
    target = release / (name + '.zip')
    temp = target.with_suffix('.tmp')
    with zipfile.ZipFile(temp, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for file, key in entries:
            if (file.is_symlink() or key.startswith(('keys/', 'runtime/')) or file.name == '.env'
                    or file.suffix in {'.pem', '.key', '.log', '.zip'} or file.name == 'registry.json'):
                raise ValueError('Not a release file: ' + key)
            data = file.read_bytes()
            if re.search(rb'-----BEGIN (?:[A-Z]+ )*PRIVATE KEY-----', data):
                raise ValueError('Refusing to package private key material: ' + key)
            archive.write(file, key)
    with zipfile.ZipFile(temp) as archive:
        if archive.testzip() or not set(required).issubset(archive.namelist()):
            raise ValueError('Invalid package')
    temp.replace(target)
    print(target)


package('auth-open-basedir-fix', [(src / k, k) for k in openssl_fix], openssl_fix)
package('auth-auto-deploy', [(src / k, k) for k in patch])
with tempfile.TemporaryDirectory() as d:
    stage = Path(d)
    for name in ['config/auth-openssl.cnf', 'composer.json', 'composer.lock', 'think', 'LICENSE.txt', 'check-auth.php',
                 'public/index.php', 'public/router.php', 'public/.htaccess', 'public/favicon.ico', 'public/robots.txt']:
        dest = stage / name
        dest.parent.mkdir(exist_ok=True, parents=True)
        shutil.copyfile(src / name, dest)
    for folder in ['app', 'config', 'database', 'route', 'extend', 'view']:
        for file in (src / folder).rglob('*'):
            if file.is_file() and (file.suffix in {'.php', '.sql', '.md'} or file.name == '.htaccess'):
                dest = stage / file.relative_to(src)
                dest.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(file, dest)
    (stage / 'runtime').mkdir()
    (stage / 'extend').mkdir(exist_ok=True)
    template = (src / '.example.env').read_text(encoding='utf-8')
    template = re.sub(r'(?m)^(DB_PASS|REDIS_PASSWORD|WECHAT_MINI_APP_ID|WECHAT_MINI_APP_SECRET|SEED_ADMIN_PASSWORD)\s*=.*$', r'\1 =', template)
    template = template.replace('APP_DEBUG = true', 'APP_DEBUG = false').replace('DB_USER = root', 'DB_USER = management_system')
    template = template.replace('; AUTH_TRUSTED_ORIGINS = https://admin.example.com', 'AUTH_TRUSTED_ORIGINS = http://47.119.136.160:23756')
    (stage / '.example.env').write_text(template, encoding='utf-8')
    shutil.copyfile(Path(__file__).with_name('DEPLOY.md'), stage / 'DEPLOY.md')
    if args.vendor_from:
        if (args.vendor_from / 'composer.lock').read_bytes() != (stage / 'composer.lock').read_bytes():
            raise ValueError('composer.lock mismatch')
        shutil.copytree(args.vendor_from / 'vendor', stage / 'vendor')
    subprocess.run([shutil.which('composer'), 'install', '--no-dev', '--no-interaction', '--prefer-dist',
                    '--no-progress', '--optimize-autoloader', '--no-scripts'], cwd=stage, check=True)
    subprocess.run(['php', 'think', 'service:discover'], cwd=stage, check=True)
    if not (stage / 'vendor/services.php').is_file():
        raise RuntimeError('Missing ThinkPHP services')
    package('management-backend-managed-keys', [
        (f, f.relative_to(stage).as_posix()) for f in sorted(stage.rglob('*'))
        if f.is_file() and f.relative_to(stage).parts[0] != 'runtime'
        and not (f.relative_to(stage).parts[0] == 'vendor' and f.name.lower() == 'readme.md')
    ])
