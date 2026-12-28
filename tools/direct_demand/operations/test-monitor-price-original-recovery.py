from pathlib import Path
from tempfile import TemporaryDirectory
import hashlib, subprocess, sys
bundle = Path(sys.argv[1]).read_bytes()
if hashlib.sha256(bundle).hexdigest() != 'f7d511dc9a049c78e162dd02454a123a991265c37b80a12a45e9f9e16ab6e2ff':
    raise SystemExit('Recheck the journal helpers against the new bundle')
lines = bundle.decode().splitlines(True)
# Import the journal writer, child append, parent assertion and parent append only.
helpers = ''.join(lines[3288:3350]+lines[3413:3415]+lines[9967:9968]+lines[10011:10018])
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


# The separate CLI entrypoints must refuse malformed authority before touching
# the application or journal; these tests have no server or credentials.
import json
for args in (['--ready-write','bad','bad'],['--ready-write-native-scoped','bad','bad','bad'],['--ready-write-native-scoped','bad','bad'],['--verify-ready','unexpected']):
    run=subprocess.run(['php',str(Path(sys.argv[1]).resolve()),*args],capture_output=True,text=True,check=False)
    assert run.returncode==2 and run.stdout.startswith('MONITOR_POST_FEED_RESULT='),run.stdout
    result=json.loads(run.stdout.split('=',1)[1])
    assert result['error']=='hook_ready_argument_invalid' and not result['native_receipt_read']
    assert result['new_posts']==result['supplier_calls']==result['site_writes']==0
print("Independent READY CLI refuses invalid authority with no side effects")
