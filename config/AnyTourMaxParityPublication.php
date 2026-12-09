<?php
declare(strict_types=1);

/** Immutable admission scope for the existing MAX photo publisher. */
final class AnyTourMaxParityPublication
{
    public const CHANNEL_ID = '-72182945320979';
    public const CHANNEL_URL = 'https://max.ru/channel_anytoour';
    public const BITRIX_SOURCE_ID = 1538;
    public const REGIONS = [1, 213];
    public const BOT_URL = 'https://max.ru/id9704048781_1_bot';
    public const CTA = 'Рассчитать на мои даты';
    public const MAX_ROWS = 10;
    public const STEP3_MANIFEST_SHA = '18b00ee446070c839f7e8641d04535a55e2f055d07cfffa30ad4883f9f7df147';
    public const STEP3_CAPTIONS_SHA = '693cbeaa222c2409a0eb3909fa54ca0a0777d845885ba1c34e0dedec79877e99';
    public const WAVE2_MANIFEST_SHA = '258bf59c77e6cc1711d58d220415af8fefc950ebbf1ce610692f4be622f53a06';
    private const WAVE2_IDS = [56002, 55750, 319, 152750, 76638, 77792, 2631];

    private function __construct(
        public readonly string $sourceSha,
        public readonly int $batch,
        private readonly array $rows
    ) {}

    public static function fromManifest(string $raw, int $batch): self
    {
        if ($raw === '' || strlen($raw) > 160000 || $batch < 1 || $batch > 24) {
            throw new InvalidArgumentException('max_parity_input_outside_scope');
        }
        $sha = hash('sha256', $raw);
        $expected = $batch <= 23 ? self::STEP3_MANIFEST_SHA : self::WAVE2_MANIFEST_SHA;
        if (!hash_equals($expected, $sha)) {
            throw new InvalidArgumentException('max_parity_manifest_sha_changed');
        }
        $manifest = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        $rows = [];
        if ($batch <= 23) {
            $destination = $manifest['destination'];
            if ($destination['url'] !== self::CHANNEL_URL || $destination['chat_id'] !== self::CHANNEL_ID
                || $destination['source_id'] !== self::BITRIX_SOURCE_ID || $destination['regions'] !== self::REGIONS
                || $destination['installed_native_bot'] !== self::BOT_URL || $destination['button_text'] !== self::CTA
                || count($manifest['source_material_batches']) !== 23) {
                throw new InvalidArgumentException('max_parity_destination_changed');
            }
            foreach ($manifest['source_material_batches'][$batch - 1] as $entry) {
                $mid = $entry['telegram_mid'];
                $tv = $entry['tvid'];
                if (!is_int($mid) || $mid <= 0 || $entry['telegram_url'] !== 'https://t.me/anytour/' . $mid) {
                    throw new InvalidArgumentException('max_parity_telegram_source_changed');
                }
                $rows[] = self::row($tv, $entry['offer_id'], $entry['catalog_anytour_id'], $entry['cover_url'],
                    $entry['cover_sha256'], $entry['telegram_url'], null);
            }
            if (count($rows) !== ($batch === 23 ? 7 : self::MAX_ROWS)) {
                throw new InvalidArgumentException('max_parity_batch_count_changed');
            }
        } else {
            if (array_column($manifest['rows'], 'hotel_id') !== self::WAVE2_IDS) {
                throw new InvalidArgumentException('max_parity_wave2_scope_changed');
            }
            foreach ($manifest['rows'] as $entry) {
                $tv = $entry['hotel_id'];
                $rows[] = self::row($tv, 'max_' . $tv, $entry['anytour_canonical_id'], $entry['photo_url'],
                    $entry['photo_sha256'], null, $entry['text']);
                $rows[array_key_last($rows)]['hotel_name'] = $entry['hotel'];
            }
        }
        if (count(array_unique(array_column($rows, 'hotel_id'))) !== count($rows)) {
            throw new InvalidArgumentException('max_parity_duplicate_hotel');
        }
        return new self($sha, $batch, $rows);
    }

