import concurrent.futures
import json
from pathlib import Path
from urllib.parse import urlencode

from tg_mass_reserve_scan import TelegramArchive, get


QUERIES = {
    '310': ['Pickalbatros Golf', 'Golf Beach Resort'],
    '381': ['Rehana Royal Beach', 'Rehana Royal'],
    '241': ['Pickalbatros Makadi', 'Albatros Makadi'],
    '268': ['JAZ Makadi Saraya', 'Makadi Saraya'],
}


def query(job):
    hotel, name = job
    try:
        raw = get('t.me', '/s/anytour?' + urlencode({'q': name}), 3_000_000)
        reader = TelegramArchive()
        reader.feed(raw.decode('utf-8'))
        rows = []
        for mid, row in reader.rows.items():
            if row['photos'] != 1 or row['has_other_media']:
                continue
            caption = ''.join(row['text']).strip()
            if name.casefold() not in caption.casefold():
                continue
            rows.append({'mid': str(mid), 'date': row['date'], 'caption': caption[:600]})
        return {'hotel': hotel, 'query': name, 'posts': rows}
    except (OSError, ValueError, UnicodeError) as err:
        return {'hotel': hotel, 'query': name, 'error': type(err).__name__}


if __name__ == '__main__':
    jobs = [(hotel, name) for hotel, names in QUERIES.items() for name in names]
    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        data = {'provider_writes': 0, 'searches': list(pool.map(query, jobs))}
    raw = json.dumps(data, ensure_ascii=False)
    Path('telegram-four-hotel-search.json').write_text(raw + '\n')
    print(raw)
