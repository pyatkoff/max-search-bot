<?php
declare(strict_types=1);

use function AnyTour\ExistingPostBatch\observeTelegramSourceBindingPublic;
use function AnyTour\ExistingPostBatch\parseTelegramMainHotelBindingPacket;
use function AnyTour\ExistingPostBatch\parseTelegramMainHotelCatalogueEvidence;
use function AnyTour\ExistingPostBatch\parseTransferPublicWidget;
use function AnyTour\ExistingPostBatch\restoreTelegramMainHotelBindingPacket;
use function AnyTour\ExistingPostBatch\telegramMainHotelBindingPacketReport;

function telegramMainBindingFixturePublication(
    PDO $pdo,
    ChannelPostRegistryService $registry,
    array $channel,
    string $handle,
    int $mid,
    string $caption,
    string $photoId,
    array $metadata
): array {
    $token = 'p_' . str_pad($handle . $mid, 24, 'x');
    $button = $channel['bot_url'] . '?start=' . $token;
    $pdo->prepare('INSERT INTO post_publications (post_channel_id,source_id,external_message_id,start_payload) VALUES (?,?,?,?)')
        ->execute([$channel['id'], $channel['source_id'], (string)$mid, $token]);
    $message = [
        'chat' => ['id' => (int)$channel['channel_id'], 'type' => 'channel', 'username' => $handle],
        'message_id' => $mid,
        'date' => 1795000000 + $mid,
        'caption' => $caption,
        'photo' => [['file_id' => 'file_' . $handle . $mid, 'file_unique_id' => $photoId, 'width' => 1000, 'height' => 1000]],
        'reply_markup' => ['inline_keyboard' => [[['text' => $channel['button_text'], 'url' => $button]]]],
    ];
    $snapshot = ChannelPostIncomingAdapter::telegramSnapshot($message);
    $snapshot['metadata'] = array_replace($snapshot['metadata'], $metadata, ['source_event_id' => 'fixture_' . $handle . $mid]);
    $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot);
    $registered = $registry->registerPublication('anytour', 'telegram', 'anyru_bot', $channel['channel_id'], (string)$mid, $snapshot);
    if (!$registered) throw new RuntimeException('binding fixture publication was not registered');
    $registry->confirmObservedButton($registered['publication_id'], $registered['version_id'], ['verified' => true, 'button_verified' => true]);
    return [$registry->publication($registered['publication_id']), $message, $button];
}

