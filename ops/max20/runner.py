import os,base64,re,hashlib,subprocess,tempfile,json
from pathlib import Path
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
           "-o", "ConnectTimeout=12", f"{user}@{host}", f"cd {ROOT} && .venv/bin/python -I -B -"]
    process = subprocess.run(ssh, input=payload, capture_output=True, timeout=650)
    if process.returncode:
        raise Stop("ESTABLISHED_SERVER_COMMAND_FAILED")

    return json.loads(process.stdout)
with tempfile.TemporaryDirectory() as work:
    src=Path("ops/max20/setup.py").read_bytes()
    assert hashlib.sha256(src).hexdigest()==os.environ['SOURCE_SHA']
    result=execute(Path(work),src)
    if not isinstance(result,list) or len(result)>120 or any(not re.fullmatch('[a-zA-Z0-9._:,-]{1,125}',x) for x in result):raise Stop('bad diagnostics')
    for line in result:print('SETUP '+line)
