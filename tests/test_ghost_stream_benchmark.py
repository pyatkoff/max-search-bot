"""Run from repository root with python3 -m unittest discover -s tests -p test_ghost_stream_benchmark.py"""
import json
import unittest
from tools import ghost_stream_benchmark as bench


def fixture(i):
    return json.dumps(dict(model=bench.SOL, reasoning=dict(effort='low'), store=False,
        service_tier='default', max_output_tokens=240,
        input=[dict(role=r,content=[dict(type='input_text',text=t)]) for r,t in
               [('developer','base'),('developer','fast'),('user',json.dumps({'test':i}))]],
        text=dict(format=dict(type='json_schema',name='manager_fast_suggestion',strict=True,
            schema=dict(type='object',additionalProperties=False,required=['draft','next_action'],
                        properties=dict(draft={'type':['string','null']},
                                        next_action=dict(type='string',enum=bench.ACTIONS)))))))


def events(parts):
    for p in parts:
        yield b'data: '+json.dumps(dict(type='response.output_text.delta',delta=p)).encode()
    item = dict(type='message', content=[dict(type='output_text',text=''.join(parts))])
    yield b'data: '+json.dumps(dict(type='response.completed',
                                    response=dict(status='completed',output=[item]))).encode()


class Benchmark(unittest.TestCase):
    def test_compare(self):
        rows = bench.cohort(map(fixture,range(100)))
        calls = []
        def fake(row, model):
            calls.append(model)
            if model=='b' and row is rows[0]:
                raise ValueError()
            if model=='c' and row is rows[1]:
                return ('no_contact',None,None)
            return ('draft',400,1800)
        out = bench.compare(rows,['a','b','c'],fake)
        self.assertEqual(len(calls),300)
        self.assertEqual(''.join(calls[:9]),'abcbcacab')
        self.assertEqual(out['a']['paired_full_response_ms']['n'],98)
        self.assertEqual(out['c']['paired_within_2s'],98)
        self.assertEqual(out['b']['errors'],1)
        self.assertEqual(out['c']['no_contact'],1)

    def test_input(self):
        for lines in [[fixture(1)]*100,map(fixture,range(99)),map(fixture,range(101))]:
            with self.assertRaises(ValueError):
                bench.cohort(lines)
        row = json.loads(fixture(1))
        body = bench.streaming_body(row,'a')
        self.assertEqual(list(body['text']['format']['schema']['properties'])[0],'next_action')
        bench.validate(row)
        row['tools'] = []
        with self.assertRaises(ValueError):
            bench.validate(row)

    def test_stream(self):
        parts = ['{"next_action":"clarify","draft":"Доб','рый день! ', 'Уточните даты."}']
        ticks = iter([1,2,350,410,850,900])
        self.assertEqual(bench.measure(events(parts),lambda:next(ticks)),('draft',350,900))
        with self.assertRaises(ValueError):
            bench.measure(list(events(parts))[:-1],lambda:1)
        self.assertFalse(bench.first_words('{"next_action":"no_contact","draft":"Раз два!'))
        self.assertEqual(bench.measure(events(['{"next_action":"no_contact","draft":null}']),
                                       lambda:1),('no_contact',None,None))

    def test_percentiles(self):
        self.assertEqual(bench.stats(range(1,101)),dict(n=100,p50=50,p90=90,p95=95))
        self.assertIsNone(bench.stats([])['p50'])
