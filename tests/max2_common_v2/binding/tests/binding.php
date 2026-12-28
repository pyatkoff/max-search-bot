<?php
declare(strict_types=1);
require __DIR__.'/support.php';
require_once dirname(__DIR__).'/services/Max2CommonValueBindingV2.php';
$checks=0;
function bindingCheck(bool $ok,string $label): void { global $checks; $checks++; if (!$ok) throw new RuntimeException('ASSERTION_FAILED_'.$label); }
function bindingSaved(array $f): array
{
    return ['status'=>'ADMITTED_SAVED_VALUE','subject'=>$f['subject'],
        'inquiry'=>['subject'=>$f['subject'],'journal_id'=>'103','native_message_id'=>$f['message_id'],'kind'=>'substantive_interest',
            'source_version'=>1,'verified_customer_message'=>true,'recorded_at_unix'=>$f['inquiry_recorded_at']],
        'actor_context'=>['subject'=>$f['subject'],'external_user_id'=>$f['actor'],'external_chat_id'=>'-'.$f['actor'],
            'customer_channel_id'=>'25','subject_actor_binding_sha256'=>hash('sha256','synthetic native reader binding')],
        'estimate'=>['admitted_saved_profile'=>true,'subject'=>$f['subject'],'inquiry_journal_id'=>'103','profile_id'=>'107',
            'profile_sha256'=>hash('sha256','synthetic saved profile'),'model_version'=>'saved_v1_model_readonly_in_common_v2',
            'currency'=>'RUB','value_rub'=>100,'input_cutoff_unix'=>$f['inquiry_recorded_at'],'event_unix'=>1795263620,'profile_observed_at_unix'=>1795263630]];
}
function bindingIdentity(array $saved,string $key): array
{
    return ['admitted'=>true,'subject'=>$saved['subject'],'inquiry_key'=>$key,'client_id'=>'654321',
        'basis'=>'saved_v1_identity_read_only','source_sha256'=>hash('sha256','synthetic exact saved CID')];
}
final class BindingGatewayFixture
{
    public int $lists=0; public int $rechecks=0; public ?array $original=null; public array $candidates=[];
    public bool $available=true; public bool $sameRecheck=true; public bool $complete=true;
    public function __construct(public array $f,bool $positive=true)
    {
        if ($positive) $this->candidates=[['tracker_record_id'=>'71','immutable_tuple_sha256'=>hash('sha256','synthetic exact HL9 tuple'),
            'counter_id'=>98615635,'metric_project_id'=>'1538','external_user_id'=>$f['actor'],'post_id'=>$f['pair']['publication_id'],
            'offer_id'=>$f['pair']['offer_id'],'client_id'=>'123456','early_kopeks'=>'2636','common_kopeks'=>'2636',
            'model_version'=>'max2_bootstrap_observed_value_v1','issuance_state'=>'issued_unconfirmed','recorded_at_unix'=>$f['entry_observed_at']-20]];
    }
    public function lookup(string $actor,array $context): ?array
    {
        $this->lists++; if (!$this->available) return null;
        bindingCheck($actor===$this->f['actor'] && $context['cutoff_unix']===$this->f['inquiry_recorded_at'],'wire_actor_and_cutoff');
        $r=['action'=>'list','context'=>$context,'external_user_id'=>$actor,'coverage'=>'all_exact_actor_own_early_reserves_at_observation',
            'complete_within_bound'=>$this->complete,'possible_max2_unresolved'=>!$this->complete,'own_reserve_only'=>true,
            'producer_contract_sha256'=>Max2ValueBindingPolicyV2::PRODUCER_CONTRACT_SHA256,'checked_at_unix'=>$this->f['now'],
            'blank_row_count'=>0,'candidates'=>$this->candidates,'status'=>$this->candidates===[]?'complete_empty':'complete'];
        return $this->original=['receipt'=>$r,'source_receipt_sha256'=>hash('sha256',Max2CommonFrameV2::canonical($r)),'received_at_unix'=>$this->f['now']];
    }
    public function recheck(array $original,string $record): ?array
    {
        $this->rechecks++; bindingCheck($original===$this->original && !isset($original['receipt']['candidates'][0]['binding_state']),'recheck_uses_unchanged_private_source_receipt');
        if (!$this->sameRecheck) return null;
        $candidate=$this->candidates[0]; bindingCheck($record===$candidate['tracker_record_id'],'exact_record_recheck');
        $r=['action'=>'recheck','status'=>'match','coverage'=>'exact_selected_record_only','candidates'=>[$candidate],'checked_at_unix'=>$this->f['now']];
        return ['receipt'=>$r,'source_receipt_sha256'=>hash('sha256',Max2CommonFrameV2::canonical($r)),'received_at_unix'=>$this->f['now']];
    }
}
final class BindingClaimFixture
{
    public string $state='unbound'; public int $calls=0;
    public function receiptClaim(string $record,string $key): array
    {
        $this->calls++; return ['status'=>'OBSERVED','binding_state'=>$this->state,'bound_inquiry_key'=>$this->state==='same_inquiry'?$key:hash('sha256','another inquiry')];
    }
}
function bindingSetup(bool $entry=true): array
{
    $db=v2BindingTestDb();$f=v2BindingFixture($db,$entry);
    if ($entry) bindingCheck(v2BindingCaptureEntry($db,$f)['status']==='CAPTURED','fixture_entry_capture');
    bindingCheck(v2BindingCaptureMessage($db,$f)['status']==='CAPTURED','fixture_message_capture');
    $saved=bindingSaved($f);$gateway=new BindingGatewayFixture($f);$claims=new BindingClaimFixture();
    $binder=new Max2CommonValueBindingV2($db,$f['map_file'],'bindingIdentity');
    return [$db,$f,$saved,$gateway,$claims,$binder];
}
function bindingProject(array $set): array { [$db,$f,$saved,$gateway,$claims,$binder]=$set;return $binder->project($saved,$f['activation'],$gateway,$claims,$f['now']); }

