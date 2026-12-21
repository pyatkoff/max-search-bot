<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../services/Manager3ReadPortV1.php';
require_once __DIR__.'/../services/Manager3ReadV1.php';

class IdeasLegacyPort implements Manager3ReadPortV1
{
    public function __construct(public array $page) {}
    public function session(): array { throw new LogicException(); }
    public function inbox(string $csrf, string $binding): array { return $this->page; }
    public function conversation(string $csrf, string $binding, int $id): array { throw new LogicException(); }
    public function attachment(string $csrf, string $binding, int $id, int $message, int $index, string $revision): array
    {
        throw new LogicException();
    }
}

final class IdeasPort extends IdeasLegacyPort
{
    public function ideas(string $csrf, string $binding): array
    {
        if ($csrf !== 'test' || $binding !== str_repeat('a',64)) throw new Manager3ReadDenied('denied',403);
        return $this->page;
    }
}

$row = ['id'=>8, 'project_key'=>'anytour', 'channel'=>'max', 'display_name'=>'Test',
    'last_preview_text'=>'', 'priority_reason'=>'recent', 'next_action'=>'reply'];
$idea = ['action'=>'reply','reason'=>'waiting','ghost'=>true,
    'at'=>'2028-02-29T10:00:00Z','since'=>'2028-02-29T09:00:06Z'];
$page = ['ok'=>true,'viewer_id'=>7,'has_more'=>false,'conversations'=>[$row]];
$smart = $page;
$smart['conversations'][0]['idea'] = $idea;
$legacy = new IdeasLegacyPort($page);
$app = new IdeasPort($smart);
$app->page['conversations'][0]['idea'] += ['draft'=>'private','purchase_30d_pct'=>90];
$app->page['conversations'][0]['private'] = true;
$read = static fn($port, $ideas, $csrf = 'test') =>
    Manager3ReadV1::read($port,$csrf,str_repeat('a',64),null,null,'',$ideas);

if (Manager3ReadV1::supportsIdeas($legacy) || !Manager3ReadV1::supportsIdeas($app)
    || $read($legacy,false) !== [$page,null] || $read($app,false) !== [$page,null]
    || $read($app,true) !== [$smart,null]) throw new RuntimeException('unexpected ideas projection');
foreach ([[$legacy,'test',400],[$app,'revoked',403]] as [$port,$csrf,$status]) {
    try { $read($port,true,$csrf); throw new LogicException('unexpected access'); }
    catch (Manager3ReadDenied $e) { if ($e->getCode() !== $status) throw $e; }
}
foreach ([null, [], ['action'=>'reply'], ['action'=>'raw']+$idea, ['reason'=>'hidden']+$idea,
    ['ghost'=>1]+$idea, ['at'=>'2027-02-29T09:00:00Z']+$idea, ['since'=>null]+$idea,
    ['since'=>'2028-02-29 10:00:00']+$idea, ['at'=>'2028-02-29T24:00:00Z']+$idea] as $bad) {
    $app->page['conversations'][0]['idea'] = $bad;
    try { $read($app,true); throw new LogicException('malformed idea accepted'); }
    catch (UnexpectedValueException $expected) {}
}
echo "PASS Manager3 ideas optional port, projection, denial and timestamp validation\n";
