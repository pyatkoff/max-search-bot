from pathlib import Path
from tempfile import TemporaryDirectory
import hashlib, subprocess, sys
bundle = Path(sys.argv[1]).read_bytes()
if hashlib.sha256(bundle).hexdigest() != '3910cdfdb7abf9d8f743a5790ae3c51be05c398894723183aba2d8f44dc7e46b':
    raise SystemExit('Recheck the journal helpers against the new bundle')
lines = bundle.decode().splitlines(True)
# Import the journal writer, child append, parent assertion and parent append only.
helpers = ''.join(lines[3270:3332]+lines[3395:3397]+lines[9123:9124]+lines[9167:9174])
if hashlib.sha256(helpers.encode()).hexdigest() != 'f3d0f6d6d4cdd96518d3af14dac897decac99c42f34d079a96accd7cbf412b22':
    raise SystemExit('Reviewed journal helper bytes changed')
with TemporaryDirectory() as tmp:
    path = Path(tmp)/'helpers.php'
    path.write_text('<?php\ndeclare(strict_types=1);\n'+helpers)
    for mode in ('ok','unknown','wrong','drift','revoked'):
        subprocess.run(['php','-d','auto_prepend_file='+str(path),'test-monitor-price-original-recovery.php',mode],check=True)
subprocess.run(['php','test-monitor-price-hotel-xml.php',str(Path(sys.argv[1]).resolve())],check=True)
subprocess.run(['php','test-monitor-price-live-xml.php'],check=True)
subprocess.run(['php','test-monitor-price-live-xml.php','--telegram'],check=True)
