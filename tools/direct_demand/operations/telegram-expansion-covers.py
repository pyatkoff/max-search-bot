"""Reproduce the exact frozen covers; a changed file remains held."""
import hashlib
import importlib.util
import io
import json
import sys
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, build_opener

from PIL import Image, ImageFont, ImageOps

def load_inputs():
    root = Path(__file__).parent
    data = (root / "telegram-expansion-cover-sources.json").read_bytes()
    assert hashlib.sha256(data).hexdigest() == "d98fccc2a6353261690037aeba032795af441850721fb19a84b0e5578afb3c0f"
    document = (root / "telegram-expansion-219.json").read_bytes()
    assert hashlib.sha256(document).hexdigest() == "9851907c9c587ea78b1fbf038fd4101a9da28ad28ace408ddbedf83292268494"
    sources = json.loads(data)
    roster = [(row, sources[str(row["tvid"])]) for row in json.loads(document)["rows"] if row["url"] is None]
    assert len(roster) == len(sources) == 212
    return roster


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def collect(inputs, renderer, logo_path, output):
    output.mkdir(parents=True, exist_ok=True)

    def picture(item):
        url = item["source_url"]
        assert urlsplit(url).hostname == "static.tourvisor.ru"
        renderer.check_photo_url(url)
        with build_opener(NoRedirect).open(url, timeout=16) as response:
            data = response.read(12_000_001)
        assert len(data) == item["bytes"] and hashlib.sha256(data).hexdigest() == item["sha256"]
        with Image.open(io.BytesIO(data)) as img:
            return ImageOps.exif_transpose(img).convert("RGB")

    def build(entry):
        row, sources = entry
        try:
            assert len(sources) == 3
            photos = [picture(item) for item in sources]
            with Image.open(logo_path) as logo:
                rendered = renderer.encode_png(renderer.draw_cover(row["name"], photos, logo))
            assert hashlib.sha256(rendered).hexdigest() == row["sha256"], "frozen_png_hash_changed"
            (output / (str(row["tvid"]) + ".png")).write_bytes(rendered)
            return row["tvid"], "ready"
        except (AssertionError, OSError, ValueError):
            return row["tvid"], "frozen_cover_unavailable"

    with ThreadPoolExecutor(max_workers=10) as pool:
        return dict(pool.map(build, inputs))


if __name__ == "__main__":
    renderer_source, logo, font, out_dir, report = map(Path, sys.argv[1:])
    spec = importlib.util.spec_from_file_location("hotel_cover_renderer", renderer_source)
    renderer = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(renderer)
    assert hashlib.sha256(font.read_bytes()).hexdigest() == "a4c5bc453ca281d90ea079e596da7ae0dfeb5777497c29ec254e76d97ff6f890"
    renderer.font = lambda size: ImageFont.truetype(str(font), size)
    result = collect(load_inputs(), renderer, logo, out_dir)
    report.write_text(json.dumps(result, indent=2) + "\n")
    print("Verified covers", sum(v == "ready" for v in result.values()), "of", len(result))
