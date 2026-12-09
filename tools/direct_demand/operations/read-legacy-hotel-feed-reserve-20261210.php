<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const EXPECTED_APP = '6c43bb2e7074f44433a9fa2b31d9a0e58ced3f54';
const OPERATIONS = '/var/www/anytoour/data/channel-post-operations';

ini_set('display_errors', '0');
ini_set('log_errors', '0');

function need(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function gitRead(string $command): string
{
    $lines = [];
    exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false ' . $command . ' 2>/dev/null', $lines, $code);
    need($code === 0, 'app_git_read_failed');
    return implode("\n", $lines);
}

function positive(mixed $value): ?int
{
    if (!is_int($value) && !is_string($value)) return null;
    return preg_match('/\A[1-9][0-9]{0,8}\z/D', (string)$value) ? (int)$value : null;
}

function exactHotel(array $meta): array
{
    $ids = [];
    foreach (['hotel_catalog_id', 'tourvisor_hotel_id', 'tourvisor_id'] as $name) {
        $id = positive($meta[$name] ?? null);
        if ($id) $ids[$id] = $name;
    }
    if (preg_match('/\Acommercial-(?:main-)?hotel-([1-9][0-9]{0,8})-v[1-9][0-9]*\z/D', (string)($meta['logical_id'] ?? ''), $match)) {
        $ids[(int)$match[1]] ??= 'commercial_logical_id';
    }
    if (count($ids) > 1) return [null, 'conflicting_ids'];
    $id = array_key_first($ids);
    return [$id, $id ? $ids[$id] : 'unbound'];
}

function scanValue(mixed $value, string $expected, int $depth = 0): bool
{
    if (is_string($value)) return $value === $expected;
    if (!is_array($value) || $depth >= 8) return false;
    foreach ($value as $element) {
        if (scanValue($element, $expected, $depth+1)) return true;
    }
    return false;
}

function archiveEvidence(): array
{
    need(realpath(OPERATIONS) === OPERATIONS, 'archive_path_changed');
    $paths = glob(OPERATIONS . '/commercial-hotel-*/publication-summary.json') ?: [];
    array_push($paths, ...(glob(OPERATIONS . '/content100-*/publication-summary.json') ?: []));
    $paths = array_unique($paths);
    need(count($paths) <= 1800, 'archive_file_limit');
    $rows = [];
    $bad = 0;
    $read = 0;
    foreach ($paths as $path) {
        if (!is_file($path) || is_link($path) || realpath($path) !== $path || filesize($path) > 4000000) { $bad++; continue; }
        $bytes = file_get_contents($path);
        $r = is_string($bytes) ? json_decode($bytes, true) : null;
        if (!is_array($r) || !is_array($r['posts'] ?? null)) { $bad++; continue; }
        $read++;
        foreach ($r['posts'] as $post) {
            if (!is_array($post) || ($post['state'] ?? '') !== 'sent' || ($post['body_photo_button_verified'] ?? false) !== true) continue;
            $channel = (string)($post['channel_id'] ?? '');
            if (!in_array($channel, ['-1002262666616','-80492244209683'], true)) continue;
            $pub = positive($post['publication_id'] ?? null);
            $tvid = positive($post['hotel_id'] ?? null);
            if (!$pub || !$tvid) continue;
            $rows[$pub][] = [
                'hotel_id' => $tvid, 'channel_id' => $channel, 'mid' => (string)($post['message_id'] ?? ''),
                'version_id' => positive($post['version_id'] ?? null), 'text_sha256' => (string)($post['text_sha256'] ?? ''),
            ];
        }
    }
    return [$rows, ['archive_summary_files_total'=>count($paths),'archive_summary_files_read'=>$read,'archive_summary_files_rejected'=>$bad,'archived_publication_ids'=>count($rows)]];
}

$pdo = null;
$phase = 'app';
try {
    need(PHP_SAPI === 'cli' && getcwd() === APP && realpath(APP) === APP, 'app_path_changed');
    need(gitRead('rev-parse HEAD') === EXPECTED_APP && gitRead('status --porcelain --untracked-files=no') === '', 'app_source_changed');
    $phase = 'archive';
    [$archive, $archiveStats] = archiveEvidence();
    $phase = 'connection';
    ob_start();
    require APP . '/config.php';
    require_once APP . '/services/ChannelPostRuntime.php';
    require_once APP . '/services/ChannelPostButtonTransport.php';
    ob_end_clean();
    $pdo = ConversationDb::connection();
    need($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql', 'mysql_required');
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $observed = gmdate(DATE_ATOM);

    $phase = 'channels';
    $registry = new ChannelPostRegistryService($pdo);
    $channels = $pdo->query("SELECT pc.id,pc.platform,pc.channel_id,pc.bot_url,pc.bot_key,pc.is_enabled,pc.source_id,s.source_key,s.is_active
        FROM post_channels pc JOIN projects p ON p.id=pc.project_id JOIN conversation_sources s ON s.id=pc.source_id
        WHERE p.project_key='anytour' AND pc.platform IN ('telegram','max') ORDER BY pc.id")->fetchAll(PDO::FETCH_ASSOC);
    $byId = array_column($channels, null, 'id');
    $scope = [
        10=>['telegram','-1002262666616','small_tg'],
        9=>['max','-80492244209683','small_max'],
        6=>['telegram','-1001845835645','large_tg'],
        4=>['max','-68765999669267','large_max'],
    ];
    foreach ($scope as $id=>$contract) {
        $c = $byId[$id] ?? [];
        need(($c['platform'] ?? null) === $contract[0] && ($c['channel_id'] ?? null) === $contract[1], 'channel_identity_changed');
        if ((int)$c['is_enabled'] && (int)$c['is_active']) {
            need((int)($registry->channel('anytour', $c['platform'], $c['bot_key'], $c['channel_id'])['id'] ?? 0) === $id, 'registry_channel_mismatch');
        }
    }
    $channelCounts = [];
    foreach ($channels as $channel) {
        $id = (int)$channel['id'];
        $channelCounts[$id] = ['id'=>$id,'platform'=>$channel['platform'],'source_key'=>$channel['source_key'],'scope'=>$scope[$id][2] ?? 'other_anytour_channel','states'=>[]];
    }

    $phase = 'publications';
    $query = $pdo->query("SELECT pp.id,pp.post_channel_id,pp.external_message_id,pp.start_payload,pp.source_id,
        v.id AS version_id,v.state,v.receipt_json,v.snapshot_json, v.claim_token IS NOT NULL AS claimed
        FROM post_publications pp JOIN post_channels pc ON pc.id=pp.post_channel_id
        JOIN projects p ON p.id=pc.project_id JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
        WHERE p.project_key='anytour' AND pc.platform IN ('telegram','max') ORDER BY pp.id LIMIT 40001");
    $rows = [];
    $seen = 0;
    $conflicts = 0;
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        need(++$seen <= 40000, 'registry_row_limit');
        $cid = (int)$row['post_channel_id'];
        need(isset($channelCounts[$cid]), 'registry_source_missing');
        $state = (string)$row['state'];
        $channelCounts[$cid]['states'][$state] = ($channelCounts[$cid]['states'][$state] ?? 0) + 1;
        if (!isset($scope[$cid]) || $scope[$cid][2] === 'large_max') continue;
        $snap = json_decode((string)$row['snapshot_json'], true);
        $receipt = json_decode((string)$row['receipt_json'], true) ?: [];
        $meta = is_array($snap['metadata'] ?? null) ? $snap['metadata'] : [];
        [$hotel, $binding] = exactHotel($meta);
        $archived = [];
        if ($cid !== 6) {
            $hash = hash('sha256', (string)($snap['text'] ?? ''));
            foreach ($archive[(int)$row['id']] ?? [] as $candidate) {
                if ($candidate['channel_id'] === $scope[$cid][1] && $candidate['mid'] === $row['external_message_id']
                    && ($candidate['version_id'] === (int)$row['version_id'] || hash_equals($candidate['text_sha256'], $hash))) {
                    $archived[$candidate['hotel_id']] = true;
                }
            }
        }
        if (count($archived) > 1 || ($hotel && $archived && !isset($archived[$hotel]))) {
            $hotel = null;
            $binding = 'conflicting_ids';
        } elseif (!$hotel && $binding === 'unbound' && count($archived) === 1) {
            $hotel = array_key_first($archived);
            $binding = 'archived_same_publication_and_content';
        }
        if ($binding === 'conflicting_ids') $conflicts++;

        $types = [];
        foreach ($snap['attachments'] ?? [] as $media) {
            if (is_array($media) && in_array($media['type'] ?? null, ['photo','image','video'], true)) $types[] = (string)$media['type'];
        }
        $c = $byId[$cid];
        $token = (string)$row['start_payload'];
        $link = ChannelPostButtonTransport::buttonUrl(['start_payload'=>$token,'channel'=>['bot_url'=>$c['bot_url']]]);
        $sameContext = $link !== '' && preg_match('/\Ap_[A-Za-z0-9_-]{24}\z/D', $token) && (int)$c['source_id'] === (int)$row['source_id']
            && (int)$c['is_enabled'] && (int)$c['is_active'];
        $botHost = $link !== '' ? parse_url($link, PHP_URL_HOST) : '';
        $botPath = $link !== '' ? strtolower(trim((string)parse_url($link, PHP_URL_PATH), '/')) : '';
        $expectedBot = $cid === 9 ? ($botHost === 'max.ru' && in_array($botPath,['anyru_bot',strtolower($c['bot_key'])],true)) : ($botHost === 't.me' && $botPath === 'anyru_bot');
        $embedded = $sameContext && (
            scanValue($snap['reply_markup'] ?? [], $link) || scanValue($snap['inline_keyboard'] ?? [], $link) || scanValue($snap['attachments'] ?? [], $link)
        );
        $verified = $sameContext && ($embedded || ($receipt['button_verified'] ?? false) === true
            || ($receipt['public_readback_verified'] ?? false) === true || ($receipt['body_photo_button_verified'] ?? false) === true
            || ($archived && $hotel && isset($archived[$hotel])));
        $native = (string)($snap['post_url'] ?? '');
        $urlHost = $cid === 9 ? 'max.ru' : 't.me';
        $safeUrl = preg_match('~\Ahttps://'.preg_quote($urlHost,'~').'/[A-Za-z0-9_/-]+\z~D', $native) ? $native : '';
        $transfer = is_array($meta['hotel_transfer'] ?? null) || isset($meta['telegram_hotel_transfer'], $meta['hotel_transfer_price_record_id'])
            || str_contains((string)($meta['source_event_id'] ?? ''), 'issue-1566')
            || array_any_compat($receipt);
        $rows[] = ['scope'=>$scope[$cid][2],'publication_id'=>(int)$row['id'],'version_id'=>(int)$row['version_id'],'mid'=>(string)$row['external_message_id'],
            'state'=>$state,'claimed'=>(bool)$row['claimed'],'tvid'=>$hotel,'binding'=>$binding,'url'=>$safeUrl,
            'photo'=>(bool)array_intersect(['image','photo'],$types),'video'=>in_array('video',$types,true),'bot_confirmed'=>(bool)($verified && $expectedBot),
            'stored_button_link'=>(bool)($sameContext && $expectedBot),'native_transfer_marked'=>$cid===6 && $transfer,'archive_same_current'=>($hotel && isset($archived[$hotel]))];
    }
    $pdo->rollBack();
    need(gitRead('rev-parse HEAD') === EXPECTED_APP, 'app_changed_after_read');
    echo json_encode(['observed_at'=>$observed,'app'=>EXPECTED_APP,'channels'=>array_values($channelCounts),'scanned_current_rows'=>$seen,
        'binding_conflicts'=>$conflicts,'archive'=>$archiveStats,'provider_calls'=>0,'production_writes'=>0,'rows'=>$rows],
        JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    $reason = $e instanceof RuntimeException && !($e instanceof PDOException) && preg_match('/^[a-z_]+$/D', $e->getMessage()) ? $e->getMessage() : 'unexpected_error';
    fwrite(STDERR,"inventory_stopped:$phase:$reason\n");
    exit(1);
} finally {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
}

function array_any_compat(array $receipt): bool
{
    $kind = (string)($receipt['repair_kind'] ?? $receipt['completion_kind'] ?? '');
    return str_contains($kind,'hotel_transfer') || str_contains($kind,'hotel_existing');
}
