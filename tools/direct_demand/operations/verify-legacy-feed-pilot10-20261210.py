from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
from pathlib import Path
import base64
import json
import re
import subprocess
import sys
import time
import xml.etree.ElementTree as ET

ROOT = 'https://app.anytoour.ru/feed/hotel-posts-'
NAMES = ('telegram','max','all')
OUT = Path('pilot')


def digest(raw):
    return sha256(raw).hexdigest()


def read_feed(name):
    raw = subprocess.check_output(['curl','-fsS','--max-time','15','--max-filesize','4000000',ROOT+name+'.xml'],timeout=18)
    assert not re.search(br'<!DOCTYPE|<!ENTITY',raw,re.I), 'xml_doctype'
    decoded = ET.fromstring(raw)
    offers = {}
    for e in decoded.findall('./shop/offers/offer'):
        key = e.attrib['id']
        assert re.fullmatch(r'(?:tg|max)_[1-9][0-9]*',key) and key not in offers, 'duplicate_or_bad_offer'
        offers[key] = (e.findtext('url'),e.findtext('picture'))
    blocks = dict((k.decode(),block) for block,k in
                  re.findall(br'(<offer id="((?:tg|max)_[0-9]+)">.*?</offer>)',raw,re.S))
    assert blocks.keys() == offers.keys(), 'offer_bytes_not_auditable'
    return raw,offers,blocks


def live():
    with ThreadPoolExecutor(max_workers=3) as pool:
        return dict(zip(NAMES,pool.map(read_feed,NAMES)))


def validate(feeds, size):
    tg,mx,all_offers = [feeds[name][1] for name in NAMES]
    assert len(tg)==len(mx)==size and len(all_offers)==size*2
    assert {x[3:] for x in tg} == {x[4:] for x in mx}
    assert all(x.startswith('tg_') for x in tg) and all(x.startswith('max_') for x in mx)
    assert tg|mx == all_offers


def select_pool(raw):
    data=json.loads(raw)
    found=[]
    for row in data:
        identity=row['catalog_anytour_ids']
        if not (isinstance(identity,list) and len(identity)==1 and isinstance(identity[0],int) and identity[0]>0):
            continue
        def usable(site):
            return [p for p in row['posts'].get(site,[]) if p.get('photo') is True and p.get('bot_confirmed') is True
                    and isinstance(p.get('url'),str) and p['url'] and isinstance(p.get('mid'),str) and p['mid']]
        t,m=usable('small_tg'),usable('small_max')
        if t and m:
            found.append({'tvid':row['tvid'],'anytour_id':identity[0],
                          'telegram':{'url':t[0]['url'],'mid':t[0]['mid']},
                          'max':{'url':m[0]['url'],'mid':m[0]['mid']}})
    assert len(found)==534 and len({r['tvid'] for r in found})==534, 'reviewed_pool_changed'
    assert all(isinstance(r['tvid'],int) and r['tvid']>0 for r in found), 'invalid_tvid'
    return found


def select():
    assert json.loads((OUT/'window.json').read_bytes())['state']=='window_observed'
    pool=select_pool((OUT/'reserve-outside-feeds.json').read_bytes())
    before=live()
    validate(before,1055)
    rows=pool[:10]
    assert len(rows)==10
    for r in rows:
        ident=r['tvid']
        assert all(f'tg_{ident}' not in before[k][1] and f'max_{ident}' not in before[k][1] for k in NAMES), 'pilot_already_in_feed'
    for k in NAMES:
        (OUT/f'old-{k}.xml').write_bytes(before[k][0])
    payload={'operation':'commercial-channel-hotel-feeds-20261210-update1','rows':rows,
             'expected_xml_sha256':{k:digest(before[k][0]) for k in NAMES}}
    (OUT/'pilot-input.json').write_text(json.dumps(payload,ensure_ascii=False)+'\n')
    print('PILOT_SELECTED '+json.dumps({'ids':[row['tvid'] for row in rows],'preimages':payload['expected_xml_sha256']}))


