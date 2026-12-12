import test from 'node:test';
import assert from 'node:assert/strict';
import {watchManagerSession, announceManagerSessionChange} from '../manager3/manager3-session.mjs';

const location = {origin:'https://example.test', href:'https://example.test/manager/?PRIVATE'};

test('native channels deliver repeated invalidations to both observers after each publisher closes',
  {timeout:3000}, async t => {
    const page = {location, BroadcastChannel};
    const observers = [1,2].map(() => new Promise(resolve => {
      const calls = [];
      const cleanup = watchManagerSession(page, (...args) => {
        calls.push(args);
        if (calls.length === 2) resolve(calls);
      });
      t.after(cleanup);
    }));
    assert.equal(announceManagerSessionChange(page), true);
    assert.equal(announceManagerSessionChange(page), true);
    assert.deepEqual(await Promise.all(observers), [[[],[]],[[],[]]]);
  });

function fixture() {
  const channels = [], messages = [];
  const page = {
    location, actorId:7, csrf:'PRIVATE', binding:'PRIVATE',
    get localStorage() { assert.fail('storage access'); },
    get sessionStorage() { assert.fail('storage access'); },
    BroadcastChannel:class {
      closed = 0;
      constructor(name) { this.name = name; channels.push(this); }
      postMessage(...args) { messages.push(args); }
      close() { this.closed++; }
    }
  };
  return {page, channels, messages};
}

test('a constant channel and null signal carry no URL, identity, token, event or user input', () => {
  const {page, channels, messages} = fixture();
  const calls = [];
  const cleanup = watchManagerSession(page, (...args) => calls.push(args));
  assert.deepEqual(messages, []);
  assert.equal(announceManagerSessionChange(page, 'PRIVATE'), true);
  assert.deepEqual(channels.map(channel => channel.name), Array(2).fill('anytour.manager.session.v1'));
  assert.deepEqual(messages, [[null]]);
  assert.deepEqual(channels.map(channel => channel.closed), [0,1]);
  const [watcher] = channels;
  watcher.onmessage({data:{actorId:7, csrf:'PRIVATE'}});
  assert.deepEqual(calls, []);
  watcher.onmessage({data:null});
  watcher.onmessageerror({data:'PRIVATE'});
  assert.deepEqual(calls, [[],[]]);
  cleanup();
});

test('cleanup is idempotent, suppresses late callbacks and permits a new observer', () => {
  const {page, channels} = fixture();
  let calls = 0;
  const cleanup = watchManagerSession(page, () => calls++);
  const {onmessage, onmessageerror} = channels[0];
  cleanup();
  cleanup();
  const again = watchManagerSession(page, () => calls++);
  onmessage({data:null});
  onmessageerror();
  assert.equal(calls, 0);
  channels[1].onmessage({data:null});
  assert.equal(calls, 1);
  again();
  assert.deepEqual(channels.map(channel => channel.closed), [1,1]);
});

test('missing support, opaque origins and constructor failures prevent observation and publication', () => {
  for (const page of [{location}, {location:{origin:'null'}, BroadcastChannel},
    {location, origin:'null', BroadcastChannel},
    {location, BroadcastChannel:class { constructor() { throw new Error('PRIVATE'); } }}]) {
    assert.throws(() => watchManagerSession(page, () => {}), {message:'manager_session_unavailable'});
    assert.equal(announceManagerSessionChange(page), false);
  }
  assert.throws(() => watchManagerSession({location,BroadcastChannel}, null), {message:'manager_session_unavailable'});
});

test('partially installed watcher and failed publisher each close their channel', () => {
  const {page, channels} = fixture();
  page.BroadcastChannel = class extends page.BroadcastChannel {
    set onmessageerror(value) { throw new Error('PRIVATE'); }
    postMessage() { throw new Error('PRIVATE'); }
  };
  assert.throws(() => watchManagerSession(page, () => {}), {message:'manager_session_unavailable'});
  assert.equal(announceManagerSessionChange(page), false);
  assert.deepEqual(channels.map(channel => channel.closed), [1,1]);
});
