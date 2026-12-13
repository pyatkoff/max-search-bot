#!/usr/bin/env python3
"""Task-local context for Codex. No daemon, external service or plugin required."""
import argparse
from collections import deque
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import stat
import subprocess
import sys
import tempfile
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
MAX_STRUCTURED = 64 << 20
PRIVATE_NAME = (
    r'authorization|cookies?|password|passwd|(?:api|private)[_-]?key|'
    r'(?:[a-z0-9_-]{1,48}[_-])?(?:token|secret)|phone|email|customer_name'
)
PRIVATE_FIELD = re.compile(rf'(?i)(?<![\w-])(?:{PRIVATE_NAME})(?![\w-])')
SENSITIVE = re.compile(
    rf'(?i)\b(?:{PRIVATE_NAME})\b["\x27]?\s*[:=]|<(?:[\w.-]+:)?(?:{PRIVATE_NAME})(?=[\s/>])|'
    r'\b(?:gh[pousr]_|github_pat_|sk-)[\w-]{12,}|-----BEGIN [A-Z ]{0,40}PRIVATE KEY|'
    r'[\w.+-]{1,64}@[\w.-]{1,254}\.\w+|(?<!\w)(?:\+\d[\d ()-]{8,22}\d|[78]\d{10})(?!\w)'
)


def safe(line):
    if SENSITIVE.search(line):
        return '[redacted]'
    return ''.join(c if c.isprintable() or c in '\n\t' else ' ' for c in line)


def digest(value):
    return hashlib.sha256(value).hexdigest()


def signature(path):
    s = path.stat()
    if not stat.S_ISREG(s.st_mode):
        raise ValueError('regular files only')
    return f'{s.st_dev}.{s.st_ino}.{s.st_size}.{s.st_mtime_ns}.{s.st_ctime_ns}'


def private_dir(task):
    key = digest(f'v2\0{ROOT}\0{task}'.encode())[:24]
    directory = Path(tempfile.gettempdir()) / f'codex-{os.getuid()}-{key}'
    directory.mkdir(mode=0o700, exist_ok=True)
    s = directory.lstat()
    if not stat.S_ISDIR(s.st_mode) or s.st_uid != os.getuid() or s.st_mode & 0o077:
        raise ValueError('unsafe task directory')
    if ROOT in directory.resolve().parents:
        raise ValueError('use a private TMPDIR outside the checkout')
    return directory


