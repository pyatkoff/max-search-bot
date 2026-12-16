<?php
declare(strict_types=1);

// CLI only, in the synthetic APP checkout populated by the delivery fixture.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require getcwd().'/services/Manager3WorkspaceAssets.php';
require getcwd().'/services/Manager3ReadPortV1.php';
require getcwd().'/services/Manager3ReadV1.php';

$port = new class implements Manager3ReadPortV1 {
    public bool $revoked = false;
    public int $reads = 0;
    public function session(): array { throw new LogicException(); }
    public function inbox(string $csrf, string $binding): array { throw new LogicException(); }
    public function attachment(string $csrf, string $binding, int $id, int $message, int $index, string $revision): array
    {
        throw new LogicException();
    }
    public function conversation(string $csrf, string $binding, int $id): array
    {
        ++$this->reads;
        if ($this->revoked || $csrf !== 'fixture' || $binding !== str_repeat('a',64) || $id !== 9) {
            throw new Manager3ReadDenied('unavailable',403);
        }
        return ['ok'=>true,'viewer_id'=>7,'conversation'=>['id'=>9,'project_key'=>'anytour',
            'channel'=>'max','display_name'=>'Synthetic'],'current_source_id'=>null,'ghost_audit'=>null,
            'history'=>['mode'=>'tail','has_more'=>false], 'messages'=>[
                ['id'=>41,'conversation_id'=>9,'sender_type'=>'customer','created_at'=>null,'text'=>'Synthetic']
            ]];
    }
};
$profile = Manager3WorkspaceAssets::transcriptProfile(getcwd());
$read = static fn(string $prior) => Manager3ReadV1::read($port,'fixture',str_repeat('a',64),9,$profile,$prior);
[$data,$digest] = $read($argv[1]);
$port->revoked = true;
try {
    $read($digest);
    throw new LogicException('Revoked request returned a transcript');
} catch (Manager3ReadDenied $error) {
    if ($error->getCode() !== 403 || $port->reads !== 2) throw $error;
}
echo json_encode(['profile'=>$profile,'digest'=>$digest,'data'=>$data,
    'active'=>Manager3WorkspaceAssets::active(getcwd()) ?? 'bundled'],JSON_THROW_ON_ERROR);
