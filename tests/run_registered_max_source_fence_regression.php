<?php
declare(strict_types=1);

require_once __DIR__ . '/../tools/direct_demand/operations/max-existing-photo/editor.php';

final class RegisteredSourceFenceStatement extends PDOStatement
{
    public function __construct(private array $expected, private int|false $result) {}

    public function execute(?array $params = null): bool
    {
        maxEditNeed($params === $this->expected, 'unexpected_query_arguments');
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->result;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}

final class RegisteredSourceFenceDatabase extends PDO
{
    public int $reads = 0;

    public function __construct(private int|false $held, private int|false $conflict) {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->reads;
        if (str_starts_with($query, 'SELECT COUNT(*) FROM post_versions')) {
            maxEditNeed(str_contains($query, "'claimed','write_started','unknown'")
                && str_contains($query, 'claim_token IS NOT NULL OR claimed_at IS NOT NULL'), 'incomplete_hold_query');
            return new RegisteredSourceFenceStatement([10], $this->held);
        }
        maxEditNeed(str_starts_with($query, 'SELECT COUNT(*) FROM post_publications')
            && str_contains($query, "JSON_EXTRACT(v.snapshot_json,'$.metadata.hotel_catalog_id')")
            && str_contains($query, 'OR p.external_message_id=?'), 'incomplete_duplicate_query');
        return new RegisteredSourceFenceStatement([MAIN_REGISTRY, 11, '55', 'target'], $this->conflict);
    }
}

$plan = [
    'hotel'=>55, 'source_publication'=>10, 'source_version'=>42, 'source_mid'=>'source',
    'source_url'=>'https://max.ru/channel_anytour/test', 'target_publication_id'=>11, 'target_mid'=>'target',
];
$source = ['snapshot'=>['metadata'=>[]]];
$resolved = ['publication_id'=>10, 'version_id'=>42, 'message_id'=>'source', 'snapshot'=>['metadata'=>[]]];
$binding = ['hotel_id'=>55, 'post_url'=>$plan['source_url'], 'offer_id'=>'max_55'];
$originalButton = 'https://max.ru/id000_bot?start=p_test';
$rec = maxEditRegisteredSourceFence(new RegisteredSourceFenceDatabase(0, 0), $plan, $source,
    $resolved, $originalButton, 'Рассчитать на мои даты', $binding);
maxEditNeed($rec['registered_source_button_sha256'] === hash('sha256', $originalButton)
    && $rec['registered_source_holds'] === 0 && $rec['registered_target_or_hotel_conflicts'] === 0, 'valid_source_refused');

$cases = [
    'held' => [1, 0, $resolved, $binding, 'registered_source_held', 1],
    'duplicate' => [0, 1, $resolved, $binding, 'registered_target_or_hotel_conflict', 2],
    'unknown_count' => [false, 0, $resolved, $binding, 'registered_source_held', 1],
    'wrong_button_resolution' => [0, 0, ['publication_id'=>12] + $resolved, $binding, 'registered_source_button_or_binding_changed', 0],
    'wrong_source_version' => [0, 0, ['version_id'=>41] + $resolved, $binding, 'registered_source_button_or_binding_changed', 0],
    'wrong_canonical_binding' => [0, 0, $resolved, ['offer_id'=>'max_56'] + $binding, 'registered_source_button_or_binding_changed', 0],
];

foreach ($cases as $name => [$held, $conflict, $entry, $map, $reason, $reads]) {
    $pdo = new RegisteredSourceFenceDatabase($held, $conflict);
    try {
        maxEditRegisteredSourceFence($pdo, $plan, $source, $entry, $originalButton, 'Рассчитать на мои даты', $map);
        throw new LogicException('unsafe_case_accepted_' . $name);
    } catch (RuntimeException $error) {
        maxEditNeed($error->getMessage() === $reason && $pdo->reads === $reads, 'wrong_result_' . $name);
    }
}
echo "MAX_REGISTERED_SOURCE_FENCE_OK " . count($cases) . " rejected cases\n";

$app = str_repeat('a', 40);
$preparedPlan = ['kind'=>'registered_unbound_photo_promotion', 'hotel'=>55,
    'source_url'=>'https://max.ru/channel_anytour/example', 'target_mid'=>'mid.example',
    'target_url'=>'https://max.ru/anytour/example'];
$sha = hash('sha256', maxEditJson($preparedPlan));
$scope = maxEditJson(['application_sha'=>$app, 'rows'=>[[55, 'max_55', $preparedPlan['source_url'],
    $preparedPlan['target_mid'], $preparedPlan['target_url'], $sha]]]);
$receipt = ['application_sha'=>$app, 'ok'=>true, 'state'=>'read_only', 'provider_writes'=>0, 'db_writes'=>0,
    'new_posts'=>0, 'ad_clicks'=>0, 'safe_targets'=>1, 'exact_sources_reconfirmed'=>1,
    'pairs'=>[['plan'=>$preparedPlan,'sha256'=>$sha,'checkpoint_sha256'=>str_repeat('b', 64)]]];
$readPrepared = static function(array $input, string $pin = '') use ($scope, $app): array {
    $rx = 'MAX_NEXT_SAFE_EXISTING_PREP ' . maxEditJson($input) . "\n";
    return maxEditRegisteredPreparation($rx, $pin === '' ? hash('sha256', $rx) : $pin,
        $scope, hash('sha256', $scope), $app);
};
$result = $readPrepared($receipt);
maxEditNeed($result['hotels'] === [55] && $result['write_admission'] === false, 'unsafe_registered_preview');
$changed = $receipt;
$changed['pairs'][0]['plan']['target_mid'] = 'mid.other';
foreach ([
    [$receipt, str_repeat('d', 64), 'prepared_input_digest_changed'],
    [['application_sha'=>str_repeat('c', 40)] + $receipt, '', 'registered_preparation_application_changed'],
    [['provider_writes'=>1] + $receipt, '', 'registered_preparation_not_read_only'],
    [['pairs'=>[]] + $receipt, '', 'registered_preparation_scope_changed'],
    [$changed, '', 'invalid_registered_preparation_plan'],
] as [$input, $pin, $expectedReason]) {
    try {
        $readPrepared($input, $pin);
        throw new LogicException('unsafe_registered_preview_accepted');
    } catch (RuntimeException $error) {
        maxEditNeed($error->getMessage() === $expectedReason, 'wrong_registered_preview_refusal');
    }
}
echo "MAX_REGISTERED_PREPARATION_OK\n";
