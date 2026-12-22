"""Install reviewed local-only blog policy and the tested widget fix atomically per file."""
import hashlib
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

original = '3c4f6c78f797f602fab26d190bd4b3b215ce1e358ae7efa9bc689745901778a6'
fixed = 'a3bc14a8c90c2f131160629299a5f115ad271f2b74638ea52de2627f648c885e'
content = Path(sys.argv[1]).resolve(strict=True)
backup = Path(sys.argv[2]).resolve(strict=True)
plugin = content / 'plugins/td-social-counter/td_social_api.php'
target = content / 'mu-plugins/swaapin-local-errors.php'
policy = (Path(__file__).resolve().parents[1] / 'ops/wordpress' / target.name).read_bytes()
for path in (plugin, target):
    if path.resolve() != path:
        raise SystemExit('Unexpected plugin symlink')
if target.exists() and target.read_bytes() != policy:
    raise SystemExit('Unreviewed local mail policy change')
source = plugin.read_bytes()
digest = hashlib.sha256(source).hexdigest()
if digest not in (original, fixed):
    raise SystemExit('Widget version changed, review before deploying')
changes = {}
if digest == original:
    needle = b"                    $access_token = $connected_account['access_token'];"
    nl = b'\r\n' if b'\r\n' in source else b'\n'
    guard = (b"                    if (empty($connected_account['access_token']) || empty($connected_account['user_id'])) {"
             + nl + b"                        break;" + nl + b"                    }" + nl)
    patched = source.replace(needle, guard + needle)
    if hashlib.sha256(patched).hexdigest() != fixed:
        raise SystemExit('Unexpected widget patch')
    changes[plugin] = patched
if not target.exists():
    changes[target] = policy
for path, data in changes.items():
    if path.exists():
        shutil.copy2(path, backup / path.name)
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as f:
        f.write(data)
    tmp = Path(f.name)
    try:
        subprocess.run(['php', '-l', str(tmp)], check=True)
        meta = path.stat() if path.exists() else path.parent.stat()
        os.chown(tmp, meta.st_uid, meta.st_gid)
        tmp.chmod(meta.st_mode & 0o777 if path.exists() else 0o644)
        if (path == plugin and path.read_bytes() != source) or (path == target and path.exists()):
            raise SystemExit('Concurrent blog change')
        tmp.replace(path)
    finally:
        tmp.unlink(missing_ok=True)
print('BLOG_RELEASE_PASS')
