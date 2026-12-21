<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Exercise the server-side component without loading APP, sessions, DB or providers.
require __DIR__.'/../../services/Manager3ReadPortV1.php';
require __DIR__.'/../../services/Manager3ReadV1.php';
function expectPort(bool $ok): void {
    if (!$ok) throw new RuntimeException('manager3_port_regression');
}

final class SyntheticReadPort implements Manager3ReadPortV1
{
    public int $calls = 0;
    public ?array $dialogue = null;
    public bool $revoked = false;
    public int $returned = 9;
    public function __construct(private readonly bool $extended) {}
    public function session(): array { throw new LogicException(); }
    public function attachment(string $csrf, string $binding, int $id, int $message, int $index, string $revision): array {
        throw new LogicException();
    }
    public function inbox(string $csrf, string $binding): array { throw new LogicException(); }
    public function conversation(string $csrf, string $binding, int $id): array {
        ++$this->calls;
        if ($this->revoked || $csrf !== 'synthetic' || $binding !== str_repeat('a',64)) {
            throw new Manager3ReadDenied('unavailable',403);
        }
        expectPort($id === 9);
        if($this->dialogue!==null)return $this->dialogue;
        return ['ok'=>true, 'viewer_id'=>7, 'conversation'=>['id'=>$this->returned,'project_key'=>'anytour',
            'channel'=>'max','display_name'=>'Synthetic'], 'current_source_id'=>null, 'ghost_audit'=>null,
            'history'=>['mode'=>'tail','has_more'=>false], 'messages'=>[]] + ($this->extended ? ['internal'=>true] : []);
    }
}

$apps = [new SyntheticReadPort(false), new SyntheticReadPort(true)];
$binding = str_repeat('a',64);
$read = static fn(int $app, string $profile, string $prior) =>
    Manager3ReadV1::read($apps[$app], 'synthetic', $binding, 9, $profile, $prior);
[$full,$digest] = $read(0,'conditional','');
expectPort(!isset($full['internal']) && strlen($digest)===64);
foreach ([
    [[0,'conditional'],[1,'conditional'],[1,'full'],[0,'full'],[0,'conditional']],
    [[0,'conditional'],[0,'full'],[1,'full'],[1,'conditional'],[0,'conditional']]
] as $sequence) {
    foreach ($sequence as [$app,$profile]) {
        [$body,$hash] = $read($app,$profile,$digest);
        expectPort($hash === $digest && ($profile === 'full' ? $body === $full :
            $body === ['ok'=>true,'viewer_id'=>7,'same_transcript'=>true,'current_source_id'=>null,'ghost_audit'=>null]));
        expectPort($read($app,$profile,'') === [$full,$digest]);
    }
}
$before = $apps[1]->calls;
try { $read(1,'unknown',$digest); throw new LogicException(); }
catch (UnexpectedValueException $e) { expectPort($apps[1]->calls === $before); }
$apps[1]->returned = 10;
try { $read(1,'conditional',$digest); throw new LogicException(); }
catch (UnexpectedValueException $e) { expectPort($e->getMessage() === 'manager3_conversation'); }
$apps[1]->revoked = true;
foreach (['conditional','full'] as $profile) {
    try { $read(1,$profile,$digest); throw new LogicException(); }
    catch (Manager3ReadDenied $e) { expectPort($e->getCode() === 403); }
}
// APP decides which question is eligible. A later event can advance the
// transcript without changing that question. Check identity on both wire forms.
$detail = $full;
$detail['messages'] = [
    ['id'=>41, 'conversation_id'=>9, 'sender_type'=>'customer', 'created_at'=>null, 'text'=>'Synthetic'],
    ['id'=>42, 'conversation_id'=>9, 'sender_type'=>'customer', 'created_at'=>null, 'text'=>'',
        'service_action'=>['type'=>'callback', 'label'=>'Open']],
];
[, $prior] = Manager3ReadV1::project('conversation', $detail, $binding, '');
$detail['current_source_id'] = 41;
$detail['ghost_audit'] = ['viewer_id'=>7, 'conversation_id'=>9, 'state'=>'ready', 'draft'=>'Synthetic',
    'expires_at'=>'2030-01-01 01:00:00', 'latest_message_id'=>42, 'last_tourist_message_id'=>41];
foreach ([$prior, ''] as $previous) {
    [$wire, $hash] = Manager3ReadV1::project('conversation', $detail, $binding, $previous);
    expectPort($hash === $prior && $wire['ghost_audit'] === $detail['ghost_audit']
        && isset($wire['same_transcript']) === ($previous !== ''));
    foreach ([
        'other conversation' => ['ghost_audit'=>['conversation_id'=>10]],
        'other viewer' => ['ghost_audit'=>['viewer_id'=>8]],
        'changed question' => ['current_source_id'=>42],
        'old transcript' => ['ghost_audit'=>['latest_message_id'=>41]],
        'no transcript' => ['messages'=>[]],
        'missing suggestion' => ['ghost_audit'=>null],
        'missing source' => ['current_source_id'=>null],
        'unready suggestion' => ['ghost_audit'=>['state'=>'pending']],
        'other message' => ['messages'=>[['conversation_id'=>10]]],
        'invalid viewer' => ['viewer_id'=>0, 'ghost_audit'=>['viewer_id'=>0]],
    ] as $case => $patch) {
        $bad = ($patch['messages'] ?? null) === [] ? $patch + $detail : array_replace_recursive($detail, $patch);
        try {
            Manager3ReadV1::project('conversation', $bad, $binding, $previous);
            throw new LogicException('accepted inconsistent snapshot: '.$case);
        } catch (UnexpectedValueException $expected) {
            expectPort($expected->getMessage() === 'inconsistent_manager3_snapshot');
        }
    }
}
echo "PASS 20 inconsistent snapshots refused before full and conditional replies\n";
expectPort(!class_exists('ManagerHttp',false) && !class_exists('ConversationDb',false));
echo "PASS two APP shapes, two profiles, both orders, rollback, revoked and mismatched reads\n";

require_once __DIR__.'/../../services/Manager3GhostRead.php';
$port=new SyntheticReadPort(true);
$port->dialogue=$detail+['internal'=>'private'];
$port->dialogue['ghost_audit']['ghost_id']=str_repeat('c',64);
$verify=static fn(string $hash,int $latest=42,int $viewer=7,string $profile='conditional')=>
    Manager3GhostRead::compare($port,$profile,'synthetic',$binding,9,$viewer,$latest,$hash);
[$expected]=Manager3ReadV1::project('conversation',$port->dialogue,$binding,$prior);
expectPort($verify($prior)===['digest'=>$prior,'result'=>$expected]&&!isset($expected['messages'])&&!isset($expected['internal']));
expectPort($verify(str_repeat('b',64))===['changed'=>true]&&$verify($prior,41)===null);
try { $verify($prior,42,8); throw new LogicException('wrong watch viewer'); }
catch (Manager3ReadDenied $e) { expectPort($e->getCode()===403); }
$before=$port->calls;
expectPort($verify($prior,42,7,'full')===null&&$port->calls===$before);
$port->dialogue['messages'][0]['text']='Edited';
expectPort($verify($prior)===['changed'=>true]);
$port->dialogue=$detail;
expectPort($verify($prior)===null);
$port->dialogue=$full;
expectPort($verify($digest)===null);
$port->revoked=true;
try { $verify($prior); throw new LogicException('revoked watch read'); }
catch (Manager3ReadDenied $e) { expectPort($e->getCode()===403); }
echo "PASS watch reuses only an authorized, same-transcript owner reply\n";
