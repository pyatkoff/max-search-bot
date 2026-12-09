"""Reconcile and verify the admitted Telegram expansion against production receipts."""
import hashlib
import json
import re
import sys
import xml.etree.ElementTree as ET
from pathlib import Path
from urllib.request import Request, urlopen


OPS = Path(__file__).parent
OUTPUT = Path("expansion")
MANIFEST = OPS / "telegram-expansion-219.json"
MANIFEST_SHA = "9851907c9c587ea78b1fbf038fd4101a9da28ad28ace408ddbedf83292268494"
FEEDS = ("telegram", "max", "all")


def sha(data):
    return hashlib.sha256(data).hexdigest()


def read_public():
    raw, offers = {}, {}
    for kind in FEEDS:
        request = Request(f"https://app.anytoour.ru/feed/hotel-posts-{kind}.xml", headers={"Cache-Control": "no-cache"})
        with urlopen(request, timeout=15) as result:
            data = result.read(4_000_001)
        assert len(data) <= 4_000_000 and b"<!DOCTYPE" not in data.upper() and b"<!ENTITY" not in data.upper()
        entries = ET.fromstring(data).findall("./shop/offers/offer")
        index = {x.attrib["id"]: x.findtext("url") for x in entries}
        assert len(entries) == len(index)
        assert all(re.fullmatch(r"(?:tg|max)_[1-9][0-9]*", k) and link for k, link in index.items())
        raw[kind], offers[kind] = data, index
    assert all(x.startswith("tg_") for x in offers["telegram"])
    assert all(x.startswith("max_") for x in offers["max"])
    assert offers["telegram"] | offers["max"] == offers["all"]
    return {k: sha(v) for k, v in raw.items()}, offers


def load_manifest():
    data = MANIFEST.read_bytes()
    assert sha(data) == MANIFEST_SHA
    plan = json.loads(data)
    ids = [r["tvid"] for r in plan["rows"]]
    assert len(ids) == len(set(ids)) == 219
    assert [i for batch in plan["batches"] for i in batch] == ids
    assert plan["batches"][0] == [56002, 55750, 319, 152750, 76638, 77792, 2631]
    return plan


def reconcile():
    plan = load_manifest()
    old = json.loads((OUTPUT / "baseline-counts.json").read_text())
    native_bytes = (OUTPUT / "pilot-native-50.json").read_bytes()
    native = json.loads(native_bytes)
    public = json.loads((OUTPUT / "pilot-public-50.json").read_text())
    assert old == {"telegram": 1282, "max": 1055, "all": 2337}
    assert native["ok"] and native["state"] == "three_xml_written" and native["xml_files_written"] == 3
    assert native["operation"] == "commercial-channel-hotel-feeds-20261210-update2"
    assert native["old_unique"] == 1292 and native["unique"] == 1342 and public["unique"] == 1342
    assert native["files_sha256"] == public["files_sha256"] and public["native_sha256"] == sha(native_bytes)
    hashes, live = read_public()
    assert hashes == public["files_sha256"]
    assert {k: len(v) for k, v in live.items()} == {"telegram": 1342, "max": 1115, "all": 2457}
    excluded = [r["tvid"] for r in plan["rows"] if f'tg_{r["tvid"]}' in live["all"]]
    todo = [r["tvid"] for r in plan["rows"] if r["tvid"] not in set(excluded)]
    assert len(todo) + len(excluded) == 219
    first = [x for x in plan["batches"][0] if x in set(todo)]
    rest = [x for x in todo if x not in set(first)]
    assert len(first) + len(rest) == len(todo)
    batches = ([first] if first else []) + [rest[i:i+10] for i in range(0, len(rest), 10)]
    assert all(1 <= len(b) <= 10 for b in batches)
    result = {"pilot_run_id": 48426876081, "excluded": excluded,
              "batches": batches, "baseline": 1342, "max_baseline": 1115,
              "baseline_sha256": hashes, "projected": 1342 + len(todo)}
    (OUTPUT / "reconciled.json").write_text(json.dumps(result, indent=2) + "\n")
    print(json.dumps({"excluded": len(excluded), "todo": len(todo), "batches": len(batches),
                      "projected": result["projected"]}))


