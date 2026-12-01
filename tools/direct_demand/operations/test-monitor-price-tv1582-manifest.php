<?php
declare(strict_types=1);

// Isolated fixture. No database, provider transport, filesystem journal or live read.
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-tv1582-manifest.php';

final class ChannelPostRegistryService {
    public array $calls = [];
    public function __construct(public array $old, public array $telegram) {}
    public function versionForPublication(int $pub, int $version): array {
        $this->calls[] = [$pub, $version];
        return $this->old;
    }
    public function publication(int $id): array {
        $this->calls[] = [$id];
        return $this->telegram;
    }
}

$roster = json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')), true, 64, JSON_THROW_ON_ERROR);
$row = array_values(array_filter($roster['rows'], static fn(array $r):bool => $r['tourvisor_hotel_id'] === 1582))[0];
$source = json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'), true, 64, JSON_THROW_ON_ERROR)['hotels'][0]['source'];
$stamp = '2026-12-01T02:00:00Z';
$record = '090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
$offer = array_replace($source['item']['offers'][0], ['recordId'=>$record, 'tourvisorHotelId'=>1582,
    'searchId'=>'14304471041', 'price'=>132270, 'departureDate'=>'2026-12-06',
    'ageSecondsAtExport'=>60, 'expiresAt'=>'2026-12-01T02:15:00Z']);
$source['generatedAt'] = $stamp;
$source['observationWindowHours'] = 36;
$source['scope']['tourvisorHotelIds'] = [1582];
$source['item']['tourvisorHotelId'] = 1582;
$source['item']['offers'] = [$offer];
$price = monitor_price_observation($source, 1582, strtotime($stamp));
$old = ['platform'=>'max', 'project_key'=>'anytour', 'publication_id'=>380, 'version_id'=>18500,
    'external_message_id'=>'mid.ffffb6caf0606fed01a1a3748c2128f9', 'snapshot'=>['post_url'=>$row['posts']['max'], 'text'=>'Старая цена MAX / 115 454 ₽']];
$telegram = ['platform'=>'telegram', 'project_key'=>'anytour', 'publication_id'=>378, 'version_id'=>18662,
    'external_message_id'=>'147', 'snapshot'=>['post_url'=>$row['posts']['telegram'], 'text'=>'Старая цена Telegram / 115 454 ₽']];
$child = ['operation'=>monitor_price_operation($price), 'manifest_hash'=>'7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770',
    'monitor_snapshot'=>$source, 'feed_binding'=>$row['feed_binding'], 'posts'=>['max:voyage-belek'=>['plan'=>[
        'old_version_id'=>18500, 'publication_id'=>380, 'message_id'=>$old['external_message_id'],
        'post_url'=>$row['posts']['max'], 'monitor_price'=>$price,
    ]]]];
$now = strtotime($stamp) + 3600;
$before = ['max'=>$old, 'telegram'=>$telegram];
$raw = monitor_tv1582_manifest_bytes($row, $source, $price, $before);
// Golden wire SHA from the original ordinary encoder on b111df1 and the synthetic versions above.
monitor_price_require(hash('sha256', $raw) === '399f31e27075ee7c687e6be874fe5fd176b7446950c4961e06fa6e6eb2bfe9d9', 'tv1582_fixture_wire_changed');

$failure = static function (array $c, ChannelPostRegistryService $reader, int $when, string $reason) use ($row): void {
    try {
        monitor_tv1582_original_manifest($row, $c, $reader, $when);
    } catch (RuntimeException $error) {
        monitor_price_require($error->getMessage() === $reason, $error->getMessage());
        return;
    }
    throw new RuntimeException('tv1582_unexpected_manifest');
};
$reader = new ChannelPostRegistryService($old, $telegram);
// All bindings check out, but synthetic historical captions cannot stand in for production bytes.
$failure($child, $reader, $now, 'tv1582_original_manifest_hash_stop');
monitor_price_require($reader->calls === [[380,18500], [378]], 'tv1582_fixture_history_read_changed');

$wrongTg = $telegram;
$wrongTg['version_id']++;
$failure($child, new ChannelPostRegistryService($old, $wrongTg), $now, 'tv1582_original_publication_version_stop');
$wrongMax = $old;
$wrongMax['external_message_id'] = 'other';
$failure($child, new ChannelPostRegistryService($wrongMax, $telegram), $now, 'tv1582_original_publication_version_stop');
$reader = new ChannelPostRegistryService($old, $telegram);
$failure($child, $reader, strtotime($price['observed_at']) + 36 * 3600, 'tv1582_original_minimum_not_usable_stop');
monitor_price_require($reader->calls === [], 'tv1582_expired_fixture_read_registry');
echo "TV1582 original manifest fixtures passed\n";
