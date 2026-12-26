"""Parity of the exact old and new gate on bounded deterministic cases.
Tests the actual extracted gate function, not a reconstruction; no provider I/O.
"""
import json, os, subprocess,tempfile
from pathlib import Path
PHP=os.environ.get("PHP_BIN","php")
STUBS=r'''
function hook_journal($op){return $GLOBALS['child'];}
function delivery_original_binding($row,$child,$route){if($GLOBALS['fault']==='binding')throw new RuntimeException('fixture');return [];}
function monitor_hook_max_only_refusal($tv,$h,$child,$binding){if($GLOBALS['fault']==='proof')throw new RuntimeException('fixture');return 10;}
function delivery_rechecked_max_scope($tv,$h,$child,$binding){if($GLOBALS['fault']==='proof')throw new TypeError('fixture');return 10;}
function monitor_hook_preflight_utc_time($v){return is_int($v)?$v:null;}
'''
CASES=r'''
$h=['reason'=>'unconfirmed_provider_attempt_unchanged','operation'=>'original'];
$state=['holds'=>[111=>$h]];$row=['tourvisor_hotel_id'=>111,'feed_binding'=>[]];$receipt=['collection_started_at'=>11];
$child=['posts'=>[[]]];$fault=null;
$cases=[
 ['eligible',$state,$row,$receipt,$child,null,10,null],
 ['protected_tvid',$state,['tourvisor_hotel_id'=>630,'feed_binding'=>[]],$receipt,$child,null,null,'protected_tvid'],
 ['no_hold',[],$row,$receipt,$child,null,null,'legacy_hold_missing'],
 ['other_reason',['holds'=>[111=>['reason'=>'partial_write_or_readback_unavailable','operation'=>'original']]],$row,$receipt,$child,null,null,'legacy_hold_not_eligible'],
 ['pending',$state+['pending'=>[]],$row,$receipt,$child,null,null,'existing_operation_pending'],
 ['feed_batch',$state+['feed_batch'=>[]],$row,$receipt,$child,null,null,'existing_operation_pending'],
 ['completed',$state+['completed'=>[111=>['operation'=>'original']]],$row,$receipt,$child,null,null,'original_already_completed'],
 ['invalid_binding',$state,['tourvisor_hotel_id'=>111],$receipt,$child,null,null,'hold_binding_invalid'],
 ['no_journal',$state,$row,$receipt,null,null,null,'original_journal_missing'],
 ['bad_binding',$state,$row,$receipt,$child,'binding',null,'legacy_binding_unverified'],
 ['bad_proof',$state,$row,$receipt,$child,'proof',null,'legacy_max_proof_unverified'],
 ['max_ack_eligible',$state,$row,$receipt,['posts'=>[['max_edit_ack'=>true]]],null,10,null],
 ['max_ack_bad_proof',$state,$row,$receipt,['posts'=>[['max_edit_ack'=>true]]],'proof',null,'legacy_max_proof_unverified'],
 ['same_start',$state,$row,['collection_started_at'=>10],$child,null,null,'collection_not_new_after_proof'],
 ['invalid_start',$state,$row,[],$child,null,null,'collection_not_new_after_proof'],
 ['older_start',$state,$row,['collection_started_at'=>9],$child,null,null,'collection_not_new_after_proof'],
];
$out=[];
foreach($cases as [$name,$s,$r,$w,$child,$fault,$expected,$reason]){
  $gate=null;
  $got=CALLER;
  if($got!==$expected)throw new RuntimeException('decision '.$name);
  if(CANDIDATE && $gate!==$reason)throw new RuntimeException('gate '.$name);
  $out[$name]=['decision'=>$got,'gate'=>$gate];
}
echo json_encode($out,JSON_THROW_ON_ERROR);
'''
def run(name, candidate):
    src=Path(name).read_text()
    function=src[src.index("function delivery_legacy_scope("):src.index("\nfunction delivery_distinct_observation")]
    body=CASES.replace("CALLER","delivery_legacy_scope($s,$r,$w,null,$gate)" if candidate else "delivery_legacy_scope($s,$r,$w,null)").replace("CANDIDATE","true" if candidate else "false")
    with tempfile.NamedTemporaryFile(mode="w",suffix=".php") as f:
        f.write("<?php\ndeclare(strict_types=1);\n"+STUBS+function+body);f.flush()
        return json.loads(subprocess.check_output([PHP,"-n",f.name],env=os.environ))
candidate=Path(__file__).with_name("monitor-price-delivery.php")
b=run(candidate,True)
s=candidate.read_text()
assert s.count("['hold_gate_reasons'][$tv]")==3
assert "original_operation_proof_missing" in s and "distinct_observation_missing" in s
print(json.dumps({"candidate_gate_checks":len(b),"all_passed":True,"production_writes":0},indent=2))
