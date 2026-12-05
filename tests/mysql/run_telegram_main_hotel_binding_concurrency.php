<?php
declare(strict_types=1);

use function AnyTour\ExistingPostBatch\restoreTelegramMainHotelBindingPacket;
use function AnyTour\ExistingPostBatch\parseTelegramMainHotelCatalogueEvidence;

$fixture = (string)getenv('ANYTOUR_BINDING_FIXTURE_ROOT');
if ($fixture === '') $fixture = dirname(__DIR__, 2);
$editor = (string)getenv('ANYTOUR_BINDING_EDITOR_ROOT');
if ($editor === '') $editor = $fixture;
require_once $fixture . '/services/ChannelPostRegistryService.php';
require_once $editor . '/tools/anytour_existing_post_batch.php';
require_once $fixture . '/tests/fixtures/telegram_main_hotel_binding_regression.php';

function localConnection(?string $name = null): PDO
{
    $port = (int)(getenv('ANYTOUR_BINDING_TEST_PORT') ?: '33761');
    if (getenv('ANYTOUR_BINDING_TEST_LOCAL') !== '1' || $port < 1024 || $port > 65535) {
        throw new RuntimeException('Enable the disposable localhost fixture using ANYTOUR_BINDING_TEST_LOCAL=1.');
    }
    return new PDO('mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4' . ($name ? ';dbname=' . $name : ''),
        getenv('ANYTOUR_BINDING_TEST_USER') ?: 'root', (string)getenv('ANYTOUR_BINDING_TEST_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

if (($argv[1] ?? '') === 'worker') {
    $pdo = localConnection($argv[2]);
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    [$plan, $digest] = telegramMainBindingFixturePacket($input['packet']);
    $catalogue = $input['catalogueBytes'] === null ? null
        : parseTelegramMainHotelCatalogueEvidence($input['catalogueBytes'], $input['catalogueDigest'], $plan);
    $registry = new ChannelPostRegistryService($pdo);
    echo json_encode(restoreTelegramMainHotelBindingPacket($pdo, $registry, $plan, $digest,
        static fn(array $row): array => ['source_message_id' => $row['source_message_id']],
        static fn(array $row, callable $work): array => $work(), $catalogue), JSON_THROW_ON_ERROR);
    exit;
}

function startWorker(string $dbName, array $packet, ?string $catalogueBytes = null, ?string $catalogueDigest = null): array
{
    $php = getenv('ANYTOUR_BINDING_TEST_PHP') ?: PHP_BINARY;
    $proc = proc_open([$php, __FILE__, 'worker', $dbName], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    verify(is_resource($proc), 'worker was not started');
    fwrite($pipes[0], json_encode(compact('packet', 'catalogueBytes', 'catalogueDigest'), JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    return [$proc, $pipes];
}

function finishWorker(array $worker): array
{
    [$process, $pipes] = $worker;
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0, 'worker failed: ' . $errors . ' output: ' . $output);
    return json_decode($output, true, 16, JSON_THROW_ON_ERROR);
}

$dbName = 'local_bind_' . bin2hex(random_bytes(5));
$pdo = localConnection();
$pdo->exec('CREATE DATABASE ' . $dbName . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo->exec('USE ' . $dbName);
$pdo->exec("CREATE TABLE projects(id BIGINT UNSIGNED PRIMARY KEY,project_key VARCHAR(100) UNIQUE,display_name VARCHAR(100),is_active INT);
CREATE TABLE conversation_sources(id BIGINT UNSIGNED PRIMARY KEY,project_id BIGINT UNSIGNED,source_key VARCHAR(100),display_name VARCHAR(100),channel VARCHAR(100),is_active INT,handling_mode VARCHAR(100));
CREATE TABLE conversations(id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO projects VALUES (1,'anytour','Fixture',1);
INSERT INTO conversation_sources VALUES (9,1,'tg_anytour_msk','Large','telegram',1,'manager'),(10,1,'tg_hotel_source','Small','telegram',1,'manager')");
foreach (['033_channel_post_context.sql','036_channel_post_member_delivery.sql','040_channel_post_reconciliation.sql'] as $migration) {
    $pdo->exec(file_get_contents($fixture . '/migrations/' . $migration));
}

$registry = new ChannelPostRegistryService($pdo);
$channel = ['project_key'=>'anytour','platform'=>'telegram','bot_key'=>'anyru_bot','channel_id'=>'-1001845835645',
    'source_key'=>'tg_anytour_msk','display_name'=>'Large','is_enabled'=>true,'bot_url'=>'https://t.me/anyru_bot',
    'button_text'=>'✈️ Рассчитать на мои даты'];
$registry->configureChannel($channel);
$registry->configureChannel(array_replace($channel, ['channel_id'=>'-1002262666616','source_key'=>'tg_hotel_source','display_name'=>'Small']));
$pdo->exec("UPDATE post_channels SET id=CASE WHEN channel_id='-1001845835645' THEN 6 ELSE 10 END");
$main = $registry->channel('anytour','telegram','anyru_bot','-1001845835645');
$small = $registry->channel('anytour','telegram','anyru_bot','-1002262666616');
$hotel = 88008;
$title = 'Harbor Concurrency Hotel';
$caption = $title . "\nLocal transaction fixture";
$photo = 'fixture_stable_photo';
[$identity] = telegramMainBindingFixturePublication($pdo,$registry,$small,'any_toour',450007,$caption,$photo,['hotel_catalog_id'=>$hotel]);
$packets = [];
foreach ([550007,550008] as $mid) {
    $targetCaption = $mid === 550007 ? "This week's recommendation\n" . $title . " 5*\nLocal catalogue fixture" : $caption;
    $targetPhoto = $mid === 550007 ? 'fixture_catalogue_photo' : $photo;
    [$target,$message,$button] = telegramMainBindingFixturePublication($pdo,$registry,$main,'anytour',$mid,$targetCaption,$targetPhoto,[]);
    $row = ['source_publication_id'=>$target['publication_id'],'source_version_id'=>$target['version_id'],
        'source_message_id'=>(string)$mid,'source_public_unixtime'=>$message['date'],
        'source_public_caption_sha256'=>hash('sha256',$targetCaption),'source_public_photo_sha256'=>hash('sha256','public fixture'),
        'hotel_id'=>$hotel,'hotel_title'=>$title,'source_content_hash'=>$target['content_hash'],
        'source_photo_sha256'=>hash('sha256',$targetPhoto),'source_button_sha256'=>hash('sha256',$button),
        'identity_publication_id'=>$identity['publication_id'],'identity_version_id'=>$identity['version_id'],
        'identity_content_hash'=>$identity['content_hash']];
    $packets[] = ['schema'=>2,'operation'=>'telegram_main_hotel_binding_v2','application_sha'=>str_repeat('a',40),
        'channel_config_version'=>(int)$main['config_version'],'observed_at'=>time()-1,'expires_at'=>time()+120,
        'evidence'=>['run_id'=>1,'job_id'=>2,'artifact_id'=>3,'sha256'=>hash('sha256','local fixture')],'rows'=>[$row]];
}

[$previewPlan,$previewDigest] = telegramMainBindingFixturePacket($packets[1]);
$preview = restoreTelegramMainHotelBindingPacket($pdo,$registry,$previewPlan,$previewDigest,static fn(): array => []);
verify($preview[0]['state'] === 'ready','read-only check did not recognize legacy candidate');
[$cataloguePacket, $catalogueBytes, $catalogueDigest] = telegramMainBindingCatalogueFixturePackets($packets[0], [0]);
[$cataloguePlan, $cataloguePlanDigest] = telegramMainBindingFixturePacket($cataloguePacket);
$catalogue = parseTelegramMainHotelCatalogueEvidence($catalogueBytes, $catalogueDigest, $cataloguePlan);
$beforePreview = telegramMainBindingFixtureTables($pdo);
$preview = restoreTelegramMainHotelBindingPacket($pdo, $registry, $cataloguePlan, $cataloguePlanDigest,
    static fn(): array => [], null, $catalogue);
verify($preview[0]['state'] === 'ready' && telegramMainBindingFixtureTables($pdo) === $beforePreview,
    'catalogue preview did not recognize the candidate without changing native tables');

$first = $packets[0]['rows'][0]['source_publication_id'];
$lockName = $dbName . '_reached_observation';
$pdo->exec("CREATE TRIGGER signal_first_candidate BEFORE INSERT ON post_observations FOR EACH ROW
BEGIN IF NEW.publication_id=$first THEN SET @fixture_seen=GET_LOCK('$lockName',0); DO SLEEP(2); END IF; END");
$firstWorker = startWorker($dbName, $cataloguePacket, $catalogueBytes, $catalogueDigest);
$deadline = microtime(true) + 5;
while (!$pdo->query("SELECT IS_USED_LOCK('$lockName')")->fetchColumn() && microtime(true) < $deadline) usleep(20000);
verify((bool)$pdo->query("SELECT IS_USED_LOCK('$lockName')")->fetchColumn(),'first worker did not enter locked observation phase');
$secondWorker = startWorker($dbName,$packets[1]);
$firstResult = finishWorker($firstWorker);
$secondResult = finishWorker($secondWorker);
verify($firstResult[0]['state'] === 'restored','catalogue binding was not restored');
verify($secondResult[0]['state'] === 'held' && $secondResult[0]['reason'] === 'hotel_source_binding_duplicate_hotel',
    'second worker did not observe and hold duplicate after concurrent commit');
$firstCurrent = $registry->publication($first);
$second = $packets[1]['rows'][0];
$secondCurrent = $registry->publication($second['source_publication_id']);
verify($firstCurrent['snapshot']['metadata']['hotel_catalog_id'] === $hotel
    && $firstCurrent['receipt']['identity_kind'] === 'catalogue'
    && $firstCurrent['receipt']['catalogue_evidence_sha256'] === $catalogueDigest
    && $firstCurrent['receipt']['request_count'] === 0 && $firstCurrent['receipt']['write_attempts'] === 0
    && $secondCurrent['version_id'] === $second['source_version_id']
    && ($secondCurrent['snapshot']['metadata']['hotel_catalog_id'] ?? null) === null,
    'database has an unexpected concurrent binding result');

$readerRoot = getenv('ANYTOUR_BINDING_READER_ROOT') ?: $editor;
$reader = $readerRoot . '/tools/direct_demand/operations/read-1566-telegram-binding-inventory.php';
if (is_file($reader)) {
    require_once $reader;
    $pageOne = telegramBindingInventoryPage($pdo,$registry,0,null,1);
    $pageTwo = telegramBindingInventoryPage($pdo,$registry,$pageOne['next_cursor'],$pageOne['watermark'],1);
    verify(count($pageOne['rows']) === 1 && count($pageTwo['rows']) === 1
        && $pageOne['rows'][0]['mid'] === '550007' && $pageTwo['rows'][0]['mid'] === '550008'
        && $pageOne['rows'][0]['hotel_id'] === (string)$hotel && $pageTwo['rows'][0]['hotel_id'] === null
        && $pageOne['watermark'] === $pageTwo['watermark']
        && $pageOne['native_exhausted'] === false && $pageTwo['native_exhausted'] === true,
        'read-only inventory failed keyset traversal');
    $denied = false;
    try {
        telegramBindingInventorySnapshot($pdo, static function () use ($pdo): array {
            $pdo->exec("INSERT INTO projects VALUES (2,'readonly-test','Fixture',1)");
            return [];
        });
    } catch (PDOException $error) {
        $denied = ($error->errorInfo[0] ?? '') === '25006';
    }
    verify($denied, 'native reader transaction accepted a write');
    echo "PASS MariaDB native reader uses two keyset pages and rejects writes in its transaction\n";
}
$pdo->exec('DROP DATABASE ' . $dbName);
echo "PASS MariaDB previews both packet profiles and a catalogue/legacy race preserves one TVID binding\n";
