"""Read-only comparison of saved GitHub Actions job lists, never release admission."""
import argparse
from collections import Counter
import hashlib
import json
from pathlib import Path


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(',', ':')).encode()).hexdigest()


def snapshot(data):
    jobs = data['jobs']
    if not isinstance(jobs, list) or not jobs:
        raise ValueError('missing or empty jobs')
    rows = {}
    runs = set()
    for job in jobs:
        for field in ('id', 'run_id'):
            if type(job[field]) is not int or job[field] <= 0:
                raise ValueError('invalid identifier')
        if job['id'] in rows:
            raise ValueError('duplicate job')
        runs.add(job['run_id'])
        steps = job.get('steps')
        if steps is not None and not isinstance(steps, list):
            raise ValueError('invalid steps')
        if not isinstance(job['name'], str) or not job['name']:
            raise ValueError('invalid job name')
        rows[job['id']] = job
    if len(runs) != 1:
        raise ValueError('mixed runs')
    total = data.get('total_count')
    if total is not None and (type(total) is not int or total < len(rows)):
        raise ValueError('inconsistent total')
    coverage = 'unknown' if total is None else 'partial' if total > len(rows) else 'count_matches'
    if data.get('has_more') or data.get('next_page') or data.get('next_cursor'):
        coverage = 'partial'
    return runs.pop(), rows, coverage


def state(row):
    return (row.get('status') or 'unknown', row.get('conclusion') or 'unknown')


def compare(current, previous=None):
    run, rows, coverage = snapshot(current)
    before = {}
    if previous is not None:
        previous_run, before, _ = snapshot(previous)
        if previous_run != run:
            raise ValueError('different runs')
    counts = Counter()
    details = []
    changes = []
    missing_steps = []
    for key, job in sorted(rows.items()):
        status, conclusion = state(job)
        counts[status + '/' + conclusion] += 1
        if previous is not None and (key not in before or digest(before[key]) != digest(job)):
            changes.append(key)
        if not job.get('steps'):
            missing_steps.append(key)
        exceptions = [[s.get('number'), s.get('name'), *state(s)]
                      for s in job.get('steps') or [] if state(s) != ('completed', 'success')]
        if (status, conclusion) != ('completed', 'success') or exceptions or key in changes:
            details.append([key, job['name'], status, conclusion, exceptions])
    return dict(run_id=run, observed=len(rows), coverage=coverage, counts=dict(counts),
                snapshot_sha256=digest(current), changed_ids=changes if previous is not None else None,
                missing_since_previous=sorted(before.keys() - rows.keys()), steps_unobserved=missing_steps,
                details=details, verification='inspect_original_before_action')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('current', type=Path)
    parser.add_argument('--previous', type=Path)
    args = parser.parse_args()
    try:
        result = compare(json.loads(args.current.read_bytes()),
                         json.loads(args.previous.read_bytes()) if args.previous else None)
        print(json.dumps(result, ensure_ascii=False, separators=(',', ':')))
    except (ValueError, KeyError, TypeError, AttributeError, OSError):
        parser.error('expected saved job lists from the same run')
