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


def validate(feeds, telegram, max_count):
    tg,mx,all_offers = [feeds[name][1] for name in NAMES]
    assert len(tg)==telegram and len(mx)==max_count and len(all_offers)==telegram+max_count
    assert {x[4:] for x in mx} <= {x[3:] for x in tg}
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



BATCHES = {
    '10': ('commercial-channel-hotel-feeds-20261210-update1', 1282, 1055),
    '50': ('commercial-channel-hotel-feeds-20261210-update2', 1292, 1065),
}


def eligible(pool, combined):
    return [row for row in pool if 'tg_'+str(row['tvid']) not in combined
            and 'max_'+str(row['tvid']) not in combined]


def select(stage):
    assert json.loads((OUT/'window.json').read_bytes())['state']=='window_observed'
    pool=select_pool((OUT/'reserve-outside-feeds.json').read_bytes())
    operation,tg,mx=BATCHES[stage]
    before=live()
    validate(before,tg,mx)
    if stage=='50':
        pilot=json.loads((OUT/'public-receipt-10.json').read_bytes())
        assert pilot['unique']==tg and pilot['max']==mx
        assert all(digest(before[k][0])==pilot['files_sha256'][k] for k in NAMES), 'pilot_public_snapshot_changed'
    rows=eligible(pool,before['all'][1])[:int(stage)]
    assert len(rows)==int(stage)
    if stage=='50':
        prepared=json.loads((OUT/'next-50-after-10.json').read_bytes())
        assert prepared['count']==50 and prepared['rows']==rows, 'prepared_batch_changed'
    for k in NAMES:
        (OUT/f'old-{stage}-{k}.xml').write_bytes(before[k][0])
    payload={'operation':operation,'rows':rows,
             'expected_xml_sha256':{k:digest(before[k][0]) for k in NAMES}}
    (OUT/f'input-{stage}.json').write_text(json.dumps(payload,ensure_ascii=False)+'\n')
    print('SELECTED '+json.dumps({'count':int(stage),'ids':[row['tvid'] for row in rows],
          'preimages':payload['expected_xml_sha256']}))


def verify(stage):
    operation,tg,mx=BATCHES[stage]
    count=int(stage)
    receipt_raw=(OUT/f'native-{stage}.json').read_bytes()
    receipt=json.loads(receipt_raw)
    input_rows=json.loads((OUT/f'input-{stage}.json').read_bytes())['rows']
    assert receipt['ok'] is True and receipt['state']=='three_xml_written' and receipt['xml_files_written']==3
    assert receipt['operation']==operation and receipt['posts_sent']==receipt['supplier_searches']==0
    assert len(receipt['rows'])==len(input_rows)==count
    assert [r['tvid'] for r in input_rows]==[r['tvid'] for r in receipt['rows']]
    for attempt in range(5):
        public=live()
        if all(digest(public[k][0])==receipt['files_sha256'][k] for k in NAMES):
            break
        if attempt==4:
            raise ValueError('public_readback_diverged_stop_no_replay')
        time.sleep(8)
    validate(public,tg+count,mx+count)
    for k in NAMES:
        raw=(OUT/f'old-{stage}-{k}.xml').read_bytes()
        prior={m.group(2).decode():m.group(1) for m in
               re.finditer(br'(<offer id="((?:tg|max)_[0-9]+)">.*?</offer>)',raw,re.S)}
        assert len(prior)=={'all':tg+mx,'telegram':tg,'max':mx}[k]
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
    result={'unique':tg+count,'telegram':tg+count,'max':mx+count,'all':tg+mx+2*count,
            'native_sha256':digest(receipt_raw),'op':operation,'files_sha256':receipt['files_sha256']}
    (OUT/f'public-receipt-{stage}.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
    print('PUBLIC_VERIFIED '+json.dumps(result,ensure_ascii=False))

    pool=select_pool((OUT/'reserve-outside-feeds.json').read_bytes())
    remaining=eligible(pool,public['all'][1])
    rows=remaining[:50]
    assert len(rows)==50
    body={'state':'prepared_only_needs_next_window_checks','parent_operation':operation,
          'pool_remaining':len(remaining),'count':50,'rows':rows}
    staged=(json.dumps(body,ensure_ascii=False,indent=2)+'\n').encode()
    (OUT/f'next-50-after-{stage}.json').write_bytes(staged)
    print('NEXT_50_PREPARED '+json.dumps({'rows':50,'sha256':digest(staged),'writes':0}))


def report(stage):
    verified=json.loads((OUT/f'public-receipt-{stage}.json').read_bytes())
    native=json.loads((OUT/f'native-{stage}.json').read_bytes())
    next_raw=(OUT/f'next-50-after-{stage}.json').read_bytes()
    next_info=json.loads(next_raw)
    items=[
      f'### HOTEL / CONTENT · {stage} пар по существующим постам',
      '',
      f"**{stage} пар добавлены.** Telegram {verified['telegram']}, MAX {verified['max']}, ALL {verified['all']}. Уникальных отелей {verified['unique']}, дублей offer_id 0. Прежние блоки офферов сверены побайтно.",
      '',
      '| TVID | Отель | Telegram MID | MAX MID | XML |',
      '| ---: | --- | ---: | --- | --- |',
    ]
    for row in native['rows']:
        t,m=row['telegram'],row['max']
        items.append(f"| {row['tvid']} | {row['name'].replace('|','/')} | [{t['mid']}]({t['url']}) | [{m['mid']}]({m['url']}) | во всех трёх |")
    items.extend(['',f"SHA-256 нативной квитанции {verified['native_sha256']}.",
      'Контекст гостиничной кнопки подтверждён для обеих публикаций каждой пары. Добавленные ссылки ведут прямо в существующие посты малых каналов.',
      'Новых постов и платных поисков 0.',
      '',f"Следующие **50 из {next_info['pool_remaining']}** подготовлены к перепроверке в свободном окне. SHA-256 пакета {digest(next_raw)}."])
    (OUT/f'issue-1566-report-{stage}.md').write_text('\n'.join(items)+'\n')


def status():
    feeds=live()
    tg,mx,all_offers=[feeds[name][1] for name in NAMES]
    assert tg|mx == all_offers and len(tg)+len(mx)==len(all_offers), 'combined_feed_parity_changed'
    tg_ids={x[3:] for x in tg if x.startswith('tg_')}
    max_ids={x[4:] for x in mx if x.startswith('max_')}
    assert len(tg_ids)==len(tg) and len(max_ids)==len(mx)
    print('PUBLIC_BASELINE '+json.dumps({'telegram':len(tg),'max':len(mx),'all':len(all_offers),
          'paired':len(tg_ids&max_ids),'telegram_only':len(tg_ids-max_ids),
          'max_only':len(max_ids-tg_ids),'unique':len(tg_ids|max_ids),'duplicate_offer_ids':0}))


if __name__=='__main__':
    if sys.argv[1]=='status':
        status()
    else:
        {'select':select,'verify':verify,'report':report}[sys.argv[1]](sys.argv[2])