require_once v2BindingTestPackage('ledger').'/tests/schema.php';
require_once dirname(__DIR__).'/services/Max2CommonValueRepositoryV2.php';
require_once dirname(__DIR__).'/services/Max2ValueLookupRepositoryV2.php';
// Only synthetic evidence in SQLite. An organic catalog start and a missing
// reserve must never fall back to the full legacy no-early-reserve amount.
function catalogSetup(string $offer='max_228', bool $organic=false, bool $post=false): array
{
    $db=v2BindingTestDb(); $f=v2BindingFixture($db,$post);
    if ($post) bindingCheck(v2BindingCaptureEntry($db,$f)['status']==='CAPTURED','catalog_parallel_post');
    // Exact read-only tuple parser, without tracker DB or network transport.
    $tuple=['71',$f['actor'],'123456','1576','1538',null,$offer,gmdate('Y-m-d H:i:s',$f['entry_observed_at']-20),
        'n2'.str_repeat('c',30),'2636','2636',Max2ValueLookupProtocolV2::MODEL,'issued_unconfirmed','12345678','715826790'];
    $parse=new ReflectionMethod(Max2ValueLookupRepositoryV2::class,'candidate');
    $candidate=$parse->invoke(null,$tuple,$f['actor'],$f['now']);
    $click=$organic ? null : $candidate['click_digest'];
    $q=$db->prepare('INSERT INTO max2_catalog_entries VALUES(77,?,?,29,25,?,?,?)');
    if (!$organic) {
        $db->exec("INSERT INTO conversations VALUES(30,'anytour','max',18,26,'-92',0)");
        $db->prepare("INSERT INTO max2_catalog_entries VALUES(76,?,?,30,26,'92',?,?)")
            ->execute([hash('sha256','forwarded marker'),$click,$offer,gmdate('Y-m-d H:i:s',$f['entry_observed_at']-1)]);
    }
    $q->execute([hash('sha256','synthetic catalog webhook'),$click,$f['actor'],$offer,gmdate('Y-m-d H:i:s',$f['entry_observed_at'])]);
    bindingCheck(v2BindingCaptureMessage($db,$f)['status']==='CAPTURED','catalog_message_capture');
    $g=new BindingGatewayFixture($f);
    $g->candidates=[$candidate];
    return [$db,$f,bindingSaved($f),$g,new BindingClaimFixture(),new Max2CommonValueBindingV2($db,$f['map_file'],'bindingIdentity')];
}
foreach ([false,true] as $organic) {
    $cat=catalogSetup('max_228',$organic); $cat[3]->candidates=[];
    bindingCheck(bindingProject($cat)['status']==='HOLD'&&$cat[3]->rechecks===0,'no_catalog_without_early_reserve');
}
$cat=catalogSetup();
$cat[0]->exec("UPDATE max2_catalog_entries SET customer_channel_id=26 WHERE id=77");
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_channel_changed');
$cat=catalogSetup();$cat[3]->available=false;
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_reader_down');
$cat=catalogSetup();$cat[3]->complete=false;
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_reader_incomplete');
$cat=catalogSetup(); $cat[0]->prepare("INSERT INTO max2_catalog_entries VALUES(78,?,NULL,29,25,'91','max_516',?)")
    ->execute([hash('sha256','parallel organic'),gmdate('Y-m-d H:i:s',$cat[1]['entry_observed_at'])]);
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_history_changed');
$cat=catalogSetup();$cat[3]=new BindingGatewayFixture($cat[1],true);
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_never_uses_post_candidate');
$legacy=bindingSetup();$legacy[3]=catalogSetup()[3];
bindingCheck(bindingProject($legacy)['status']==='HOLD','post_never_uses_catalog_candidate');
foreach([228,516,877,1554,1654,2077,3726,3737] as $tvid) {
    $cat=catalogSetup('max_'.$tvid); $projected=bindingProject($cat); $b=$projected['binding']??[];
    bindingCheck($projected['status']==='READY' && $b['status']==='UNIQUE_OBSERVED_MAX2'
        && $b['entry_kind']==='hotel_catalog' && $b['offer_id']==='max_'.$tvid
        && $b['publication_id']===null && $b['version_id']===null && $b['entry_id']===null
        && $b['initial_common_kopeks']===2636 && $b['catalog_entry_id']==='77'
        && $cat[3]->rechecks===1 && $cat[4]->calls===1,'catalog_admitted_'.$tvid);
    $catalogDb=$cat[0];
    ledgerMemorySchema($catalogDb);
    $activation=$cat[1]['activation']+['version'=>1,'producer_contract_sha256'=>Max2ValueBindingPolicyV2::PRODUCER_CONTRACT_SHA256];
    $ledger=new Max2CommonValueRepositoryV2($catalogDb,$activation,true);
    $args=[$b,$projected['estimate'],$projected['identity'],$projected['recheck'],$cat[1]['now']];
    foreach ([['publication_id'=>'1'],['catalog_entry_id'=>'9'],['click_digest'=>hash('sha256','wrong')],
        ['catalog_entry_key'=>hash('sha256','wrong')],['catalog_created_at'=>1795263499]] as $wrong) {
        $invalid=$args; $invalid[0]=$wrong+$args[0];
        bindingCheck($ledger->reserve(...$invalid)['status']==='HOLD','catalog_revalidate_ledger');
    }
    $withoutReceipt=$args; unset($withoutReceipt[3]['click_digest']);
    bindingCheck($ledger->reserve(...$withoutReceipt)['status']==='HOLD'
        && (int)$catalogDb->query('SELECT COUNT(*) FROM max2_common_value_accounts_v2')->fetchColumn()===0,'catalog_no_reserve_after_conflict');
    $result=$ledger->reserve(...$args);
    bindingCheck($result['status']==='RESERVED' && $result['delta_kopeks']===7364 && !$result['delivery_permitted'],'catalog_delta_no_delivery');
    bindingCheck($ledger->reserve(...$args)['status']==='ALREADY_RECORDED','catalog_deduplicated');
    $stored=$catalogDb->query('SELECT entry_id,publication_id,version_id,offer_id,tracker_record_id FROM max2_common_value_accounts_v2')->fetch(PDO::FETCH_ASSOC);
    bindingCheck($stored===['entry_id'=>null,'publication_id'=>null,'version_id'=>null,'offer_id'=>'max_'.$tvid,'tracker_record_id'=>'71'],
        'catalog_no_post_identifiers');
    $catalogDb->exec('DELETE FROM max2_catalog_entries');
    bindingCheck($ledger->reserve(...$args)['status']==='HOLD','catalog_revalidate_current_journal');

}
foreach (['post_id'=>'53','entry_kind'=>'channel_post','offer_id'=>'max_516','external_user_id'=>'92',
    'click_digest'=>hash('sha256','wrong'),'recorded_at_unix'=>1795263510] as $key=>$wrong) {
    $cat=catalogSetup(); $cat[3]->candidates[0][$key]=$wrong;
    bindingCheck(bindingProject($cat)['status']==='HOLD'&&$cat[3]->rechecks===0,'catalog_wrong_'.$key);
}
$cat=catalogSetup();$cat[3]->sameRecheck=false;
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_recheck_unavailable');
$cat=catalogSetup();$cat[4]->state='other_inquiry';
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_prior_claim');
$cat=catalogSetup();$cat[3]->candidates[]=$cat[3]->candidates[0];
bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_ambiguous_receipt');
$cat=catalogSetup('max_228',false,true);
bindingCheck(bindingProject($cat)['status']==='HOLD','mixed_catalog_and_post_held');
$cat=catalogSetup('max_228',true);
bindingCheck(bindingProject($cat)['status']==='HOLD','organic_never_paid');
foreach(["UPDATE max2_catalog_entries SET offer_id='max_516'","UPDATE max2_catalog_entries SET external_user_id='93' WHERE id=77",
 "UPDATE max2_catalog_entries SET click_digest=NULL","DELETE FROM max2_catalog_entries"] as $change) {
    $cat=catalogSetup(); $cat[0]->exec($change);
    bindingCheck(bindingProject($cat)['status']==='HOLD','catalog_mutated_evidence');
}

