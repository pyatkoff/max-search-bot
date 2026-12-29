#!/usr/bin/env bash
# Build the pinned Yandex stdio server on a disposable Linux x86_64 runner.
# Usage: bash build.sh [clean-source-directory|-] [new-output-directory]
# Input "-" downloads the public commit. No npm, Git, tokens or SSH needed.
set -euo pipefail
umask 077
source_arg=${1:--}
target=$(realpath -m -- "${2:-./yandex-mcp}")
[[ ! -e "$target" && ! -L "$target" ]] || { echo 'Output already exists' >&2; exit 1; }
mkdir -p "$(dirname "$target")"
work=$(mktemp -d "$(dirname "$target")/.ohbuild.XXXXXXXX")
cleanup_build() {
  python3 -IB - "$work" <<'PY'
from pathlib import Path
import shutil,sys
p=Path(sys.argv[1])
if p.name.startswith('.ohbuild.') and p.is_dir() and not p.is_symlink():
    shutil.rmtree(p)
PY
}
trap cleanup_build EXIT
export HOME="$work/home"
mkdir "$HOME" "$work/pnpm"
node_bin=$(command -v node)
# Even in CI, only forward public network configuration to the package manager.
network_env=(env -i "PATH=$PATH" "HOME=$HOME" "CI=true")
for k in HTTPS_PROXY HTTP_PROXY NO_PROXY https_proxy http_proxy no_proxy SSL_CERT_FILE NODE_EXTRA_CA_CERTS; do
  if [[ -n ${!k-} ]]; then network_env+=("$k=${!k}"); fi
done
if [[ -f /etc/ssl/certs/ca-certificates.crt && -z ${NODE_EXTRA_CA_CERTS:-} ]]; then
  network_env+=(NODE_EXTRA_CA_CERTS=/etc/ssl/certs/ca-certificates.crt)
fi
launch_node() {
  env -i "PATH=$PATH" "HOME=$HOME" "CI=true" "$node_bin" "$@"
}
download() {
  "${network_env[@]}" curl --disable --proto '=https' --proto-redir '=https' -fsSL --retry 2 --max-time 120 "$1" -o "$2"
  printf '%s  %s\n' "$3" "$2" | sha256sum --check --status
}
abi=$(launch_node -p "process.platform + '-' + process.arch + '-' + process.versions.modules")
case "$abi" in
  linux-x64-137) native_sha=99c43785639d5d3690c396ba245ee680ac8b469a46b19233a3546f0eb7f8e312 ;;
  linux-x64-127) native_sha=94ce113ea2d9347fcd1cf8e46445cc271d1dbd02d05a64aa460442222f023b11 ;;
  *) echo 'Expected Node 22 or 24, Linux x86_64 (glibc).' >&2; exit 1 ;;
esac
commit=6609c3403ebe1cb493419538517c77fa75b4019c
if [[ "$source_arg" == '-' ]]; then
  download "https://codeload.github.com/VKirill/ohmy-seo/tar.gz/$commit" "$work/source.tar.gz" 2d860f133ff170edede1d3efec7c1234f7635016c6cc130ab12f5bf8a1790347
  mkdir "$work/src"
  tar --extract --gzip --no-same-owner --no-same-permissions --strip-components=1 --directory="$work/src" --file="$work/source.tar.gz"
  source_arg=$work/src
fi
python3 -IB - "$source_arg" "$work" <<'PY'
import hashlib,sys,re
from pathlib import Path
root,work=map(Path,sys.argv[1:])
# Copy only the pinned inputs, never a package .env, cache or install hook.
selected=[root/f for f in ('package.json','.npmrc','tsconfig.base.json','pnpm-workspace.yaml','pnpm-lock.yaml','LICENSE')]
for name in ['core','yandex-seo']:
    pkg=root/'packages'/name
    selected.extend([pkg/'package.json',pkg/'tsconfig.json'])
    selected.extend(p for p in (pkg/'src').rglob('*') if p.is_file())
