from collections import defaultdict
from datetime import datetime, timezone
from hashlib import sha256
import json
from pathlib import Path
import re
from urllib.parse import urlencode

import requests

IDS = [56002,55750,165997,76393,1633,114913,165597,319,75593,110287,110288,131935,152750,133426,76638,116691,169957,2523,4498,77792,2632,2631,13835,77684]
SOURCE = "https://anytoour.ru"
CANONICAL = SOURCE + "/_preview/search3-local-candidate/data/hotel-details-read-v1.php"
FEED_ROOT = "https://app.anytoour.ru/feed/hotel-posts-"
TV = SOURCE + "/api-v2.php"
PHOTO_ROOT = re.compile(r"https://static\.tourvisor\.ru/hotel_pics/verybig/(\d+)/[A-Za-z0-9._-]+\.(?:jpe?g|png)", re.I)


def need(condition, reason):
    if not condition:
        raise ValueError(reason)


def get_bytes(url, params, limit):
    with requests.get(url, params=params, timeout=(8, 24), allow_redirects=False, stream=True) as resp:
        need(resp.status_code == 200, f"http_{resp.status_code}")
        data = bytearray()
        for part in resp.iter_content(65536):
            data += part
            need(len(data) <= limit, "oversize")
    return bytes(data)


def canonical_catalog():
    params = [("catalog", "anytour")] + [("legacyHotelIds[]", ident) for ident in IDS]
    raw = get_bytes(CANONICAL, params, 4000000)
    data = json.loads(raw)
    need(data.get("ok") is True and data.get("source") == "anytour-canonical-catalog" and data.get("catalog") == "anytour", "canonical_source")
    links = defaultdict(set)
    for row in data["links"]:
        legacy = int(row["legacyHotelId"])
        canon = int(row["anytourHotelId"])
        if legacy in IDS and canon > 0:
            links[legacy].add(canon)
    profiles = {int(row["id"]): row for row in data["items"]}
    return links, profiles, sha256(raw).hexdigest()


def read_feeds():
    import xml.etree.ElementTree as ET
    sets = []
    for feed in ("telegram", "max", "all"):
        raw = get_bytes(FEED_ROOT + feed + ".xml", {}, 20000000)
        items = [x.attrib["id"] for x in ET.fromstring(raw).findall("./shop/offers/offer")]
        need(len(items) == len(set(items)), "duplicate_offer_id")
        sets.append(set(items))
    tg, mx, combined = sets
    need(len(tg) == len(mx) == 1055 and tg | mx == combined and len(combined) == 2110, "public_feed_baseline_changed")
    need({x.removeprefix("tg_") for x in tg} == {x.removeprefix("max_") for x in mx}, "platform_roster_changed")
    return combined


def extract_hotel(data, ident):
    current = data
    for _ in range(4):
        if isinstance(current, list):
            need(len(current) == 1, "provider_ambiguous")
            current = current[0]
        if not isinstance(current, dict):
            break
        if str(current.get("id", current.get("hotelId", ""))) == str(ident):
            return current
        next_data = next((current[k] for k in ("data", "hotel", "result") if isinstance(current.get(k), (dict, list))), None)
        if next_data is None:
            break
        current = next_data
    raise ValueError("provider_identity")


def country_code(row):
    country = row.get("country")
    if isinstance(country, dict):
        country = country.get("id")
    return int(row.get("countryId") or row.get("country_id") or country or 0)


def image_urls(hotel, country):
    source = next((hotel[key] for key in ("images", "photos", "gallery", "pictures") if isinstance(hotel.get(key), (dict, list))), [])
    result = []
    def visit(value):
        if isinstance(value, dict):
            for item in value.values():
                visit(item)
        elif isinstance(value, list):
            for item in value:
                visit(item)
        elif isinstance(value, str):
            value = value.strip()
            if value.startswith("//static.tourvisor.ru/"):
                value = "https:" + value
            match = PHOTO_ROOT.fullmatch(value)
            if match and int(match.group(1)) == country and value not in result:
                result.append(value)
    visit(source)
    return result[:4]


