<?php
declare(strict_types=1);
/** Read-only contact for 190 existing, reviewed MAX publications.
 * No generated tokens, no media downloads, no tracking, no data writes.
 */
require_once __DIR__.'/max2-hotel-media.php';

final class Max2HotelContactV190
{
    private const SEALS='resources/max2-common-v2/contact-seals-v190.json';
    private const SHA='936397b6e516e817c75cb7a7163ae8f78f3f3fb3ed368fe274244a46c0116638';
    private const BOT='https://max.ru/id9704048781_1_bot';

    public static function index(string $file): array
    {
        if (is_link($file)||!is_file($file)||filesize($file)>50000) throw new RuntimeException('CONTACT_SEALS_UNAVAILABLE');
        $raw=file_get_contents($file);
        if (!is_string($raw)||!hash_equals(self::SHA,hash('sha256',$raw))) throw new RuntimeException('CONTACT_SEALS_CHANGED');
        $rows=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($rows)||count($rows)!==190) throw new RuntimeException('CONTACT_SEALS_SCOPE');
        $pubs=[];$posts=[];
        foreach($rows as $id=>$row){
            if (!preg_match('~\A[1-9][0-9]{0,8}\z~D',(string)$id)||!is_array($row)||!array_is_list($row)||count($row)!==3
                ||!is_string($row[0])||!preg_match('~\A[1-9][0-9]{0,18}\z~D',$row[0])
                ||!is_string($row[1])||!preg_match('~\Ahttps://max\.ru/channel_anytour/[A-Za-z0-9_-]{11}\z~D',$row[1])
                ||!is_string($row[2])||!preg_match('~\A[a-f0-9]{64}\z~D',$row[2])||isset($pubs[$row[0]])||isset($posts[$row[1]]))
                 throw new RuntimeException('CONTACT_SEALS_SCOPE');
            $pubs[$row[0]]=true;$posts[$row[1]]=true;
        }
        return $rows;
    }

    /** Reject cross-binding before consulting the database. */
    public static function resolve(string $offer,string $post,array $index,callable $binding,callable $lookup): ?array
    {
        if(!preg_match('~\Amax_([1-9][0-9]{0,8})\z~D',$offer,$m))return null;
        $tv=$m[1];$record=$index[$tv]??null;
        if(!is_array($record)||count($record)!==3)return null;
        [$pub,$expected,$seal]=$record;
        if($post!==$expected)return null;
        $pair=$binding($pub);
        if(!is_array($pair)||($pair['post_url']??null)!==$post||($pair['post_id']??null)!==$pub
            ||($pair['publication_id']??null)!==$pub||($pair['hotel_id']??null)!==$tv||($pair['offer_id']??null)!==$offer
            ||($pair['alias']??null)!=='h1_'.substr(hash('sha256','anytour|'.$offer.'|'.$post),0,32))return null;
        $row=$lookup($pub);
        $token=$row['route']??null;
        if(!is_string($token)||!preg_match('~\Ap_[A-Za-z0-9_-]{24}\z~D',$token)
            ||(string)($row['publication']??'')!==$pub||($row['post']??null)!==$post
            ||!preg_match('~\A[a-f0-9]{64}\z~D',$row['message_sha']??''))return null;
        $address=hash('sha256',self::BOT.'?start='.$token);
        $actual=hash('sha256',json_encode([$tv,$pub,$post,$row['message_sha'],$address],
            JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        if(!hash_equals($seal,$actual))return null;
        return ['offer'=>$offer,'post'=>$post,'publication'=>$pub,'token'=>$token,'seal'=>$actual];
    }

    public static function request(string $method,string $query,string $pathInfo,array $index,callable $binding,callable $lookup): array
    {
        if($method!=='GET')return [405,'{}'];
        if($pathInfo!==''||!($q=Max2HotelMedia::parameters($query)))return [400,'{}'];
        try{
            $result=self::resolve($q['offer'],$q['post'],$index,$binding,$lookup);
            if($result===null)return [404,'{}'];
            return [200,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)];
        }catch(Throwable){return [503,'{}'];}
    }

    public static function runtimeIndex(): array {return self::index(__DIR__.'/'.self::SEALS);}
}
if(PHP_SAPI==='cli'||realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__)return;
ini_set('display_errors','0');ini_set('log_errors','0');
ob_start();
try{
    $method=$_SERVER['REQUEST_METHOD']??'';$query=$_SERVER['QUERY_STRING']??'';$path=$_SERVER['PATH_INFO']??'';
    require_once __DIR__.'/services/Max2CommonEntryEvidenceV2.php';
    [$code,$body]=Max2HotelContactV190::request($method,$query,$path,Max2HotelContactV190::runtimeIndex(),
        [Max2CommonEntryEvidenceV2::class,'publicBinding'],[Max2HotelMedia::class,'activePublication']);
}catch(Throwable){$code=503;$body='{}';}
ob_end_clean();
http_response_code($code);
header_remove('Access-Control-Allow-Origin');header_remove('Access-Control-Allow-Credentials');
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');header('Cross-Origin-Resource-Policy: same-origin');header('X-Robots-Tag: noindex, nofollow');
if($code===405)header('Allow: GET');
echo $body;
