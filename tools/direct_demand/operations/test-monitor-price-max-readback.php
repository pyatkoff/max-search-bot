<?php
declare(strict_types=1);

// Exercise the editor's real GET helper with a transport that cannot write.
const FIXTURE_MID = 'mid.fixture';

function need(bool $condition, string $reason): void {
    if (!$condition) throw new RuntimeException($reason);
}

final class ChannelPostApiTransport {
    public static array $responses = [];
    public static int $gets = 0;

    public static function buttonRequest(string $platform, string $method, string $path, array $query, $payload): array {
        if ([$platform,$method,$path,$query,$payload] !== ['max','GET','/messages/'.FIXTURE_MID,[],null]) {
            throw new LogicException('unexpected provider request');
        }
        if (self::$responses === []) throw new LogicException('unexpected extra GET');
        self::$gets++;
        return array_shift(self::$responses);
    }
}

$editor = file_get_contents(__DIR__.'/update-commercial-price-20261104-remaining1.php');
$start = strpos($editor, 'function readMax(');
need($start !== false, 'editor GET helper missing');
$end = strpos($editor, 'function photoSignature(', $start);
need($end !== false && $start < $end, 'editor GET helper end missing');
eval(substr($editor,$start,$end-$start));

$body = ['body'=>['mid'=>FIXTURE_MID,'text'=>'unchanged']];
$response = static fn(int $http, bool $transport=false, $data=null):array =>
    ['http'=>$http,'transport_error'=>$transport,'data'=>$data];
$success = $response(200,false,$body);
$cases = [
    // First response, second response if allowed, post-edit and expected success.
    'first GET succeeds' => [[$success],true,true],
    'transport timeout' => [[$response(0,true),$success],true,true],
    '408' => [[$response(408),$success],true,true],
    '502' => [[$response(502),$success],true,true],
    '504' => [[$response(504),$success],true,true],
    'second transient error' => [[$response(502),$response(504)],true,false],
    'preflight' => [[$response(502)],false,false],
    'zero without transport failure' => [[$response(0)],true,false],
    '200 with malformed data' => [[$response(200,false,'invalid')],true,false],
];
foreach ([401,403,404,429,500,503] as $status) {
    $cases['terminal HTTP '.$status] = [[$response($status)],true,false];
}

if (isset($argv[1])) {
    [$responses,$afterEdit,$shouldSucceed] = $cases[$argv[1]];
    ChannelPostApiTransport::$responses = $responses;
    $result = null;
    try {
        $result = readMax(FIXTURE_MID,$afterEdit);
    } catch (RuntimeException $error) {
        need(!$shouldSucceed && $error->getMessage() === 'max_read_failed', $argv[1].': unexpected failure');
    }
    need(($shouldSucceed ? $result === $body : $result === null) && ChannelPostApiTransport::$gets === count($responses),
        $argv[1].': wrong outcome or GET count');
    if (count($responses) === 2) {
        // The post-text and final checks run in the same editor process.
        ChannelPostApiTransport::$responses = [$response(502)];
        try {
            readMax(FIXTURE_MID,true);
            throw new LogicException('second GET retry budget was replenished');
        } catch (RuntimeException $error) {
            need($error->getMessage() === 'max_read_failed', 'unexpected final read failure');
        }
        need(ChannelPostApiTransport::$gets === 3, 'retry allowance exceeded in final check');
    }
    exit(0);
}

// Bind the tested modes to the actual before-edit, post-text, button-only and final call sites.
preg_match_all('/\breadMax\s*\(([^)]*)\)/',substr($editor,$end),$calls);
$arguments = array_map(static fn(string $args):string => preg_replace('/\s+/','',$args), $calls[1]);
need($arguments === [
    '$mid',
    '$plan[\'message_id\'],$monitorMode',
    '$plan[\'message_id\']',
    '$plan[\'message_id\'],$monitorMode&&!$adoptMax&&$plan[\'update_text\']',
], 'editor GET final/preflight scope changed');

// Each fixture is one editor process, with a fresh static retry budget.
foreach (array_keys($cases) as $case) {
    $process = proc_open([PHP_BINARY,'-n',__FILE__,$case], [0=>STDIN,1=>STDOUT,2=>STDERR], $pipes);
    need(is_resource($process) && proc_close($process) === 0, 'failed case: '.$case);
}
echo 'MAX readback GET cases passed: '.count($cases)."\n";