def verify():
    receipt_raw=(OUT/'native.json').read_bytes()
    receipt=json.loads(receipt_raw)
    input_rows=json.loads((OUT/'pilot-input.json').read_bytes())['rows']
    assert receipt['ok'] is True and receipt['state']=='three_xml_written' and receipt['xml_files_written']==3
    assert receipt['posts_sent']==receipt['supplier_searches']==0
    assert len(receipt['rows'])==len(input_rows)==10
    assert [r['tvid'] for r in input_rows]==[r['tvid'] for r in receipt['rows']]
    for attempt in range(5):
        public=live()
        if all(digest(public[k][0])==receipt['files_sha256'][k] for k in NAMES):
            break
        if attempt==4:
            raise ValueError('public_readback_diverged_stop_no_replay')
        time.sleep(8)
    validate(public,1065)
    for k in NAMES:
        raw=(OUT/f'old-{k}.xml').read_bytes()
        prior=dict((m.group(2).decode(),m.group(1)) for m in
                   re.finditer(br'(<offer id="((?:tg|max)_[0-9]+)">.*?</offer>)',raw,re.S))
        assert len(prior)==(2110 if k=='all' else 1055)
        assert all(public[k][2].get(ident)==value for ident,value in prior.items()), 'old_offer_bytes_changed'
        expected={}
        for row,planned in zip(receipt['rows'],input_rows):
            side_keys=('telegram','max') if k=='all' else (k,)
            for side in side_keys:
                observed=row[side]
                assert observed['mid']==planned[side]['mid'] and observed['url']==planned[side]['url']
                assert observed['context_verified'] is True and observed['photo_verified'] is True
                ident=('tg_' if side=='telegram' else 'max_')+str(row['tvid'])
                expected[ident]=observed['url']
        assert set(public[k][1])-set(prior)==set(expected)
        assert all(public[k][1][ident][0]==url and public[k][1][ident][1] for ident,url in expected.items())
    print('PILOT_PUBLIC_VERIFIED '+json.dumps({'unique':1065,'all':2130,'native_receipt_sha256':digest(receipt_raw),
          'files_sha256':receipt['files_sha256'],'rows':receipt['rows']},ensure_ascii=False))
    result={'unique':1065,'all':2130,'native_sha256':digest(receipt_raw),'op':receipt['operation'],'files_sha256':receipt['files_sha256']}
    (OUT/'public-receipt.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')

    pool=select_pool((OUT/'reserve-outside-feeds.json').read_bytes())
    remaining=[row for row in pool[10:] if 'tg_'+str(row['tvid']) not in public['all'][1]
               and 'max_'+str(row['tvid']) not in public['all'][1]]
    assert len(remaining)==524
    body={'state':'prepared_only_needs_next_window_checks','intended_window':'after PRICE 02:30 MSK',
          'parent_operation':receipt['operation'],'pool_remaining':524,'count':50,'rows':remaining[:50]}
    staged=(json.dumps(body,ensure_ascii=False,indent=2)+'\n').encode()
    (OUT/'next-50-prepared.json').write_bytes(staged)
    print('NEXT_50_PREPARED '+json.dumps({'rows':50,'sha256':digest(staged),'writes':0}))


def report():
    verified=json.loads((OUT/'public-receipt.json').read_bytes())
    native=json.loads((OUT/'native.json').read_bytes())
    next_raw=(OUT/'next-50-prepared.json').read_bytes()
    items=[
      '### HOTEL / CONTENT · пилот рекламы по существующим постам',
      '',
      '**10 пар добавлены.** Telegram 1 065, MAX 1 065, ALL 2 130. Уникальных отелей 1 065, дублей offer_id 0. Прежние блоки офферов сохранили свои байты.',
      '',
      '| TVID | Отель | Telegram MID | MAX MID | XML |',
      '| ---: | --- | ---: | --- | --- |',
    ]
    for row in native['rows']:
        t,m=row['telegram'],row['max']
        items.append(f"| {row['tvid']} | {row['name'].replace('|','/')} | [{t['mid']}]({t['url']}) | [{m['mid']}]({m['url']}) | во всех трёх |")
    items.extend(['',f"SHA-256 нативной квитанции \`{verified['native_sha256']}\`.",
      'Контекст гостиничной кнопки подтверждён для обеих публикаций каждой пары. Добавленные ссылки ведут прямо в существующие посты малых каналов.',
      'Новых постов и платных поисков 0.',
      '',f"Следующие **50 из 524** подготовлены к перепроверке после PRICE 02:30 МСК. SHA-256 пакета \`{digest(next_raw)}\`. Записи по следующей партии не запускались."])
    (OUT/'issue-1566-report.md').write_text('\n'.join(items)+'\n')


if __name__=='__main__':
    {'select':select,'verify':verify,'report':report}[sys.argv[1]]()
