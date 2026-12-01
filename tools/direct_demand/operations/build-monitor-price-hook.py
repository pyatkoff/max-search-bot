"""Bundle the existing editor/writer verbatim for the existing collector's CLI hook."""
import argparse, base64, gzip, hashlib, json, pathlib, re

args = argparse.ArgumentParser()
args.add_argument('destination', type=pathlib.Path)
args.add_argument('--app-compatibility-trust', type=pathlib.Path)
args = args.parse_args()

root = pathlib.Path(__file__).parent
prefix = '<?php\ndeclare(strict_types=1);\n'
def source(name):
    value = (root / name).read_text()
    assert value.startswith(prefix), name
    return value[len(prefix):]
contract = source('monitor-price-contract.php')
hook_contract = source('monitor-price-hook-contract.php').replace("require_once __DIR__.'/monitor-price-contract.php';", '')
editor = source('update-commercial-price-20261104-remaining1.php').replace("require_once __DIR__.'/monitor-price-contract.php';", '')
writer = source('publish-commercial-channel-hotel-feeds-20261103-1.php').replace("require_once __DIR__.'/monitor-price-contract.php';", '')
driver = source('monitor-price-after-collection.php').replace("require_once __DIR__.'/monitor-price-hook-contract.php';", '')
pins_source = editor.split('$accepted=[', 1)[1].split('foreach($accepted as', 1)[0]
pins = dict(re.findall(r'''["']([^"']+\.php|migrations/[^"']+\.sql)["']\s*=>\s*["']([a-f0-9]{40})["']''', pins_source))
assert len(pins) == 23
assert pins['services/ConversationRecordClock.php'] == '8f1d5b9a4888174a0867408594a164fc776ddbe4'
packed_roster = (root / 'monitor-price-expanded-roster-20261111.json.gz').read_bytes()
roster = gzip.decompress(packed_roster)
rows = json.loads(roster)['rows']
assert 1 <= len(rows) <= 1000
assert len({r['tourvisor_hotel_id'] for r in rows}) == len(rows)
assert len({r['posts'][c] for r in rows for c in ['max','telegram']}) == 2 * len(rows)
assert all(isinstance(r['tourvisor_hotel_id'], int) and r['tourvisor_hotel_id'] > 0 for r in rows)
values = {'HOOK_ACCEPTED_BASE': '8164359eba9a633f3f25d743e534386ecffe622f',
          'HOOK_ROSTER_COUNT': len(rows),
          'HOOK_ROSTER_GZIP_B64': base64.b64encode(packed_roster).decode(),
          'HOOK_RUNTIME_PINS_B64': base64.b64encode(json.dumps(pins).encode()).decode(),
          'HOOK_CONTRACT_B64': base64.b64encode(contract.encode()).decode(),
          'HOOK_EDITOR_B64': base64.b64encode(editor.encode()).decode(),
          'HOOK_WRITER_B64': base64.b64encode(writer.encode()).decode()}
compat_source = ''
if args.app_compatibility_trust is not None:
    trust = json.loads(args.app_compatibility_trust.read_text())
    digests = {'VERIFIER_SHA256': 64, 'KEY_SHA256': 64, 'FIXTURE_SHA256': 64, 'PUBLISHER_SHA': 40}
    if (not isinstance(trust, dict) or set(trust) != set(digests)
            or not all(isinstance(trust[name], str) and re.fullmatch(r'[a-f0-9]+', trust[name])
                       and len(trust[name]) == size for name, size in digests.items())):
        raise ValueError('Invalid PRICE APP compatibility trust')
    # Only the opt-in editor needs its parent package's immutable path. Preserve
    # the legacy bundle bytes when compatibility mode is omitted.
    child_header = "        $compat=base64_decode(HOOK_EDITOR_COMPAT_B64,true)"
    if driver.count(child_header) != 1:
        raise ValueError("PRICE editor compatibility header changed")
    driver = driver.replace(child_header,
        '        $header.=\'const PRICE_COMPAT_PARENT_PACKAGE_FILE=\'.var_export(__FILE__,true).";\\n";\n' + child_header)
    compat_source = source('monitor-price-app-compatibility.php')
    values.update({'PRICE_COMPAT_' + name: value for name, value in trust.items()})
    values['PRICE_COMPAT_DIRECTORY'] = '/var/www/anytoour/data/price-publisher-compatibility-v1'
    values['HOOK_EDITOR_COMPAT_B64'] = base64.b64encode(compat_source.encode()).decode()
# Reject HTTP before even defining embedded source constants.
result = prefix + "if(PHP_SAPI!=='cli'){http_response_code(404);exit;}\n"
result += ''.join('const '+key+'='+json.dumps(value)+';\n' for key, value in values.items())
redirect_contract = source('monitor-price-telegram-ads19.php')
result += contract + '\n' + hook_contract + '\n' + redirect_contract + '\n' + compat_source + driver
args.destination.write_text(result)
print(json.dumps({'bytes': len(result.encode()), 'sha256': hashlib.sha256(result.encode()).hexdigest(), 'pairs': len(rows), 'supplier_calls': 0}))