class Task:
    def __init__(self, directory):
        self.root = directory
        self.db = sqlite3.connect(directory / 'state.sqlite')
        self.db.executescript("""
            CREATE TABLE IF NOT EXISTS files(path TEXT PRIMARY KEY, stamp TEXT, sha TEXT);
            CREATE TABLE IF NOT EXISTS views(key TEXT PRIMARY KEY, sha TEXT);
            CREATE TABLE IF NOT EXISTS sources(path TEXT PRIMARY KEY, sha TEXT);
            CREATE TABLE IF NOT EXISTS terms(word TEXT, path TEXT, line INTEGER, pos INTEGER,
                PRIMARY KEY(word, path, line)) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS by_source ON terms(path);
        """)

    def store(self, temp):
        with temp.open('rb') as f:
            sha = hashlib.file_digest(f, 'sha256').hexdigest()
        dest = self.root / sha
        if dest.exists():
            temp.unlink()
        else:
            temp.chmod(0o400)
            temp.replace(dest)
        return dest

    def snapshot(self, path, fresh=False):
        key = str(path)
        stamp = signature(path)
        row = self.db.execute('SELECT stamp,sha FROM files WHERE path=?', (key,)).fetchone()
        if row and row[0] == stamp and not fresh and (self.root / row[1]).is_file():
            return self.root / row[1]
        with tempfile.NamedTemporaryFile(dir=self.root, delete=False) as f:
            temp = Path(f.name)
            try:
                with path.open('rb') as src:
                    shutil.copyfileobj(src, f)
                if signature(path) != stamp:
                    raise ValueError('file changed while reading')
            except BaseException:
                temp.unlink()
                raise
        blob = self.store(temp)
        self.db.execute('INSERT OR REPLACE INTO files VALUES(?,?,?)', (key, stamp, blob.name))
        return blob

    def index(self, paths, fresh=False):
        old = dict(self.db.execute('SELECT path,sha FROM sources'))
        changed = 0
        for name in old.keys() - paths:
            self.db.execute('DELETE FROM terms WHERE path=?', (name,))
            self.db.execute('DELETE FROM sources WHERE path=?', (name,))
        for name in sorted(paths):
            blob = self.snapshot(ROOT / name, fresh)
            if old.get(name) == blob.name:
                continue
            changed += 1
            self.db.execute('DELETE FROM terms WHERE path=?', (name,))
            with blob.open('rb') as f:
                pos = 0
                for number, raw in enumerate(f, 1):
                    line = raw.decode('utf-8')
                    if '\0' in line:
                        raise ValueError('binary source')
                    if not SENSITIVE.search(line):
                        self.db.executemany('INSERT INTO terms VALUES(?,?,?,?)',
                                            ((word, name, number, pos) for word in words(line)))
                    pos += len(raw)
            self.db.execute('INSERT OR REPLACE INTO sources VALUES(?,?)', (name, blob.name))
        return f'files={len(paths)} changed={changed} removed={len(old.keys() - paths)}'

    def refresh_index(self, fresh):
        paths = {row[0] for row in self.db.execute('SELECT path FROM sources')}
        if not paths:
            raise ValueError('index explicit reviewed source files first')
        self.index(checked_paths([ROOT / name for name in sorted(paths)]), fresh)
        return list(self.db.execute('SELECT path,sha FROM sources ORDER BY path'))

    def search(self, query, limit):
        terms = words(query)
        if not 1 <= len(terms) <= 32:
            raise ValueError('use 1 to 32 words')
        marks = ','.join('?' for _ in terms)
        sql = f"""SELECT path,line,pos FROM terms WHERE word IN ({marks})
                  GROUP BY path,line HAVING COUNT(*)=? ORDER BY path,line LIMIT ?"""
        hits = list(self.db.execute(sql, (*terms, len(terms), limit+1)))
        wanted = {}
        for name, number, pos in hits[:limit]:
            wanted.setdefault(name, []).append((number, pos))
        for name, numbers in wanted.items():
            sha, = self.db.execute('SELECT sha FROM sources WHERE path=?',(name,)).fetchone()
            with (self.root / sha).open('rb') as f:
                for i, offset in numbers:
                    f.seek(offset)
                    yield f'{name}:{i}: {f.readline().decode().rstrip()}'
        if len(hits) > limit:
            yield '[more hits]'
        if not hits:
            yield 'no matching lines'


def words(text):
    return {digest(w.encode()) for w in re.findall(r'\w+', text.casefold()) if len(w) < 128}


def checked_paths(names):
    paths = set()
    for name in names:
        if Path(name).is_symlink():
            raise ValueError('index requires ordinary files')
        p = Path(name).resolve(strict=True)
        rel = p.relative_to(ROOT)
        if p.suffix not in {'.md', '.js', '.mjs', '.php', '.py', '.ts', '.css', '.sh'}:
            raise ValueError('index reviewed code and Markdown only')
        if any(x.startswith('.') for x in rel.parts) or p.name in {'config.php', 'secrets.php'}:
            raise ValueError('private source')
        paths.add(str(rel))
    subprocess.run(['git', '--literal-pathspecs', 'ls-files', '--error-unmatch', '--', *sorted(paths)],
                   cwd=ROOT, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=True)
    return paths


def select_json(value, parts):
    if not parts:
        yield value
        return
    first, *rest = parts
    if first == '*' and isinstance(value, list):
        for child in value:
            yield from select_json(child, rest)
    elif isinstance(value, dict) and first in value:
        yield from select_json(value[first], rest)
    elif isinstance(value, list) and first.isdecimal() and int(first) < len(value):
        yield from select_json(value[int(first)], rest)
    else:
        raise ValueError('missing JSON field or invalid array selector')


