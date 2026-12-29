"""One pinned, owner-authorized installation. Only a public key and ciphertext may be uploaded."""
import tarfile
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time

from cryptography.fernet import Fernet
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric.x25519 import X25519PrivateKey, X25519PublicKey
from cryptography.hazmat.primitives.kdf.hkdf import HKDF

HERE = Path(__file__).parent
BRANCH = "audit/direct-read-20261229-c57c"
TMP = Path(os.environ["RUNNER_TEMP"])


def prepare():
    private = X25519PrivateKey.generate()
    raw = private.private_bytes(serialization.Encoding.Raw, serialization.PrivateFormat.Raw,
                                serialization.NoEncryption())
    public = private.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)
    with (TMP / "session.key").open("xb") as f:
        f.write(raw)
    (TMP / "session.pub").write_text(public.hex())
    with open(os.environ["GITHUB_OUTPUT"], "a") as out:
        print("public=" + public.hex(), file=out)


def boxes():
    private = X25519PrivateKey.from_private_bytes((TMP / "session.key").read_bytes())
    owner = X25519PublicKey.from_public_bytes(bytes.fromhex(os.environ["OWNER_PUBLIC"]))
    context = ("direct-read/" + os.environ["GITHUB_SHA"] + "/" + os.environ["GITHUB_RUN_ID"]).encode()
    material = HKDF(algorithm=hashes.SHA256(), length=64, salt=None,
                    info=context).derive(private.exchange(owner))
    return Fernet(base64.urlsafe_b64encode(material[:32])), Fernet(base64.urlsafe_b64encode(material[32:]))


def wait_for_ciphertext():
    path = "repos/pyatkoff/max-search-bot/contents/" + BRANCH + "/setupdirect.enc?ref=" + BRANCH
    for _ in range(60):
        proc = subprocess.run(["gh", "api", path, "--jq", ".content"], capture_output=True, timeout=15)
        if proc.returncode == 0:
            data = base64.b64decode(proc.stdout).strip()
            if 0 < len(data) < 220000:
                (TMP / "input.enc").write_bytes(data)
                return
            raise Stop("INVALID_INPUT")
        time.sleep(5)
    raise Stop("NO_ENCRYPTED_INPUT")


PIN = "SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0"
ROOT = "/var/www/anytoour/data/www/d.anytoour.ru"


class Stop(Exception):
    pass


def execute(work, payload):
    if not all(os.environ.get(key) for key in ("SSH_HOST", "SSH_USER", "SSH_KEY")):
        raise Stop("ESTABLISHED_SSH_SETTINGS_UNAVAILABLE")
    host, user = os.environ["SSH_HOST"], os.environ["SSH_USER"]
    port = os.environ.get("SSH_PORT") or "22"
    if (not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9.-]{0,253}", host)
            or not re.fullmatch(r"[A-Za-z0-9_-]+", user)
            or not re.fullmatch(r"[1-9][0-9]{0,4}", port) or int(port) > 65535):
        raise Stop("SSH_TARGET_INVALID")
    encoded = os.environ["SSH_KEY"].strip().replace("\r", "")
    try:
        private = (encoded.replace("\\n", "\n") if "PRIVATE KEY" in encoded
                   else base64.b64decode(encoded).decode())
        key = work / "key"
        key.write_text(private.rstrip() + "\n")
        key.chmod(0o600)
    except (OSError, ValueError):
        raise Stop("SSH_KEY_FORMAT_INVALID") from None
    scan = subprocess.run(["ssh-keyscan", "-p", port, "-T", "8", "-t", "ed25519,ecdsa,rsa", host],
                          capture_output=True, text=True, timeout=30)
    trusted = []
    for line in scan.stdout.splitlines():
        fields = line.split()
        if len(fields) >= 3 and not fields[0].startswith("#"):
            pin = "SHA256:" + base64.b64encode(hashlib.sha256(
                base64.b64decode(fields[2])).digest()).decode().rstrip("=")
            if pin == PIN:
                trusted.append(line)
    if not trusted:
        raise Stop("HOST_CONTINUITY_PIN_MISMATCH_STOP")
    known = work / "known_hosts"
    known.write_text("\n".join(trusted) + "\n")

    ssh = ["ssh", "-F", "/dev/null", "-p", port, "-i", str(key),
           "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes",
           "-o", "UserKnownHostsFile=" + str(known), "-o", "GlobalKnownHostsFile=/dev/null",
           "-o", "ConnectTimeout=12", f"{user}@{host}", f"""cd {ROOT} && .venv/bin/python -I -B -c 'import sys;exec(sys.stdin.buffer.read({len(payload)}))'"""]
    process = subprocess.run(ssh, input=payload+(TMP/'package.tar.gz').read_bytes(), capture_output=True, timeout=490)
    if process.returncode:
        raise Stop("ESTABLISHED_SERVER_COMMAND_FAILED")
    if len(process.stdout) > 16000000:
        raise Stop("SIZE_LIMIT")
    return json.loads(process.stdout)