def clean_name(value):
    return " ".join(re.findall(r"[a-z0-9]+", str(value).lower()))


def related_names(a, b):
    a, b = clean_name(a), clean_name(b)
    if a == b and a:
        return True
    sa, sb = set(a.split()), set(b.split())
    common = sa & sb
    return len(common) >= 2 and len(common) / max(len(sa), len(sb), 1) >= .7


def main():
    source = json.loads(Path("wave2-candidates.json").read_bytes())
    scope = {row["native_tourvisor_id"]: row for row in source["rows"]}
    observed = json.loads(Path("pub/registry.json").read_bytes())
    need([row["hotel_id"] for row in observed["rows"] if row["clear_in_registry"]] == IDS, "registry_scope_changed")
    combined = read_feeds()
    links, profiles, canonical_sha = canonical_catalog()
    admitted = []
    report = []
    for ident in IDS:
        if len(admitted) == 10:
            break
        row = scope[ident]
        proof = {"hotel_id": ident, "work_id": row["work_id"]}
        report.append(proof)
        try:
            need(not row["old_brand_alias_risk"] and not row["weak_brand_match"], "candidate_marked")
            need(f"tg_{ident}" not in combined and f"max_{ident}" not in combined, "already_in_xml")
            mapped = links[ident]
            need(len(mapped) == 1, "canonical_missing_or_ambiguous")
            canonical = profiles.get(next(iter(mapped)))
            need(isinstance(canonical, dict), "canonical_profile_missing")
            proof["canonical_id"] = canonical["id"]
            proof["canonical_name"] = canonical.get("name")
            params = {"action": "hotel_details", "hotelId": ident}
            raw = get_bytes(TV, params, 4000000)
            hotel = extract_hotel(json.loads(raw), ident)
            name = hotel.get("name") or hotel.get("hotelName")
            country = country_code(hotel)
            proof.update(provider_name=name, provider_country=country, provider_sha256=sha256(raw).hexdigest())
            need(country == row["country_id"], "provider_country_mismatch")
            need(name and related_names(name, row["name"]), "provider_name_needs_independent_review")
            need(canonical.get("name") and related_names(canonical["name"], name), "canonical_name_needs_independent_review")
            canon_country = canonical.get("countryId")
            need(canon_country is None or int(canon_country) == country, "canonical_country_mismatch")
            photos = image_urls(hotel, country)
            need(len(photos) >= 3, "provider_gallery_unusable")
            common = hotel.get("common")
            description = common.get("description") if isinstance(common, dict) else hotel.get("description")
            proof["description"] = re.sub(r"<[^>]*>", " ", description)[:1400] if isinstance(description, str) else ""
            proof["region"] = row["region_name"]
            proof["source"] = TV + "?" + urlencode(params)
            proof["photo_urls"] = photos
            proof["state"] = "candidate_for_visual_review"
            admitted.append({"hotel_id": ident, "hotel": name, "anytour_canonical_id": canonical["id"], "photo_urls": photos, "commercial_send_allowed": False})
        except (ValueError, KeyError, TypeError, requests.RequestException) as e:
            reason = str(e)
            proof["state"] = "hold"
            proof["reason"] = reason if re.fullmatch(r"[a-z0-9_]+", reason) else "unverified_source"
    out = Path("pub")
    evidence = {"observed_at": datetime.now(timezone.utc).isoformat(), "canonical_sha256": canonical_sha, "prepared_candidates": len(admitted), "rows": report}
    (out / "media-read.json").write_text(json.dumps(evidence, ensure_ascii=False, indent=2) + "\n")
    (out / "cover-input.json").write_text(json.dumps({"state": "EDITORIAL_AND_TOURVISOR_PHOTO_SOURCES_REVIEWABLE_NOT_SENT", "rows": admitted}, ensure_ascii=False, indent=2) + "\n")
    print(json.dumps(evidence, ensure_ascii=False))


if __name__ == "__main__":
    main()
