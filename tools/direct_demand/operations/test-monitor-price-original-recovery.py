from pathlib import Path
from tempfile import TemporaryDirectory
import hashlib, subprocess, sys
bundle = Path(sys.argv[1]).read_bytes()
if hashlib.sha256(bundle).hexdigest() != 'b29a28d51b511bf3d869420561aac81a289409ce365270a37fb2f91274863708':
    raise SystemExit('Recheck the journal helpers against the new bundle')
lines = bundle.decode().splitlines(True)
# Import the journal writer, child append, parent assertion and parent append only.
helpers = ''.join(lines[3270:3332]+lines[3395:3397]+lines[9278:9279]+lines[9322:9329])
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