def prepare_batch(ordinal, cover):
    operation = json.loads((OUTPUT / "reconciled.json").read_text())
    hashes, live = read_public()
    expected = operation["baseline_sha256"] if ordinal == 0 else json.loads(
        (OUTPUT / f"after-{ordinal-1}.json").read_text())["hashes"]
    assert hashes == expected, "intervening feed change; reconciliation required"
    ids = operation["batches"][ordinal]
    assert all(f"tg_{i}" not in live["all"] for i in ids)
    payload = {"ids": ids, "ordinal": ordinal, "run_id": int(sys.argv[4]),
               "expected_sha256": hashes, "cover_commit": cover}
    (OUTPUT / "batch.json").write_text(json.dumps(payload) + "\n")
    (OUTPUT / f"before-{ordinal}.json").write_text(json.dumps({k: len(v) for k, v in live.items()}) + "\n")


def verify_batch(ordinal):
    receipt = json.loads((OUTPUT / f"native-{ordinal}.json").read_text())
    previous = json.loads((OUTPUT / f"before-{ordinal}.json").read_text())
    chosen = json.loads((OUTPUT / "batch.json").read_text())["ids"]
    assert [r["tvid"] for r in receipt["rows"]] == chosen[:len(receipt["rows"])]
    accepted = [r for r in receipt["rows"] if r["state"] == "published_and_verified"]
    expected = receipt.get("files_sha256") or json.loads(
        (OUTPUT / "batch.json").read_text())["expected_sha256"]
    hashes, live = read_public()
    assert hashes == expected
    assert len(live["max"]) == previous["max"]
    assert len(live["telegram"]) == previous["telegram"] + len(accepted)
    for row in accepted:
        assert row["url"] == f'https://t.me/anytour/{row["mid"]}'
        assert live["telegram"][row["offer_id"]] == live["all"][row["offer_id"]] == row["url"]
        assert re.fullmatch(r"[a-f0-9]{64}", row["public_html_sha256"])
    (OUTPUT / f"after-{ordinal}.json").write_text(json.dumps({"hashes": hashes, "accepted": accepted,
                                                              "tg": len(live["telegram"]), "state": receipt["state"]}) + "\n")
    assert receipt["state"] == "batch_complete"


def final():
    expected = json.loads((OUTPUT / "reconciled.json").read_text())
    files = sorted(OUTPUT.glob("after-*.json"), key=lambda p: int(p.stem.split("-")[1]))
    receipts = [json.loads(p.read_bytes()) for p in files]
    hashes, live = read_public()
    done = [row for item in receipts for row in item["accepted"]]
    assert len(done) == len({row["tvid"] for row in done})
    assert len(live["telegram"]) == expected["baseline"] + len(done)
    assert len(live["max"]) == expected["max_baseline"]
    assert hashes == (receipts[-1]["hashes"] if receipts else expected["baseline_sha256"])
    for row in done:
        assert live["telegram"].get(row["offer_id"]) == row["url"]
    outcomes = [r for p in sorted(OUTPUT.glob("native-*.json")) for r in json.loads(p.read_bytes())["rows"]]
    result = {"tg": len(live["telegram"]), "max": len(live["max"]), "all": len(live["all"]),
              "duplicate_offer_id": 0, "accepted": done, "excluded": expected["excluded"],
              "held": [r for r in outcomes if r["state"] == "hold"],
              "complete": len(receipts) == len(expected["batches"]) and all(r["state"] == "batch_complete" for r in receipts),
              "sha256": hashes}
    (OUTPUT / "tour-max-handoff.json").write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n")
    print(json.dumps({k: (len(v) if isinstance(v, list) else v) for k, v in result.items()}))


if __name__ == "__main__":
    command = sys.argv[1]
    if command == "reconcile":
        reconcile()
    elif command == "prepare":
        prepare_batch(int(sys.argv[2]), sys.argv[3])
    elif command == "verify":
        verify_batch(int(sys.argv[2]))
    elif command == "final":
        final()
    else:
        raise SystemExit("unknown command")
