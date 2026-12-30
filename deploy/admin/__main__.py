"""Run the release zip directly with Python 3.6+ on the web server."""
import argparse
import http.client
import json
import os
from pathlib import Path
import re
import stat
import sys
import tempfile
from urllib.parse import urlsplit
import zipfile


def require(condition, message):
    if not condition:
        raise ValueError(message)


def normalize(url):
    require(re.fullmatch(r'https?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/?', url),
            '前端地址只能包含协议、主机和端口')
    p = urlsplit(url)
    require(p.port != 0, '端口无效')
    default = 443 if p.scheme == 'https' else 80
    return p.scheme + '://' + p.hostname + (':' + str(p.port) if p.port and p.port != default else '')


def update_env(raw, origin):
    # ThinkPHP reads global AUTH_* and [AUTH] entries via parse_ini_file.
    text = raw.decode('utf-8-sig')
    newline = '\r\n' if '\r\n' in text else '\n'
    lines = text.splitlines(True)
    section = ''
    found = {}
    for i, line in enumerate(lines):
        if line.lstrip().startswith('['):
            section = line.split(']', 1)[0].strip()[1:].upper()
        match = re.match(r'^\s*(\w+)\s*=\s*([^;\r\n]*)(;.*)?$', line.rstrip('\r\n'))
        if not match:
            continue
        key = (section + '_' if section else '') + match[1].upper()
        if key in ('AUTH_TRUSTED_ORIGINS', 'AUTH_COOKIE_PROFILE', 'AUTH_COOKIE_SECURE'):
            require(key not in found, '请先合并 .env 中重复的 ' + key)
            found[key] = (i, match[1], match[2].strip().strip('"'), match[3] or '')
    def value(key):
        return found[key][2] if key in found else ''
    key = 'AUTH_TRUSTED_ORIGINS'
    urls = [s.strip() for s in value(key).split(',') if s.strip()]
    for url in urls:
        normalize(url)
    updates = {}
    if origin not in [s.lower().rstrip('/') for s in urls]:
        updates[key] = ','.join(urls + [origin])
    if origin.startswith('https://'):
        updates.update(AUTH_COOKIE_PROFILE='prod', AUTH_COOKIE_SECURE='true')
    else:
        require(value('AUTH_COOKIE_SECURE').lower() in ('', 'false', '0', 'off')
                and value('AUTH_COOKIE_PROFILE') in ('', 'dev'),
                '后端已配置安全 Cookie，请使用 HTTPS 站点地址，不会自动降级。')
    prefix = []
    for k, v in updates.items():
        if k not in found:
            prefix.append(k + ' = ' + v + newline)
        elif value(k) != v:
            i, name, _, comment = found[k]
            lines[i] = name + ' = ' + v + (' ' + comment if comment else '') + newline
    return (''.join(prefix + lines)).encode('utf-8')


def replace(path, data):
    require(not path.is_symlink(), '不覆盖符号链接 ' + str(path))
    old = path.stat() if path.exists() else None
    with tempfile.NamedTemporaryFile(dir=str(path.parent), delete=False) as tmp:
        name = tmp.name
        try:
            tmp.write(data)
            tmp.close()
            if old and hasattr(os, 'chown'):
                os.chown(name, old.st_uid, old.st_gid)
            os.chmod(name, stat.S_IMODE(old.st_mode) if old else 0o644)
            os.replace(name, str(path))
        finally:
            if os.path.exists(name):
                os.unlink(name)


