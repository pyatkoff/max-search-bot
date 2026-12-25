<?php
declare(strict_types=1);
// Only the publisher's isolated copy of the exact application reader may run here.
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require dirname(__DIR__).'/services/ManagerHotelKnowledge.php';
$now=time();
$date=static fn(int $delta)=>gmdate('Y-m-d\TH:i:s\Z',$now+$delta);
$index=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$total=0;
foreach ($index as $entry) {
    $core=$entry['accepted_binding'];
    $ref=$core['hotel_ref'];
    $country=$core['identity_anchor']['country'];
    foreach ($entry['accepted_source_names'] as $name) {
        $native=['project_key'=>'anytour','source_identity'=>$entry['source_identity'],'selected_hotel'=>$name,'selected_room'=>'Fixture Room',
            'provenance'=>['message_id'=>1,'event_id'=>1,'publication_sha256'=>hash('sha256','fixture publication'),'source_sha256'=>hash('sha256','fixture native')]];
        $retained=['hotel'=>['anytour_hotel_id'=>$ref['id'],'name'=>$name,'category'=>null,'country'=>$country,'region'=>null],
            'provider'=>'tourvisor','operator_raw'=>null,'offer_digest'=>hash('sha256','fixture offer'),'source_scope_digest'=>hash('sha256','fixture source'),
            'checkin'=>gmdate('Y-m-d',$now+864000),'nights'=>7,'party'=>['adults'=>2,'children'=>0,'child_ages'=>[]],'room_raw'=>'Fixture Room','meal_raw'=>null,'placement_raw'=>null,
            'price'=>['amount'=>'1','currency'=>'RUB','basis'=>'whole_party','source_listing_state'=>'legacy_ready_estimate','source_final_price_verified'=>false,'current_price_verified'=>false,'refresh_required'=>true],
            'observed_at'=>$date(-300),'last_seen_at'=>$date(-120),'expires_at'=>$date(3600),'availability'=>'unverified','booking_enabled'=>false,'photos_read'=>false];
        foreach ([false,true] as $wrong) {
            if ($wrong) {
                $native['selected_hotel']='INTAKE UNKNOWN NAME';
                $retained['hotel']['name']='INTAKE UNKNOWN NAME';
            }
            $results=[
                ManagerHotelKnowledge::capture($native,$now),
                ManagerHotelKnowledge::captureRetainedCandidate($retained,hash('sha256','fixture request'),$date(0),$country,$now),
            ];
            foreach ($results as $r) {
                if ($wrong) {
                    if (($r['reason']??null)!=='source_name_mismatch') exit(3);
                } elseif (($r['status']??null)!=='available'||$r['hotel_ref']!==$ref||$r['binding_revision']!==$entry['binding_revision']) exit(4);
                ++$total;
            }
        }
    }
}
if ($total===0 || $total!==(int)$argv[1]) exit(5);
echo json_encode(['checks'=>$total]);
