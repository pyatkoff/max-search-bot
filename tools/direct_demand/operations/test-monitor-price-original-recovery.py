from pathlib import Path
from tempfile import TemporaryDirectory
import hashlib, subprocess, sys
bundle = Path(sys.argv[1]).read_bytes()
if hashlib.sha256(bundle).hexdigest() != 'a6b081358a5f2b704a05e741406f30305e41ef01148f2251365575299383b39e':
    raise SystemExit('Recheck the journal helpers against the new bundle')
lines = bundle.decode().splitlines(True)
# Import the journal writer, child append, parent assertion and parent append only.
helpers = ''.join(lines[3200:3269]+lines[3332:3334]+lines[5139:5140]+lines[5183:5190])
with TemporaryDirectory() as tmp:
    path = Path(tmp)/'helpers.php'
    path.write_text('<?php\ndeclare(strict_types=1);\n'+helpers)
    for mode in ('ok','unknown','wrong','drift','revoked'):
        subprocess.run(['php','-d','auto_prepend_file='+str(path),'test-monitor-price-original-recovery.php',mode],check=True)
subprocess.run(['php','test-monitor-price-hotel-xml.php',str(Path(sys.argv[1]).resolve())],check=True)
