"""Read-only diagnostics. A summary never certifies a test plan or exit status."""
from collections import Counter
import json
from pathlib import Path
import re

_MAX_JSON = 16 * 1024 * 1024
_MAX_LINE = 32768
_ANSI = re.compile(r'\x1b\[[0-?]*[ -/]*[@-~]')
_PRIVATE = re.compile(
    r'authorization|cookie|token|password|passwd|secret|api[-_ ]?key|private key|signature'
    r'|bearer |gh[pousr]_|github_pat_|https?://|\S@\S|[a-z0-9+/=_-]{40}', re.I)
_ERROR = re.compile(
    r'::error|##\[error\]|\b(?:\w*error|\w*exception|fatal|panic|fail(?:ed|ure)?)\b'
    r'|exit code [1-9]|traceback \(most recent call last\)', re.I)
_WARN = re.compile(r'\bwarn(?:ing)?\b', re.I)
_COUNTS = re.compile(r'\b(\d+) (passed|failed|flaky|skipped|errors?|interrupted)\b', re.I)
_TOTAL = re.compile(r'\bTOTAL (\d+) \| (?:PASS (\d+) \| )?FAIL (\d+)\b', re.I)


def _excerpt(line):
    if _PRIVATE.search(line):
        return '[redacted]'
    return ''.join(c if c.isprintable() else ' ' for c in line[:180]).strip()


def _status(failed, incomplete, partial):
    if failed:
        return 'failed'
    if incomplete:
        return 'incomplete'
    return 'partial' if partial else 'reported-pass'


def _playwright(report, limit):
    """Check aggregate counts against the nested report, including all retries."""
    counts, details = Counter(), []
    incomplete = False
    stack = list(report['suites'])
    while stack:
        suite = stack.pop()
        stack.extend(suite.get('suites', []))
        for spec in suite.get('specs', []):
            for test in spec['tests']:
                result = test['status']
                if result not in ('expected', 'unexpected', 'skipped', 'flaky'):
                    raise ValueError('unknown result')
                counts[result] += 1
                attempts = [r['status'] for r in test['results']]
                counts['retries'] += max(0, len(attempts) - 1)
                if result == 'expected':
                    if not attempts or attempts[-1] != test['expectedStatus']:
                        incomplete = True
                    if test['expectedStatus'] != 'passed':
                        counts['expected_failures'] += 1
                    if attempts == ['passed']:
                        continue
                label = f"{test['projectName']} {spec['file']}:{spec['line']} {spec['title']}"
                details.append((result != 'unexpected', result + ' ' + _excerpt(label)))
    keys = ('expected', 'unexpected', 'flaky', 'skipped')
    incomplete |= any(counts[k] != report['stats'][k] for k in keys)
    total = sum(counts[k] for k in keys)
    errors = len(report['errors'])
    status = _status(errors or counts['unexpected'], incomplete or not total,
                     counts['flaky'] or counts['skipped'] or counts['retries'] or counts['expected_failures'])
    head = f'playwright status={status} total={total} errors={errors}'
    head += ''.join(f' {key}={counts[key]}' for key in (*keys, 'retries', 'expected_failures'))
    return '\n'.join([head] + [line for _, line in sorted(details)[:limit]])


def _lines(stream):
    """Keep line numbers even across giant records, without buffering the file."""
    while raw := stream.readline(_MAX_LINE):
        if len(raw) == _MAX_LINE and not raw.endswith(b'\n'):
            while raw and not raw.endswith(b'\n'):
                raw = stream.readline(_MAX_LINE)
            yield None
        else:
            yield _ANSI.sub('', raw.decode('utf-8', 'replace')).rstrip()


def summarize(path: Path, *, tests: bool = False, limit: int = 8) -> str:
    """Summarize a saved log or test report without changing it. Limit diagnostics."""
    if not 1 <= limit <= 100:
        raise ValueError('limit must be in 1..100')
    with path.open('rb') as stream:
        if tests and stream.peek(4096).lstrip().startswith(b'{'):
            raw = stream.read(_MAX_JSON + 1)
            if len(raw) > _MAX_JSON:
                return 'json status=incomplete size>16MiB'
            try:
                return _playwright(json.loads(raw), limit)
            except (ValueError, KeyError, TypeError, AttributeError, RecursionError):
                return 'json status=incomplete invalid or unsupported report'
        return _text(stream, tests, limit)


