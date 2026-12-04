"""Verify the FEED55 source address inventory. This file only reads local evidence.

Run without options to check the committed inventory against PRICE-1000.
To reconstruct the rows, pass --evidence DIR, then optionally --emit.
DIR contains config.json and <original_artifact_id>.zip for the seven groups.
The exact config, archive IDs and download hashes are recorded at
https://github.com/pyatkoff/max-search-bot/blob/7b349f829e6d8e12d40e7054016a1b7971db4a17/.github/workflows/price27316-feed55-compile.yml#L87-L100
The accepted three-feed result is artifact 14612218553 from the same run:
https://github.com/pyatkoff/max-search-bot/actions/runs/44699391595/artifacts/14612218553
"""

import argparse
import csv
import gzip
import hashlib
import json
import sys
from pathlib import Path
from urllib.parse import urlsplit
from zipfile import ZipFile


ROOT = Path(__file__).resolve().parent
INVENTORY = ROOT / "price-feed55-source-addresses.csv"
BASELINE = ROOT / "monitor-price-expanded-roster-20261111.json.gz"
BASELINE_SHA256 = "b671558af880a7ab186364c35e3750ee1ffdd500931d6f868d1f0f142a550abf"
INVENTORY_SHA256 = "ea05b7c766e0dbc459e79bc473ff4867d7441733492a96b9968bb33771306a3a"
# tools/direct_demand/operations/feed55/write/config.json at 7b349f82
CONFIG_SHA256 = "31a3bf2f4752b5c0101468c58be6f410deae1dca43d36ab7f5c3678c6b1cb8ad"
FIELDS = ("batch", "hotel_id", "platform", "publication_id", "original_version_id",
          "channel_id", "message_id", "post_url")


def require(ok, message):
    if not ok:
        raise ValueError(message)


def pinned(raw, expected, label):
    require(hashlib.sha256(raw).hexdigest() == expected, f"{label} checksum mismatch")
    return raw


def original_rows(directory):
    config = json.loads(pinned((directory / "config.json").read_bytes(), CONFIG_SHA256, "FEED55 config"))
    result = []
    for group in config["groups"]:
        batch = group["batch"]
        with ZipFile(directory / f"{group['original_artifact_id']}.zip") as archive:
            manifest = json.loads(pinned(archive.read("manifest.json"), group["manifest_sha256"], "manifest"))
            approval = json.loads(pinned(archive.read("approval.json"), group["approval_sha256"], "approval"))
            output = pinned(archive.read("original-native-output.jsonl"), group["publication_output_sha256"], "publication output")
            published = json.loads(output.splitlines()[-1])
            terminal = json.loads(archive.read("terminal-verified.json"))

        ids = set(group["hotel_ids"])
        manifest_rows = {r["hotel_id"]: r for r in manifest["rows"]}
        require(set(approval["hotel_ids"]) == set(manifest_rows) == ids, f"hotel IDs changed in group {batch}")
        require(approval["manifest_sha256"] == group["manifest_sha256"], "approval for another manifest")
        require(approval["operation"] == manifest["operation"] == published["operation"] == group["publication_operation"],
                "publication operation mismatch")
        require(published["ok"] is True and published["posts"] == terminal["posts"], "terminal receipt mismatch")
        require({(p["hotel_id"], p["platform"]) for p in published["posts"]} ==
                {(h, platform) for h in ids for platform in ("max", "telegram")}, "incomplete published pairs")
        for post in published["posts"]:
            hotel = manifest_rows[post["hotel_id"]]
            require(post["state"] == "sent" and post["body_photo_button_verified"] is True, "unverified publication")
            require(post["text_sha256"] == hotel["text_sha256"] and post["photo_sha256"] == hotel["photo_sha256"]
                    and post["button_text"] == manifest["button_text"] and post["button_url"], "publication content mismatch")
            row = dict(post, batch=batch, original_version_id=post["version_id"])
            result.append({key: str(row[key]) for key in FIELDS})
    return sorted(result, key=lambda row: (int(row["hotel_id"]), row["platform"]))


def verify(rows):
    baseline = json.loads(gzip.decompress(pinned(BASELINE.read_bytes(), BASELINE_SHA256, "PRICE-1000")))["rows"]
    old_ids = {int(row["tourvisor_hotel_id"]) for row in baseline}
    old_urls = {url for row in baseline for url in row["posts"].values()}
    ids = {int(row["hotel_id"]) for row in rows}
    require(len(baseline) == len(old_ids) == 1000 and len(ids) == 55 and not (old_ids & ids), "hotel scope mismatch")
    require(len(rows) == 110, "expected exactly 110 existing posts")
    require({(int(row["hotel_id"]), row["platform"]) for row in rows} ==
            {(h, p) for h in ids for p in ("max", "telegram")}, "missing paired address")
    require(not old_urls.intersection(row["post_url"] for row in rows), "post URL overlaps PRICE-1000")
    for keys in (("publication_id",), ("post_url",), ("platform", "channel_id", "message_id")):
        require(len({tuple(row[k] for k in keys) for row in rows}) == 110, f"duplicate address {keys}")
    for row in rows:
        require(all(row[k] for k in FIELDS) and all(int(row[k]) > 0 for k in
                ("batch", "hotel_id", "publication_id", "original_version_id")), "incomplete source address")
        url = urlsplit(row["post_url"])
        host = "max.ru" if row["platform"] == "max" else "t.me"
        require(url.scheme == "https" and url.netloc == host and url.path.count("/") == 2 and not url.query and not url.fragment,
                "unexpected post URL")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--evidence", type=Path)
    parser.add_argument("--emit", action="store_true", help="write reconstructed CSV to standard output")
    args = parser.parse_args()
    if args.emit and not args.evidence:
        parser.error("--emit needs original evidence")
    if args.evidence:
        expected = original_rows(args.evidence)
        verify(expected)
        if args.emit:
            writer = csv.DictWriter(sys.stdout, fieldnames=FIELDS, lineterminator="\n")
            writer.writeheader()
            writer.writerows(expected)
            return
    pinned(INVENTORY.read_bytes(), INVENTORY_SHA256, "source address inventory")
    with INVENTORY.open(newline="", encoding="utf-8") as stream:
        reader = csv.DictReader(stream)
        require(tuple(reader.fieldnames or ()) == FIELDS, "inventory columns mismatch")
        rows = list(reader)
    verify(rows)
    if args.evidence:
        require(rows == expected, "inventory differs from original publications")
    print("FEED55_SOURCE_ADDRESSES_OK hotels=55 max=55 telegram=55 existing_price_hotels=1000 overlap=0"
          + (" original_receipts=110" if args.evidence else ""))


if __name__ == "__main__":
    main()
