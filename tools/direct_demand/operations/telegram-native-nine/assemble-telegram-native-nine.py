#!/usr/bin/env python3
"""Assemble the reviewed #1566 reader body locally. No SSH, API or DB access."""

import argparse
import base64
import hashlib
import re
from pathlib import Path

READER_BLOB = '11bedea9497a21cd9a8c77a1835e86930be675c7'
REQUEST_SHA = '4683ad9879754795a43ae79e2bdcf58fc79bd8deea06c641084d27fed2010693'
ENTRY = "$out=['schema'=>1"
PHP_START = '<?php\ndeclare(strict_types=1);\n'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('reviewed_reader', type=Path)
    parser.add_argument('--application-sha', required=True, help='APP from the existing accepted-release verifier')
    parser.add_argument('--repository-sha', required=True, help='Observed main from that same verification')
    parser.add_argument('--run-id', required=True, help='Actual original GitHub run ID')
    parser.add_argument('--output', required=True, type=Path)
    parser.add_argument('--request', type=Path, help='Schema 2 request verified by the existing workflow')
    parser.add_argument('--request-sha', help='Digest from the existing workflow request admission')
    args = parser.parse_args()
    if not all(re.fullmatch(r'[a-f0-9]{40}', value) for value in (args.application_sha, args.repository_sha)):
        parser.error('SHA from verifier is invalid')
    if not re.fullmatch(r'[1-9][0-9]{0,19}', args.run_id):
        parser.error('run ID is invalid')
    if (args.request is None) != (args.request_sha is None):
        parser.error('a workflow request requires its admitted digest')
    if args.request_sha is not None and not re.fullmatch(r'[a-f0-9]{64}', args.request_sha):
        parser.error('request digest is invalid')

    exact = args.reviewed_reader.read_bytes()
    current_blob = hashlib.sha1(f'blob {len(exact)}\0'.encode() + exact).hexdigest()
    if current_blob != READER_BLOB:
        parser.error('reviewed #1566 reader blob changed')
    source = exact.decode('utf-8')
    if source.count(ENTRY) != 1:
        parser.error('reviewed reader entry boundary is ambiguous')
    source = source.split(ENTRY, 1)[0]
    for name, value in [('APPLICATION_SHA', args.application_sha), ('REPOSITORY_SHA', args.repository_sha),
                        ('NATIVE_RUN_ID', args.run_id)]:
        marker = f'__{name}__'
        if source.count(marker) != 1:
            parser.error(f'reviewed reader marker {name} changed')
        source = source.replace(marker, value)

    package = Path(__file__).resolve().parent
    projection = (package / 'telegram-native-nine-observation.php').read_text(encoding='utf-8')
    if not projection.startswith(PHP_START):
        parser.error('projector entry header changed')
    request_path = args.request or (package / 'telegram-native-nine-request.json')
    request = request_path.read_bytes()
    request_sha = hashlib.sha256(request).hexdigest()
    if request_sha != (args.request_sha or REQUEST_SHA):
        parser.error('read-only request changed')
    b64 = base64.b64encode(request).decode('ascii')
    entry = f"\n$nineObservation = nineBindingObserve(base64_decode('{b64}', true), '{request_sha}');\n"
    entry += "echo jsonRead($nineObservation), PHP_EOL;\nexit($nineObservation['scope_read_complete'] ? 0 : 2);\n"
    with args.output.open('x', encoding='utf-8') as handle:
        handle.write(source + projection[len(PHP_START):] + entry)


if __name__ == '__main__':
    main()
