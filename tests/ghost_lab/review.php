<?php
declare(strict_types=1);

use GhostLab\BlindReview;

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../../tools/ghost_lab/BlindReview.php';

function verifyReview(bool $ok): void {
    if (!$ok) throw new RuntimeException('check failed at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
}
function example(int $n, string $split='eval'): array {
    return [
        'case'=>hash('sha256','example'.$n), 'dialogue'=>hash('sha256','dialogue'.$n),
        'group'=>hash('sha256','group'.$n), 'prefix'=>hash('sha256','context'.$n),
        'split'=>$split,'admitted'=>true,'seen_in_training'=>false,'hard'=>$n<=100
    ];
}
$rows=array_map('example', range(1,452));
$rows[]=example(453,'train');
$rows[]=array_replace(example(454,'train'),['group'=>$rows[0]['group']]);
$rows[]=array_replace(example(455),['seen_in_training'=>true]);
$rows[]=array_replace(example(456),['seen_in_training'=>null]);
$rows[]=array_replace(example(457,'train'),['admitted'=>false]);
$rows[]=array_replace(example(458,'reserved'),['hard'=>true]);
$rows[]=array_replace(example(459),['group'=>$rows[9]['group'],'hard'=>true]);
$result=BlindReview::plan($rows);
verifyReview($result===BlindReview::plan(array_reverse($rows)));
$changed=$rows;
$changed[1]['prefix']=hash('sha256','corrected');
verifyReview($result['selection_revision']!==BlindReview::plan($changed)['selection_revision']);
verifyReview($result['shortfalls']===['quick'=>0,'main'=>0,'hard'=>1]);
verifyReview($result['excluded_groups']===5 && $result['sets']['train']===[example(453)['case']]);
$all=array_merge(...array_values($result['sets']));
verifyReview(count($all)===450 && count(array_unique($all))===450 && !in_array($rows[0]['case'],$all,true));
$full=BlindReview::plan(array_map('example',range(1,650)),500);
verifyReview(array_map('count',$full['sets'])===['quick'=>50,'main'=>500,'hard'=>100,'train'=>0]);
foreach (['case','prefix','dialogue'] as $field) {
    try {
        BlindReview::plan([example(1),array_replace(example(2,'train'),[$field=>example(1)[$field]])]);
        verifyReview(false);
    } catch (InvalidArgumentException $expected) {}
}
$context=['messages'=>[['role'=>'customer','text'=>'Летим вдвоём в июле.','id'=>111]],
    'origin_post'=>null,'history_incomplete'=>false,'media_unread'=>false,'manager_id'=>222];
$sample=['context'=>$context,'sol_draft'=>'Из какого города вылетаете?',
    'manager_reply'=>'Сколько человек летит?','disposition'=>'accepted_edited'];
$calls=[];
$judge=static function($in) use (&$calls,$sample) {
    verifyReview(array_keys($in)===['context','A','B'] && !str_contains(json_encode($in), 'id'));
    $calls[]=$in['A'];
    return ['decision'=>$in['A']===$sample['sol_draft']?'A':'B','facts_ok'=>true,'trip_ok'=>true];
};
verifyReview(BlindReview::compare($sample,$judge)===['decision'=>'sol']);
verifyReview(count($calls)===2 && $calls[0]!==$calls[1]);
verifyReview(BlindReview::compare($sample,fn()=>['decision'=>'A','facts_ok'=>true,'trip_ok'=>true])['decision']==='order_conflict');
verifyReview(BlindReview::compare($sample,fn()=>['decision'=>'A','facts_ok'=>false,'trip_ok'=>true])['decision']==='insufficient');
foreach (['tie','both_bad','insufficient'] as $v) verifyReview(BlindReview::compare($sample,fn()=>['decision'=>$v])['decision']===$v);
$never=static fn()=>throw new RuntimeException('unsafe judge call');
foreach ([['context'=>['history_incomplete'=>true]+$context],['context'=>['media_unread'=>true]+$context],
          ['manager_reply'=>'Напишите @sample_handle'],['sol_draft'=>'[фрагмент скрыт]'],['sol_draft'=>'https://example.invalid']] as $patch)
    verifyReview(BlindReview::compare($patch+$sample,$never)['decision']==='insufficient');
verifyReview(BlindReview::compare(['manager_reply'=>$sample['sol_draft']]+$sample,$never)['decision']==='identical');
echo "group isolation and blind review OK\n";