def _text(stream, tests, limit):
    counts = Counter()
    samples = {k: {} for k in ('errors', 'flaky', 'skipped', 'todo', 'warnings')}
    lines = 0
    plan = None
    unittest_count = None
    tap = incomplete = False
    for lines, line in enumerate(_lines(stream), 1):
        if line is None:
            counts['oversize'] += 1
            continue
        kind = None
        # Successful names often describe a negative case ("PASS handles failure").
        if line.startswith(('PASS ', '✔ ')):
            continue
        if tests:
            if match := re.fullmatch(r'Ran (\d+) tests? in [0-9.]+s', line):
                unittest_count = int(match[1])
                continue
            if unittest_count is not None and re.fullmatch(r'OK(?: \(.+\))?', line):
                skipped = sum(map(int, re.findall(r'(?:skipped|expected failures)=(\d+)', line)))
                counts['passed'] += unittest_count - skipped
                counts['skipped'] += skipped
                unittest_count = None
                continue
            if match := re.fullmatch(r'ℹ (tests|pass|fail|cancelled|skipped|todo) (\d+)', line):
                key, value = match[1], int(match[2])
                if key == 'tests':
                    plan = value
                else:
                    counts[{'pass': 'passed', 'fail': 'failed', 'cancelled': 'failed'}.get(key, key)] += value
                continue
            if match := re.fullmatch(r'(\d+) [\w /-]*checks passed', line):
                counts['passed'] += int(match[1])
                continue
            if line.startswith('TAP version '):
                tap = True
                continue
            if match := re.fullmatch(r'1\.\.(\d+)(?:\s+#.*)?', line):
                incomplete |= plan is not None
                tap, plan = True, int(match[1])
                continue
            if match := re.match(r'^(not )?ok\s+(\d+)\b', line):
                tap = True
                counts['cases'] += 1
                incomplete |= int(match[2]) != counts['cases']
                directive = re.search(r'\s+#\s*(skip|todo)\b', line, re.I)
                if directive:
                    kind = 'todo' if directive[1].lower() == 'todo' else 'skipped'
                elif match[1]:
                    kind = 'errors'
                else:
                    counts['passed'] += 1
                    continue
            elif line.startswith('Bail out!'):
                kind = 'errors'
            elif match := _TOTAL.search(line):
                total, passed, failed = match.groups()
                counts['passed'] += int(passed) if passed else max(0, int(total) - int(failed))
                incomplete |= bool(passed and int(passed) + int(failed) != int(total))
                if int(failed):
                    counts['failed'] += int(failed)
                    kind = 'errors'
                else:
                    continue
            elif match := re.search(r'Running (\d+) tests?\b', line):
                plan = int(match[1])
                continue
            elif line.startswith(('##[error]', '::error', '✖ ')):
                kind = 'errors'
            elif matches := _COUNTS.findall(line):
                failures = 0
                for number, key in matches:
                    key = key.lower()
                    if key in ('error', 'errors', 'interrupted'):
                        key = 'failed'
                    counts[key] += int(number)
                    if key == 'failed':
                        failures += int(number)
                if not failures and not _ERROR.search(_COUNTS.sub('', line)):
                    continue
                kind = 'errors'
            elif tap and (match := re.match(r'^# (tests|suites|pass|fail|cancelled|skipped|todo) (\d+)\b', line)):
                if match[1] in ('fail', 'cancelled') and int(match[2]):
                    kind = 'errors'
                else:
                    continue
            elif re.search(r'\b(?:flaky|skipped)\b', line, re.I):
                kind = 'flaky' if 'flaky' in line.lower() else 'skipped'
        if not kind:
            if _ERROR.search(line):
                kind = 'errors'
            elif _WARN.search(line):
                kind = 'warnings'
        if kind:
            counts[kind] += 1
            bucket = samples[kind]
            if len(bucket) < limit:
                bucket.setdefault(_excerpt(line), lines)

    head = 'tap' if tap else 'text'
    if tests:
        incomplete |= unittest_count is not None
        if tap:
            incomplete |= not plan or plan != counts['cases']
        elif plan is not None:
            incomplete |= not plan or plan != counts['passed'] + counts['skipped'] + counts['flaky'] + counts['todo']
        else:
            incomplete |= not counts['passed']
        status = _status(counts['errors'] or counts['failed'], incomplete or counts['oversize'],
                         counts['flaky'] or counts['skipped'] or counts['todo'])
        head += f' status={status} passed={counts["passed"]}'
    keys = ('errors', 'warnings', 'oversize', 'failed', 'flaky', 'skipped', 'todo')
    head += f' lines={lines}' + ''.join(f' {k}={counts[k]}' for k in keys if counts[k])
    details = [f'L{n} {kind} {text}' for kind, bucket in samples.items() for text, n in bucket.items()]
    return '\n'.join([head] + details[:limit])