PINS={"app":"0477e91b025fdd8243e2134e61b99514f02c595048f85598b25236f6bf22304b","skills":"303ac561ac52fd16621bdb0a466dd2d9b16bda588e6271ab43e3c29eeaf719d5","runtime":"e227ca6ef484694144133aedb03d9e63b2e4dcc0a5a1a6c979c4b737ee52285d"}

def check(path):
    h=hashlib.sha256()
    for x in sorted(path.rglob('*')):
        if x.is_symlink() or not (x.is_file() or x.is_dir()):
            raise Stop('UNSAFE_FILE')
        if x.is_file():
            h.update(x.relative_to(path).as_posix().encode()+b'\0'+hashlib.sha256(x.read_bytes()).digest())
    if h.hexdigest()!=PINS[path.name]:
        raise Stop('BAD_STOCK_'+path.name.upper()+'_'+h.hexdigest())


def pack():
    root=TMP/'pkg'
    with tarfile.open(root/'yandex.tgz','r:gz') as f:
        for member in f:
            if not (member.isfile() or member.isdir()) or Path(member.name).parts[0]!='app':
                raise Stop('UNSAFE_PACKAGE')
            f.extract(member,root,filter='data')
    with tarfile.open(TMP/'package.tar.gz','w:gz',compresslevel=3,dereference=True) as tar:
        for group in PINS:
            check(root/group)
            for x in sorted((root/group).rglob('*')):
                if x.is_file():
                    tar.add(x,arcname=x.relative_to(root).as_posix(),recursive=False)


def read():
    request, response = boxes()
    (TMP / "session.key").unlink()
    packet = json.loads(request.decrypt((TMP / "input.enc").read_bytes(), ttl=450))
    if not isinstance(packet, dict) or not all(isinstance(v, str) for v in packet.values()):
        raise Stop("INVALID_AUTHORIZATION_PACKET")
    source = (HERE / "reader.py").read_bytes()
    if hashlib.sha256(source).hexdigest() != os.environ["READER_SHA256"]:
        raise Stop("READER_CHANGED")
    payload = ("AUTH_INPUT = " + repr(packet) + "\n").encode() + source
    compile(payload, "<server>", "exec")
    with tempfile.TemporaryDirectory(dir=TMP) as folder:
        result = execute(Path(folder), payload)
    if result.get("selector") != packet.get("selector"):
        raise Stop("SCOPE_MISMATCH")
    sealed = response.encrypt(json.dumps(result, ensure_ascii=False, allow_nan=False).encode())
    (TMP / "response.enc").write_bytes(sealed)


if __name__ == "__main__":
    os.umask(0o077)
    try:
        {"pack":pack,"prepare": prepare, "wait": wait_for_ciphertext, "read": read}[sys.argv[1]]()
    except Stop as exc:
        print(str(exc))
        sys.exit(1)
    except Exception as exc:
        print("Failed at " + sys.argv[1] + " (" + type(exc).__name__ + ")")
        sys.exit(1)