    private static function row(int $hotelId, string $offer, int $catalogId, string $cover, string $coverSha,
        ?string $telegramUrl, ?string $text): array
    {
        if ($hotelId <= 0 || $catalogId <= 0 || $offer !== 'max_' . $hotelId
            || preg_match('~\Ahttps://raw\.githubusercontent\.com/pyatkoff/max-search-bot/[a-f0-9]{40}/\.github/traffic-publish/[A-Za-z0-9/_\.-]+\.png\z~D', $cover) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/D', $coverSha) !== 1) {
            throw new InvalidArgumentException('max_parity_source_row_invalid');
        }
        return ['hotel_id'=>$hotelId, 'offer_id'=>$offer, 'catalog_id'=>$catalogId, 'cover_url'=>$cover,
            'cover_sha256'=>$coverSha, 'telegram_url'=>$telegramUrl, 'source_caption'=>$text];
    }

    public function rows(): array
    {
        return $this->rows;
    }

    /** Read the exact native read-only caption receipt, preserving its audited TVID ↔ MID pairing. */
    public function withCaptions(string $receipt): array
    {
        $rows = $this->rows;
        if ($this->batch === 24) {
            if ($receipt !== '') {
                throw new InvalidArgumentException('max_parity_wave2_unexpected_captions');
            }
            return $rows;
        }
        if (strlen($receipt) > 2_000_000 || !hash_equals(self::STEP3_CAPTIONS_SHA, hash('sha256', $receipt))) {
            throw new InvalidArgumentException('max_parity_caption_receipt_changed');
        }
        $decoded = json_decode($receipt, true, 32, JSON_THROW_ON_ERROR);
        $source = $decoded['source_material_batches'][$this->batch - 1] ?? [];
        if (array_column($source, 'tvid') !== array_column($rows, 'hotel_id')) {
            throw new InvalidArgumentException('max_parity_caption_batch_changed');
        }
        foreach ($rows as $i => &$row) {
            $entry = $source[$i];
            $caption = $entry['source_caption'];
            if ($entry['telegram_url'] !== $row['telegram_url'] || $entry['offer_id'] !== $row['offer_id']
                || $entry['cover_url'] !== $row['cover_url'] || $entry['cover_sha256'] !== $row['cover_sha256']
                || $entry['state'] !== 'source_material_verified'
                || !hash_equals($entry['source_caption_sha256'], hash('sha256', $caption))) {
                throw new InvalidArgumentException('max_parity_caption_source_changed');
            }
            $row['hotel_name'] = $entry['hotel_name'];
            $row['source_caption'] = $caption;
        }
        unset($row);
        return $rows;
    }

    public function admitsHotel(int $hotelId): bool
    {
        return in_array($hotelId, array_column($this->rows, 'hotel_id'), true);
    }

    /** The caller reads this permit from the existing protected release owner's directory. */
    public function verifyPermit(array $permit, string $app, string $run, string $preparationSha, int $now): void
    {
        $scope = [
            'manifest_sha256'=>$this->sourceSha, 'batch'=>$this->batch, 'channel_id'=>self::CHANNEL_ID,
            'bitrix_source_id'=>self::BITRIX_SOURCE_ID, 'regions'=>self::REGIONS, 'bot_url'=>self::BOT_URL,
            'button_text'=>self::CTA, 'hotel_ids'=>array_column($this->rows, 'hotel_id'),
            'application_sha'=>$app, 'run_id'=>$run,
            'preparation_sha256'=>$preparationSha,
        ];
        foreach ($scope as $field=>$value) {
            if (!array_key_exists($field, $permit) || $permit[$field] !== $value) {
                throw new InvalidArgumentException('max_parity_permit_scope_changed');
            }
        }
        $issued = $permit['issued_at'] ?? null;
        $expires = $permit['expires_at'] ?? null;
        if (!is_int($permit['release_slot_comment_id'] ?? null) || $permit['release_slot_comment_id'] <= 0
            || array_diff_key($permit, $scope + ['issued_at'=>null, 'expires_at'=>null, 'release_slot_comment_id'=>null])
            || preg_match('/\A[a-f0-9]{40}\z/D', $app) !== 1
            || preg_match('/\A[1-9][0-9]*\z/D', $run) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/D', $preparationSha) !== 1
            || !is_int($issued) || !is_int($expires) || $issued > $now
            || $expires <= $now || $expires - $issued > 900) {
            throw new InvalidArgumentException('max_parity_permit_invalid_or_expired');
        }
    }
}
