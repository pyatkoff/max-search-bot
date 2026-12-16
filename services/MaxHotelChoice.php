<?php declare(strict_types=1);

/** Customer-provided trip preference. Never a source of verified inventory, price or attribution. */
final class MaxHotelChoice
{
    private const MEALS=[2=>'Без питания',3=>'Завтраки',4=>'Завтрак и ужин',5=>'Полный пансион',7=>'Всё включено',9=>'Ультра всё включено'];

    public static function decode(string $token,string $encoded,array $post,int $now): ?array
    {
        if(($post['project_key']??null)!=='anytour'||($post['platform']??null)!=='max'
            ||($post['bot_key']??null)!=='id9704048781_1_bot'||($post['start_payload']??null)!==$token
            ||!preg_match('/\A[\w-]{36}\z/D',$encoded))return null;
        $bytes=base64_decode(strtr($encoded,'-_','+/'),true);
        if(!is_string($bytes)||strlen($bytes)!==27)return null;
        // Transport checksum only. The canonical publication always owns hotel identity.
        $body=substr($bytes,0,23);
        if(!hash_equals(substr(hash('sha256',$token.'|'.base64_encode($body),true),0,4),substr($bytes,23)))return null;
        $v=unpack('Jtour/nday/Ncents/Cnights/Cmeal/Nexpires',$body);
        $tv=unpack('N',"\0".substr($body,20))[1];
        $today=intdiv($now+10800,86400);
        if($v['tour']<=0||$v['cents']<=0||$v['day']<=$today||$v['day']>$today+366
            ||$v['expires']<=$now||$v['expires']>$now+960||!isset(self::MEALS[$v['meal']])
            ||$v['nights']<5||$v['nights']>14)return null;
        $file=dirname(__DIR__).'/resources/max2-common-v2/canonical-map-v1055.json';
        $map=json_decode((string)@file_get_contents($file),true);
        $binding=$map['bindings_by_post_id'][$post['publication_id']??0]??null;
        if(!$binding||$binding['offer_id']!=='max_'.$tv||$binding['post_url']!==($post['snapshot']['post_url']??null)
            ||(string)($post['channel_id']??'')!==$map['channel_id'])return null;
        $hotel=SourceQualificationPrompt::publicationContext($post)['hotel_name']??'';
        return ['hotel'=>$hotel?:'TV'.$tv,'tv'=>$tv,'tour'=>(string)$v['tour'],'date'=>gmdate('d.m.Y',$v['day']*86400),
            'nights'=>$v['nights'],'meal'=>self::MEALS[$v['meal']],'cents'=>$v['cents']];
    }

    public static function record(?array $entry,array $choice,int $publication): void
    {
        if(!$entry||($entry['duplicate']??true)!==false)return;
        try{
            $q=ConversationDb::connection()->prepare('SELECT conversation_id FROM post_entries WHERE id=? AND publication_id=? AND version_id=?');
            $q->execute([$entry['entry_id'],$publication,$entry['version_id']]);
            $id=(int)$q->fetchColumn();
            if($id>0&&ConversationRecorder::eventForConversation($id,'max2_tour_choice',
                ['entry_id'=>$entry['entry_id'],'choice'=>$choice],'customer'))return;
        }catch(Throwable $ignored){}
        DiagnosticLogger::log('max2_tour_choice','context_not_saved',[],null,'error');
    }

    public static function details(array $choice): array
    {
        if(!isset($choice['hotel'],$choice['tour'],$choice['tv'],$choice['date'],$choice['meal'],$choice['nights'],$choice['cents']))return [];
        return [
            ['label'=>'Отель','value'=>$choice['hotel'].' · TV'.$choice['tv']],
            ['label'=>'Тур','value'=>'№'.$choice['tour'].' · из Москвы '.$choice['date'].' · '.$choice['nights'].' ночей · 2 взрослых · '.$choice['meal']],
            ['label'=>'Со слов клиента, проверить','value'=>number_format($choice['cents']/100,2,',',' ').' ₽'],
        ];
    }
}
