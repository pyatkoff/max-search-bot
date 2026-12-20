from pathlib import Path
from tempfile import TemporaryDirectory
import hashlib, subprocess, sys
bundle = Path(sys.argv[1]).read_bytes()
if hashlib.sha256(bundle).hexdigest() != '5daf0841080c722e2db21bbc44632da7404b0ca2754fffdb9574eeac5bb1fd3c':
    raise SystemExit('Recheck the journal helpers against the new bundle')
lines = bundle.decode().splitlines(True)
# Import the journal writer, child append, parent assertion and parent append only.
helpers = ''.join(lines[3191:3260]+lines[3323:3325]+lines[4957:4958]+lines[4998:5005])
with TemporaryDirectory() as tmp:
    path = Path(tmp)/'helpers.php'
    path.write_text('<?php\ndeclare(strict_types=1);\n'+helpers)
    for mode in ('ok','unknown','wrong','drift','revoked'):
        subprocess.run(['php','-d','auto_prepend_file='+str(path),'test-monitor-price-original-recovery.php',mode],check=True)