$set=bindingSetup();$out=bindingProject($set);
bindingCheck($out['status']==='READY' && $out['binding']['status']==='UNIQUE_OBSERVED_MAX2'
    && $out['binding']['initial_common_kopeks']===2636 && $out['identity']['client_id']==='123456'
    && $out['identity']['basis']==='bound_max2_receipt' && $set[3]->lists===1 && $set[3]->rechecks===1,'unique_receipt_exact_inquiry_ready');
// Read all exact pairs through the production evidence reader. Legacy digests must
// be byte-identical to the signed 1,055-row projection even with the supplement.
$db=v2BindingTestDb();
$f=v2BindingFixture($db);
$extraPath=dirname($f['map_file']).'/supplement-v267.json';
$extra=json_decode(file_get_contents($extraPath),true,16,JSON_THROW_ON_ERROR);
bindingCheck(hash_file('sha256',$extraPath)===Max2CommonEntryEvidenceV2::SUPPLEMENT_SHA256
    && count($extra['bindings_by_post_id'])===267,'supplement_pin_and_size');
$thirdPath=dirname($f['map_file']).'/supplement-v190.json';
$third=json_decode(file_get_contents($thirdPath),true,16,JSON_THROW_ON_ERROR);
bindingCheck(hash_file('sha256',$thirdPath)===Max2CommonEntryEvidenceV2::SUPPLEMENT_190_SHA256
    && count($third['bindings_by_post_id'])===190,'supplement190_pin_and_size');
