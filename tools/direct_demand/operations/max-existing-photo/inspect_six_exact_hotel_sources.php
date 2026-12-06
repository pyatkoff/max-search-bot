<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

try {
    $app = 'bdd5cb023bf0c6252bf40506ffbb8d62359c2d8f';
    maxEditInstalled($app);
    ob_start();
    try {
        require getcwd() . '/config.php';
        require_once getcwd() . '/services/ChannelPostRuntime.php';
        require_once getcwd() . '/services/ChannelPostEntryService.php';
    } finally {
        ob_end_clean();
    }
    $pdo = ConversationDb::connection();
    maxEditNeed($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') !== false
        && $pdo->beginTransaction(), 'read_only_snapshot_unavailable');
    $registry = new ChannelPostRegistryService($pdo);
    $rows = [];
    try {
        $query = $pdo->prepare("SELECT p.id AS publication_id, p.post_channel_id AS channel_id,
                p.external_message_id AS mid, v.id AS version_id, p.state AS publication_state, v.state AS version_state
            FROM post_publications p JOIN post_versions v
                ON p.current_version_id=v.id AND p.id=v.publication_id
            WHERE p.post_channel_id IN (?,?) AND CASE WHEN JSON_VALID(v.snapshot_json)
                THEN JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json,'$.metadata.hotel_catalog_id')) END=? ORDER BY p.id LIMIT 20");
        $mapping = json_decode(file_get_contents(getcwd().'/resources/max2-common-v2/canonical-map-v1055.json'),
            true, 32, JSON_THROW_ON_ERROR);
        maxEditNeed(count($mapping['bindings_by_post_id'] ?? []) === 1055, 'installed_canonical_map_unconfirmed');
        foreach ([1111,135442,1428,496,119045,162750] as $hotel) {
            $query->execute([HOTEL_REGISTRY,MAIN_REGISTRY,(string)$hotel]);
            $registered = $query->fetchAll(PDO::FETCH_ASSOC);
            $query->closeCursor();
            $found = [];
            foreach ($registered as $entry) {
                $mid = $entry['mid'] ?? '';
                if (preg_match('/\Amid\.[0-9a-f]{32}\z/D', $mid)) {
                    $entry['url'] = maxEditUrl($mid,(int)$entry['channel_id'] === MAIN_REGISTRY ? MAIN_MAX : HOTEL_MAX);
                }
                $found[] = $entry;
            }
            $canonical = [];
            foreach ($mapping['bindings_by_post_id'] as $entry) {
                if ((int)($entry['hotel_id'] ?? 0) === $hotel) {
                    $canonical[] = [$entry['publication_id'], $entry['offer_id'], $entry['post_url']];
                }
            }
            $rows[]=['hotel_id'=>$hotel,'exact_native_bindings'=>$found,'installed_canonical_sources'=>$canonical];
        }
    } finally {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'diagnosed','application_sha'=>$app,'rows'=>$rows,'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
} catch (Throwable $e) {
    $reason=$e->getMessage();
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D',$reason) ? $reason : 'native_form_read_failed',
        'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
    exit(2);
}
