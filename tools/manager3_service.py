"""Render a candidate for an isolated system service. No installation or server access."""
import argparse
from hashlib import sha256
from pathlib import Path
import re
import json


def prepare(out, kit, digest, php, fpm, app, private):
    """Render only. The caller must supply a digest from verified build evidence."""
    if not re.fullmatch('[a-f0-9]{64}', digest):
        raise ValueError('kit pin required')
    with kit.open('rb') as stream:
        wire = stream.read((18 << 20) + 1)
    if len(wire) > 18 << 20 or sha256(wire).hexdigest() != digest:
        raise ValueError('kit mismatch')
    for name in (php, fpm, app, private):
        if not re.fullmatch('/[a-zA-Z0-9._/-]+', name) or any(t in ('.','..','') for t in name.split('/')[1:]):
            raise ValueError('canonical paths required')
    prefix = '/srv/anytour-manager3'
    root = prefix + '/releases/' + digest
    reader = root + '/reader'
    writer = root + '/writer'
    state = reader + '/state'
    data = '/var/lib/anytour-manager3'
    run = '/run/anytour-manager3'
    clients = ['/run/anytour-m3-' + op + '.sock' for op in ('view','login','logout')]
    for parent in (app, private):
        for other in (prefix, data, run, php, fpm, '/usr/bin/python3', *clients):
            if other == parent or other.startswith(parent + '/') or parent.startswith(other + '/'):
                raise ValueError('overlapping service paths')
    common = f"""User=anytour-m3
UMask=0077
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateDevices=yes
PrivateNetwork=yes
RestrictNamespaces=yes
ProtectProc=invisible
PrivateTmp=yes
ProtectKernelLogs=yes
ProtectKernelModules=yes
ProtectKernelTunables=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
LockPersonality=yes
CapabilityBoundingSet=
RestrictAddressFamilies=AF_UNIX
IPAddressDeny=any
LimitCORE=0
InaccessiblePaths={app} {private}
TimeoutStopSec=10s
StandardOutput=null
StandardError=null
"""
    services = {
        'pool.conf':f"""[global]
daemonize = no
error_log = /dev/null
[manager3]
listen = {run}/reader.sock
listen.mode = 0660
pm = static
pm.max_children = 2
chdir = {reader}
clear_env = yes
security.limit_extensions = .php
request_terminate_timeout = 10s
php_admin_value[open_basedir] = {reader}
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = off
php_admin_flag[allow_url_fopen] = off
php_admin_flag[session.auto_start] = off
php_admin_value[disable_functions] = exec,system,passthru,shell_exec,proc_open,popen,pcntl_exec
""",
        'anytour-m3-retention.service':f"""[Unit]
Description=Manager3 local retention
After=local-fs.target
Before=anytour-m3-reader.service

[Service]
Type=exec
{common}StandardInput=null
Restart=on-failure
RestartSec=2s
Group=anytour-m3
WorkingDirectory={writer}
BindPaths={data}/state:{state}
ReadWritePaths={state}
BindReadOnlyPaths={data}/pilot.json:{writer}/pilot.json
InaccessiblePaths={reader}/bundle
ExecStart={php} -d auto_prepend_file= -d auto_append_file= -d allow_url_fopen=0 -d display_errors=0 -d log_errors=0 -d open_basedir={writer}:{state} {writer}/Receiver.php retention

[Install]
WantedBy=multi-user.target
""",
        'anytour-m3-reader.service':f"""[Unit]
Description=Manager3 isolated PHP-FPM
BindsTo=anytour-m3-retention.service
After=anytour-m3-retention.service

[Service]
Type=exec
{common}StandardInput=null
Restart=on-failure
RestartSec=2s
Group=anytour-m3-ingress
RuntimeDirectory=anytour-manager3
RuntimeDirectoryMode=0750
WorkingDirectory={reader}
BindReadOnlyPaths={data}/state:{state}
InaccessiblePaths={writer} {data}
ExecStart={fpm} -n -d extension=fileinfo -F -y {root}/pool.conf

[Install]
WantedBy=multi-user.target
"""}
    for operation in ("view", "login", "logout"):
        group = "anytour-m3-feed" if operation == "view" else "anytour-m3-identity"
        name = "anytour-m3-" + operation
        depends = """BindsTo=anytour-m3-retention.service
After=anytour-m3-retention.service
"""
        services[name+".socket"] = f"""[Unit]
Description=Manager3 private {operation} socket
{depends}
[Socket]
ListenStream=/run/{name}.sock
Accept=yes
SocketUser=root
SocketGroup={group}
SocketMode=0660
MaxConnections=1
Backlog=1
RemoveOnStop=yes

[Install]
WantedBy=multi-user.target
"""
        services[name+"@.service"] = f"""[Unit]
Description=Manager3 private {operation} receiver
{depends}
[Service]
Type=exec
{common}Group=anytour-m3
StandardInput=socket
Restart=no
RuntimeMaxSec=10s
WorkingDirectory={writer}
BindPaths={data}/state:{state}
ReadWritePaths={state}
BindReadOnlyPaths={data}/pilot.json:{writer}/pilot.json {data}/authorities.pub:{writer}/authorities.pub
InaccessiblePaths={reader}/bundle
ExecStart=/usr/bin/python3 -I -S -B {root}/manager3_receive.py {php} {operation}
"""

    files = {name: content.encode() for name, content in services.items()}
    files['manager3_receive.py'] = Path(__file__).with_name('manager3_receive.py').read_bytes()
    if out.parent.resolve(strict=True) != out.absolute().parent:
        raise ValueError('canonical output parent required')
    out.mkdir(mode=0o700)
    for name, content in files.items():
        path = out / name
        with path.open('xb') as stream:
            stream.write(content)
        path.chmod(0o600)
    return {name: sha256(content).hexdigest() for name, content in files.items()}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--kit', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    for key in ('sha256','php','fpm','app','private'):
        parser.add_argument('--' + key, required=True)
    args = parser.parse_args()
    print(json.dumps(prepare(args.output, args.kit, args.sha256, args.php,
                             args.fpm, args.app, args.private), sort_keys=True))
