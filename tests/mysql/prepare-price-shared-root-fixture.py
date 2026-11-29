"""Prepare the exact already-tested native editor fixture for split roots.

Only the fixture's path/lock setup changes. The actual editor module, APP
runtime, guards, native MySQL database and original assertions do not.
"""
import hashlib
from pathlib import Path
import sys

src, dest = map(Path, sys.argv[1:])
raw = src.read_bytes()
if hashlib.sha1(b"blob "+str(len(raw)).encode()+b"\0"+raw).hexdigest() != "30c4d876d85aa706e86d90ba4a0b52c4f803e9e2":
    raise RuntimeError("reviewed native fixture bytes changed")
s = raw.decode()


def once(old, new):
    global s
    if s.count(old) != 1:
        raise RuntimeError("fixture anchor changed")
    s = s.replace(old,new,1)


once("count($argv)!==4", "count($argv)!==5")
once("[$self,$original,$ops,$app]=$argv;", """[$self,$original,$ops,$app,$shared]=$argv;
if(realpath($shared)!==$shared||!is_dir($shared)||$shared===$app
    ||str_starts_with($shared,$app.'/')||str_starts_with($app,$shared.'/')
    ||getcwd()!==$shared)throw new RuntimeException('separate_shared_root_required');""")
once("ini_get('open_basedir')!==$app", "ini_get('open_basedir')!==$app.PATH_SEPARATOR.$shared")
once("global $price,$payload,$text,$priorGate,$registry,$peer,$configs,$nativeChannels,$app;",
     "global $price,$payload,$text,$priorGate,$registry,$peer,$configs,$nativeChannels,$shared;")
once("""    $journalPath=tempnam($app.'/tests/mysql','caption-journal-');
    need(is_string($journalPath)&&str_starts_with($journalPath,$app.'/tests/mysql/'),'fixture_temp_path');""",
     """    $journalPath=$shared.'/receipt-'.$platform.'-'.$serial.'.jsonl';
    need(!file_exists($journalPath)&&!is_link($journalPath),'fixture_journal_must_be_new');""")
once("""$lock=fopen($journalPath,'c+');need(is_resource($lock)&&flock($lock,LOCK_EX|LOCK_NB),'fixture_lock_failed');""",
     """$lock=fopen($journalPath,'x+');need(is_resource($lock)&&flock($lock,LOCK_EX|LOCK_NB),'fixture_lock_failed');
    $inode=fstat($lock);$second=fopen($journalPath,'r');
    need(is_resource($second)&&!flock($second,LOCK_EX|LOCK_NB),'second_writer_not_blocked');
    fclose($second);""")
once("""    flock($lock,LOCK_UN);fclose($lock);unlink($journalPath);return $result;""",
     """    $after=fstat($lock);need($after['ino']===$inode['ino']&&$after['dev']===$inode['dev'],'journal_inode_changed');
    rewind($lock);$persisted=stream_get_contents($lock);
    flock($lock,LOCK_UN);fclose($lock);
    $again=fopen($journalPath,'r');need(is_resource($again)&&flock($again,LOCK_SH|LOCK_NB),'journal_readback_failed');
    $stat=fstat($again);need($stat['ino']===$inode['ino']&&$stat['dev']===$inode['dev']
        &&stream_get_contents($again)===$persisted,'shared_journal_changed');
    flock($again,LOCK_UN);fclose($again);return $result;""")
once("echo 'PRICE_NATIVE_EDITOR_LOOP_OK checks='", "echo 'PRICE_NATIVE_EDITOR_SHARED_ROOT_OK checks='")
dest.write_text(s)