$reader=new Max2CommonEntryEvidenceV2($db,$f['map_file']);
$seen=[];
foreach ([Max2CommonEntryEvidenceV2::MAP_SHA256=>$f['map'],Max2CommonEntryEvidenceV2::SUPPLEMENT_SHA256=>$extra,Max2CommonEntryEvidenceV2::SUPPLEMENT_190_SHA256=>$third] as $pin=>$table) {
    foreach ($table['bindings_by_post_id'] as $id=>$row) {
        $pub=(string)$id;
        bindingCheck($pub===$row['post_id'] && $pub===$row['publication_id'] && $row['offer_id']==='max_'.$row['hotel_id']
            && $row['alias']==='h1_'.substr(hash('sha256','anytour|'.$row['offer_id'].'|'.$row['post_url']),0,32),'exact_public_pair');
        foreach (['post_id','post_url','alias','offer_id'] as $field) {
            bindingCheck(!isset($seen[$field][$row[$field]]),'public_pair_not_shadowed');
            $seen[$field][$row[$field]]=true;
        }
        $snapshot=json_encode(['post_url'=>$row['post_url']],JSON_THROW_ON_ERROR);
        $db->prepare('UPDATE post_publications SET id=?')->execute([$pub]);
        $db->prepare('UPDATE post_versions SET publication_id=?,snapshot_json=?')->execute([$pub,$snapshot]);
        $db->prepare('UPDATE post_entries SET publication_id=?')->execute([$pub]);
        $e=$reader->read('41','29',$f['actor'],$f['event_key']);
        $expected=hash('sha256',json_encode(['version'=>1,'map_sha256'=>$pin,'pair'=>$row,'entry_id'=>'41',
            'entry_key'=>$f['entry_key'],'version_id'=>'59','snapshot_sha256'=>hash('sha256',$snapshot)],JSON_THROW_ON_ERROR));
        bindingCheck(($e['pair_mapping_sha256']??null)===$expected && $e['map_sha256']===$pin
            && $e['offer_id']===$row['offer_id'] && $e['publication_id']===$pub,'pair_digest_pinned_to_own_map');
    }
    bindingCheck(Max2CommonEntryEvidenceV2::publicBinding($pub)===$row,'public_coordinates_only');
}
bindingCheck(Max2CommonEntryEvidenceV2::publicBinding('01')===null
    && Max2CommonEntryEvidenceV2::publicBinding('9999999999999999')===null,'no_public_fallback');
