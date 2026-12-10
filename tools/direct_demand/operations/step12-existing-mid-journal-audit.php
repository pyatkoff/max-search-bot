<?php
declare(strict_types=1);

require getcwd().'/config.php';
require_once getcwd().'/tools/anytour_existing_post_batch.php';
require_once getcwd().'/services/AnyTourPublisherBotConnection.php';
require_once getcwd().'/config/AnyTourPublisherV36WavePlan.php';

function audit(array $mids): void
{
    if (count($mids)!==227 || count(array_unique($mids))!==227 || array_filter($mids, static fn($m):bool=>!is_int($m)||$m<1||$m>1819)) {
        throw new RuntimeException('unexpected_target_scope');
    }
    $rights=['status'=>'unavailable'];
    try {
        $publisher = new AnyTourPublisherBotConnection();
        $actor = AnyTour\ExistingPostBatch\publisherKeyboardActor(ConversationDb::connection(), static fn(int $id):bool=>$publisher->mayConfigure($id));
        $status = $publisher->status($actor);
        $rights = $publisher->withPublisher($actor, (int)$status['version'], static function (array $binding, callable $read):array {
            $id='-1001845835645';
            $chat=$read('telegram','POST','getChat',[],['chat_id'=>$id])['data']['result']??[];
            if ((string)($chat['id']??'')!==$id || ($chat['type']??'')!=='channel' || strtolower((string)($chat['username']??''))!=='anytour') {
                return ['status'=>'chat_identity_unconfirmed'];
            }
            $person=$read('telegram','POST','getChatMember',[],['chat_id'=>$id,'user_id'=>(string)$binding['bot_id']])['data']['result']??[];
            $matched=(string)($person['user']['id']??'')===(string)$binding['bot_id'];
            return ['status'=>$matched?'channel_verified':'member_unconfirmed','can_edit_messages'=>$matched
                && (($person['status']??'')==='creator'||($person['can_edit_messages']??null)===true),
                'latest_pinned_mid'=>isset($chat['pinned_message']['message_id']) ? (int)$chat['pinned_message']['message_id'] : null];
        }, false);
    } catch (Throwable $e) { }
    $results=[];
    foreach ($mids as $mid) {
        $path=AnyTourPublisherV36WavePlan::transferJournalPath((string)$mid);
        $states=[];
        $note='absent';
        if (is_file($path) && realpath($path)===$path) {
            $f=fopen($path,'rb');
            if (is_resource($f)) {
                if (flock($f,LOCK_SH | LOCK_NB)) {
                    $raw=stream_get_contents($f,6000001);
                    $note='invalid_or_incomplete';
                    if (is_string($raw) && strlen($raw)<=6000000 && ($raw===''||str_ends_with($raw,"\n"))) {
                        $valid=true;
                        foreach (explode("\n",trim($raw)) as $line) {
                            if ($line==='') continue;
                            $e=json_decode($line,true);
                            $s=$e['state']??null;
                            if (!is_string($s) || !preg_match('/\A[a-z_]{1,80}\z/D',$s)) {$valid=false;break;}
                            $states[]=$s;
                        }
                        if ($valid) $note='saved';
                    }
                } else {$note='busy';}
                fclose($f);
            } else {$note='unavailable';}
        }
        $results[]=['mid'=>$mid,'journal_status'=>$note,'states'=>$states];
    }
    echo json_encode(['channel_rights'=>$rights,'provider_writes'=>0,'feed_writes'=>0,'route_writes'=>0,'rows'=>$results],JSON_THROW_ON_ERROR)."\n";
}