def filtered(blob, args):
    if PRIVATE_FIELD.search(args.selector) or PRIVATE_FIELD.search(args.fields or ''):
        raise ValueError('sensitive selector')
    if blob.stat().st_size > MAX_STRUCTURED:
        raise ValueError('structured input exceeds 64 MiB, use read --match')
    text = blob.read_text(encoding='utf-8-sig')
    if args.action == 'json':
        items = select_json(json.loads(text), args.selector.split('.') if args.selector else [])
    else:
        if re.search('<!DOCTYPE|<!ENTITY', text, re.I):
            raise ValueError('DTD and entity declarations unsupported')
        root = ET.fromstring(text)
        for node in root.iter():
            if PRIVATE_FIELD.search(node.tag):
                node.clear()
                node.text = '[redacted]'
            for name in node.attrib:
                if PRIVATE_FIELD.search(name):
                    node.set(name, '[redacted]')
        items = root.iterfind(args.selector or '.')
    fields = args.fields.split(',') if args.fields else []
    selected = []
    count = 0
    for count, item in enumerate(items, 1):
        if count <= args.limit:
            selected.append(item)
    yield f'matches={count} selected={len(selected)}'
    for item in selected:
        if isinstance(item, ET.Element):
            if not fields:
                yield ET.tostring(item, encoding='unicode')
                continue
            item = {f: item.get(f[1:]) if f.startswith('@') else
                    item.text if f == '.' else item.findtext(f) for f in fields}
        elif fields:
            if not isinstance(item, dict) or not all(f in item for f in fields):
                raise ValueError('projection requires present object fields')
            item = {f: item[f] for f in fields}
        yield json.dumps(item, ensure_ascii=False, separators=(',', ':'))



def read_lines(blob, args):
    before = deque(maxlen=args.context)
    through = last = hits = 0
    with blob.open(errors='replace', encoding='utf-8') as src:
        for no, line in enumerate(src, 1):
            if args.until and line.startswith(args.until):
                break
            if no < args.start:
                continue
            if args.match in line:
                if hits == args.limit:
                    yield '[more matches]'
                    break
                hits += 1
                through = no + args.context
                for number, prior in before:
                    if number > last:
                        yield f'{number}: {prior.rstrip()}'
            if no <= through:
                yield f'{no}: {line.rstrip()}'
                last = no
            before.append((no, line))
    if not hits:
        yield 'no matching lines'


def capture(task, command):
    if not command:
        raise ValueError('missing command')
    with tempfile.NamedTemporaryFile(dir=task.root, delete=False) as f:
        try:
            result = subprocess.run(command, stdout=f, stderr=subprocess.STDOUT)
        except OSError:
            Path(f.name).unlink()
            raise
    return task.store(Path(f.name)), result.returncode


def bounded(lines, maximum):
    out = bytearray()
    clipped = False
    for line in lines:
        raw = (safe(line)+'\n').encode('utf-8', 'replace')
        if len(out)+len(raw) > maximum:
            out += raw[:maximum-len(out)]
            clipped = True
            break
        out += raw
    return out.decode('utf-8', 'ignore').rstrip() + ('\n[truncated]' if clipped else '')


def checkpoint(task, args):
    file = task.root / 'checkpoint.json'
    if args.action == 'save':
        data = {k: getattr(args,k) for k in STATE}
        if any(not s.strip() or SENSITIVE.search(s) for s in data.values()):
            raise ValueError('empty or sensitive checkpoint field')
        data['head'] = subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
        encoded = json.dumps(data, ensure_ascii=False, indent=1).encode()
        if len(encoded) > 2048:
            raise ValueError('checkpoint exceeds 2048 bytes')
        with tempfile.NamedTemporaryFile(dir=task.root,delete=False) as fp:
            fp.write(encoded)
        Path(fp.name).replace(file)
        print(file)
    else:
        stored = file.read_text()
        print(stored)
        head = subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
        if head != json.loads(stored)['head']:
            print('HEAD changed:', head)
        print('Recheck live state, permissions, blockers and CI before acting.')


STATE = ('goal','rules','verified','run','blocker','next')


