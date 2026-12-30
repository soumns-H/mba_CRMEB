"""Build with the same origin in every deployment, independent of developer .env files."""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import zipfile

here = Path(__file__).resolve().parent
root = here.parents[1]
frontend = root / 'frontend'
if '--skip-build' not in sys.argv:
    subprocess.run([shutil.which('npm'), 'run', 'build'], cwd=str(frontend), check=True,
                   env=dict(os.environ, VITE_API_BASE_URL='/api/v1', VITE_REQUEST_TIMEOUT_MS='15000'))
dist = frontend / 'dist'
target = root / 'releases/admin.zip'
target.parent.mkdir(exist_ok=True)
with zipfile.ZipFile(str(target.with_suffix('.tmp')), 'w', zipfile.ZIP_DEFLATED) as bundle:
    for name in ('__main__.py', 'DEPLOY.md'):
        bundle.write(str(here / name), name)
    for file in sorted(dist.rglob('*')):
        if file.is_file():
            if file.suffix not in ('.js', '.css', '.html', '.svg') or file.is_symlink():
                raise ValueError('Unexpected release file ' + str(file))
            bundle.write(str(file), 'dist/' + file.relative_to(dist).as_posix())
target.with_suffix('.tmp').replace(target)
print(target)
