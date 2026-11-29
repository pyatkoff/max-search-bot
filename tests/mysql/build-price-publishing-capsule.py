"""Create an immutable-source test capsule without executing or copying MAX main.

This is intentionally NOT a production deployment tool. The 23 prior pins
are all retained, plus the five observed bootstrap dependencies. Only a
reviewed exact APP commit is accepted. Dynamic paths outside this test
boundary remain blocked; there is no claim of complete writer isolation.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess


def require(condition, reason):
    if not condition:
        raise RuntimeError(reason)


def build(repo, dest, version):
    require(version in ('v0', 'v1'), 'unknown fixture capsule version')
    manifest = json.loads(Path(__file__).with_name(f"price-publishing-capsule-{version}.json").read_text())
    require(manifest["scope"] == "native_fixture_only" and manifest["write_admission"] is False, "fixture scope")
    pins = manifest["original_pins"]
    extra = manifest["extra_observed_php"]
    require(len(pins) == 23 and len(extra) == 5 and not set(pins) & set(extra), "exact inventory")
    expected = pins | extra
    ref = manifest["app_commit"]
    require(ref == {'v0': 'fdbd09ba7da404369c31ebeea18667a7dca38830',
                    'v1': '9f6d77f6f75dbbeedddd0eda70ccadabe65a7f83'}[version], 'unexpected fixture source')
    require(re.fullmatch(r"[0-9a-f]{40}", ref), "exact commit required")

    def git(*args):
        return subprocess.check_output(["git", "--no-replace-objects", "-C", str(repo), *args])

    require(git("rev-parse", ref+"^{commit}").decode().strip() == ref, "source identity")
    dest.mkdir(mode=0o700, parents=False, exist_ok=False)
    for path, sha in sorted(expected.items()):
        require(re.fullmatch(r"(services|integrations)/[A-Za-z0-9_]+\.php|migrations/[A-Za-z0-9_]+\.sql", path)
                and re.fullmatch(r"[0-9a-f]{40}", sha), "invalid entry")
        row = git("ls-tree", ref, "--", path).decode().strip()
        require(row == f"100644 blob {sha}\t{path}", "reviewed file differs: "+path)
        raw = git("cat-file", "blob", sha)
        require(hashlib.sha1(b"blob "+str(len(raw)).encode()+b"\0"+raw).hexdigest() == sha,
                "blob identity differs: "+path)
        target = dest/path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(raw)
        target.chmod(0o400)
    require(not (dest/"config.php").exists() and not (dest/"project.php").exists(), "unexpected config")
    print("PRICE_CAPSULE_BUILT "+json.dumps(dict(version=version, source=ref, files=len(expected), original_pins=len(pins),
          additional_observed=len(extra), php_files=sum(p.endswith(".php") for p in expected),
          production_writes=0, write_admission=False)), flush=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, required=True)
    parser.add_argument("--dest", type=Path, required=True)
    parser.add_argument('--version', choices=['v0', 'v1'], default='v1')
    args = parser.parse_args()
    build(args.repo, args.dest, args.version)