def execute(task, args):
    op = args.action
    if op in ('save', 'resume'):
        checkpoint(task, args)
        return 0
    if op == 'index':
        print(task.index(checked_paths(args.paths), args.fresh))
        return 0
    if op == 'search':
        sources = task.refresh_index(args.fresh)
        key = digest(json.dumps(['search', args.query, args.limit, args.budget]).encode())
        sig = digest(json.dumps(sources).encode())
        old = task.db.execute('SELECT sha FROM views WHERE key=?',(key,)).fetchone()
        if not args.fresh and old == (sig,):
            print('unchanged')
            return 0
        print(bounded(task.search(args.query, args.limit), args.budget))
        task.db.execute('INSERT OR REPLACE INTO views VALUES(?,?)',(key,sig))
        return 0

    status = 0
    if op == 'run':
        command = args.command
        blob, status = capture(task, command[1:] if command[:1] == ['--'] else command)
    elif op == 'diff':
        if args.base.startswith('-'):
            raise ValueError('invalid ref')
        ref = subprocess.check_output(['git', 'rev-parse', '--verify', args.base+'^{commit}'],
                                      cwd=ROOT, text=True, stderr=subprocess.DEVNULL).strip()
        blob, status = capture(task, ['git', '--literal-pathspecs', 'diff', '--no-ext-diff',
                                     '--no-textconv', '--no-color', '-U2', ref, '--', *args.paths])
    else:
        args.file = args.file.resolve(strict=True)
        blob = task.snapshot(args.file, args.fresh)
    print(f'original={blob} bytes={blob.stat().st_size}' +
          (f' exit={status}' if op in ('diff','run') else ''), flush=True)
    options = {k:v for k,v in vars(args).items() if k != 'fresh'}
    key = digest(json.dumps(options, sort_keys=True, default=str).encode())
    last = task.db.execute('SELECT sha FROM views WHERE key=?', (key,)).fetchone()
    if last == (blob.name,) and not args.fresh and op != 'run':
        print('unchanged')
        return status
    if op in ('json','xml'):
        lines = filtered(blob, args)
    elif op in ('log','tests','run'):
        from codex_log_summary import summarize
        lines = summarize(blob, tests=op != 'log', limit=args.limit).splitlines()
    else:
        lines = read_lines(blob, args)
    result = bounded(lines, args.budget)
    print(result)
    if not status and op != 'run':
        task.db.execute('INSERT OR REPLACE INTO views VALUES(?,?)', (key, blob.name))
    return status if status >= 0 else 128-status


def parse_args():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--task', required=True, help='stable private task identifier')
    parser.add_argument('--fresh', action='store_true', help='read source and show the view again')
    parser.add_argument('--budget', type=int, default=3072, help='maximum UTF-8 excerpt bytes')
    commands = parser.add_subparsers(dest='action', required=True)
    for name in ('read','json','xml','log','tests','diff','run','index','search','save','resume'):
        sub = commands.add_parser(name)
        if name in ('save','resume'):
            if name == 'save':
                for field in STATE:
                    sub.add_argument('--'+field, required=True)
            continue
        sub.add_argument('--limit', type=int, default=8 if name in ('log','tests','run','search') else 40)
        if name in ('index','diff'):
            sub.add_argument('paths', nargs='+' if name=='index' else '*')
        elif name == 'run':
            sub.add_argument('command', nargs=argparse.REMAINDER)
        elif name == 'search':
            sub.add_argument('query')
        else:
            sub.add_argument('file', type=Path)
        if name in ('read','diff'):
            sub.add_argument('--start', type=int, default=1)
            sub.add_argument('--match', default='')
            sub.add_argument('--context',type=int,default=0,choices=range(0,11))
            sub.add_argument('--until', help='stop before a line beginning with this text')
        if name == 'diff':
            sub.add_argument('--base', default='HEAD')
        if name in ('json','xml'):
            sub.add_argument('selector', nargs='?', default='')
            sub.add_argument('--fields')
    args = parser.parse_args()
    if args.budget < 1 or getattr(args,'limit',1)<1 or getattr(args,'start',1)<1:
        parser.error('positive limits required')
    if args.action in ('log','tests','run') and args.limit > 100:
        parser.error('log limit cannot exceed 100')
    return args


def main():
    args = parse_args()
    os.umask(0o077)
    task = Task(private_dir(args.task))
    try:
        with task.db:
            return execute(task, args)
    finally:
        task.db.close()


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, ET.ParseError, sqlite3.Error, subprocess.CalledProcessError,
            SyntaxError, KeyError, RecursionError) as exc:
        reason = str(exc) if type(exc) is ValueError else type(exc).__name__
        print('context error:', safe(reason), file=sys.stderr)
        sys.exit(2)
