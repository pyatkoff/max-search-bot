#!/usr/bin/env bash
# Package the pinned public skills. Never run their helpers during installation.
set -euo pipefail
umask 077
[[ $# == 2 ]] || { echo "Usage: bash docs.sh OHMY_SEO_SOURCE NEW_SKILLS_DIR" >&2; exit 2; }
python3 -I -B - "$1" "$2" <<'PY'
from pathlib import Path, PurePosixPath
import hashlib
import io
import os
import subprocess
import sys
import tarfile

src, dest = map(Path, sys.argv[1:])
if os.path.lexists(dest):
    raise SystemExit("Skills destination already exists")
# VKirill/ohmy-seo @ 6609c3403ebe1cb493419538517c77fa75b4019c
skill = src / "skills" / "ohmy-seo-mcp"
if not skill.is_dir() or skill.is_symlink() or (src / "LICENSE").is_symlink():
    raise SystemExit("Invalid skill source")
oh = {"LICENSE": (src / "LICENSE").read_bytes()}
for path in skill.rglob("*"):
    if path.is_symlink() or not (path.is_dir() or path.is_file()):
        raise SystemExit("Unexpected skill entry")
    if path.is_file():
        name = path.relative_to(skill).as_posix()
        if name in oh:
            raise SystemExit("Duplicate skill entry")
        oh[name] = path.read_bytes()
sha = hashlib.sha256()
for name, data in sorted(oh.items()):
    sha.update(name.encode() + b"\0" + hashlib.sha256(data).digest())
if sha.hexdigest() != "21bee0116727651ae2f35ba94fcf4628551a8d7ae527ca5f38291539614190bf":
    raise SystemExit("Unexpected ohmy-seo skill files")

revision = "063acf44b768e7fdfb4925a19cee0263b5e7d7ff"
url = "https://codeload.github.com/VKirill/yandex-direct-docs/tar.gz/" + revision
archive = subprocess.check_output(["curl", "-q", "--fail", "--silent", "--show-error",
    "--proto", "=https", "--retry", "2", "--max-time", "75", "--max-filesize", "5000000", url])
if hashlib.sha256(archive).hexdigest() != "42eb4b01eac7e61f07168710e8391792f66454e54a42fc8da80f472abd62639f":
    raise SystemExit("Unexpected Direct reference archive")
docs = {}
prefix = "yandex-direct-docs-" + revision + "/"
with tarfile.open(fileobj=io.BytesIO(archive), mode="r:gz") as tar:
    for m in tar:
        if not m.name.startswith(prefix):
            continue
        name = m.name[len(prefix):]
        if name != "SKILL.md" and not (name.startswith("docs/") and name.endswith(".md")):
            continue
        path = PurePosixPath(name)
        if not m.isfile() or path.is_absolute() or ".." in path.parts or path.as_posix() != name or name in docs:
            raise SystemExit("Unsafe Direct reference entry")
        body = tar.extractfile(m).read()
        if name != "SKILL.md" and b"source: https://yandex.ru/support/direct/ru/" not in body[:750]:
            raise SystemExit("Direct reference missing source attribution")
        docs[name] = body
if len(docs) != 510 or b"name: yandex-direct" not in docs.get("SKILL.md", b""):
    raise SystemExit("Incomplete Direct reference")
dest.mkdir(parents=True, mode=0o700)
for directory, contents in [("ohmy-seo-mcp", oh), ("yandex-direct", docs)]:
    for name, body in sorted(contents.items()):
        target = dest / directory / name
        target.parent.mkdir(parents=True, exist_ok=True)
        with target.open("xb") as f:
            f.write(body)
print("Pinned skills ready: ohmy-seo-mcp with MIT license and yandex-direct with 509 articles")
PY
