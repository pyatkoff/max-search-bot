"""Isolated text-only Ghost benchmark. No application DB, UI, jobs or fallback.

Feed 100 distinct, reviewed, anonymized automaticBody(..., fast=true)
JSON objects as JSONL on stdin. Use --validate first. --run-approved makes
300 billed calls with no retries. Supply exact, separately verified model
IDs via --astra and --tera. Only aggregate metrics leave the process.
"""
import argparse
import copy
import hashlib
import http.client
import json
import math
import os
import re
import sys
import time

ACTIONS = ['clarify', 'answer_question', 'check_offer', 'prepare_selection', 'no_contact']
PREFIX = re.compile(r'^\s*\{\s*"next_action"\s*:\s*"([a-z_]+)"\s*,\s*"draft"\s*:\s*"')
SOL = 'gpt-6.2-sol'


def validate(body):
    if (set(body) != {'model','reasoning','service_tier','store','max_output_tokens','input','text'}
            or body['model'] != SOL or body['store'] is not False
            or body['reasoning'] != {'effort':'low'} or body['service_tier'] != 'default'
            or body['max_output_tokens'] != 240):
        raise ValueError()
    fmt = body['text']['format']
    schema = fmt['schema']
    if (fmt['type'] != 'json_schema' or fmt['strict'] is not True
            or fmt['name'] != 'manager_fast_suggestion'
            or list(schema['properties']) != ['draft','next_action']
            or schema['required'] != ['draft','next_action']
            or schema['additionalProperties'] is not False
            or schema['properties']['next_action']['enum'] != ACTIONS):
        raise ValueError()
    if [m['role'] for m in body['input']] != ['developer','developer','user']:
        raise ValueError()
    for msg in body['input']:
        part, = msg['content']
        if (set(msg) != {'role','content'} or set(part) != {'type','text'}
                or part['type'] != 'input_text' or not isinstance(part['text'], str)
                or not part['text'].strip()):
            raise ValueError()
    if not isinstance(json.loads(body['input'][-1]['content'][0]['text']), dict):
        raise ValueError()


def cohort(lines):
    rows, seen = [], set()
    for line in lines:
        if len(rows) >= 100 or len(line) > 262144:
            raise ValueError()
        body = json.loads(line)
        validate(body)
        context = json.loads(body['input'][-1]['content'][0]['text'])
        key = hashlib.sha256(json.dumps(context, sort_keys=True).encode()).digest()
        if key in seen or (rows and (rows[0]['input'][:-1] != body['input'][:-1]
                                    or rows[0]['text'] != body['text'])):
            raise ValueError()
        seen.add(key)
        rows.append(body)
    if len(rows) != 100:
        raise ValueError()
    return rows


def first_words(buf):
    match = PREFIX.match(buf)
    if not match or match[1] not in ACTIONS[:-1]:
        return False
    tail = buf[match.end():]
    try:
        # A partial escape or incomplete Unicode sequence is never displayed.
        try:
            draft, _ = json.JSONDecoder().raw_decode('"' + tail)
            # An actual closing quote terminates a final word even without punctuation.
            draft += ' '
        except ValueError:
            draft = json.loads('"' + tail + '"')
        return len(re.findall(r'\w+(?=\W)', draft)) >= 2
    except ValueError:
        return False


def unique_fields(pairs):
    result = dict(pairs)
    if len(result) != len(pairs):
        raise ValueError()
    return result


