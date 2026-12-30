"""Run from the project root with python deploy/admin/test_release.py after build."""
import http.server
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import threading
import zipfile


def test_release(tmp):
    archive = Path(__file__).resolve().parents[2] / 'releases/admin.zip'
    web = tmp / 'web'
    api = tmp / 'backend'
    home = tmp / 'home'
    home.mkdir()
    web.mkdir()
    (api / 'config').mkdir(parents=True)
    (api / 'config/auth.php').touch()
    env = api / '.env'
    index = web / 'index.html'
    old = b'APP_DEBUG = false\r\nAUTH_TRUSTED_ORIGINS = http://admin.test:23759\r\n[DATABASE]\r\nHOST = db\r\n'
    env.write_bytes(old)
    index.write_bytes('管理系统基座 /assets/index-old.js'.encode())

    class Handler(http.server.BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass

        def send(self, status, body):
            self.send_response(status)
            self.end_headers()
            self.wfile.write(body)

        def do_GET(self):
            if self.path == '/api/health':
                return self.send(200, b'{"data":{"status":"up"}}')
            self.send(200, (index if self.path in ['/', '/login'] else web / self.path[1:]).read_bytes())

        def do_POST(self):
            assert self.path == '/api/v1/auth/refresh'
            assert self.headers['Origin'] == origin and self.headers['Host'] == origin[7:]
            assert self.rfile.read(int(self.headers['Content-Length'])) == b'{}'
            if origin.encode() in env.read_bytes():
                self.send(401, b'{"code":"AUTH_TOKEN_INVALID"}')
            else:
                self.send(403, b'{"code":"AUTH_ORIGIN_REJECTED"}')

    with http.server.HTTPServer(('127.0.0.1', 0), Handler) as server:
        origin = 'http://admin.test:' + str(server.server_port)
        threading.Thread(target=server.serve_forever, daemon=True).start()

        def run(*args, success=True):
            p = subprocess.run([sys.executable, str(archive), '--origin', origin, '--web', str(web),
                                '--backend', str(api)] + list(args), stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                               env=dict(os.environ, HOME=str(home), USERPROFILE=str(home), PYTHONIOENCODING='utf-8'))
            assert (p.returncode == 0) == success, p.stdout.decode()
            return p.stdout.decode()

        run('--web', str(home / 'wrong'), success=False)
        run('--check', success=False)
        assert env.read_bytes() == old
        assert '401' in run()
        assert env.read_bytes() == old.replace(b'23759', b'23759,' + origin.encode())
        assert '401' in run('--check')
        assert '配置一致' in run()
        assert len(list(home.iterdir())) == 1
        assert next(home.iterdir()).joinpath('.env').read_bytes() == old
        with zipfile.ZipFile(str(archive)) as z:
            assert z.testzip() is None
            assert index.read_bytes() == z.read('dist/index.html')
            assert all(s.startswith('dist/') or s in ['__main__.py', 'DEPLOY.md'] for s in z.namelist())
        env.write_bytes(b'[AUTH]\nTRUSTED_ORIGINS = "https://x.test"\n')
        assert '仍拒绝来源' in run('--check', success=False)
        run()
        assert env.read_bytes() == ('[AUTH]\nTRUSTED_ORIGINS = https://x.test,' + origin + '\n').encode()
        secure = b'AUTH_COOKIE_SECURE = true\n'
        env.write_bytes(secure)
        run(success=False)
        assert env.read_bytes() == secure
        server.shutdown()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as directory:
        test_release(Path(directory))
    print('Deployment checks passed')
