from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
from hashlib import sha256
import json
from pathlib import Path
import re
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, urlopen
import xml.etree.ElementTree as ET

ROOT = 'https://app.anytoour.ru/feed/hotel-posts-'
CANON = 'https://anytoour.ru/_preview/search3-local-candidate/data/hotel-details-read-v1.php'


def get(url, limit):
    with urlopen(Request(url, headers={'User-Agent':'AnyTour public inventory'}), timeout=20) as res:
        if res.status != 200 or res.geturl() != url:
            raise ValueError('unexpected_http_response')
        data = res.read(limit+1)
    if len(data) > limit:
        raise ValueError('response_too_large')
    return data


def feed(name):
    raw = get(ROOT+name+'.xml', 20000000)
    if re.search(br'<!DOCTYPE|<!ENTITY', raw, re.I):
        raise ValueError('unexpected_dtd')
    rows = {}
    for item in ET.fromstring(raw).findall('./shop/offers/offer'):
        key = item.attrib['id']
        if not re.fullmatch(r'(?:tg|max)_[1-9][0-9]*', key) or key in rows:
            raise ValueError('bad_or_duplicate_offer_id')
        rows[key] = (item.findtext('./url') or '').strip()
    if not rows:
        raise ValueError('empty_feed')
    return rows, sha256(raw).hexdigest()


def canonical_batch(ids):
    try:
        args = [('catalog','anytour')] + [('legacyHotelIds[]', ident) for ident in ids]
        raw = get(CANON+'?'+urlencode(args), 5000000)
        data = json.loads(raw)
        if data.get('ok') is not True or data.get('source') != 'anytour-canonical-catalog' or data.get('catalog') != 'anytour':
            raise ValueError('unexpected_canonical_source')
        found = defaultdict(set)
        profiles = {int(row['id']) for row in data['items']}
        for row in data['links']:
            tvid = int(row['legacyHotelId'])
            canonical = int(row['anytourHotelId'])
            if tvid in ids and canonical in profiles:
                found[tvid].add(canonical)
        return {ident: sorted(found[ident]) for ident in ids}, sha256(raw).hexdigest()
    except Exception:
        return {ident: None for ident in ids}, None


def media_state(rows):
    return {'any_photo': any(r['photo'] for r in rows),
            'any_video':any(r['video'] for r in rows),
            'bot_confirmed':any(r['bot_confirmed'] for r in rows),
            'same_post_photo_and_bot':any(r['photo'] and r['bot_confirmed'] and r['url'] for r in rows)}


def match_large(url):
    try:
        p = urlsplit(url)
        path = p.path.strip('/').lower()
        match = re.fullmatch(r'(?:s/)?anytour/([1-9][0-9]*)', path)
        if p.hostname in ('t.me','telegram.me','telegram.dog') and match:
            return match.group(1)
    except ValueError:
        pass
    return None


def mode_counts(ids, checks, by_side):
    out = {'unique_tvid':len(ids),'canonical_exact':0,'canonical_missing':0,'canonical_ambiguous':0,
           'canonical_unobserved':0,'photo_and_bot_with_exact_canonical':0,
           'tg_ready_photo_bot_canonical':0,'max_ready_photo_bot_canonical':0,'complete_pairs':0}
    out['availability'] = {'telegram':0,'max':0,'pairs':0,'telegram_only':0,'max_only':0}
    out['telegram_quality'] = Counter()
    out['max_quality'] = Counter()
    for ident in ids:
        t, m = by_side['small_tg'].get(ident, []), by_side['small_max'].get(ident, [])
        out['availability']['telegram'] += bool(t)
        out['availability']['max'] += bool(m)
        out['availability']['pairs'] += bool(t and m)
        out['availability']['telegram_only'] += bool(t and not m)
        out['availability']['max_only'] += bool(m and not t)
        can = checks.get(ident)
        canon_tag = 'canonical_unobserved' if can is None else 'canonical_missing' if not can else 'canonical_exact' if len(can) == 1 else 'canonical_ambiguous'
        out[canon_tag] += 1
        t_stats, m_stats = media_state(t), media_state(m)
        for label, stats, rows in [('telegram',t_stats,t),('max',m_stats,m)]:
            if rows:
                for k,v in stats.items():
                    out[label+'_quality'][k] += v
                tag = ('photo_bot' if stats['same_post_photo_and_bot'] else
                       'photo_and_bot_on_different_posts' if stats['any_photo'] and stats['bot_confirmed'] else
                       'photo_only' if stats['any_photo'] else 'bot_only' if stats['bot_confirmed'] else 'neither')
                out[label+'_quality'][tag] += 1
        if can is not None and len(can) == 1:
            tg_ready, max_ready = t_stats['same_post_photo_and_bot'], m_stats['same_post_photo_and_bot']
            out['tg_ready_photo_bot_canonical'] += tg_ready
            out['max_ready_photo_bot_canonical'] += max_ready
            out['photo_and_bot_with_exact_canonical'] += tg_ready or max_ready
            out['complete_pairs'] += tg_ready and max_ready
    return out


