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
expectPort(!class_exists('ManagerHttp',false) && !class_exists('ConversationDb',false));
echo "PASS two APP shapes, two profiles, both orders, rollback, revoked and mismatched reads\n";
