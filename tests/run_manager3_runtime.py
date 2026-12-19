"""Cross an actual HTTP process boundary using only synthetic identities and reads."""
from hashlib import sha256
from http.client import HTTPConnection
from pathlib import Path
from io import BytesIO
from zipfile import ZipFile
import base64
import fcntl
import json
import os
import re
import selectors
import socket
import shutil
import subprocess
import tempfile
import time
import unittest

import run_manager3_build_source as fixture
from manager3_runtime import assemble, pack, prepare, unpack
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
        tree.git('switch','--detach',tree.base)
        shutil.copytree(fixture.ROOT / 'modules/manager3', tree.repo / 'modules/manager3')
        self.host = tree.commit()
        self.tree = tree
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

    def package(self):
        return pack(self.pins[0],self.host,*self.pins[1:])

    def test_move_without_app(self):
        digest, wire = self.package()
        self.tree.commit('services/Manager3ReadPortV1.php')
        self.assertEqual(self.package(),(digest,wire))
        with self.assertRaises(ValueError):
            pack(self.pins[0],self.tree.git('rev-parse','HEAD'),*self.pins[1:])
        release = self.root / 'release.zip'
        release.write_bytes(wire)
        shutil.copyfile(fixture.ROOT / 'tools/manager3_runtime.py',self.root / 'offline.py')
        self.tree.doCleanups()
        self.assertFalse(self.pins[0].exists())
        subprocess.run(['python3','-I','-S','-B','offline.py','--unpack','release.zip',
            '--sha256',digest,'--output','moved'],check=True,cwd=self.root,env={'PATH':os.environ['PATH']})
        target = self.root / 'moved'
        self.assertEqual({p.name for p in target.iterdir()},{'reader','writer'})
        self.assertEqual({p.name for p in (target/'writer').iterdir()},
                         {'Manager3ReadV1.php','ViewerFile.php','Sync.php','Receiver.php'})
        for name in ['Sync.php','Receiver.php','authorities.pub','pilot.json']:
            self.assertFalse((target/'reader'/name).exists())
        self.assertFalse((target/'writer/authorities.pub').exists())
        self.assertFalse((target/'writer/pilot.json').exists())
        self.assertFalse((target/'reader/state').exists())
        self.assertIn(self.digest.encode(),(target/'reader/index.php').read_bytes())
        for member in self.bundle.iterdir():
            self.assertEqual(member.read_bytes(), (target/'reader/bundle'/member.name).read_bytes())
        with self.assertRaises(FileExistsError):
            unpack(wire,digest,target)
        output = self.root / 'invalid'
        with self.assertRaises(ValueError):
            unpack(wire+b'x',digest,output)
        for name in ['../outside','reader/bundle/runtime.json','writer/ViewerFile.php','reader/index.php']:
            other = BytesIO()
            with ZipFile(BytesIO(wire)) as source, ZipFile(other,'w') as archive:
                for info in source.infolist():
                    payload = source.read(info)
                    if info.filename == name:
                        payload = b'{}' if name.endswith('.json') else payload+b' '
                    archive.writestr(info,payload)
                if name.startswith('..'):
                    archive.writestr(name,b'x')
            with self.assertRaises(ValueError):
                unpack(other.getvalue(),sha256(other.getvalue()).hexdigest(),output)
            self.assertFalse(output.exists())
            self.assertFalse((self.root/'outside').exists())

    def start(self):
        digest,wire = self.package()
        parent = self.root / 'standalone'
        unpack(wire,digest,parent)
        self.root = parent / 'reader'
        self.bundle = self.root / 'bundle'
        issuer = parent / 'issuer'
        issuer.mkdir(mode=0o700)
        shutil.copyfile(fixture.ROOT / 'tests/support/manager3-sync.php', issuer / 'sync.php')
        self.issuer = subprocess.Popen(['php','-d','open_basedir='+str(issuer),'-d','display_errors=0',
            '-d','log_errors=1','sync.php'], cwd=issuer, text=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
            stderr=subprocess.PIPE, env={'PATH':os.environ['PATH']})
        def finish_issuer():
            _, errors = self.issuer.communicate(timeout=5)
            self.assertEqual(self.issuer.returncode,0,errors)
            self.assertNotRegex(errors,r'PHP (Warning|Notice)')
        self.addCleanup(finish_issuer)
        self.writer = parent / 'writer'
        state = self.root / 'state'
        state.mkdir(mode=0o700)
        self.set_pilot()
        self.keys = self.writer / 'authorities.pub'
        self.keys.write_bytes(self.signed())
        self.keys.chmod(0o400)
        self.receiver = ['php','-d','open_basedir='+str(self.writer)+os.pathsep+str(state),
                         '-d','allow_url_fopen=0','-d','display_errors=0','-d','log_errors=0']
        # Synthetic provisioning is deliberately outside the command receiver.
        subprocess.run(self.receiver + ['-r', """
            umask(0077);
            require 'Sync.php';
            $keys = file_get_contents('authorities.pub');
            $sync = new Manager3Sync(dirname(getcwd()).'/reader/state',substr($keys,0,32),substr($keys,32));
            $sync->enroll(7);
            $sync->enroll(8);
        """],cwd=self.writer,check=True,env={'PATH':os.environ['PATH']})
        self.send('view')
        self.token = self.send('login')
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

    def set_pilot(self,actor=7,role='manager',ttl=600):
        config = self.writer / 'pilot.json'
        config.unlink(missing_ok=True)
        config.write_text(json.dumps(dict(actor=actor,role=role,until=int(time.time())+ttl),separators=(',',':')))
        config.chmod(0o400)

    def signed(self):
        with selectors.DefaultSelector() as selector:
            selector.register(self.issuer.stdout, selectors.EVENT_READ)
            self.assertTrue(selector.select(5))
            return base64.b64decode(self.issuer.stdout.readline().strip(),validate=True)

    def receive(self,command,frame,denied):
        result = subprocess.run(self.receiver + ['Receiver.php',command],input=frame,
            capture_output=True,timeout=5,cwd=self.writer,env={'PATH':os.environ['PATH']})
        self.assertEqual(result.stderr,b'')
        self.assertEqual(result.returncode,1 if denied else 0,command)
        if denied:
            self.assertEqual(result.stdout,b'')
        elif command == 'login':
            self.assertTrue(re.fullmatch(rb'[a-f0-9]{128}\n',result.stdout))
            return result.stdout.strip().decode()
        else:
            self.assertEqual(result.stdout,b'ok\n')

    def send(self,mode,denied=False,**params):
        if mode == 'logout':
            return self.receive(mode,params['token'].encode(),denied)
        self.issuer.stdin.write(json.dumps(dict(mode=mode,**params))+'\n')
        self.issuer.stdin.flush()
        self.frame = self.signed()
        return self.receive('login' if mode=='login' else 'view',self.frame,denied)

    def test_service_files(self):
        digest, wire = self.package()
        archive = self.root / 'm3.zip'
        archive.write_bytes(wire)
        target = self.root / 'units'
        def generate(expected=digest, php='/usr/bin/php', app='/srv/app'):
            command = ['python3','-I','-S','-B',fixture.ROOT/'tools/manager3_service.py',
                '--kit',archive,'--sha256',expected,'--output',target,'--php',php,
                '--fpm','/usr/sbin/php-fpm','--app',app,'--private','/srv/private']
            return subprocess.run(command, capture_output=True, timeout=5)
        for args in [dict(expected='0'*64),dict(php='/usr/bin/php\nOther=yes'),dict(app='/srv/..'),
                     dict(app='/srv'),dict(app='/run/anytour-m3-view.sock'),dict(php='php')]:
            self.assertNotEqual(generate(**args).returncode,0)
            self.assertFalse(target.exists())
        result = generate()
        self.assertEqual(result.returncode,0,result.stderr)
        self.assertEqual(json.loads(result.stdout),{
            f.name:sha256(f.read_bytes()).hexdigest() for f in target.iterdir()})
        self.assertNotEqual(generate().returncode,0)
        prefix = '/srv/anytour-manager3/releases/'+digest
        reader = (target/'anytour-m3-reader.service').read_text()
        self.assertIn('InaccessiblePaths='+prefix+'/writer /var/lib/anytour-manager3',reader)
        self.assertIn('BindReadOnlyPaths=/var/lib/anytour-manager3/state:'+prefix+'/reader/state',reader)
        self.assertNotIn('authorities.pub', reader)
        self.assertNotIn('authorities.pub', (target/'anytour-m3-retention.service').read_text())
        self.assertIn('php_admin_value[open_basedir] = '+prefix+'/reader', (target/'pool.conf').read_text())
        self.assertEqual((target/'manager3_receive.py').read_bytes(),
                         (fixture.ROOT/'tools/manager3_receive.py').read_bytes())
        self.assertEqual(len(list(target.iterdir())),10)
        for op in ('view','login','logout'):
            name = 'anytour-m3-'+op
            sock = (target/(name+'.socket')).read_text()
            service = (target/(name+'@.service')).read_text()
            self.assertIn('SocketGroup=anytour-m3-'+('feed' if op=='view' else 'identity')+'\n',sock)
            self.assertIn('SocketMode=0660\n',sock)
            self.assertIn('StandardInput=socket\n',service)
            self.assertIn('Restart=no\n',service)
            self.assertIn('manager3_receive.py /usr/bin/php '+op+'\n',service)
            for unit in (service,sock,reader):
                self.assertIn('BindsTo=anytour-m3-retention.service\n',unit)

    def test_socket_activation(self):
        self.start()
        self.assertTrue((fixture.ROOT/'tools/manager3_receive.py').is_file())
        api, session = '/manager/manager3-read.php', dict(action='session')

        def exchange(op, data, denied=False):
            client, peer = socket.socketpair()
            command = ['python3','-I','-S','-B',fixture.ROOT/'tools/manager3_receive.py',shutil.which('php'),op]
            with client, peer, subprocess.Popen(command, stdin=peer, stdout=subprocess.PIPE,
                    stderr=subprocess.PIPE, cwd=self.writer, env={'PATH':os.environ['PATH']}) as child:
                peer.close()
                client.settimeout(8)
                client.sendall(data)
                client.shutdown(socket.SHUT_WR)
                self.assertEqual(child.communicate(timeout=9),(b'',b''))
                answer = client.recv(256,socket.MSG_WAITALL)
                self.assertEqual(child.returncode,1 if denied else 0)
                if denied:
                    self.assertEqual(answer,b'')
                elif op=='login':
                    self.assertRegex(answer,rb'^[a-f0-9]{128}\n\Z')
                    return answer.strip().decode()
                else:
                    self.assertEqual(answer,b'ok\n')

        def signed(mode, **kwargs):
            self.issuer.stdin.write(json.dumps(dict(mode=mode,**kwargs))+'\n')
            self.issuer.stdin.flush()
            return self.signed()

        exchange('logout',self.token.encode())
        self.request(api,403,session)
        exchange('view',signed('view',seq=2,actor=8),True)
        exchange('view',signed('view',seq=2,swap=True),True)
        exchange('login',signed('login',swap=True),True)
        exchange('login',b'x'*2113,True)
        exchange('enroll',b'',True)
        snapshot = signed('view',seq=2)
        exchange('view',snapshot)
        exchange('view',snapshot,True)
        assertion = signed('login')
        self.token = exchange('login',assertion)
        exchange('login',assertion,True)
        proof = json.loads(self.request(api,200,session)[0])
        self.binding = proof['binding']
        media = dict(action='attachment',csrf=proof['csrf'],conversation_id=9,
                     message_id=11,attachment=0,revision='b'*64)
        self.request(api,200,media)
        exchange('view',signed('revoke',seq=3))
        self.request(api,403,media)
        self.request(api,403,session)
        exchange('login',signed('login'),True)

    def test_private_receiver(self):
        self.start()
        login = self.frame
        self.receive('login',login,True)
        self.receive('view',login,True)
        self.receive('enroll',b'7',True)
        self.receive('login',login+b' ' * 2048,True)
        self.receive('logout',self.token.encode()+b'\n',True)
        self.keys.chmod(0o600)
        self.send('login',denied=True)
        self.keys.chmod(0o400)
        self.send('login',repeat=True)
        self.keys.rename(self.writer/'alias')
        self.keys.symlink_to('alias')
        self.send('view',seq=2,denied=True)
        self.keys.unlink()
        (self.writer/'alias').rename(self.keys)
        self.send('view',seq=2,repeat=True)

    def request(self, route, status, body=None, cookie=True, extra=None):
        headers = {'Cookie':'__Host-manager3='+self.token} if cookie else {}
        if body:
            headers.update({'Content-Type':'application/json','Sec-Fetch-Site':'same-origin','X-Manager3-Read':'1'})
            if body['action'] != 'session':
                headers['X-Manager3-Binding'] = self.binding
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

    def test_private_store(self):
        self.start()
        state = self.root / 'state'
        actor = state / (self.token[:64]+'.view')
        self.assertEqual(actor.stat().st_mode & 0o777,0o600)
        original = actor.read_bytes()
        self.assertNotIn(self.token.encode(),original)
        api = '/manager/manager3-read.php'
        session = dict(action='session')
        proof = json.loads(self.request(api,200,session)[0])
        self.binding = proof['binding']
        inbox = dict(action='inbox',csrf=proof['csrf'])
        with open(str(actor)+'.lock','rb') as lock:
            fcntl.flock(lock,fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.send('empty',seq=2,denied=True)
            self.assertEqual(actor.read_bytes(),original)
        pending = Path(str(actor)+'.new')
        pending.touch(mode=0o600)
        self.request(api,503,session)
        pending.unlink()
        actor.chmod(0o640)
        self.request(api,503,session)
        actor.chmod(0o600)
        alias = state / 'alias'
        os.link(actor,alias)
        self.request(api,503,session)
        alias.unlink()
        actor.rename(alias)
        self.request(api,503,session)
        actor.symlink_to(alias)
        self.request(api,503,session)
        actor.unlink()
        alias.rename(actor)
        actor.write_bytes(original[:-1])
        self.request(api,503,inbox)
        actor.write_bytes(b'x'+original[1:])
        self.request(api,503,session)
        actor.write_bytes(original)
        self.request(api,200,inbox)
        with open(actor,'rb') as previous:
            self.send('revoke',seq=2)
            self.assertNotEqual(os.fstat(previous.fileno()).st_ino,actor.stat().st_ino)
            self.assertEqual(previous.read(),original)
            self.request(api,403,inbox)
        self.assertNotIn(b'Synthetic',actor.read_bytes())
        self.assertNotIn(sha256(self.token.encode()).hexdigest().encode(),actor.read_bytes())

    def test_pilot_expiry(self):
        self.start()
        path = self.root / 'state' / (self.token[:64]+'.view')
        before = path.read_bytes()
        position = path.stat().st_ino
        self.receive('expire',b'7',True)
        self.receive('expire',b'',False)
        self.assertEqual(path.stat().st_ino,position)
        self.assertEqual(path.read_bytes(),before)
        self.set_pilot(ttl=4)
        self.send('view',seq=2,ttl=60,denied=True)
        self.send('view',seq=2,ttl=2)
        self.keys.rename(self.writer/'offline')
        with subprocess.Popen(self.receiver+['Receiver.php','retention'],cwd=self.writer,
                stdin=subprocess.DEVNULL,stdout=subprocess.PIPE,stderr=subprocess.PIPE,
                env={'PATH':os.environ['PATH']}) as timer:
            try:
                time.sleep(2.1)
                self.request('/manager/manager3-read.php',403,dict(action='session'))
                self.assertEqual(timer.communicate(timeout=6),(b'',b''))
                self.assertEqual(timer.returncode,0)
            finally:
                if timer.poll() is None:
                    timer.terminate()
                    timer.wait(timeout=5)
        after = path.read_bytes()
        header,body = after.split(b'\n')
        record = json.loads(header[65:])
        self.assertEqual((record['sequence'],record['generation'],record['role']),(2,1,'revoked'))
        self.assertEqual((record['sessions'],record['consumed'],body),([],[],b'[[],[]]'))
        self.assertNotIn(b'Synthetic',after)
        self.assertNotIn(base64.b64encode(b'Synthetic file'),after)
        self.assertNotIn(sha256(self.token.encode()).hexdigest().encode(),after)
        self.receive('expire',b'',False)
        self.assertEqual(path.read_bytes(),after)
        (self.writer/'offline').rename(self.keys)
        self.set_pilot()
        self.send('view',seq=3,denied=True)
        self.send('view',seq=2,generation=2,denied=True)
        self.send('view',seq=3,generation=2)
        self.request('/manager/manager3-read.php',403,dict(action='session'))
        (self.writer/'pilot.json').unlink()
        self.send('login',generation=2,denied=True)

    def test_signed_changes(self):
        self.start()
        self.send('login',repeat=True,denied=True)
        self.send('login',age=31,denied=True)
        self.send('login',swap=True,denied=True)
        self.send('login',actor=8,denied=True)
        self.send('view',seq=2,swap=True,denied=True)
        self.send('view',seq=2,role='admin',denied=True)
        for ttl in [-1,61]:
            self.send('view',seq=2,ttl=ttl,denied=True)
        for mode in ['foreign','extra','tamper','wrong-viewer','missing-file','broken-link','duplicate']:
            self.send(mode,seq=2,denied=True)
        api = '/manager/manager3-read.php'
        session = dict(action='session')
        first = json.loads(self.request(api,200,session)[0])
        self.binding = first['binding']
        query = dict(action='conversation',csrf=first['csrf'],conversation_id=9)
        media = dict(query,action='attachment',message_id=11,attachment=0,revision='b'*64)
        self.request(api,200,media)
        self.send('empty',actor=8,denied=True)
        self.set_pilot(actor=8)
        self.send('empty',actor=8)
        original = self.token
        self.token = self.send('login',actor=8)
        self.request(api,403,query)
        second = json.loads(self.request(api,200,session)[0])
        self.binding = second['binding']
        self.request(api,403,dict(media,csrf=second['csrf']))
        self.send('logout',token=self.token)
        self.request(api,403,session)
        self.set_pilot()
        self.token, self.binding = original, first['binding']
        self.request(api,200,query)
        self.send('empty',seq=3)
        self.send('view',seq=2,denied=True)
        self.request(api,403,query)
        self.request(api,403,media)
        self.request(api,403,query,extra={'X-Manager3-Transcript':'c'*64})
        self.send('view',seq=4,role='admin',generation=2,denied=True)
        self.set_pilot(role='admin')
        self.send('view',seq=4,role='admin',generation=2)
        self.request(api,403,session)
        self.send('login',denied=True)
        self.token = self.send('login',generation=2)
        self.request(api,200,session)
        self.send('view',seq=5,role='admin',generation=2,ttl=2)
        time.sleep(2.1)
        self.request(api,403,session)
        self.send('view',seq=6,role='admin',generation=2,denied=True)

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
        self.binding = json.loads(session)['binding']
        inbox = dict(action='inbox', csrf=json.loads(session)['csrf'])
        self.assertNotIn(inbox['csrf'].encode(),html)
        self.request(api,403,dict(inbox,csrf='invalid'))
        self.request(api,401,{'action':'session'},extra={'Cookie':'anytour_manager_panel=synthetic'})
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
        self.send('revoke',seq=2)
        self.send('view',repeat=True,denied=True)
        self.send('view',seq=3,denied=True)
        self.send('login',denied=True)
        self.request(page,302)
        for body in [dict(action='session'),inbox,query,media]:
            self.request(api,403,body)
        self.request(api,403,query,extra=follow)
        self.send('view',seq=3,generation=2)
        self.request(api,403,query)
        self.token = self.send('login',generation=2)
        self.request(api,403,query)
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