function telegramMainBindingFixture(?PDO $pdo = null, bool $ratedTitles = false): array
{
    $pdo ??= new PDO('sqlite::memory:', null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    createChannelPostRegistryFixture($pdo);
    $pdo->exec("INSERT INTO projects VALUES (1,'anytour','AnyTour fixture',1);
        INSERT INTO conversation_sources VALUES (9,1,'tg_anytour_msk','Large channel','telegram',1,'manager'),
        (10,1,'tg_hotel_source','Small channel','telegram',1,'manager')");
    $registry = new ChannelPostRegistryService($pdo);
    $config = ['project_key' => 'anytour', 'platform' => 'telegram', 'bot_key' => 'anyru_bot',
        'channel_id' => '-1001845835645', 'source_key' => 'tg_anytour_msk', 'display_name' => 'Large channel',
        'is_enabled' => true, 'bot_url' => 'https://t.me/anyru_bot', 'button_text' => '✈️ Рассчитать на мои даты'];
    $registry->configureChannel($config);
    $registry->configureChannel(array_replace($config, ['channel_id' => '-1002262666616', 'source_key' => 'tg_hotel_source', 'display_name' => 'Small channel']));
    $pdo->exec("UPDATE post_channels SET id=CASE WHEN channel_id='-1001845835645' THEN 6 ELSE 10 END");
    $main = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
    $small = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1002262666616');
    $packet = [
        'schema' => 2,
        'operation' => 'telegram_main_hotel_binding_v2',
        'application_sha' => str_repeat('a', 40),
        'channel_config_version' => (int)$main['config_version'],
        'observed_at' => time() - 5,
        'expires_at' => time() + 120,
        'evidence' => ['run_id' => 1, 'job_id' => 2, 'artifact_id' => 3, 'sha256' => hash('sha256', 'fixture evidence')],
        'rows' => [],
    ];
    $originals = [];
    $titles = ['Atlas Dunes Resort','Cedar Bay Hotel','Riverside Sands','Harbor Point Resort',
        'Mountain Laurel Lodge','Lagoon Garden Hotel','Seaside Palm Suites'];
    foreach ($titles as $index => $title) {
        $hotel = 88001 + $index;
        $targetMid = 550001 + $index;
        $caption = $title . ($ratedTitles ? ' 5*' : '') . "\nSeven nights with breakfast";
        $photoId = 'stable_photo_' . $hotel;
        [$identity] = telegramMainBindingFixturePublication($pdo, $registry, $small, 'any_toour',
            450001 + $index, $caption, $photoId, ['hotel_catalog_id' => $hotel, 'monitor_price_record_id' => 'sibling-price-only']);
        [$target, $message, $button] = telegramMainBindingFixturePublication($pdo, $registry, $main, 'anytour',
            $targetMid, $caption, $photoId, []);
        $packet['rows'][] = [
            'source_publication_id' => $target['publication_id'],
            'source_version_id' => $target['version_id'],
            'source_message_id' => (string)$targetMid,
            'source_public_unixtime' => $message['date'],
            'source_public_caption_sha256' => hash('sha256', $caption),
            'source_public_photo_sha256' => hash('sha256', 'tgme_widget_message_photo_wrap ' . $targetMid),
            'hotel_id' => $hotel,
            'hotel_title' => $title,
            'source_content_hash' => $target['content_hash'],
            'source_photo_sha256' => hash('sha256', $photoId),
            'source_button_sha256' => hash('sha256', $button),
            'identity_publication_id' => $identity['publication_id'],
            'identity_version_id' => $identity['version_id'],
            'identity_content_hash' => $identity['content_hash'],
        ];
        $originals[$target['publication_id']] = $target;
    }
    return [$pdo, $registry, $packet, $originals];
}

function telegramMainBindingFixturePacket(array $packet): array
{
    $bytes = json_encode($packet, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $digest = hash('sha256', $bytes);
    return [parseTelegramMainHotelBindingPacket($bytes, $digest, $packet['application_sha'], time()), $digest, $bytes];
}

function telegramMainBindingCatalogueFixturePackets(array $packet, array $catalogueIndexes, ?callable $mutateEvidence = null): array
{
    $catalogueRows = [];
    foreach ($catalogueIndexes as $index) {
        $row = $packet['rows'][$index];
        unset($row['identity_publication_id'], $row['identity_version_id'], $row['identity_content_hash']);
        $row['identity_kind'] = 'catalogue';
        $packet['rows'][$index] = $row;
        $catalogueRows[] = $row;
    }
    $evidence = [
        'schema' => 1,
        'operation' => 'telegram_main_hotel_catalogue_identity_v1',
        'application_sha' => $packet['application_sha'],
        'catalogue' => ['run_id' => 4, 'artifact_id' => 5, 'sha256' => hash('sha256', 'fixture catalogue artifact')],
        'rows' => $catalogueRows,
    ];
    if ($mutateEvidence !== null) {
        $evidence = $mutateEvidence($evidence);
    }
    $bytes = json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $digest = hash('sha256', $bytes);
    $packet['catalogue_evidence_sha256'] = $digest;
    return [$packet, $bytes, $digest];
}

function telegramMainBindingFixtureTables(PDO $pdo): array
{
    return [
        $pdo->query('SELECT * FROM post_publications ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM post_versions ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM post_observations ORDER BY publication_id,source_event_key')->fetchAll(),
    ];
}

function telegramMainBindingFixtureRejects(callable $operation): bool
{
    try {
        $operation();
    } catch (InvalidArgumentException | RuntimeException | JsonException $error) {
        return true;
    }
    return false;
}

function runTelegramMainHotelCatalogueBindingRegression(): void
{
    [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
    $packet['rows'] = array_slice($packet['rows'], 0, 4);
    $packet['rows'][1]['source_version_id'] += 100000;
    $catalogueIndexes = [0, 1, 3];
    [$cataloguePacket, $evidenceBytes, $evidenceDigest] = telegramMainBindingCatalogueFixturePackets($packet, $catalogueIndexes);
    [$plan, $digest] = telegramMainBindingFixturePacket($cataloguePacket);
    $evidence = parseTelegramMainHotelCatalogueEvidence($evidenceBytes, $evidenceDigest, $plan);
    $before = telegramMainBindingFixtureTables($pdo);
    $read = static fn(array $row): array => ['source_message_id' => $row['source_message_id']];
    $guard = static fn(array $row, callable $work): array => $work();

    postCheck('catalogue binding rejects evidence with a different approved digest', telegramMainBindingFixtureRejects(
        static fn() => parseTelegramMainHotelCatalogueEvidence($evidenceBytes, str_repeat('b', 64), $plan)));
    $changedBytes = str_replace('Atlas Dunes Resort', 'Unrelated Resort', $evidenceBytes);
    postCheck('catalogue binding detects changed evidence bytes before authorizing registry rows',
        $changedBytes !== $evidenceBytes && telegramMainBindingFixtureRejects(
            static fn() => parseTelegramMainHotelCatalogueEvidence($changedBytes, $evidenceDigest, $plan)));
    foreach (['source_message_id' => '999999', 'source_publication_id' => 999999, 'source_version_id' => 999999,
        'source_content_hash' => str_repeat('b', 64), 'source_photo_sha256' => str_repeat('c', 64),
        'source_button_sha256' => str_repeat('d', 64), 'hotel_id' => 99999, 'hotel_title' => 'Wrong Hotel'] as $field => $value) {
        [$badPacket, $badEvidence, $badDigest] = telegramMainBindingCatalogueFixturePackets($packet, $catalogueIndexes,
            static function (array $proof) use ($field, $value): array {
                $proof['rows'][0][$field] = $value;
                return $proof;
            });
        [$badPlan] = telegramMainBindingFixturePacket($badPacket);
        postCheck('catalogue binding requires exact proof pin ' . $field, telegramMainBindingFixtureRejects(
            static fn() => parseTelegramMainHotelCatalogueEvidence($badEvidence, $badDigest, $badPlan)));
    }
    postCheck('catalogue binding has no unauthenticated proof or fallback path',
        manualPostThrows(static fn() => restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest,
            static fn() => throw new LogicException('untrusted catalogue triggered the public probe'), $guard),
            'hotel_source_binding_catalogue_evidence_required')
        && $before === telegramMainBindingFixtureTables($pdo));
    [$otherRevision, $otherEvidence, $otherDigest] = telegramMainBindingCatalogueFixturePackets($packet, $catalogueIndexes,
        static fn(array $proof): array => array_replace($proof, ['application_sha' => str_repeat('b', 40)]));
    [$otherPlan] = telegramMainBindingFixturePacket($otherRevision);
    postCheck('catalogue evidence must attest the admitted application SHA',
        telegramMainBindingFixtureRejects(static fn() => parseTelegramMainHotelCatalogueEvidence($otherEvidence, $otherDigest, $otherPlan)));
    $substituted = $cataloguePacket;
    $substituted['rows'][0]['hotel_id'] = 99999;
    [$substitutedPlan, $substitutedDigest] = telegramMainBindingFixturePacket($substituted);
    postCheck('catalogue binding does not reuse an authenticated evidence object for different rows',
        telegramMainBindingFixtureRejects(static fn() => restoreTelegramMainHotelBindingPacket(
            $pdo, $registry, $substitutedPlan, $substitutedDigest, $read, $guard, $evidence))
        && $before === telegramMainBindingFixtureTables($pdo));

    // This small-channel snapshot is intentionally unusable as the old proof.
    $pdo->prepare("UPDATE post_versions SET state='requires_attention' WHERE id=?")
        ->execute([$packet['rows'][0]['identity_version_id']]);
    $routesBefore = $pdo->query('SELECT * FROM conversation_sources ORDER BY id')->fetchAll();
    $channelsBefore = $pdo->query('SELECT * FROM post_channels ORDER BY id')->fetchAll();
    $results = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $read, $guard, $evidence);
    $keptHotelMetadataOnly = true;
    foreach ([0, 2, 3] as $index) {
        $row = $plan['rows'][$index];
        $id = $row['source_publication_id'];
        $old = $originals[$id];
        $current = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $old['start_payload']);
        $expected = $old['snapshot'];
        $expected['metadata']['hotel_catalog_id'] = $row['hotel_id'];
        $expected['title'] = $row['hotel_title'];
        $catalogueReceipt = ($current['receipt']['identity_kind'] ?? null) === 'catalogue'
            && ($current['receipt']['catalogue_evidence_sha256'] ?? null) === $evidenceDigest;
        $keptHotelMetadataOnly = $keptHotelMetadataOnly && $current['snapshot'] === $expected
            && $current['content_hash'] === $old['content_hash'] && $current['start_payload'] === $old['start_payload']
            && $current['version_id'] === $results[$index]['version_id'] && $current['publication_id'] === $id
            && $current['receipt']['write_attempts'] === 0 && $current['receipt']['request_count'] === 0
            && $catalogueReceipt === ($index !== 2);
    }
    $stale = $plan['rows'][1]['source_publication_id'];
    postCheck('catalogue binding isolates a stale MID and preserves the independent catalogue and legacy rows',
        array_column($results, 'state') === ['restored', 'held', 'restored', 'restored']
        && $registry->publication($stale) === $originals[$stale] && $keptHotelMetadataOnly
        && (int)$pdo->query('SELECT SUM(write_attempts) FROM post_versions')->fetchColumn() === 0
        && $routesBefore === $pdo->query('SELECT * FROM conversation_sources ORDER BY id')->fetchAll()
        && $channelsBefore === $pdo->query('SELECT * FROM post_channels ORDER BY id')->fetchAll());

    [$repacked, $repackedEvidence, $repackedEvidenceDigest] = telegramMainBindingCatalogueFixturePackets(
        $packet, $catalogueIndexes, static function (array $proof): array {
            $proof['catalogue']['run_id']++;
            return $proof;
        });
    [$repackedPlan, $repackedDigest] = telegramMainBindingFixturePacket($repacked);
    $repackedProof = parseTelegramMainHotelCatalogueEvidence($repackedEvidence, $repackedEvidenceDigest, $repackedPlan);
    $after = telegramMainBindingFixtureTables($pdo);
    $replayed = restoreTelegramMainHotelBindingPacket($pdo, $registry, $repackedPlan, $repackedDigest, $read, $guard, $repackedProof);
    postCheck('catalogue binding replay preserves the first audited receipt across approved repackaging',
        $repackedEvidenceDigest !== $evidenceDigest && $repackedDigest !== $digest
        && array_column($replayed, 'state') === ['already_restored', 'held', 'already_restored', 'already_restored']
        && $after === telegramMainBindingFixtureTables($pdo));

    [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
    $packet['rows'] = array_slice($packet['rows'], 0, 2);
    [$packet, $evidenceBytes, $evidenceDigest] = telegramMainBindingCatalogueFixturePackets($packet, [0, 1]);
    [$plan, $digest] = telegramMainBindingFixturePacket($packet);
    $evidence = parseTelegramMainHotelCatalogueEvidence($evidenceBytes, $evidenceDigest, $plan);
    $held = $plan['rows'][0];
    $main = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
    $racingGuard = static function (array $row, callable $work) use ($pdo, $registry, $main, $held): array {
        if ($row['source_message_id'] === $held['source_message_id']) {
            telegramMainBindingFixturePublication($pdo, $registry, $main, 'anytour', 559998, 'Competing post', 'competing_photo',
                ['logical_id' => 'commercial-atlas-dunes-resort-' . $held['hotel_id'] . '-v1']);
        }
        return $work();
    };
    $raced = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $read, $racingGuard, $evidence);
    postCheck('catalogue binding rechecks legacy logical-ID duplicates after public reading and restores the next row',
        array_column($raced, 'state') === ['held', 'restored']
        && $raced[0]['reason'] === 'hotel_source_binding_duplicate_hotel'
        && $registry->publication($held['source_publication_id']) === $originals[$held['source_publication_id']]);
}

function telegramMainBindingFixturePublic(array $row, array $original, ?string $archiveButton = null): Closure
{
    $mid = $row['source_message_id'];
    $url = 'https://t.me/anytour/' . $mid;
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $caption = str_replace("\n", '<br>', $escape($original['snapshot']['text']));
    $archiveButton ??= 'https://t.me/anyru_bot?start=' . $original['start_payload'];
    $page = '<!doctype html><html><head><meta charset="utf-8"></head><body><article data-post="anytour/' . $mid . '">'
        . '<div class="tgme_widget_message_text">' . $caption . '</div>'
        . '<a class="tgme_widget_message_photo_wrap ' . $mid . '" href="' . $url . '"'
        . ' style="background-image:url(https://cdn-telegram.org/photo.jpg)"></a>'
        . '<time datetime="' . gmdate('c', $row['source_public_unixtime']) . '"></time>';
    $button = '<a class="tgme_widget_message_inline_button" href="' . $escape($archiveButton) . '">✈️ Рассчитать на мои даты</a>';
    $footer = '</article></body></html>';
    return static fn(string $requested): string => match ($requested) {
        $url . '?embed=1&mode=tme' => $page . $footer,
        'https://t.me/s/anytour?before=' . ((int)$mid + 1) => $page . $button . $footer,
        default => throw new LogicException('unexpected binding fixture public request'),
    };
}

final class TelegramMainBindingFixtureLostCommit extends PDO
{
    public bool $loseCommitReceipt = false;

    public function commit(): bool
    {
        $committed = parent::commit();
        if ($committed && $this->loseCommitReceipt) {
            $this->loseCommitReceipt = false;
            throw new PDOException('synthetic connection loss after commit');
        }
        return $committed;
    }
}

function runTelegramMainHotelBindingFailureRegression(): void
{
    $expired = 'hotel_source_binding_evidence_expired';
    $guard = static fn(array $row, callable $work): array => $work();
    foreach ([false, true] as $apply) {
        [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
        $packet['rows'] = array_slice($packet['rows'], 0, 3);
        [$plan, $digest] = telegramMainBindingFixturePacket($packet);
        $mids = array_column($plan['rows'], 'source_message_id');
        $before = telegramMainBindingFixtureTables($pdo);
        $now = $plan['observed_at'];
        $clock = static function () use (&$now): int { return $now; };
        $seen = [];
        $read = static function (array $row) use (&$now, &$seen, $mids, $plan): array {
            $seen[] = $row['source_message_id'];
            if ($row['source_message_id'] === $mids[1]) $now = $plan['expires_at'];
            return ['source_message_id' => $row['source_message_id']];
        };
        $stop = null;
        $results = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $read, $apply ? $guard : null,
            stopReason: $stop, clock: $clock);
        $report = telegramMainHotelBindingPacketReport($results, $mids, $stop);
        $label = $apply ? 'registry-only apply' : 'read-only preview';
        postCheck('binding v2 ' . $label . ' keeps its completed prefix when evidence expires during the next read',
            $report['ok'] === false && $report['stop_reason'] === $expired
            && array_column($report['results'], 'state') === [$apply ? 'restored' : 'ready']
            && $report['unreached_message_ids'] === array_slice($mids, 1) && $seen === array_slice($mids, 0, 2)
            && $registry->publication($plan['rows'][1]['source_publication_id']) === $originals[$plan['rows'][1]['source_publication_id']]
            && $registry->publication($plan['rows'][2]['source_publication_id']) === $originals[$plan['rows'][2]['source_publication_id']]
            && !$pdo->inTransaction());
        $after = telegramMainBindingFixtureTables($pdo);
        postCheck('binding v2 ' . $label . ' creates no version or receipt for unreached MID',
            $apply ? count($after[1]) === count($before[1]) + 1 && count($after[2]) === count($before[2]) + 1
                : $after === $before);

        postCheck('binding v2 refuses expiry on entry before any public read',
            manualPostThrows(static fn() => restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest,
                static fn() => throw new LogicException('expired evidence started public read'), clock: $clock), $expired)
            && telegramMainBindingFixtureTables($pdo) === $after);
    }

    [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
    $packet['rows'] = array_slice($packet['rows'], 0, 3);
    [$plan, $digest] = telegramMainBindingFixturePacket($packet);
    $mids = array_column($plan['rows'], 'source_message_id');
    $second = $plan['rows'][1];
    $clock = static function () use ($pdo, $plan, $second): int {
        if ($pdo->inTransaction()) {
            $id = (int)$pdo->query('SELECT current_version_id FROM post_publications WHERE id=' . $second['source_publication_id'])->fetchColumn();
            if ($id !== $second['source_version_id']) return $plan['expires_at'];
        }
        return $plan['observed_at'];
    };
    $before = telegramMainBindingFixtureTables($pdo);
    $stop = null;
    $results = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest,
        static fn(): array => [], $guard, stopReason: $stop, clock: $clock);
    $report = telegramMainHotelBindingPacketReport($results, $mids, $stop);
    $after = telegramMainBindingFixtureTables($pdo);
    postCheck('binding v2 rolls back an expired uncommitted successor and retains earlier verified receipts',
        $report['ok'] === false && $report['stop_reason'] === $expired
        && array_column($report['results'], 'state') === ['restored']
        && $report['unreached_message_ids'] === array_slice($mids, 1)
        && count($after[1]) === count($before[1]) + 1 && count($after[2]) === count($before[2]) + 1
        && $registry->publication($second['source_publication_id']) === $originals[$second['source_publication_id']]
        && !$pdo->inTransaction());

    foreach ([false, true] as $apply) {
        [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
        $packet['rows'] = array_slice($packet['rows'], 0, 3);
        [$plan, $digest] = telegramMainBindingFixturePacket($packet);
        $mids = array_column($plan['rows'], 'source_message_id');
        $badDates = [$mids[0] => '', $mids[1] => '2026-02-31T12:00:00+00:00'];
        $public = static function (array $row) use ($originals, $mids, $badDates): array {
            $read = telegramMainBindingFixturePublic($row, $originals[$row['source_publication_id']]);
            $mid = $row['source_message_id'];
            $fixture = isset($badDates[$mid]) ? static fn(string $url): string => str_replace(
                gmdate('c', $row['source_public_unixtime']), $badDates[$mid], $read($url)) : $read;
            return observeTelegramSourceBindingPublic($row, $fixture, true, $mids);
        };
        $before = telegramMainBindingFixtureTables($pdo);
        $results = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $public, $apply ? $guard : null);
        postCheck('binding v2 holds malformed dates and independently continues a valid public MID in ' . ($apply ? 'apply' : 'preview'),
            array_column($results, 'state') === ['held', 'held', $apply ? 'restored' : 'ready']
            && $results[0]['reason'] === 'public_caption_or_date_unavailable'
            && $results[1]['reason'] === 'public_caption_or_date_unavailable'
            && ($apply || telegramMainBindingFixtureTables($pdo) === $before));
    }

    $sample = $plan['rows'][0];
    $mid = $sample['source_message_id'];
    $body = telegramMainBindingFixturePublic($sample, $originals[$sample['source_publication_id']])(
        'https://t.me/anytour/' . $mid . '?embed=1&mode=tme');
    $timezoneless = gmdate('Y-m-d H:i:s', $sample['source_public_unixtime']);
    $legacy = str_replace(gmdate('c', $sample['source_public_unixtime']), $timezoneless, $body);
    postCheck('legacy public widget still accepts a valid timezone-free datetime',
        parseTransferPublicWidget($legacy, 'anytour', $mid)['published_unixtime'] === (new DateTimeImmutable($timezoneless))->getTimestamp()
        && manualPostThrows(static fn() => parseTransferPublicWidget($legacy, 'anytour', $mid, strictDate: true),
            'public_caption_or_date_unavailable'));
    postCheck('binding v2 normalizes a malformed public datetime before it can abort the batch',
        manualPostThrows(static fn() => parseTransferPublicWidget(
            str_replace(gmdate('c', $sample['source_public_unixtime']), 'broken', $body), 'anytour', $mid, strictDate: true),
            'public_caption_or_date_unavailable'));

    [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
    $packet['rows'] = array_slice($packet['rows'], 0, 2);
    $first = $packet['rows'][0];
    $malformed = $originals[$first['source_publication_id']]['snapshot'];
    $malformed['published_at'] = '2026-02-31 12:00:00';
    $packet['rows'][0]['source_public_unixtime'] = (new DateTimeImmutable('2026-03-03T12:00:00+00:00'))->getTimestamp();
    $pdo->prepare('UPDATE post_versions SET snapshot_json=? WHERE id=?')->execute([
        json_encode($malformed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $first['source_version_id'],
    ]);
    [$plan, $digest] = telegramMainBindingFixturePacket($packet);
    $before = telegramMainBindingFixtureTables($pdo);
    $results = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, static fn(): array => []);
    postCheck('binding v2 rejects a native calendar rollover even when it would match the approved timestamp',
        array_column($results, 'state') === ['held', 'ready']
        && $results[0]['reason'] === 'hotel_source_binding_identity_changed'
        && telegramMainBindingFixtureTables($pdo) === $before);
}

function runTelegramMainHotelBindingRegression(): void
{
    $urls = [];
    $newestWindow = '<div data-post="anytour/9010"></div><div data-post="anytour/9009"></div>';
    $otherWindow = '<div data-post="anytour/9001"></div>';
    $windowReader = \AnyTour\ExistingPostBatch\telegramMainBindingPublicReader(['9010', '9009', '9001'],
        static function (string $url) use (&$urls, $newestWindow, $otherWindow): string {
            $urls[] = $url;
            return str_ends_with($url, 'before=9011') ? $newestWindow : $otherWindow;
        });
    $windowHost = 'https://t.me/s/anytour?before=';
    postCheck('binding v2 shares only archive windows covering the exact MID',
        $windowReader($windowHost.'9011') === $newestWindow
        && $windowReader($windowHost.'9010') === $newestWindow
        && $windowReader($windowHost.'9002') === $otherWindow
        && $urls === [$windowHost.'9011', $windowHost.'9002']);
    postCheck('binding v2 archive reuse preserves exact embed requests and rejects foreign MIDs',
        $windowReader('https://t.me/anytour/9009?embed=1&mode=tme') === $otherWindow
        && count($urls) === 3
        && manualPostThrows(
            static fn() => $windowReader($windowHost.'9003'), 'hotel_source_binding_public_scope_invalid'));
    postCheck('binding v2 matches exact rated title below a generic opening without matching a namesake',
        \AnyTour\ExistingPostBatch\telegramMainHotelCaptionHasTitle(
            "Горящий тур\nУ отеля Hotel Exact 5* новый пляж", 'Hotel Exact')
        && !\AnyTour\ExistingPostBatch\telegramMainHotelCaptionHasTitle(
            "Горящий тур\nHotel Exact Palace 5* — новый отель", 'Hotel Exact'));
    [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
    [$plan, $digest, $bytes] = telegramMainBindingFixturePacket($packet);
    $before = telegramMainBindingFixtureTables($pdo);
    $observed = [];
    $public = static function (array $row) use ($pdo, &$observed): array {
        if ($pdo->inTransaction()) throw new LogicException('public read took place inside a registry transaction');
        $observed[] = $row['source_message_id'];
        return ['source_message_id' => $row['source_message_id']];
    };
    $guarded = [];
    $guard = static function (array $row, callable $work) use (&$guarded): array {
        $guarded[] = $row['source_message_id'];
        return $work();
    };
    $preview = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $public);
    postCheck('binding v2 previews seven arbitrary MID without changing registry tables',
        array_column($preview, 'state') === array_fill(0, 7, 'ready')
        && $observed === array_column($packet['rows'], 'source_message_id')
        && $before === telegramMainBindingFixtureTables($pdo));

    $sample = $packet['rows'][0];
    $sampleOriginal = $originals[$sample['source_publication_id']];
    $sampleMids = array_column($packet['rows'], 'source_message_id');
    $read = telegramMainBindingFixturePublic($sample, $sampleOriginal);
    $widget = observeTelegramSourceBindingPublic($sample, $read, true, $sampleMids);
    postCheck('binding v2 reads exact embed and archive widgets for an arbitrary admitted MID',
        $widget['source_message_id'] === $sample['source_message_id']
        && $widget['caption_sha256'] === $sample['source_public_caption_sha256']
        && $widget['button_sha256'] === $sample['source_button_sha256']
        && $widget['photo_marker_sha256'] === $sample['source_public_photo_sha256']);
    $foreignButton = telegramMainBindingFixturePublic($sample, $sampleOriginal, 'https://t.me/anyru_bot?start=p_' . str_repeat('z', 24));
    postCheck('binding v2 rejects an unrelated archive token and never reads a MID outside the package',
        manualPostThrows(static fn() => observeTelegramSourceBindingPublic($sample, $foreignButton, true, $sampleMids),
            'hotel_source_binding_public_button_changed')
        && manualPostThrows(static fn() => observeTelegramSourceBindingPublic($sample,
            static fn() => throw new LogicException('out-of-scope MID triggered read'), true, [$sampleMids[1]]),
            'hotel_source_binding_public_scope_invalid'));

    $foreignPublicPost = $sampleOriginal;
    $foreignPublicPost['snapshot']['text'] = 'A different hotel on the public post';
    $splitProof = $packet;
    $splitProof['rows'] = [array_replace($sample, [
        'source_public_caption_sha256' => hash('sha256', $foreignPublicPost['snapshot']['text']),
    ])];
    [$splitPlan, $splitDigest] = telegramMainBindingFixturePacket($splitProof);
    $splitPublic = static fn(array $row): array => observeTelegramSourceBindingPublic($row,
        telegramMainBindingFixturePublic($row, $foreignPublicPost), true, $sampleMids);
    $splitResult = restoreTelegramMainHotelBindingPacket($pdo, $registry, $splitPlan, $splitDigest, $splitPublic);
    postCheck('binding v2 holds separately matching native and public fingerprints that describe different captions',
        ($splitResult[0]['state'] ?? null) === 'held' && $before === telegramMainBindingFixtureTables($pdo));

    $originalTimeZone = date_default_timezone_get();
    date_default_timezone_set('Europe/Moscow');
    try {
        $nonUtcPreview = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest,
            static fn(array $row): array => ['source_message_id' => $row['source_message_id']]);
    } finally {
        date_default_timezone_set($originalTimeZone);
    }
    postCheck('binding v2 compares the stored UTC Telegram date independently of the runtime timezone',
        array_column($nonUtcPreview, 'state') === array_fill(0, 7, 'ready'));

    $invalidInputs = [];
    $invalidInputs['wrong approval digest'] = [$bytes, str_repeat('b', 64), $packet['application_sha'], time()];
    $invalidInputs['wrong application revision'] = [$bytes, $digest, str_repeat('b', 40), time()];
    $invalidInputs['expired approval'] = [$bytes, $digest, $packet['application_sha'], $packet['expires_at'] + 1];
    $duplicateKeyBytes = str_replace('"schema":2', '"schema":2,"schema":2', $bytes);
    $invalidInputs['ambiguous duplicate JSON key'] = [$duplicateKeyBytes, hash('sha256', $duplicateKeyBytes), $packet['application_sha'], time()];
    $malformedPackets = ['v1 uses the old format' => array_replace($packet, ['schema' => 1])];
    foreach (['source_message_id', 'source_publication_id', 'hotel_id'] as $key) {
        $collision = $packet;
        $collision['rows'][6][$key] = $collision['rows'][0][$key];
        $malformedPackets['duplicate ' . $key] = $collision;
    }
    $forgedScope = $packet;
    $forgedScope['rows'][0]['source_message_id'] = '01';
    $malformedPackets['noncanonical MID'] = $forgedScope;
    foreach ($invalidInputs as $label => $arguments) {
        postCheck('binding v2 rejects ' . $label, telegramMainBindingFixtureRejects(
            static fn() => parseTelegramMainHotelBindingPacket(...$arguments)));
    }
    foreach ($malformedPackets as $label => $invalidPacket) {
        postCheck('binding v2 rejects ' . $label, telegramMainBindingFixtureRejects(
            static fn() => telegramMainBindingFixturePacket($invalidPacket)));
    }
    postCheck('binding v2 invalid packages have no registry side effects', $before === telegramMainBindingFixtureTables($pdo));

    $applied = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $public, $guard);
    $after = telegramMainBindingFixtureTables($pdo);
    $confirmed = array_column($applied, null, 'publication_id');
    $preserved = true;
    foreach ($packet['rows'] as $row) {
        $id = $row['source_publication_id'];
        $old = $originals[$id];
        $current = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $old['start_payload']);
        $desired = $old['snapshot'];
        $desired['title'] = $row['hotel_title'];
        $desired['metadata']['hotel_catalog_id'] = $row['hotel_id'];
        $preserved = $preserved && $current['publication_id'] === $id && $current['version_id'] !== $old['version_id']
            && $current['version_id'] === $confirmed[$id]['version_id'] && $current['snapshot'] === $desired
            && $current['content_hash'] === $old['content_hash'] && $current['start_payload'] === $old['start_payload']
            && SourceQualificationPrompt::publicationContext($current)['hotel_name'] === $row['hotel_title']
            && $current['receipt']['write_attempts'] === 0 && $current['receipt']['request_count'] === 0
            && $old['snapshot'] === $registry->versionForPublication($id, $old['version_id'])['snapshot'];
    }
    postCheck('binding v2 changes only hotel metadata and retains origin, token, keyboard, caption, photo, timestamp and URL',
        array_column($applied, 'state') === array_fill(0, 7, 'restored') && $preserved
        && count($after[1]) === count($before[1]) + 7 && count($after[2]) === count($before[2]) + 7
        && $guarded === array_column($packet['rows'], 'source_message_id')
        && $registry->pendingPublications('anytour', 'telegram', 'anyru_bot') === []
        && (int)$pdo->query('SELECT SUM(write_attempts) FROM post_versions')->fetchColumn() === 0);

    $repacked = $packet;
    $repacked['rows'] = array_reverse($repacked['rows']);
    $repacked['expires_at']++;
    [$repackedPlan, $repackedDigest] = telegramMainBindingFixturePacket($repacked);
    $replayed = restoreTelegramMainHotelBindingPacket($pdo, $registry, $repackedPlan, $repackedDigest, $public, $guard);
    postCheck('binding v2 repackaging a previously confirmed row does not mint a second version or observation',
        $digest !== $repackedDigest && array_column($replayed, 'state') === array_fill(0, 7, 'already_restored')
        && $after === telegramMainBindingFixtureTables($pdo));

    [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture();
    $packet['rows'][1]['source_content_hash'] = str_repeat('e', 64);
    $packet['rows'][2]['hotel_id'] = 99002;
    $unknown = $packet['rows'][3]['source_version_id'];
    $pdo->prepare("INSERT INTO post_versions (publication_id,version_number,content_hash,snapshot_json,state,write_attempts,created_at,updated_at)
        SELECT publication_id,version_number+1,content_hash,snapshot_json,'unknown',1,created_at,updated_at FROM post_versions WHERE id=?")
        ->execute([$unknown]);
    $main = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
    $existingHotel = $packet['rows'][4]['hotel_id'];
    telegramMainBindingFixturePublication($pdo, $registry, $main, 'anytour', 559999, 'Already assigned post', 'stable_other_photo',
        ['logical_id' => 'commercial-mountain-laurel-lodge-' . $existingHotel . '-v1']);
    $badButton = $packet['rows'][5]['source_message_id'];
    $publicWithMismatch = static function (array $row) use ($badButton): array {
        if ($row['source_message_id'] === $badButton) throw new RuntimeException('hotel_source_binding_public_button_changed');
        return ['source_message_id' => $row['source_message_id']];
    };
    [$plan, $digest] = telegramMainBindingFixturePacket($packet);
    $mixed = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $publicWithMismatch, $guard);
    $byPublication = array_column($mixed, null, 'publication_id');
    $heldReasons = [
        1 => 'hotel_source_binding_changed',
        2 => 'hotel_source_binding_identity_changed',
        3 => 'hotel_source_binding_held',
        4 => 'hotel_source_binding_duplicate_hotel',
        5 => 'hotel_source_binding_public_button_changed',
    ];
    $mixedIsolated = true;
    foreach ($packet['rows'] as $index => $row) {
        $id = $row['source_publication_id'];
        $current = $registry->publication($id);
        $expectedState = isset($heldReasons[$index]) ? 'held' : 'restored';
        $mixedIsolated = $mixedIsolated && ($byPublication[$id]['state'] ?? null) === $expectedState;
        if ($expectedState === 'held') {
            $mixedIsolated = $mixedIsolated && $current === $originals[$id]
                && ($byPublication[$id]['reason'] ?? null) === $heldReasons[$index];
        }
    }
    postCheck('binding v2 continues independent rows after stale versions, wrong hotel, unknown writer, duplicate and changed public button',
        $mixedIsolated && !$pdo->inTransaction());

    [$pdo, $registry, $packet] = telegramMainBindingFixture();
    $packet['rows'] = [$packet['rows'][0]];
    $id = $packet['rows'][0]['source_publication_id'];
    [$plan, $digest] = telegramMainBindingFixturePacket($packet);
    $beforeFailure = telegramMainBindingFixtureTables($pdo);
    $pdo->exec("CREATE TRIGGER fail_v2_observation BEFORE INSERT ON post_observations WHEN NEW.publication_id=$id
        BEGIN SELECT RAISE(FAIL,'synthetic observation insert failure'); END");
    try {
        $result = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest,
            static fn(array $row): array => ['source_message_id' => $row['source_message_id']], $guard);
        $failed = ($result[0]['state'] ?? null) !== 'restored';
    } catch (RuntimeException $error) {
        $failed = true;
    }
    postCheck('binding v2 rolls back successor and CAS when observation insertion fails',
        $failed && !$pdo->inTransaction() && $beforeFailure === telegramMainBindingFixtureTables($pdo));

    $databaseFile = tempnam(sys_get_temp_dir(), 'anytour-bind-');
    if ($databaseFile === false) throw new RuntimeException('binding fixture persistent database unavailable');
    try {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $dsn = 'sqlite:' . $databaseFile;
        $lost = new TelegramMainBindingFixtureLostCommit($dsn, null, null, $options);
        [$pdo, $registry, $packet, $originals] = telegramMainBindingFixture($lost);
        [$plan, $digest] = telegramMainBindingFixturePacket($packet);
        $lost->loseCommitReceipt = true;
        $readback = static fn(array $row): array => ['source_message_id' => $row['source_message_id']];
        $unknown = restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest, $readback, $guard);
        $freshConnection = new PDO($dsn, null, null, $options);
        $freshRegistry = new ChannelPostRegistryService($freshConnection);
        $first = $packet['rows'][0];
        $second = $packet['rows'][1];
        $reconciled = $freshRegistry->publication($first['source_publication_id']);
        postCheck('binding v2 marks a lost commit receipt unknown and stops before attempting the remaining MID',
            array_column($unknown, 'state') === ['unknown']
            && $unknown[0]['publication_id'] === $first['source_publication_id']
            && $reconciled['version_id'] !== $first['source_version_id']
            && $freshRegistry->publication($second['source_publication_id']) === $originals[$second['source_publication_id']]);

        $packet['rows'] = [$first];
        [$plan, $digest] = telegramMainBindingFixturePacket($packet);
        $verifiedTables = telegramMainBindingFixtureTables($freshConnection);
        $reconciledRetry = restoreTelegramMainHotelBindingPacket($freshConnection, $freshRegistry, $plan, $digest, $readback, $guard);
        postCheck('binding v2 can reconcile a durable commit on a fresh connection without replaying it',
            array_column($reconciledRetry, 'state') === ['already_restored']
            && $reconciledRetry[0]['version_id'] === $reconciled['version_id']
            && telegramMainBindingFixtureTables($freshConnection) === $verifiedTables);
    } finally {
        unlink($databaseFile);
    }

    require_once __DIR__.'/telegram_main_hotel_revision_binding.php';
    runTelegramMainHotelRevisionBindingRegression();
    runTelegramMainHotelCatalogueBindingRegression();
    runTelegramMainHotelBindingFailureRegression();
}