digest=hashlib.sha256()
for path in sorted(selected):
    if path.is_symlink() or not path.is_file() or path.resolve()!=root.resolve()/path.relative_to(root):
        raise SystemExit('Unsafe source path')
    rel=path.relative_to(root)
    data=path.read_bytes()
    digest.update(rel.as_posix().encode()+b'\0'+hashlib.sha256(data).digest())
    for name in ['build','prod']:
        if name=='prod' and 'src' in rel.parts: continue
        target=work/name/rel
        target.parent.mkdir(parents=True,exist_ok=True)
        target.write_bytes(data)
if digest.hexdigest()!='fd5831efdbd41fa3f991b30def0caffc7e8ada0a6495812aa32be196cdea4172':
    raise SystemExit('Source manifest mismatch')
# Hoisted pnpm needs only these workspace importers. All package versions,
# snapshots, integrity digests and the original source lockfile remain intact.
for name in ['build','prod']:
    lock=work/name/'pnpm-lock.yaml'
    a,b=lock.read_text().split('importers:\n')
    c,d=b.split('\npackages:\n')
    keep=[e for e in re.split(r'(?m)(?=^  \S)',c)
          if e.startswith(('  .:', '  packages/core:', '  packages/yandex-seo:'))]
    if len(keep)!=3: raise SystemExit('Lockfile shape mismatch')
    lock.write_text(a+'importers:\n\n'+''.join(keep)+'\npackages:\n'+d)
PY
download https://registry.npmjs.org/pnpm/-/pnpm-10.33.2.tgz "$work/pnpm.tgz" 7a7bcf13d7f6ceb3946c03978373d99be9fde1cafc3000bdfed4c4f791167610
tar -xzf "$work/pnpm.tgz" --strip-components=1 -C "$work/pnpm"
download "https://github.com/WiseLibs/better-sqlite3/releases/download/v12.11.1/better-sqlite3-v12.11.1-node-v${abi##*-}-linux-x64.tar.gz" "$work/sqlite.tgz" "$native_sha"
install_locked() {
  "${network_env[@]}" "$node_bin" "$work/pnpm/bin/pnpm.cjs" install --ignore-scripts --frozen-lockfile --reporter=append-only "$@"
}
cd "$work/build"
install_locked
launch_node node_modules/typescript/bin/tsc -b packages/yandex-seo
cd "$work/prod"
install_locked --prod --offline
python3 -IB - "$work" <<'PY'
from pathlib import Path
import json,shutil,sys,tarfile
work=Path(sys.argv[1])
out=work/'release'
prod=work/'prod'
modules=prod/'node_modules'
def add_tree(root,target):
    for src in root.rglob('*'):
        rel=src.relative_to(root)
        # Exclude build metadata, documentation source maps, browser-only
        # ExcelJS assets, native compiler inputs, tests and executable shims.
        if any(p in ('.bin','.pnpm','.github','test','tests','__tests__') for p in rel.parts): continue
        if rel.parts[0] in ('.modules.yaml','.pnpm-workspace-state-v1.json'): continue
        if rel.parts[:2] in [('exceljs','dist'),('better-sqlite3','src'),('better-sqlite3','deps')]: continue
        if src.suffix in ('.map','.ts','.cts','.mts','.gyp') or src.name.startswith('.env'): continue
        if src.is_symlink(): raise SystemExit('Unexpected dependency symlink')
        if not src.is_file(): continue
        dest=target/rel
        dest.parent.mkdir(parents=True,exist_ok=True)
        shutil.copyfile(src,dest)
