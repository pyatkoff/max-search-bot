<?php
declare(strict_types=1);

namespace GhostLab;

if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../../services/ManagerExternalBenchmarkTextRedactor.php';

/** Private, offline comparison. Requires the complete frozen group manifest, never a page of unrelated pairs. */
final class BlindReview
{
    /** Use the previously admitted split of the entire peer group. No per-message random splitting. */
    public static function plan(array $manifest, int $mainSize=300): array
    {
        if ($mainSize<300 || $mainSize>500) throw new \InvalidArgumentException('main_size');
        $limits=['quick'=>50,'main'=>$mainSize,'hard'=>100];
        $sets=['quick'=>[], 'main'=>[], 'hard'=>[], 'train'=>[]];
        $rows=$groups=$owners=[];
        foreach ($manifest as $row) {
            foreach (['case','group','dialogue','prefix'] as $field) {
                if (!is_string($row[$field]??null) || !preg_match('/^[a-f0-9]{64}$/D',$row[$field]))
                    throw new \InvalidArgumentException('private_digest_required');
            }
            $case=$row['case'];
            $group=$row['group'];
            if (isset($rows[$case])) throw new \InvalidArgumentException('duplicate_case');
            foreach (['dialogue','prefix'] as $field) {
                $key=$field.':'.$row[$field];
                if (($owners[$key]??$group)!==$group) throw new \InvalidArgumentException('group_collision');
                $owners[$key]=$group;
            }
            $split=$row['split']??null;
            // "eval" denotes the approved benchmark cohort only, never a sealed product control.
            if (($row['admitted']??false)!==true || !is_bool($row['hard']??null)
                || !in_array($split,['train','eval'],true)
                || ($split==='eval' && ($row['seen_in_training']??null)!==false)
                || (isset($groups[$group]) && $groups[$group]!==$split)) $split='excluded';
            $groups[$group]=$split;
            $rows[$case]=$row;
        }
        ksort($rows,SORT_STRING);
        $bindings=$seen=$prefixes=[];
        foreach ($rows as $id=>$row) {
            $bindings[]=[$id,$row['group'],$row['dialogue'],$row['prefix'],
                $row['hard']??null,$groups[$row['group']]];
        }
        // Prefer a hard step if one exists in a group. Never recycle surplus evaluation data for training.
        foreach ([true,false] as $hard) foreach ($rows as $id=>$row) {
            $g=$row['group'];
            if ($groups[$g]==='excluded' || $row['hard']!==$hard || isset($prefixes[$row['prefix']])) continue;
            $set='train';
            if ($groups[$g]==='eval') {
                if (isset($seen[$g])) continue;
                $set=$hard?'hard':(count($sets['quick'])<50?'quick':'main');
                if (count($sets[$set])>=$limits[$set]) continue;
                $seen[$g]=true;
            }
            $prefixes[$row['prefix']]=true;
            $sets[$set][]=$id;
        }
        $missing=[];
        foreach ($limits as $set=>$n) $missing[$set]=$n-count($sets[$set]);
        return ['sets'=>$sets,'shortfalls'=>$missing,'excluded_groups'=>count(array_keys($groups,'excluded',true)),
            'unused_cases'=>count($rows)-array_sum(array_map('count',$sets)),
            'selection_revision'=>hash('sha256',serialize([$bindings,$sets,$missing]))];
    }

    /** Redaction is a second check, never authority to access, disclose or train on a row. */
    private static function clean(mixed $text): bool
    {
        return is_string($text) && trim($text)!=='' && strlen($text)<=8192 && preg_match('//u',$text)===1
            && !str_contains($text,'[') && \ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($text)===$text;
    }

    /** Caller passes an independently privacy-reviewed ManagerGhostAuditService sample and a local judge.
     * Each presentation is independent. A stable preference still requires a factual pass.
     * Only the caller sees the winning source. No text or disposition in the returned decision.
     */
    public static function compare(array $row, callable $judge): array
    {
        $ctx=$row['context']??[];
        $messages=$ctx['messages']??[];
        $skip=['decision'=>'insufficient'];
        if (($ctx['history_incomplete']??true)!==false || ($ctx['media_unread']??true)!==false
            || !is_array($messages) || !array_is_list($messages) || !$messages || count($messages)>120
            || (end($messages)['role']??'')!=='customer') return $skip;
        $input=['messages'=>[],'origin_post'=>null];
        foreach ($messages as $m) {
            if (!in_array($m['role']??null,['customer','manager','ai'],true) || !self::clean($m['text']??null)) return $skip;
            $input['messages'][]=['role'=>$m['role'],'text'=>$m['text']];
        }
        if (isset($ctx['origin_post'])) {
            foreach (['title','text'] as $k) {
                if (!self::clean($ctx['origin_post'][$k]??null)) return $skip;
                $input['origin_post'][$k]=$ctx['origin_post'][$k];
            }
        }
        $choices=[$row['sol_draft']??null,$row['manager_reply']??null];
        foreach ($choices as $answer) if (!self::clean($answer)) return $skip;
        if (trim($choices[0])===trim($choices[1])) return ['decision'=>'identical'];
        $first=random_int(0,1);
        $votes=[];
        foreach ([$first,1-$first] as $i) {
            $vote=$judge(['context'=>$input,'A'=>$choices[$i],'B'=>$choices[1-$i]]);
            $v=$vote['decision']??null;
            if (!in_array($v,['A','B','tie','both_bad','insufficient'],true)) return $skip;
            if ($v==='A' || $v==='B') {
                if (($vote['facts_ok']??null)!==true || ($vote['trip_ok']??null)!==true) return $skip;
                $v=($v==='A'?$i:1-$i)===0?'sol':'manager';
            }
            $votes[]=$v;
        }
        if ($votes[0]!==$votes[1]) return ['decision'=>'order_conflict'];
        return ['decision'=>$votes[0]];
    }
}
