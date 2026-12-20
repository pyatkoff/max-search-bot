<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerExternalBenchmarkTextRedactor.php';

/** Private, read-only view of the pair captured by ManagerGhostAuditService. */
final class GhostEditReview
{
    public static function project(array $row): ?array
    {
        $draft=self::text($row['sol_draft']??null);
        $reply=self::text($row['manager_reply']??null);
        if($draft===null||$reply===null)return null;

        // Only a bounded tail of role/text fields. Do not copy arbitrary producer metadata.
        $context=json_decode((string)($row['context_json']??''),true,32);
        $messages=$context['messages']??null;
        $tail=[];$incomplete=($context['history_incomplete']??true)!==false;
        if(!is_array($messages)||!array_is_list($messages))$incomplete=true;
        else{
            if(count($messages)>12)$incomplete=true;
            foreach(array_slice($messages,-12) as $message){
                $role=$message['role']??null;
                if(!in_array($role,['customer','manager','ai'],true)){$incomplete=true;continue;}
                $text=self::text($message['text']??null);
                if($text===null||$text==='[фрагмент скрыт]')$incomplete=true;
                $tail[]=['role'=>$role,'text'=>$text];
            }
        }
        return [
            'disposition'=>'accepted_edited','source'=>'first_audited_send',
            'sol_draft'=>$draft,'manager_reply'=>$reply,
            'comparison'=>self::compare($draft,$reply),
            'context_tail'=>$tail,'history_incomplete'=>$incomplete||!$tail,
            'media_unread'=>($context['media_unread']??true)!==false,
        ];
    }

    private static function text(mixed $value): ?string
    {
        if(!is_string($value)||trim($value)===''||!preg_match('//u',$value)||str_starts_with(ltrim($value),'data:'))return null;
        return ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($value);
    }

    /** Lexical triage only. A changed price or negation can reverse a near-identical reply. */
    private static function compare(string $draft,string $reply): array
    {
        $a=self::tokens($draft);$b=self::tokens($reply);
        $counts=array_count_values($b);$shared=0;
        foreach($a as $word){
            if(($counts[$word]??0)>0){--$counts[$word];++$shared;}
        }
        $min=min(count($a),count($b));$max=max(count($a),count($b));
        $signal=match(true){
            trim($draft)===trim($reply)=>'difference_hidden',
            $min===0=>'insufficient_words',
            $a===$b=>'same_words',
            $min<4=>'insufficient_words',
            $shared*4<=$min=>'rewrite_candidate',
            $shared*5>=$max*4=>'high_overlap',
            default=>'partial_overlap',
        };
        $numbers=static fn(array $words):array=>array_values(preg_grep('/^\p{N}+$/u',$words));
        return ['signal'=>$signal,'draft_words'=>count($a),'reply_words'=>count($b),'shared_words'=>$shared,
            'numbers_changed'=>$numbers($a)!==$numbers($b),
            'negation_changed'=>self::negations($a)!==self::negations($b),
            'question_changed'=>str_contains($draft,'?')!==str_contains($reply,'?'),
            'semantic_review_required'=>true];
    }

    private static function negations(array $tokens): array
    {
        return array_values(array_intersect($tokens,['не','нет','нельзя','без','невозможно']));
    }

    private static function tokens(string $text): array
    {
        // Redaction markers are not evidence of reuse. Match repeated words at most once per occurrence.
        $text=str_replace([
            '[аккаунт скрыт]','[имя скрыто]','[номер скрыт]','[телефон скрыт]','[email скрыт]',
            '[ссылка не прочитана]','[ссылка на подборку не прочитана]','[дата рождения скрыта]','[фрагмент скрыт]',
        ],' ',mb_strtolower($text,'UTF-8'));
        preg_match_all('/\p{L}+|\p{N}+/u',$text,$words);
        return $words[0];
    }
}
