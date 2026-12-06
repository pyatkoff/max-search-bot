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