$dir=sys_get_temp_dir().'/supplement-test-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
$primary=$dir.'/canonical-map-v1055.json';
$second=$dir.'/supplement-v267.json';
try {
    copy($f['map_file'],$primary);
    foreach ([[$extraPath,$extra],[$thirdPath,$third]] as [$input,$table]) {
        $second=$dir.'/'.basename($input);
        $lastPair=end($table['bindings_by_post_id']);
        $lastPub=$lastPair['publication_id'];
        $snapshot=json_encode(['post_url'=>$lastPair['post_url']],JSON_THROW_ON_ERROR);
        $db->prepare('UPDATE post_publications SET id=?')->execute([$lastPub]);
        $db->prepare('UPDATE post_versions SET publication_id=?,snapshot_json=?')->execute([$lastPub,$snapshot]);
        $db->prepare('UPDATE post_entries SET publication_id=?')->execute([$lastPub]);
        foreach (['missing','changed','symlink'] as $failure) {
            if ($failure==='changed') file_put_contents($second,file_get_contents($input)." ");
            if ($failure==='symlink') symlink(realpath($input),$second);
            $incomplete=new Max2CommonEntryEvidenceV2($db,$primary);
            bindingCheck($incomplete->read('41','29',$f['actor'],$f['event_key'])===null,'bad_supplement_never_accepted');
            $other=v2BindingTestDb();$first=v2BindingFixture($other);
            $legacy=(new Max2CommonEntryEvidenceV2($other,$primary))->read('41','29',$first['actor'],$first['event_key']);
            bindingCheck($legacy['map_sha256']===Max2CommonEntryEvidenceV2::MAP_SHA256,'legacy_intact_without_supplement');
            if (is_link($second)||is_file($second)) unlink($second);
        }
    }
} finally {
    if (is_link($second)||is_file($second)) unlink($second);
    if (is_file($primary)) unlink($primary);
    rmdir($dir);
}
$f['pair']=$row;
$f['resolved']['publication_id']=$pub;
bindingCheck(v2BindingCaptureEntry($db,$f)['status']==='CAPTURED'
    && v2BindingCaptureEntry($db,$f)['status']==='ALREADY_CAPTURED','new_pair_observed_once');
