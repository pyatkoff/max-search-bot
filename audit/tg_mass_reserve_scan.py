import concurrent.futures
import datetime
import hashlib
import html.parser
import http.client
import json
import re
from pathlib import Path
from xml.etree import ElementTree


def get(host, path, limit, accept='text/html'):
    conn = http.client.HTTPSConnection(host, timeout=12)
    try:
        conn.request('GET', path, headers={'Accept': accept, 'Cache-Control': 'no-cache, max-age=0'})
        response = conn.getresponse()
        data = response.read(limit + 1)
        if response.status != 200 or len(data) > limit:
            raise ValueError(f'HTTP_{response.status}_OR_SIZE')
        return data
    finally:
        conn.close()


class TelegramArchive(html.parser.HTMLParser):
    void = {'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'}

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.stack = []
        self.rows = {}
        self.current = None

    def handle_starttag(self, tag, raw):
        attrs = dict(raw)
        styles = set((attrs.get('class') or '').split())
        match = re.fullmatch(r'anytour/(\d+)', attrs.get('data-post') or '')
        is_post = bool(match and 'tgme_widget_message' in styles)
        is_caption = 'tgme_widget_message_text' in styles
        if is_post:
            self.current = {'mid': int(match[1]), 'photos': 0, 'has_other_media': False, 'text': [], 'links': [], 'date': None}
            self.rows[self.current['mid']] = self.current
        if self.current is not None:
            if 'tgme_widget_message_photo_wrap' in styles:
                self.current['photos'] += 1
            if tag in {'video', 'audio'} or any(re.search('video_|roundvideo|grouped|document|voice|sticker', c) for c in styles if c.startswith('tgme_widget_message_')):
                self.current['has_other_media'] = True
            if tag == 'time' and attrs.get('datetime'):
                self.current['date'] = attrs['datetime']
            if tag == 'a' and attrs.get('href'):
                self.current['links'].append(attrs['href'])
            if tag == 'br' and any(v[2] for v in self.stack):
                self.current['text'].append('\n')
        if tag not in self.void:
            self.stack.append((tag, is_post, is_caption))

    def handle_endtag(self, tag):
        for i in range(len(self.stack) - 1, -1, -1):
            if self.stack[i][0] == tag:
                if any(v[1] for v in self.stack[i:]):
                    self.current = None
                del self.stack[i:]
                break

    def handle_data(self, data):
        if self.current is not None and any(v[2] for v in self.stack):
            self.current['text'].append(data)


def archive_window(before):
    try:
        raw = get('t.me', f'/s/anytour?before={before}', 2_500_000)
        reader = TelegramArchive()
        reader.feed(raw.decode('utf-8'))
        return before, reader.rows
    except (OSError, ValueError, http.client.HTTPException, UnicodeError) as err:
        return before, type(err).__name__


def archive_candidates():
    known = set(json.loads(Path('audit/tg-mass-reserved-mids.json').read_text()))
    windows = (17, 37, 48, 65, 82, 105, 125, 146, 166, 192, 230, 266, 300, 316, 346, 372, 385, 402,
               445, 474, 501, 516, 540, 560, 588, 612, 626, 646, 664, 693, 716, 768, 799)
    posts = {}
    errors = {}
    with concurrent.futures.ThreadPoolExecutor(max_workers=5) as pool:
        for before, found in pool.map(archive_window, windows):
            if isinstance(found, str):
                errors[before] = found
            else:
                posts.update(found)
    candidates = []
    for mid, row in sorted(posts.items()):
        if mid in known or row['photos'] != 1 or row['has_other_media'] or not row['date']:
            continue
        caption = ''.join(row['text']).strip()
        if not caption or re.search(r'розыгрыш|конкурс|подборк[аиу]|подбор отелей|[Кк]лиентский отзыв|[Нн]аши туристы|впечатлени[яе] менеджер|сертификат|итоги года|важное объявление|закреп|сбор средств', caption, re.I):
            continue
        hotel_lines = re.findall(r'(?m)^\s*[^\n]{4,110}\b[1-5]\s*[*★]', caption)
        if len(hotel_lines) > 1 or not (hotel_lines or re.search(r'\bотел[ьяею]\b.*?(?:стоимост|тур|резорт)|\bтуры? в\s+[A-ZА-Я]', caption, re.I|re.S)):
            continue
        price_urls = sorted({url for url in row['links'] if re.fullmatch(r'https://(?:anytour\.online|anytour\.com|anytoour\.ru)/poisk-turov(?:-tg)?/[a-z0-9]{10}/?', url, re.I)})
        candidates.append({'mid': str(mid), 'date': row['date'], 'caption_sha256': hashlib.sha256(caption.encode()).hexdigest(),
                           'caption': caption[:800], 'price_urls': price_urls,
                           'hotel_button': any(re.fullmatch(r'https://t.me/anyru_bot\?start=p_[A-Za-z0-9_-]+', u) for u in row['links'])})
    return {'scanned': len(posts), 'unindexed': sum(mid not in known for mid in posts), 'failures': errors, 'candidates': candidates}


def route_2457():
    host = 'app.anytoour.ru'
    feed = get(host, '/feed/hotel-posts-telegram.xml', 16_000_000, 'application/xml')
    offers = ElementTree.fromstring(feed).findall('.//offer')
    chosen = [node for node in offers if node.get('id') == 'tg_2457']
    raw = get(host, '/hotel-posts-telegram-main19.php?offer=tg_2457', 6000, 'application/json')
    route = json.loads(raw)
    return {'feed_offers': len(offers), 'feed_sha256': hashlib.sha256(feed).hexdigest(),
            'offer_instances': len(chosen), 'source_urls': [n.findtext('url') for n in chosen],
            'offer_id': route.get('offer_id'), 'post_url': route.get('post_url')}


if __name__ == '__main__':
    out = {'asof': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'provider_writes': 0}
    try:
        out['route'] = route_2457()
    except (OSError, ValueError, http.client.HTTPException, ElementTree.ParseError) as err:
        out['route'] = {'error': str(err)[:160]}
    out['archive'] = archive_candidates()
    result = json.dumps(out, ensure_ascii=False)
    Path('telegram-mass-reserve-proof.json').write_text(result + '\n')
    print(result)
