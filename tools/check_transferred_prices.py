"""Offline inspection of three retained feeds. Never creates an edit plan."""
from datetime import datetime
import hashlib
import json
from pathlib import Path
import re
import sys
import xml.etree.ElementTree as ET

from prepare_promoted_hotel_prices import MAX_XML_BYTES, MOSCOW, TARGET_FILE, parse_offer, read_targets


def registry():
    raw = TARGET_FILE.with_name("promoted_hotel_price_transfers_204.json").read_bytes()
    if hashlib.sha256(raw).hexdigest() != "caa91821c833908b139029c27a8d3ebbdf9e56c24f8e12c26b2e3dbaaae4756b":
        raise ValueError("transfer_registry_changed")
    return read_targets(raw)


def index(raw):
    if len(raw) > MAX_XML_BYTES or re.search(rb"<!\s*(?:DOCTYPE|ENTITY)\b", raw, re.I):
        raise ValueError("unsafe_xml")
    root = ET.fromstring(raw.decode("utf-8-sig"))
    if root.tag != "yml_catalog" or len(root.findall("shop/offers")) != 1:
        raise ValueError("invalid_catalog")
    offers = {}
    for item in root.findall("shop/offers/offer"):
        offers.setdefault(item.get("id"), []).append(item)
    return offers


def inspect(feeds, targets, now):
    if now.tzinfo is None:
        raise ValueError("timezone_required")
    result = {}
    for tv, channels in targets.items():
        try:
            if set(channels) != {"telegram"} or "hold" in channels["telegram"]:
                raise ValueError("outside_scope")
            values = []
            for key, name in (("tg", "telegram"), ("max", "max")):
                for source in (name, "all"):
                    items = feeds[source].get(f"{key}_{tv}", [])
                    if len(items) != 1:
                        raise ValueError("missing_or_duplicate_feed_offer")
                    item = items[0]
                    if key == "tg" and (len(item.findall("url")) != 1 or len(item.find("url"))
                                        or item.findtext("url") != channels["telegram"]["url"]):
                        raise ValueError("telegram_destination_changed")
                    values.append(parse_offer(item, now.astimezone(MOSCOW)))
            if any(value != values[0] for value in values):
                raise ValueError("platform_offer_mismatch")
            result[tv] = "feed_terms_match"
        except ValueError as exc:
            result[tv] = str(exc)
    return result


if __name__ == "__main__":
    folder = Path(sys.argv[1])
    feeds = {name: index((folder / (name + ".xml")).read_bytes()) for name in ("telegram", "max", "all")}
    print(json.dumps({"delivery_confirmed": False, "feeds": inspect(feeds, registry(), datetime.now(MOSCOW))}))
