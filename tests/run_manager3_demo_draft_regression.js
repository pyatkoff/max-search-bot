'use strict';
// Actual shipped script in a synthetic DOM harness. This is not browser/ACL evidence.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const script=fs.readFileSync(path.join(__dirname,'../manager3/assets/manager3.js'),'utf8');
function fixture({wide=false}={}){
  function element(dataset={}){
    const events=new Map(),attrs=new Map();
    return {dataset,value:'',selectionStart:0,selectionEnd:0,selectionDirection:'none',hidden:false,
      setAttribute(k,v){attrs.set(k,v)},getAttribute(k){return attrs.get(k)},removeAttribute(k){attrs.delete(k)},
      addEventListener(k,f){events.set(k,f)},fire(k,event={}){events.get(k)?.(event)},
      setSelectionRange(start,end,direction){Object.assign(this,{selectionStart:start,selectionEnd:end,selectionDirection:direction})},
      focus(){this.focused=true},contains(){return false}};
  }
  const body=element({view:'dialogues',mobile:'list'});body.classList={contains:k=>k==='manager3'};
  const threads=['0','1','2'].map(demoThread=>element({demoThread}));
  for(const thread of threads)thread.getClientRects=()=>body.dataset.mobile==='chat'?[]:[{}];
  threads[0].setAttribute('aria-pressed','true');
  const buttons=['dialogues','ideas'].map(view=>element({view}));
  const panels=['dialogues','ideas'].map(panel=>element({panel}));
  const editor=element(),menu=element(),back=element(),scroller=element();
  const threadList=element(),chat=element();
  threadList.getClientRects=()=>wide||body.dataset.mobile==='list'?[{}]:[];
  chat.contains=target=>[editor,back,scroller].includes(target);
  let transcriptTop=0;
  scroller.scrollHeight=180;
  Object.defineProperties(scroller,{
    clientHeight:{get:()=>body.dataset.view==='dialogues'&&body.dataset.mobile==='chat'?100:0},
    scrollTop:{
      get:()=>scroller.clientHeight?transcriptTop:0,
      set:value=>{if(scroller.clientHeight)transcriptTop=Math.min(value,scroller.scrollHeight-scroller.clientHeight)}
    }
  });
  const ids={'m3-demo-draft':editor};
  for(const id of ['m3-chat-avatar','m3-chat-name','m3-chat-channel','m3-msg-in','m3-msg-out','m3-msg-last'])ids[id]=element();
  const win=element(),storageWrites=[],navigations=[];
  const documentEvents=element();
  const document={body,documentElement:element(),querySelector:s=>({'.m3-menu':menu,'.m3-list':threadList,'.m3-chat':chat,'.m3-messages':scroller,'.m3-back':back}[s]),
    querySelectorAll:s=>({'input[name=theme]':[],'.m3-nav button':buttons,'[data-panel]':panels,'[data-demo-thread]':threads}[s]),
    getElementById:id=>ids[id],addEventListener:documentEvents.addEventListener,fire:documentEvents.fire};
  const context={document,localStorage:{getItem:()=>null,setItem:(...args)=>storageWrites.push(args)},
    history:{replaceState(){}},location:{pathname:'/manager3/',replace:v=>navigations.push(v)},
    addEventListener:win.addEventListener,fetch:()=>assert.fail('network call')};
  vm.runInNewContext(script,context,{filename:'manager3.js'});
  return {editor,threads,buttons,panels,body,back,scroller,document,win,storageWrites,navigations,ids};
}
const f=fixture(),{editor,threads,buttons,body,back,win,storageWrites,navigations,ids}=f;
let n=0;
function check(label,fn){fn();n++;console.log('PASS '+label)}
check('initial draft is empty',()=>assert.equal(editor.value,''));
editor.value='Привет, турист!';editor.setSelectionRange(2,7,'backward');
threads[1].fire('click');
check('second dialogue starts empty',()=>{assert.equal(editor.value,'');assert.equal(ids['m3-chat-name'].textContent,'Александр')});
editor.value='Второй текст\nСтрока';editor.setSelectionRange(3,3,'none');
threads[0].fire('click');
check('first dialogue restores exact text and selection',()=>assert.deepEqual([editor.value,editor.selectionStart,editor.selectionEnd,editor.selectionDirection],['Привет, турист!',2,7,'backward']));
threads[0].fire('click');
check('same dialogue does not overwrite selection',()=>assert.equal(editor.selectionStart,2));
buttons[1].fire('click');buttons[0].fire('click');
check('ideas navigation preserves draft',()=>{assert.equal(body.dataset.view,'dialogues');assert.equal(editor.value,'Привет, турист!')});
back.fire('click');threads[0].fire('click');
check('mobile back and reopen preserves draft and keeps focus on the heading',()=>{
  assert.equal(editor.value,'Привет, турист!');
  assert.equal(editor.focused,undefined);
  assert.equal(ids['m3-chat-name'].focused,true);
  assert.equal(body.dataset.mobile,'chat');
});
threads[1].fire('click');
check('second draft has isolated multiline text and caret',()=>assert.deepEqual([editor.value,editor.selectionStart],['Второй текст\nСтрока',3]));
threads[2].fire('click');
check('third dialogue does not inherit text',()=>assert.equal(editor.value,''));
threads[0].fire('click');editor.value='';threads[1].fire('click');threads[0].fire('click');
check('deletion does not resurrect previous draft',()=>assert.equal(editor.value,''));
check('no draft storage writes',()=>assert.deepEqual(storageWrites,[]));
win.fire('pagehide');win.fire('pageshow',{persisted:true});
check('leaving page clears draft and requires fresh admission on BFCache restore',()=>{assert.equal(editor.value,'');assert.deepEqual(navigations,['/manager/manager3-preview.php']);threads[1].fire('click');assert.equal(editor.value,'')});
check('new page starts empty',()=>assert.equal(fixture().editor.value,''));
check('editing the default dialogue makes it the compact pane until Back',()=>{
  const {editor,body,back}=fixture();
  assert.equal(body.dataset.mobile,'list');
  editor.fire('focus');
  assert.equal(body.dataset.mobile,'chat');
  back.fire('click');
  assert.equal(body.dataset.mobile,'list');
});
check('wide focus outside the chat undoes only the editor-induced pane choice',()=>{
  const {editor,body,threads,scroller,document}=fixture({wide:true});
  editor.fire('focus');
  document.fire('focusin',{target:scroller});
  assert.equal(body.dataset.mobile,'chat');
  document.fire('focusin',{target:threads[1]});
  assert.equal(body.dataset.mobile,'list');
  threads[1].fire('click');
  editor.fire('focus');
  document.fire('focusin',{target:threads[0]});
  assert.equal(body.dataset.mobile,'chat');
});
check('focus restores the saved selection after an unfocused native reset and another switch',()=>{
  const {editor,threads}=fixture();
  editor.value='Привет, турист!';
  editor.setSelectionRange(2,7,'backward');
  threads[1].fire('click');
  threads[0].fire('click');
  editor.setSelectionRange(0,0,'none');
  threads[2].fire('click');
  threads[0].fire('click');
  editor.setSelectionRange(0,0,'none');
  editor.fire('focus');
  assert.deepEqual([editor.selectionStart,editor.selectionEnd,editor.selectionDirection],[2,7,'backward']);
  editor.setSelectionRange(4,4,'none');
  threads[1].fire('click');
  threads[0].fire('click');
  editor.setSelectionRange(0,0,'none');
  editor.fire('focus');
  assert.equal(editor.selectionStart,4);
});
check('releasing Tab restores a range reset after focus and does not override later edits',()=>{
  const {editor,threads}=fixture();
  editor.value='Привет, турист!';
  editor.setSelectionRange(2,7,'backward');
  threads[1].fire('click');
  threads[0].fire('click');
  editor.fire('focus');
  editor.setSelectionRange(0,0,'none');
  editor.fire('keyup',{key:'Tab'});
  assert.deepEqual([editor.selectionStart,editor.selectionEnd,editor.selectionDirection],[2,7,'backward']);
  threads[1].fire('click');
  threads[0].fire('click');
  editor.fire('focus');
  editor.fire('keydown',{key:'ArrowRight'});
  editor.setSelectionRange(7,7,'none');
  editor.fire('keyup',{key:'Tab'});
  assert.equal(editor.selectionStart,7);
});
check('pointer placement replaces a pending selection before focus and while Tab is held',()=>{
  const {editor,threads}=fixture();
  editor.value='0123456789';
  for(const tabHeld of [false,true]){
    editor.setSelectionRange(4,5,'backward');
    threads[1].fire('click');
    threads[0].fire('click');
    if(tabHeld)editor.fire('focus');
    editor.fire('pointerdown');
    editor.setSelectionRange(10,10,'none');
    if(tabHeld)editor.fire('keyup',{key:'Tab'});
    else editor.fire('focus');
    assert.deepEqual([editor.selectionStart,editor.selectionEnd],[10,10]);
  }
});
check('reading position is separate for each thread and survives the mobile list and Ideas',()=>{
  const {threads,buttons,back,scroller}=fixture();
  threads[0].fire('click');
  assert.equal(scroller.scrollTop,80);
  scroller.scrollTop=23;
  back.fire('click');
  threads[1].fire('click');
  assert.equal(scroller.scrollTop,80);
  scroller.scrollTop=44;
  back.fire('click');
  threads[0].fire('click');
  assert.equal(scroller.scrollTop,23);
  buttons[1].fire('click');
  buttons[0].fire('click');
  assert.equal(scroller.scrollTop,23);
  back.fire('click');
  threads[1].fire('click');
  assert.equal(scroller.scrollTop,44);
});
console.log(n+' synthetic draft checks passed');
