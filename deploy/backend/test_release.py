import shlex
import hashlib, json, os, socket, subprocess, tempfile, time, urllib.request, zipfile
from pathlib import Path

release=Path(__file__).resolve().parents[2]/'releases'
with tempfile.TemporaryDirectory() as tmp:
    web=Path(tmp)/'site'
    web.mkdir()
    scratch=Path(tmp)/'tmp'
    scratch.mkdir()
    # Restrict both CLI and HTTP to the hosting panel's site + temp layout.
    php=[os.environ.get('PHP_BIN','php'), *shlex.split(os.environ.get('PHP_TEST_OPTIONS','')), '-d','open_basedir='+os.pathsep.join(map(str,[web,scratch])), '-d','sys_temp_dir='+str(scratch)]
    env=dict(os.environ)
    env.pop('OPENSSL_CONF', None)
    env.pop('SSLEAY_CONF', None)
    reg=web/'keys/registry.json'
    def unpack(name):
        with zipfile.ZipFile(release / (name+'.zip')) as bundle:
            assert not bundle.testzip()
            assert not any(s.startswith(('runtime/', 'keys/')) or Path(s).name=='.env' or s.endswith('.pem') for s in bundle.namelist())
            print(name, len(bundle.namelist()), flush=True)
            bundle.extractall(web)
    unpack('management-backend-managed-keys')
    (web/'.env').write_text('APP_DEBUG = false\n')
    def entries():
        return json.loads(reg.read_text())['keys']
    def run(*args):
        return subprocess.run([*php, *args], env=env, cwd=web, check=True, stdout=subprocess.PIPE)
    run('think','list')
    assert not reg.exists()
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        address='127.0.0.1:'+str(sock.getsockname()[1])
    with subprocess.Popen([*php,'-S',address,'-t','public','public/router.php'],cwd=web,env=env,stderr=subprocess.DEVNULL,stdout=subprocess.DEVNULL) as proc:
        try:
            def ping():
                with urllib.request.build_opener(urllib.request.ProxyHandler({})).open('http://'+address+'/api/ping',timeout=20) as response:
                    assert json.load(response)['code']=='OK'
            time.sleep(0.65)
            ping()
            first=entries()[0]
            assert first['status']=='signing' and len(entries())==1
            key=web/'keys'/first['private_key']
            before=hashlib.sha256(key.read_bytes()).digest()
            unpack('auth-auto-deploy')
            ping()
            assert len(entries())==1 and before==hashlib.sha256(key.read_bytes()).digest()
            # An explicitly configured path outside the site must not be probed either.
            env['OPENSSL_CONF']=str(Path(tmp)/'outside'/'openssl.cnf')
            run('think','auth:keygen','--kid=2026-12-a')
            assert entries()[-1]['kid']=='2026-12-a'
            (web/'keys/2026-12-a.key.pem').unlink()
            (web/'config/auth-openssl.cnf').unlink()
            (web/'app/auth/Support/KeyStore.php').unlink()
            unpack('auth-open-basedir-fix')
            ping()
            assert [k['status'] for k in entries()]==['verify_only','verify_only','signing']
            assert (web/'keys'/entries()[-1]['private_key']).is_file()
            assert (web/'.env').read_text()=='APP_DEBUG = false\n'
            print('HTTP first boot, repeat extraction, CLI keygen, missing key recovery OK',flush=True)
        finally:
            proc.terminate()
            proc.wait(timeout=8)