def main():
    inv = json.loads(Path('pub/registry.json').read_bytes())
    with ThreadPoolExecutor(max_workers=3) as pool:
        read_feeds = dict(zip(('telegram','max','all'),pool.map(feed,('telegram','max','all'))))
    tg, mx, union = (read_feeds[name][0] for name in ('telegram','max','all'))
    if tg | mx != union or not all(k.startswith('tg_') for k in tg) or not all(k.startswith('max_') for k in mx):
        raise ValueError('feed_union_mismatch')
    if any(union.get(k)!=v for k,v in (tg | mx).items()):
        raise ValueError('feed_url_parity_mismatch')
    tg_ids, max_ids = {int(k[3:]) for k in tg}, {int(k[4:]) for k in mx}
    in_feeds = tg_ids | max_ids
    by_side = defaultdict(lambda: defaultdict(list))
    skipped = defaultdict(Counter)
    for row in inv['rows']:
        if row['state'] != 'sent' or not row['tvid']:
            skipped[row['scope']][row['state'] + ('_unbound' if not row['tvid'] else '_bound')] += 1
            continue
        by_side[row['scope']][row['tvid']].append(row)
    old_tg, old_max = set(by_side['small_tg']), set(by_side['small_max'])
    old = old_tg | old_max
    absent = old-in_feeds
    to_check = sorted(old)
    groups = [to_check[i:i+24] for i in range(0,len(to_check),24)]
    with ThreadPoolExecutor(max_workers=4) as pool:
        checked = list(pool.map(canonical_batch,groups))
    canonical = {ident: status for segment,_ in checked for ident,status in segment.items()}

    ready = []
    for ident in sorted(absent):
        entry = {'tvid':ident,'catalog_anytour_ids':canonical.get(ident),'posts':{}}
        for site in ('small_tg','small_max'):
            entry['posts'][site] = [{key:row[key] for key in ('url','mid','photo','video','bot_confirmed','stored_button_link','binding')}
                                    for row in by_side[site].get(ident,[]) if not row['claimed']]
        ready.append(entry)
    if read_feeds['telegram'][1] != inv['route_telegram_source_sha256']:
        raise ValueError('telegram_projected_base_changed')
    mapped = {ident: inv['effective_large_tg'].get(f'tg_{ident}') for ident in tg_ids}
    large_literal = sum(match_large(tg[k]) is not None for k in tg)
    cohort_cutoff = '2026-12-09T21:10:59+00:00'
    v36_pre_cutoff = {ident for ident, rows in by_side['large_tg'].items()
                      if any(row['journal_accepted_at'] and row['journal_accepted_at'] <= cohort_cutoff for row in rows)}
    large_public = {ident: rows for ident,rows in by_side['large_tg'].items()}
    route = []
    collision_mids = {'1700','1723'}
    for ident, versions in sorted(large_public.items()):
        matched = [r for r in versions if r['bot_confirmed'] and (r['photo'] or r['video']) and not r['claimed']
                   and match_large(r['url']) == r['mid'] and r['mid'] not in collision_mids]
        same = mapped.get(ident)
        route_status = ('already_routes_to_verified_mid' if any(r['mid']==same for r in matched) else
                        'no_current_telegram_offer' if ident not in tg_ids else
                        'hold_existing_large_route_mismatch' if same is not None else
                        'native_ready_requires_current_direct_admission' if len(matched)==1 else
                        'hold_missing_or_ambiguous_native_evidence')
        route.append({'tvid':ident,'route_status':route_status,'transfer_journal_pre_cutoff':ident in v36_pre_cutoff,'native_candidates':[
            {'mid':r['mid'],'url':r['url'],'transfer_marked':r['native_transfer_marked']} for r in matched]})
    summary = {
        'app':inv['app'],'registry_observed_at':inv['observed_at'],'feed_observed_at':datetime.now(timezone.utc).isoformat(),
        'channels':inv['channels'],'archive':inv['archive'],'scanned_current_rows':inv['scanned_current_rows'],
        'registry_exclusions':dict(skipped),'binding_conflicts':inv['binding_conflicts'],'feed_counts':{'telegram':len(tg),'max':len(mx),'all':len(union),'unique_tvid':len(in_feeds),'tg_routes_to_large':sum(v is not None for v in mapped.values()),'tg_literal_large_urls':large_literal,'paired_tvid':len(tg_ids & max_ids)},
        'feed_sha256':{name: x[1] for name,x in read_feeds.items()},
        'old':mode_counts(old,canonical,by_side),'outside_all_feeds':mode_counts(absent,canonical,by_side),
        'unverified_small_max_with_archive_hint':sum(r['scope']=='small_max' and not r['tvid'] and bool(r['archive_candidates']) for r in inv['rows']),
        'canonical_batch_count':len(groups),'canonical_batches_failed':sum(digest is None for _,digest in checked),
        'route_current':{'registry_large_bound_tvid':len(large_public),'transfer_journal_before_0011_msk_tvid':len(v36_pre_cutoff),
            'transfer_journal_before_0011_msk_status':dict(Counter(r['route_status'] for r in route if r['transfer_journal_pre_cutoff'])),
            'status':dict(Counter(r['route_status'] for r in route)),
            'transfer_marked_outside_old_route':sum(r['route_status']=='native_ready_requires_current_direct_admission'
                and any(z['transfer_marked'] for z in r['native_candidates']) for r in route)},
        'supplier_calls':0,'provider_writes':0,'feed_writes':0}
    dest = Path('pub')
    (dest/'inventory-rollup.json').write_text(json.dumps(summary,ensure_ascii=False,indent=2)+'\n')
    (dest/'reserve-outside-feeds.json').write_text(json.dumps(ready,ensure_ascii=False,indent=2)+'\n')
    (dest/'routes-current-large.json').write_text(json.dumps(route,ensure_ascii=False,indent=2)+'\n')
    print('INVENTORY_ROLLUP '+json.dumps(summary,ensure_ascii=False,separators=(',',':')))


if __name__ == '__main__':
    main()
