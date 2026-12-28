"""Bundle the existing editor/writer verbatim for the existing collector's CLI hook."""
import base64, gzip, hashlib, io, json, pathlib, re, sys

root = pathlib.Path(__file__).parent
prefix = '<?php\ndeclare(strict_types=1);\n'
def source(name):
    value = (root / name).read_text()
    assert value.startswith(prefix), name
    return value[len(prefix):]
contract = source('monitor-price-contract.php')
hook_contract = '\n'.join([source('monitor-price-journal-delta-codec.php'),
    source('monitor-price-journal-delta-tail.php').replace("require_once __DIR__.'/monitor-price-journal-delta-codec.php';", ''),
    source('monitor-price-hook-contract.php').replace("require_once __DIR__.'/monitor-price-contract.php';", '').replace("require_once __DIR__.'/monitor-price-journal-delta-codec.php';", '')])
editor = source('update-commercial-price-20261104-remaining1.php').replace("require_once __DIR__.'/monitor-price-contract.php';", '')
writer = source('publish-commercial-channel-hotel-feeds-20261103-1.php').replace("require_once __DIR__.'/monitor-price-contract.php';", '')
driver = source('monitor-price-after-collection.php').replace("require_once __DIR__.'/monitor-price-hook-contract.php';", '')
driver = driver.replace("require_once __DIR__.'/monitor-price-delivery.php';", source('monitor-price-delivery.php'))
# Keep the deletion plan and its recovery path inside the existing, pinned writer.
for unit in ('expiry', 'expiry-plan', 'expiry-transaction'):
    file = 'monitor-price-' + unit + '.php'
    include = "require_once __DIR__.'/" + file + "';"
    assert driver.count(include) == 1, file
    driver = driver.replace(include, source(file).replace("require_once __DIR__.'/monitor-price-hook-contract.php';", ''))
driver = driver.replace("require_once __DIR__.'/monitor-price-minima.php';", source('monitor-price-minima.php'))
driver = driver.replace("require_once __DIR__.'/monitor-price-vitrine-adapter-v2.php';", source('monitor-price-vitrine-adapter-v2.php'))
journal_preparation = source('monitor-price-journal-preparation.php')
native_policy = source('monitor-price-native-policy.php')
driver = driver.replace("require_once __DIR__.'/monitor-price-native-policy.php';", '')
driver = driver.replace("require_once __DIR__.'/monitor-price-ready-pass.php';", source('monitor-price-ready-pass.php'))
driver = driver.replace("require_once __DIR__.'/monitor-price-journal-preparation.php';", '')
recovery_sources = []
for file in ('monitor-price-tv1582-manifest.php', 'monitor-price-tv1582-recovery.php'):
    recovery_sources.append(source(file))
    driver = driver.replace(f"require_once __DIR__.'/{file}';", '')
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
feed55_path = root / 'monitor-price-feed55-approved-20261208.json'
feed55_scope = feed55_path.read_bytes()
feed55_sha = hashlib.sha256(feed55_scope).hexdigest()
assert feed55_sha == '178cbce4cabe82cc84a6d6b9ccf2f40882987193283d4667bae584ab1ef6b8e3'
addon = json.loads(feed55_scope)
extra_rows = addon['rows']
assert addon['schema_version'] == 1 and addon['source_run'] == 48061210170
assert len(extra_rows) == 43 and len({r['tourvisor_hotel_id'] for r in rows + extra_rows}) == len(rows) + 43
assert len({r['posts'][c] for r in rows + extra_rows for c in ('max','telegram')}) == 2 * (len(rows) + 43)
# Historical HOTEL evidence confirms an existing XML destination only. Never
# add these addresses to the transferred post editor or to the receipt roster.
hotel_xml = (root / 'monitor-price-hotel-xml-evidence.json').read_bytes()
if (hashlib.sha256(hotel_xml).hexdigest() != '93502a6b6e95d318737e5b06e5defc1bcfab173ae2fef34c621a8d3fcf77f305'
        or feed55_sha != '178cbce4cabe82cc84a6d6b9ccf2f40882987193283d4667bae584ab1ef6b8e3'):
    raise ValueError('HOTEL XML evidence or FEED55 changed')
xml_scope = {}
transfers = json.loads((root / 'monitor-price-transferred-204-bindings.json').read_bytes())['rows']
for route in json.loads(hotel_xml)['rows']:
    tv = route['tvid']
    original, = (r for r in extra_rows if r['tourvisor_hotel_id'] == tv)
    if (tv in xml_scope or route['price_write_authorized'] is not False
            or route['blocked'] != (tv == 1589) or route['app_route'] != (tv != 1589)
            or route['url'] != 'https://t.me/anytour/' + str(route['mid'])
            or original['posts']['telegram'] != route['source_url']
            or original['feed_binding']['destinations']['telegram'] != route['source_url']
            or any(t['tvid'] == tv or t['target_url'] == route['url']
                   or t['publication_id'] == route['publication_id'] for t in transfers)):
        raise ValueError('invalid or overlapping HOTEL XML route')
    fields = ('source_url','source_publication_id','source_version','url','publication_id','version','mid','blocked')
    xml_scope[tv] = {k: route[k] for k in fields}
    encoded_row = json.dumps(original, ensure_ascii=False, separators=(',', ':')).encode()
    xml_scope[tv]['row_sha256'] = hashlib.sha256(encoded_row).hexdigest()