bindingCheck(v2BindingCaptureMessage($db,$f)['status']==='CAPTURED','new_pair_message_capture');
$added=[$db,$f,bindingSaved($f),new BindingGatewayFixture($f),new BindingClaimFixture(),
    new Max2CommonValueBindingV2($db,$f['map_file'],'bindingIdentity')];
$linked=bindingProject($added);
bindingCheck($linked['status']==='READY' && $linked['binding']['initial_common_kopeks']===2636
    && $linked['binding']['offer_id']===$row['offer_id'] && $added[3]->rechecks===1,'new_pair_only_after_exact_receipt');
$added[3]->candidates[0]['post_id']=$set[1]['pair']['publication_id'];
bindingCheck(bindingProject($added)['reason']==='MAX2_RECEIPT_CONFLICT','same_hotel_other_publication_held');

// The binding is read-only; only fixture capture wrote its own private frames.
bindingCheck((int)$set[0]->query('SELECT COUNT(*) FROM max2_common_entry_frames_v2')->fetchColumn()===2,'binding_does_not_write_capture_or_old_state');
$set[4]->state='same_inquiry';bindingCheck(bindingProject($set)['status']==='READY','same_inquiry_claim_can_extend_value');
$set[4]->state='other_inquiry';bindingCheck(bindingProject($set)['reason']==='MAX2_RECEIPT_ALREADY_BOUND_ELSEWHERE','other_inquiry_claim_held');

$set=bindingSetup(false);$set[3]=new BindingGatewayFixture($set[1],false);$out=bindingProject($set);
bindingCheck($out['status']==='READY' && $out['binding']['status']==='PROVEN_NO_NEW_EARLY_RESERVE'
    && $out['binding']['initial_common_kopeks']===0 && $out['identity']['client_id']==='654321' && $set[3]->rechecks===0,'complete_empty_ordinary_message_needs_no_hotel');
$set[3]->complete=false;bindingCheck(bindingProject($set)['status']==='HOLD','incomplete_zero_is_not_absence');
$set[3]->complete=true;$set[3]->available=false;bindingCheck(bindingProject($set)['reason']==='OWN_EARLY_LOOKUP_UNAVAILABLE','unavailable_zero_is_not_absence');

$set=bindingSetup();$extra=$set[3]->candidates[0];$extra['tracker_record_id']='72';$set[3]->candidates[]=$extra;
bindingCheck(bindingProject($set)['reason']==='POSSIBLE_MAX2_AMBIGUOUS' && $set[3]->rechecks===0,'multiple_receipts_never_select_latest');
$set=bindingSetup();$set[3]->candidates[0]['recorded_at_unix']=$set[1]['inquiry_recorded_at']+1;
bindingCheck(bindingProject($set)['reason']==='RECEIPT_AFTER_INQUIRY','later_launch_does_not_rebind_prior_inquiry');
$set=bindingSetup();$set[3]->candidates[0]['offer_id']='max_999999';
bindingCheck(bindingProject($set)['reason']==='MAX2_RECEIPT_CONFLICT','wrong_offer_held');
$set=bindingSetup();$set[3]->sameRecheck=false;
bindingCheck(bindingProject($set)['reason']==='EXACT_EARLY_RECHECK_UNAVAILABLE','failed_point_recheck_held');

