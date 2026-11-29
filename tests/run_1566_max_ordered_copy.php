<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/integrations/ChannelPostIncomingAdapter.php';
require $root . '/tools/direct_demand/operations/max-existing-photo/editor.php';

function expectResult(bool $condition, string $description): void
{
    if (!$condition) throw new LogicException($description);
}

function expectRefusal(callable $action, string $reason): void
{
    try {
        $action();
    } catch (RuntimeException $e) {
        expectResult($e->getMessage() === $reason, "Expected $reason, received " . $e->getMessage());
        return;
    }
    throw new LogicException("Expected $reason");
}

// No network or database. The actual MAX adapter normalizes every simulated response.
final class ChannelPostApiTransport
{
    public static array $messages = [];
    public static function buttonRequest(string $platform, string $method, string $path, array $query, $body): array
    {
        expectResult($platform === 'max' && $method === 'GET' && str_starts_with($path, '/messages/')
            && $query === [] && $body === null, 'Fixture allows only GET by exact MID');
        $mid = substr($path, strlen('/messages/'));
        return ['http'=>200, 'data'=>self::$messages[$mid]];
    }
}

final class TargetRecord extends PDOStatement
{
    public function __construct(private readonly array $expected, private readonly array $ids) {}
    public function execute(?array $params = null): bool
    {
        expectResult($params === $this->expected, 'Look up the selected MID in the main-channel registry');
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        expectResult($mode === PDO::FETCH_COLUMN, 'Read registered publication IDs');
        return $this->ids;
    }
}

final class FixtureRegistryConnection extends PDO
{
    public array $ids = [];
    public function __construct(private readonly string $targetMid) {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        expectResult($query === 'SELECT id FROM post_publications WHERE post_channel_id=? AND external_message_id=?',
            'Expected a read-only lookup');
        return new TargetRecord([MAIN_REGISTRY,$this->targetMid], $this->ids);
    }
}

function mediaAttachment(string $type, int $id): array
{
    $identity = $type === 'image' ? 'photo_id' : 'id';
    return ['type'=>$type, 'payload'=>[$identity=>(string)$id, 'token'=>'fixture_' . $id]];
}

function message(string $mid, int $timestamp, array $attachments, string $text, array $markup = []): array
{
    return ['timestamp'=>$timestamp, 'url'=>maxEditUrl($mid, MAIN_MAX),
        'recipient'=>['chat_type'=>'channel', 'chat_id'=>MAIN_MAX],
        'body'=>['mid'=>$mid, 'text'=>$text, 'markup'=>$markup, 'attachments'=>$attachments]];
}

$targetMid = 'mid.ffffc1752b045fed0199e43dd2a87d84';
$laterMid = 'mid.ffffc1752b045fed01a217c9934956ba';
$oldDate = 1700000000222;
$laterDate = $oldDate + 10000;
$pdo = new FixtureRegistryConnection($targetMid);
$sourceCaption = "🌊 AnyTour Hotel\nНомер с видом на море & пляж";
$sourceMarkup = [['type'=>'strong','from'=>3,'length'=>12]];
$sourcePhoto = mediaAttachment('image', 198765);
$proof = ['target_ms'=>$oldDate, 'target_url'=>maxEditUrl($targetMid, MAIN_MAX),
    'source_photo_id'=>'198765', 'source_markup_sha256'=>maxEditMarkupDigest($sourceMarkup)];
$copied = message($targetMid, $oldDate, [$sourcePhoto], $sourceCaption, $sourceMarkup);
$later = message($laterMid, $laterDate, [mediaAttachment('image', 4344)], 'Later post');

foreach ([['video'], ['video','image'], ['image','image'], ['image']] as $types) {
    $attachments = [];
    foreach ($types as $i => $type) $attachments[] = mediaAttachment($type, 4000 + $i);
    $original = message($targetMid, $oldDate, $attachments, 'Предыдущий пост');
    $plan = ['kind'=>'ordered_source_copy', 'target_mid'=>$targetMid, 'target_url'=>$original['url'],
        'target_ms'=>$oldDate, 'target_media'=>$types, 'later_post_mid'=>$laterMid, 'later_post_timestamp'=>$laterDate,
        'caption'=>$sourceCaption, 'target_fingerprint'=>ChannelPostIncomingAdapter::contentFingerprint(
            ChannelPostIncomingAdapter::maxSnapshot($original))];
    ChannelPostApiTransport::$messages = [$targetMid=>$original, $laterMid=>$later];
    $pdo->ids = [17];
    expectRefusal(fn() => maxEditTarget($pdo, $plan), 'target_already_registered');
    $pdo->ids = [];
    $changed = $plan;
    $changed['later_post_mid'] = $targetMid;
    expectRefusal(fn() => maxEditTarget($pdo, $changed), 'target_no_longer_proven_historical');
    ChannelPostApiTransport::$messages[$laterMid]['timestamp'] = $oldDate;
    expectRefusal(fn() => maxEditTarget($pdo, $plan), 'target_no_longer_proven_historical');
    ChannelPostApiTransport::$messages[$laterMid] = $later;
    $preimage = maxEditTarget($pdo, $plan);
    expectResult($preimage['fingerprint'] === $plan['target_fingerprint'], 'Exact old target');

    $writes = 0;
    $nativePut = function () use ($copied, $targetMid, &$writes): array {
        $writes++;
        ChannelPostApiTransport::$messages[$targetMid] = $copied;
        return ['success'=>false, 'http'=>0]; // A timeout can follow a successful edit.
    };
    $journal = tmpfile();
    expectResult($journal !== false, 'Durable temporary receipt');
    try {
        $readback = maxEditBodyOnce($journal, $plan, $proof, $nativePut, 'maxEditRead');
        expectResult($writes === 1 && $readback['snapshot']['text'] === $sourceCaption
            && $readback['snapshot']['markup'] === $sourceMarkup
            && maxEditPhotos($readback['snapshot']) === ['198765'], 'Verify the changed post after a lost response');
        // A subsequent preflight of the same row cannot make a second mutation.
        expectRefusal(fn() => maxEditTarget($pdo, $plan), 'ordered_target_changed');

        $readback['snapshot']['markup'] = [];
        expectRefusal(fn() => maxEditValidatePost($readback, $proof, $plan), 'updated_text_photo_or_history_unconfirmed');
        ChannelPostApiTransport::$messages[$targetMid] = $original;
        $writes = 0;
        $uncertain = static function () use (&$writes): array {
            $writes++;
            return ['success'=>false, 'http'=>0];
        };
        try {
            maxEditBodyOnce($journal, $plan, $proof, $uncertain, 'maxEditRead');
            throw new LogicException('Unchanged target accepted after unknown response');
        } catch (RuntimeException $error) {
            expectResult($error->getMessage() === 'updated_text_photo_or_history_unconfirmed'
                && $writes === 1, 'Unknown outcome performs one write and fails verification');
        }
    } finally {
        fclose($journal);
    }
}

echo "Ordered MAX replacements verified for one video, mixed media, photo album and single photo.\n";
