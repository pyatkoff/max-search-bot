"""Cross an actual HTTP process boundary using only synthetic identities and reads."""
from hashlib import sha256
from http.client import HTTPConnection
from pathlib import Path
import json
import os
import re
import selectors
import shutil
import subprocess
import tempfile
import unittest

import run_manager3_build_source as fixture
from manager3_runtime import assemble, prepare
from manager3_server import project


class Runtime(unittest.TestCase):
    def setUp(self):
        tree = fixture.Source()
        self.addCleanup(tree.doCleanups)
        tree.setUp()
        view = tree.commit('manager3/manager3-inbox.css')
        tree.git('switch', '--detach', tree.base)
        server = tree.commit('services/Manager3ReadHttp.php')
        self.pins = (tree.repo, tree.base, view, fixture.ui.package(
            tree.repo, tree.base, view, interface=True)[0]['version'],
            server, project(tree.repo, tree.base, server)[0]['version'])
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name).resolve()
        self.bundle = self.root / 'bundle'
        self.digest = prepare(self.bundle, *self.pins)

    def test_build(self):
        self.assertEqual(self.digest, assemble(*self.pins)[0])
        for i in (3, 5):
            pins = list(self.pins)
            pins[i] = '0' * 129
            with self.assertRaises(ValueError):
                prepare(self.root / 'foreign', *pins)
            self.assertFalse((self.root / 'foreign').exists())
        with self.assertRaises(FileExistsError):
            prepare(self.bundle, *self.pins)
        self.assertEqual({p.name for p in self.bundle.iterdir()}, {
            'Manager3ReadPortV1.php','Manager3ReadHttp.php','Manager3ReadV1.php',
            'workspace.php','runtime.json','manager3.css','reader.css','manager3.js','reader.js'})

    def start(self):
        shutil.copyfile(fixture.ROOT / 'modules/manager3/Runtime.php', self.root / 'Runtime.php')
        shutil.copyfile(fixture.ROOT / 'tests/support/manager3-runtime.php', self.root / 'fixture.php')
        (self.root / 'empty').mkdir()
        server = subprocess.Popen(['php', '-d', 'open_basedir='+str(self.root),
            '-d', 'display_errors=0', '-d', 'allow_url_fopen=0', '-d', 'log_errors=1',
            '-S', '127.0.0.1:0', '-t', 'empty', 'fixture.php'], cwd=self.root, stdin=subprocess.DEVNULL,
            stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, env={'PATH':os.environ['PATH'],'PIN':self.digest})
        def cleanup():
            server.terminate()
            errors = server.communicate(timeout=5)[1]
            self.assertNotRegex(errors, rb'PHP (Warning|Fatal error|Notice)')
        self.addCleanup(cleanup)
        with selectors.DefaultSelector() as selector:
            selector.register(server.stderr, selectors.EVENT_READ)
            self.assertTrue(selector.select(5))
            self.port = int(re.search(rb'127.0.0.1:(\d+)', server.stderr.readline())[1])

    def request(self, route, status, body=None, cookie=True, extra=None):
        headers = {'Cookie':'synthetic=one'} if cookie else {}
        if body:
            headers.update({'Content-Type':'application/json','Sec-Fetch-Site':'same-origin','X-Manager3-Read':'1'})
            if body['action'] != 'session':
                headers['X-Manager3-Binding'] = 'a'*64
        client = HTTPConnection('127.0.0.1', self.port, timeout=5)
        try:
            client.request('POST' if body else 'GET', route, json.dumps(body) if body else None, headers | (extra or {}))
            response = client.getresponse()
            data = response.read()
            self.assertEqual(response.status, status, route)
            self.assertIsNone(response.getheader('Set-Cookie'))
            self.assertEqual(response.getheader('Cache-Control'), 'no-store')
            if status != 200:
                self.assertNotIn(b'Synthetic', data)
            return data, response.headers
        finally:
            client.close()

    def test_separate_http_process(self):
        self.start()
        self.check_routes()

    def check_routes(self):
        page, api = '/manager/manager3-preview.php', '/manager/manager3-read.php'
        self.assertEqual(self.request('/manager3/',302,cookie=False)[1]['Location'], page)
        self.request(page,302,cookie=False)
        self.request(api,405)
        self.request(api,401,{'action':'session'},cookie=False)
        for route in ('/workspace.php','/runtime.json','/manager/','/manager3/static/reader.js',api+'?actor=1'):
            self.request(route,404)
        html, _ = self.request(page,200)
        self.assertNotIn(b'synthetic-csrf',html)
        urls = re.findall(rb'(/manager3/static/([a-f0-9]{64})/[^"]+)', html)
        self.assertEqual(len(urls),4)
        for url, digest in urls:
            content, _ = self.request(url.decode(),200,cookie=False)
            self.assertEqual(sha256(content).hexdigest(),digest.decode())
        session, headers = self.request(api,200,{'action':'session'})
        self.assertEqual(headers['X-Manager3-Server'], self.pins[5])
        self.assertEqual(json.loads(session)['actorId'],7)
        inbox = dict(action='inbox', csrf='synthetic-csrf')
        self.request(api,403,inbox,extra={'X-Manager3-Binding':'b'*64})
        self.assertEqual(json.loads(self.request(api,200,inbox)[0])['conversations'][0]['id'],9)
        query = dict(inbox,action='conversation',conversation_id=9)
        transcript, headers = self.request(api,200,query)
        self.assertEqual(json.loads(transcript)['conversation']['id'],9)
        self.assertEqual(headers['X-Manager3-Profile'],'conditional')
        follow = {'X-Manager3-Transcript':headers['X-Manager3-Transcript']}
        self.assertTrue(json.loads(self.request(api,200,query,extra=follow)[0])['same_transcript'])
        media = dict(query,action='attachment',message_id=11,attachment=0,revision='b'*64)
        self.assertEqual(self.request(api,200,media)[0],b'Synthetic file')
        self.request(api,403,dict(query,conversation_id=10))
        (self.root / 'revoked').touch()
        self.request(page,302)
        for body in [dict(action='session'),inbox,query,media]:
            self.request(api,403,body)
        self.request(api,403,query,extra=follow)
        (self.root / 'revoked').unlink()
        for name in ['reader.js','Manager3ReadHttp.php','runtime.json']:
            path = self.bundle / name
            original = path.read_bytes()
            path.unlink()
            path.write_bytes(original+b' ')
            path.chmod(0o400)
            self.request(page,503)
            if name.endswith('.php'):
                self.request(api,503,query)
            path.unlink()
            path.write_bytes(original)
            path.chmod(0o400)
        self.request(page,200)


if __name__ == '__main__':
    unittest.main()