$db=v2BindingTestDb();$f=v2BindingFixture($db);v2BindingCaptureEntry($db,$f);$second=v2BindingAddEntry($db,$f);v2BindingCaptureEntry($db,$second);v2BindingCaptureMessage($db,$f);
$g=new BindingGatewayFixture($f);$claims=new BindingClaimFixture();$binder=new Max2CommonValueBindingV2($db,$f['map_file'],'bindingIdentity');
bindingCheck($binder->project(bindingSaved($f),$f['activation'],$g,$claims,$f['now'])['reason']==='EXACT_INQUIRY_ENTRY_UNPROVED','multiple_entries_do_not_choose_latest_hotel');

$set=bindingSetup();$set[0]->exec("UPDATE post_versions SET snapshot_json='{\"post_url\":\"https://max.ru/wrong\"}'");
bindingCheck(bindingProject($set)['reason']==='IMMUTABLE_PUBLICATION_PAIR_CHANGED','changed_entry_snapshot_held');
$set=bindingSetup();$set[0]->exec("UPDATE messages SET external_message_id='mid.Other'");
bindingCheck(bindingProject($set)['reason']==='INQUIRY_NATIVE_FRAME_CHANGED','changed_native_message_held');
$set=bindingSetup();$set[0]->exec("UPDATE messages SET sender_id='92'");
bindingCheck(bindingProject($set)['reason']==='INQUIRY_NATIVE_FRAME_CHANGED','changed_native_actor_held');
foreach (['before_inquiry'=>1795263599,'after_saved_profile'=>1795263631,'capture_lag'=>1795263901] as $clockCase=>$at) {
    $set=bindingSetup(); $row=v2BindingFrameRow($set[0],null); $frame=json_decode($row['frame_json'],true,32,JSON_THROW_ON_ERROR);
    $frame['observed_at_unix']=$at;$json=Max2CommonFrameV2::canonical($frame);
    $set[0]->prepare('UPDATE max2_common_entry_frames_v2 SET observed_at_unix=?,frame_json=?,frame_sha256=? WHERE frame_key=?')->execute([$at,$json,hash('sha256',$json),$row['frame_key']]);
    if ($clockCase==='capture_lag') { $set[2]['estimate']['profile_observed_at_unix']=1795264000;$set[1]['now']=1795264100; }
    bindingCheck(bindingProject($set)['reason']==='AUTHENTICATED_INQUIRY_FRAME_CONFLICT' && $set[3]->lists===0,'capture_clock_'.$clockCase);
}
$set=bindingSetup();$row=v2BindingFrameRow($set[0],null);$decoded=json_decode($row['frame_json'],true,32,JSON_THROW_ON_ERROR);
$decoded=array_reverse($decoded,true);$formatted=json_encode($decoded,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
$set[0]->prepare('UPDATE max2_common_entry_frames_v2 SET frame_json=? WHERE frame_key=?')->execute([$formatted,$row['frame_key']]);
bindingCheck(bindingProject($set)['status']==='READY','storage_key_order_and_spaces_preserve_canonical_digest');
$decoded['actor']['external_user_id']='92';$set[0]->prepare('UPDATE max2_common_entry_frames_v2 SET frame_json=? WHERE frame_key=?')->execute([json_encode($decoded,JSON_THROW_ON_ERROR),$row['frame_key']]);
bindingCheck(bindingProject($set)['reason']==='AUTHENTICATED_INQUIRY_FRAME_MISSING','altered_frame_rejected');

$set=bindingSetup(false);$set[2]['subject']['platform']='telegram';$set[2]['inquiry']['subject']=$set[2]['subject'];$set[2]['estimate']['subject']=$set[2]['subject'];
bindingCheck(bindingProject($set)['reason']==='CROSS_CHANNEL_EARLY_RESERVE_UNRESOLVED','telegram_linked_max_not_assumed_zero');
$set[0]->exec("UPDATE customer_channels SET channel='telegram',external_chat_id='91'");$out=bindingProject($set);
bindingCheck($out['status']==='READY' && $out['binding']['initial_common_kopeks']===0 && $set[3]->lists===0,'separate_native_telegram_identity_full_common_value');
echo 'PASS ',$checks," synthetic exact inquiry-binding assertions; no native DB, HTTP auth success or provider calls\n";