def install(archive, web, backend, origin):
    env = backend / '.env'
    index = web / 'index.html'
    require((backend / 'config/auth.php').is_file() and env.is_file() and not env.is_symlink(),
            '后端目录不正确或 .env 不是普通文件，请核对 --backend')
    require(web != backend and web not in backend.parents and web not in Path.home().resolve().parents
            and web != Path.home().resolve(), '请核对前端目录，不能包含后端或备份目录')
    require(index.is_file() and not index.is_symlink() and b'/assets/index-' in index.read_bytes()
            and '管理系统基座'.encode() in index.read_bytes(),
            '未找到已有的管理端 index.html，请核对 --web，不能多套一层 dist')
    assets = web / 'assets'
    require(not assets.is_symlink(), '请检查 assets 路径')
    old = env.read_bytes()
    new = update_env(old, origin)
    files = {}
    for name in archive.namelist():
        if name.startswith('dist/'):
            require(re.fullmatch(r'dist/(?:index\.html|[\w-]+\.svg|assets/[\w.-]+\.(?:css|js|svg))', name),
                    '压缩包静态文件清单异常')
            dest = web / name[5:]
            require(not dest.is_symlink(), '站点文件不能为符号链接')
            files[dest] = archive.read(name)
    require(index in files and len(files) > 1, '部署包不完整')
    changes = [f for f in files if not f.exists() or f.read_bytes() != files[f]]
    if old == new and not changes:
        print('站点已是当前版本，配置一致。')
        return
    backup = Path(tempfile.mkdtemp(prefix='admin-backup-', dir=str(Path.home())))
    print('备份目录', backup)
    if old != new:
        (backup / '.env').write_bytes(old)
        os.chmod(str(backup / '.env'), 0o600)
    for f in changes:
        if f.exists():
            copy = backup / f.relative_to(web)
            copy.parent.mkdir(exist_ok=True)
            copy.write_bytes(f.read_bytes())
    if not assets.exists():
        assets.mkdir()
        assets.chmod(0o755)
    # Keep old hashed bundles around for open tabs. Publish the entry point last.
    for f in changes:
        if f != index:
            replace(f, files[f])
    if old != new:
        require(env.read_bytes() == old, '配置已被其他进程修改，请重新部署')
        replace(env, new)
    if index in changes:
        replace(index, files[index])
    print('已更新静态文件', len(changes), '个。可信来源已配置。')


def check(origin, archive):
    site = urlsplit(origin)
    def request(path, body=None):
        conn = (http.client.HTTPSConnection(site.hostname, site.port, timeout=8)
                if site.scheme == 'https' else http.client.HTTPConnection('127.0.0.1', site.port, timeout=8))
        try:
            conn.request('GET' if body is None else 'POST', path, body,
                         {'Origin': origin, 'Host': site.netloc, 'Content-Type': 'application/json',
                          'Cache-Control': 'no-cache'})
            res = conn.getresponse()
            return res.status, res.read(1024 * 1024)
        finally:
            conn.close()
    entry = re.search(rb'/assets/index-[\w-]+\.js', archive.read('dist/index.html'))[0]
    for path in ['/', '/login', entry.decode()]:
        status, data = request(path)
        require(status == 200 and (entry in data if path in ('/', '/login')
                                   else data == archive.read('dist' + path)),
                path + ' 未返回新版页面或资源，请检查站点目录、默认首页、伪静态和缓存')
    print('通过：新版首页、登录页、主脚本')
    status, data = request('/api/health')
    require(status == 200 and json.loads(data).get('data', {}).get('status') == 'up',
            '健康检查失败，请检查 /api/ 反向代理、MySQL 和 Redis')
    print('通过：/api/health')
    status, data = request('/api/v1/auth/refresh', b'{}')
    code = json.loads(data).get('code')
    require(code != 'AUTH_ORIGIN_REJECTED', '后端仍拒绝来源，请核对代理目标和生效的 .env，重载对应 PHP-FPM 后运行 --check')
    require(status == 401 and code == 'AUTH_TOKEN_INVALID',
            '匿名续期检查异常 HTTP ' + str(status) + '，请核对后端认证日志')
    print('通过：匿名续期返回 401，来源校验已通过。请在浏览器验收。')


def main():
    parser = argparse.ArgumentParser(description='更新现有管理后台并自检')
    parser.add_argument('--origin', default='http://47.119.136.160:23756')
    parser.add_argument('--web', type=Path, default=Path('/www/wwwroot/47.119.136.160_23656'))
    parser.add_argument('--backend', type=Path, default=Path('/www/wwwroot/47.119.136.160_23759'))
    parser.add_argument('--check', action='store_true', help='只检查，不修改文件')
    args = parser.parse_args()
    origin = normalize(args.origin)
    print('管理站点', origin)
    if origin.startswith('http://'):
        print('HTTP 仅供联调，正式登录请改用 HTTPS。')
    with zipfile.ZipFile(sys.argv[0]) as archive:
        if not args.check:
            install(archive, args.web.resolve(), args.backend.resolve(), origin)
        check(origin, archive)


if __name__ == '__main__':
    try:
        main()
    except (UnicodeError, json.JSONDecodeError):
        sys.exit('请检查 .env 的 UTF-8 编码和 /api/ 的 JSON 响应。')
    except (OSError, ValueError, http.client.HTTPException, zipfile.BadZipFile) as error:
        sys.exit('部署或检查未完成：' + str(error))