def measure(lines, elapsed):
    buf, first = '', None
    for line in lines:
        if elapsed() > 30000 or len(line) > 1048576:
            raise ValueError()
        if not line.startswith(b'data:'):
            continue
        event = json.loads(line[5:])
        kind = event['type']
        if kind == 'response.output_text.delta':
            buf += event['delta']
            if len(buf) > 32768:
                raise ValueError()
            if first is None and first_words(buf):
                first = elapsed()
        elif kind == 'response.completed':
            r = event['response']
            item, = [v for v in r['output'] if v['type'] == 'message']
            part, = item['content']
            if r['status'] != 'completed' or part['type'] != 'output_text' or part['text'] != buf:
                raise ValueError()
            obj = json.loads(buf, object_pairs_hook=unique_fields)
            if (set(obj) != {'next_action','draft'} or obj['next_action'] not in ACTIONS
                    or (obj['draft'] is not None and not isinstance(obj['draft'], str))):
                raise ValueError()
            # Match projectCompact and the draft text limits in ManagerAiDraftProposal.
            # Abstention is a valid result, but never a usable draft or a latency win.
            draft = obj['draft']
            if draft is None:
                outcome = 'no_contact' if obj['next_action'] == 'no_contact' else 'no_draft'
                return (outcome, None, None)
            if (obj['next_action'] == 'no_contact' or not draft.strip(' \t\r\n')
                    or len(draft) > 3000 or re.search(r'[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\ud800-\udfff]', draft)):
                raise ValueError()
            return ('draft', first, elapsed())
        elif kind in ('error','response.failed','response.incomplete'):
            raise ValueError()
    raise ValueError()


def streaming_body(row, model):
    body = copy.deepcopy(row)
    schema = body['text']['format']['schema']
    schema['required'] = ['next_action','draft']
    schema['properties'] = {k:schema['properties'][k] for k in schema['required']}
    return dict(body, model=model, stream=True)


def request(row, model):
    payload = json.dumps(streaming_body(row, model), ensure_ascii=False).encode()
    conn = http.client.HTTPSConnection('api.openai.com', timeout=30)
    start = time.monotonic_ns()
    try:
        conn.request('POST','/v1/responses',payload,{
            'Authorization':'Bearer ' + os.environ['OPENAI_API_KEY'],
            'Content-Type':'application/json','Accept':'text/event-stream'})
        response = conn.getresponse()
        if response.status != 200:
            raise RuntimeError('provider rejected request')
        return measure(response, lambda: (time.monotonic_ns()-start)//1000000)
    finally:
        conn.close()


def stats(values):
    a = sorted(v for v in values if v is not None)
    return dict(n=len(a), **{'p'+str(p): a[math.ceil(len(a)*p/100)-1] if a else None
                             for p in (50,90,95)})


def compare(rows, models, call):
    results = {m:[] for m in models}
    for i, row in enumerate(rows):
        offset = i % len(models)
        for m in models[offset:] + models[:offset]:
            try:
                result = call(row, m)
            except (ValueError, KeyError, TypeError, AttributeError, OSError, http.client.HTTPException):
                result = ('error', None, None)
            results[m].append(result)
            if len(results[m]) >= 3 and all(v[0]=='error' for v in results[m][-3:]):
                raise RuntimeError('repeated failure')
    pairs = [i for i in range(len(rows)) if all(r[i][0]=='draft' for r in results.values())]
    words = [i for i in pairs if all(r[i][1] is not None for r in results.values())]
    return {m: dict(attempts=len(r), drafts=sum(v[0]=='draft' for v in r),
                    no_draft=sum(v[0]=='no_draft' for v in r),
                    no_contact=sum(v[0]=='no_contact' for v in r),
                    errors=sum(v[0]=='error' for v in r),
                    paired_two_words_ms=stats(r[i][1] for i in words),
                    paired_full_response_ms=stats(r[i][2] for i in pairs),
                    paired_within_2s=sum(r[i][2]<=2000 for i in pairs))
            for m,r in results.items()}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--validate',action='store_true')
    mode.add_argument('--run-approved',action='store_true')
    parser.add_argument('--astra')
    parser.add_argument('--tera')
    args = parser.parse_args()
    try:
        data = cohort(sys.stdin)
        if args.validate:
            print('100 inputs validated, no requests')
        else:
            ids = [SOL,args.astra,args.tera]
            if (not os.getenv('OPENAI_API_KEY') or len(set(ids)) != 3
                    or not all(re.fullmatch(r'[a-zA-Z0-9._-]{1,100}', m or '') for m in ids)):
                raise ValueError()
            print(json.dumps(compare(data, ids, request)))
    except Exception:
        sys.exit('Benchmark stopped. Check input, model availability and access. Do not retry blindly.')