nm=out/'node_modules'
add_tree(modules,nm)
# Preserve pnpm's local Zod 4 resolution for both workspaces. Jimp resolves
# the hoisted Zod 3; the SDK itself already has a nested Zod 4 dependency.
for name,base in [('core',nm/'@ohmy-seo'/'mcp-core'),('yandex-seo',out)]:
    pkg=work/'build'/'packages'/name
    base.mkdir(parents=True,exist_ok=True)
    shutil.copyfile(pkg/'package.json',base/'package.json')
    shutil.copyfile(work/'build'/'LICENSE',base/'LICENSE')
    add_tree(pkg/'dist',base/'dist')
    local=prod/'packages'/name/'node_modules'
    if set(p.name for p in local.iterdir())-{'zod','@ohmy-seo','.bin'}:
        raise SystemExit('Unexpected workspace dependency layout')
    add_tree(local/'zod',base/'dist'/'node_modules'/'zod')
sqlite=nm/'better-sqlite3'
if json.loads((sqlite/'package.json').read_text())['version']!='12.11.1':
    raise SystemExit('Native module version mismatch')
with tarfile.open(work/'sqlite.tgz') as arc:
    member=arc.getmember('build/Release/better_sqlite3.node')
    if not member.isfile(): raise SystemExit('Native module archive mismatch')
    dest=sqlite/member.name
    dest.parent.mkdir(parents=True)
    with arc.extractfile(member) as f, dest.open('xb') as o:
        shutil.copyfileobj(f,o)
if not all((out/path).is_file() for path in ['dist/index.js','dist/lib/api-gateway.js','dist/lib/api/reports-polling.js']):
    raise SystemExit('Expected API modules not found')
PY
cd "$work/release"
launch_node --input-type=module <<'JS'
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { createInterface } from 'node:readline';
import { once } from 'node:events';
import Database from 'better-sqlite3';
const db = new Database(':memory:');
assert.equal(db.prepare('select 1 as one').get().one, 1);
db.close();
const proc = spawn(process.execPath, [process.cwd()+'/dist/index.js'], {
  cwd:process.env.HOME, stdio:['pipe','pipe','inherit'],
  env:{HOME:process.env.HOME, PATH:process.env.PATH,
       MCP_YANDEX_SEO_MASTER_KEY:randomBytes(32).toString('hex'),
       MCP_YANDEX_SEO_DB_PATH:process.env.HOME+'/smoke.db'}
});
const exit=once(proc,'exit');
const timer=setTimeout(()=>proc.kill('SIGKILL'),30000);
const lines=createInterface({input:proc.stdout})[Symbol.asyncIterator]();
function send(message) {
  proc.stdin.write(JSON.stringify({jsonrpc:'2.0',...message})+'\n');
}
async function rpc(id,method,params={}) {
  send({id,method,params});
  const line=await lines.next();
  assert.ok(!line.done,'Server closed early');
  const message=JSON.parse(line.value);
  assert.equal(message.id,id);
  assert.ok(message.result && !message.error && !message.result.isError,method);
  return message.result;
}
try {
  const init=await rpc(1,'initialize',{protocolVersion:'2025-03-26',capabilities:{},clientInfo:{name:'offline-smoke',version:'1'}});
  assert.equal(init.serverInfo.name,'mcp-yandex-seo');
  send({method:'notifications/initialized'});
  const list=await rpc(2,'tools/list');
  const names=new Set(list.tools.map(t=>t.name));
  for (const n of ['yandex_direct_list_campaigns','yandex_direct_account_health','yandex_direct_analytics','yandex_direct_api','list_accounts']) assert.ok(names.has(n),n);
  assert.equal(names.size,list.tools.length);
  await rpc(3,'tools/call',{name:'list_accounts',arguments:{}});
  console.log('Offline stdio check passed, tools:',names.size,'Node:',process.version);
  proc.stdin.end();
  const [code]=await exit;
  assert.equal(code,0);
} finally {
  clearTimeout(timer);
  if(proc.exitCode===null) proc.kill();
}
JS
cd "$work"
mv --no-clobber --no-target-directory release "$target"
[[ ! -e release ]]
du -sh "$target"