if set(xml_scope) != {236, 1589, 2522, 2794, 26844, 64918, 73082}:
    raise ValueError('unexpected HOTEL XML scope')
compressed_feed55 = io.BytesIO()
with gzip.GzipFile(fileobj=compressed_feed55, mode='wb', mtime=0) as archive:
    archive.write(feed55_scope)
values = {'HOOK_ACCEPTED_BASE': '8164359eba9a633f3f25d743e534386ecffe622f',
          'HOOK_HOTEL_XML_B64': base64.b64encode(json.dumps(xml_scope).encode()).decode(),
          'HOOK_ROSTER_COUNT': len(rows),
          'HOOK_ROSTER_GZIP_B64': base64.b64encode(packed_roster).decode(),
          'HOOK_FEED55_SCOPE_SHA256': feed55_sha,
          'HOOK_FEED55_SCOPE_B64': base64.b64encode(compressed_feed55.getvalue()).decode(),
          'HOOK_RUNTIME_PINS_B64': base64.b64encode(json.dumps(pins).encode()).decode(),
          'HOOK_CONTRACT_B64': base64.b64encode(contract.encode()).decode(),
          'HOOK_EDITOR_B64': base64.b64encode(editor.encode()).decode(),
          'HOOK_WRITER_B64': base64.b64encode(writer.encode()).decode()}
# Reject HTTP before even defining embedded source constants.
result = prefix + "if(PHP_SAPI!=='cli'){http_response_code(404);exit;}\n"
result += ''.join('const '+key+'='+json.dumps(value)+';\n' for key, value in values.items())
redirect_contract = source('monitor-price-telegram-ads19.php')
# Share the editor transport and receipt code with the already locked parent.
# Keep the CLI entry point, recovery constants and MAX transport out of the parent.
def editor_section(start, end):
    return editor[editor.index(start):editor.index(end, editor.index(start))]
telegram_editor = '\n'.join([
    editor_section('function need(', 'function readMax('),
    editor_section('function photoSignature(', 'const TV1582_MAX_RECORD'),
    editor_section('function priceObservationMetadata(', 'function captionSource('),
])
for symbol in ('need', 'durable', 'tg', 'photoSignature', 'snapshotMatches', 'safeResult', 'priceObservationMetadata'):
    telegram_editor = re.sub(r'\b' + symbol + r'(?=\()', 'price_editor_' + symbol, telegram_editor)
# All manifests travel in the same pinned CLI. No server path may replace the reviewed lists.
def tg_packed(name, digest):
    raw = (root / name).read_bytes()
    if hashlib.sha256(raw).hexdigest() != digest:
        raise ValueError('unexpected Telegram registry: ' + name)
    packed = io.BytesIO()
    with gzip.GzipFile(fileobj=packed, mode='wb', mtime=0) as archive:
        archive.write(raw)
    return json.dumps(base64.b64encode(packed.getvalue()).decode())

tg_sources = []
for unit in ('roster','fastfill','anytour','copy','price-history','price-preview',
             'delivery-routes','delivery-journal','delivery-store','delivery'):
    part = source('telegram-' + unit + '.php')
    part = re.sub(r"^require_once __DIR__\.'/telegram-[a-z-]+\.php';\n", '', part, flags=re.MULTILINE)
    part = part.replace("require_once __DIR__.'/monitor-price-contract.php';\n", '')
    part = part.replace("require_once __DIR__.'/monitor-price-journal-delta-tail.php';\n", '')
    tg_sources.append(part)
tg_code = '\n'.join(tg_sources)
for file, digest in [('telegram-538.json','d0b2e770fa646e8f4e96e042e3bd360c50c4ee7fd7a098b138527ffd9351f1fd'),
                     ('telegram-218.json','7e71df459a0f768e40d765afa2307a51883b6120b84b8600b452c6267f8ccc1d'),
                     ('telegram-1589-routes.json','0a65b3f998c90c2edfab188575af65ecf02f667979211cec356382d0b22c8eb5')]:
    needle = "file_get_contents(__DIR__.'/" + file + "')"
    if tg_code.count(needle) != 1:
        raise ValueError('unexpected manifest reader')
    tg_code = tg_code.replace(needle, 'gzdecode(base64_decode('+tg_packed(file,digest)+',true),400000)')
if '__DIR__' in tg_code or 'require_once ' in tg_code:
    raise ValueError('unbundled dependency')
driver = driver.replace("require_once __DIR__.'/telegram-delivery.php';", tg_code)
result += '\n'.join([contract, hook_contract, redirect_contract, *recovery_sources, journal_preparation, native_policy, telegram_editor, source('monitor-price-original-plan.php'), source('monitor-price-original-recovery.php'), source('monitor-price-original-native.php'), driver])
dest = pathlib.Path(sys.argv[1]); dest.write_text(result)
print(json.dumps({'bytes': len(result.encode()), 'sha256': hashlib.sha256(result.encode()).hexdigest(), 'pairs': len(rows), 'supplier_calls': 0}))
