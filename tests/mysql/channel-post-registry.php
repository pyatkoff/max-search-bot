<?php
declare(strict_types=1);

// Optional locally; mandatory with the explicit MySQL service configuration in CI.
// Refuse every application database and any pre-existing schema before doing DDL.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dsn = getenv('CHANNEL_POST_TEST_MYSQL_DSN');
if (!is_string($dsn) || $dsn === '') { echo "SKIP native channel post MySQL fixture is not configured\n"; exit(0); }
if (!preg_match('/\Amysql:host=(127\.0\.0\.1|localhost|mysql);(?:port=([0-9]{1,5});)?dbname=channel_post_registry_test;charset=utf8mb4\z/D', $dsn)) {
    fwrite(STDERR, "Refusing non-ephemeral channel post MySQL configuration\n"); exit(1);
}
require_once dirname(__DIR__, 2) . '/services/ChannelPostRegistryService.php';
require_once dirname(__DIR__, 2) . '/services/ChannelPostAutomationService.php';
require_once dirname(__DIR__, 2) . '/services/MigrationRunner.php';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$user = (string)(getenv('CHANNEL_POST_TEST_MYSQL_USER') ?: 'root');
$password = (string)(getenv('CHANNEL_POST_TEST_MYSQL_PASSWORD') ?: '');
try { $pdo = new PDO($dsn, $user, $password, $options); }
catch (Throwable $error) { fwrite(STDERR, "Native fixture connection failed\n"); exit(1); }
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'channel_post_registry_test' || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() !== 0) {
    fwrite(STDERR, "Refusing a non-empty or unexpected native fixture schema\n"); exit(1);
}
$pdo->exec("CREATE TABLE projects (id BIGINT UNSIGNED NOT NULL PRIMARY KEY,project_key VARCHAR(64) NOT NULL UNIQUE,display_name VARCHAR(191) NOT NULL,is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE conversation_sources (id BIGINT UNSIGNED NOT NULL PRIMARY KEY,project_id BIGINT UNSIGNED NOT NULL,source_key VARCHAR(96) NOT NULL,display_name VARCHAR(191) NOT NULL,channel VARCHAR(32) NOT NULL,is_active TINYINT NOT NULL DEFAULT 1,handling_mode VARCHAR(16) NOT NULL DEFAULT 'manager',FOREIGN KEY (project_id) REFERENCES projects(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE conversations (id BIGINT UNSIGNED NOT NULL PRIMARY KEY,project_key VARCHAR(64) NOT NULL,channel VARCHAR(32) NOT NULL,status VARCHAR(32) NOT NULL DEFAULT 'ai',manager_id BIGINT UNSIGNED NULL,source_id BIGINT UNSIGNED NULL,entry_channel VARCHAR(64) NULL,external_chat_id VARCHAR(191) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE conversation_events (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,conversation_id BIGINT UNSIGNED NOT NULL,event_type VARCHAR(64) NOT NULL,actor_type VARCHAR(32),payload_json LONGTEXT,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY (conversation_id) REFERENCES conversations(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$runner = new MigrationRunner(dirname(__DIR__, 2) . '/migrations', $pdo);
$splitter = new ReflectionMethod(MigrationRunner::class, 'splitStatements');
foreach (['033_channel_post_context.sql', '036_channel_post_member_delivery.sql', '040_channel_post_reconciliation.sql'] as $migrationFile) {
    $migration = (string)file_get_contents(dirname(__DIR__, 2) . '/migrations/' . $migrationFile);
    foreach ($splitter->invoke($runner, $migration) as $statement) $pdo->exec($statement);
}

$passed = 0;
function nativePostCheck(string $name, bool $condition): void
{
    global $passed;
    if (!$condition) throw new RuntimeException('FAIL ' . $name);
    $passed++; echo 'PASS ' . $name . "\n";
}
function nativePostReject(callable $operation, string $reason): bool
{
    try { $operation(); } catch (InvalidArgumentException $error) { return $error->getMessage() === $reason; }
    return false;
}
function nativePostConstraint(callable $operation): bool
{
    try { $operation(); } catch (PDOException $error) { return (string)$error->getCode() === '23000'; }
    return false;
}
nativePostCheck('actual forward migration creates all private channel tables on native MySQL', (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('post_channels','post_publications','post_versions','post_observations','post_entries','post_member_deliveries','post_channel_reconciliation')")->fetchColumn() === 7);
nativePostCheck('all migrated tables use InnoDB with real foreign keys', (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'post_%' AND engine='InnoDB'")->fetchColumn() === 7 && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema=DATABASE() AND table_name LIKE 'post_%'")->fetchColumn() === 12);
$pdo->exec("INSERT INTO projects VALUES (1,'anytour','AnyTour',1),(2,'foreign','Foreign',1)");
$pdo->exec("INSERT INTO conversation_sources VALUES (11,1,'max_anytour_msk1','Москва','max',1,'manager'),(12,1,'tg_anytour_msk','ТГ Москва','telegram',1,'ask'),(13,1,'max_other','Другой','max',1,'manager'),(14,1,'max_ai','ИИ','max',1,'ai'),(21,2,'max_anytour_msk1','Чужой','max',1,'manager')");
$pdo->exec("INSERT INTO conversations (id,project_key,channel,status,manager_id,source_id,external_chat_id) VALUES (100,'anytour','max','manager',77,11,'501'),(101,'anytour','telegram','waiting_manager',NULL,12,'502'),(102,'anytour','max','waiting_manager',NULL,11,'503'),(200,'foreign','max','ai',NULL,21,'504')");
$registry = new ChannelPostRegistryService($pdo);
$configuration = ['project_key'=>'anytour','platform'=>'max','bot_key'=>'id9704048781_1_bot','channel_id'=>'80095447388179','source_key'=>'max_anytour_msk1','display_name'=>'Тест канала','bot_url'=>'https://max.ru/id9704048781_1_bot'];
$configured = $registry->configureChannel($configuration);
nativePostCheck('native configuration is disabled by default and canonicalizes channel identity', (int)$configured['is_enabled'] === 0 && $configured['channel_id'] === '-80095447388179');
$snapshot = ['text'=>"  Турция\n150 000 ₽ за всех  ",'format'=>'html','attachments'=>[['type'=>'image','provider'=>'max','photo_id'=>'123','url'=>'https://cdn.example.com/original.png','token'=>'PRIVATE-token']],'post_url'=>'https://max.ru/c/-80095447388179/AaE53iyDMmw','metadata'=>['source_event_id'=>'initial-channel-event','source_revision_ms'=>'1791972000001']];
nativePostCheck('disabled channel cannot register a publication', $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','AaE53iyDMmw',$snapshot) === null);
$configured = $registry->configureChannel($configuration + ['is_enabled'=>true,'expected_version'=>1]);
nativePostCheck('native locked config CAS increments version and rejects old editor', (int)$configured['config_version'] === 2 && nativePostReject(fn()=>$registry->configureChannel($configuration + ['is_enabled'=>true,'expected_version'=>1]),'channel_configuration_conflict'));
nativePostCheck('AI-only source cannot publish a manager button or mutate source policy', nativePostReject(fn()=>$registry->configureChannel(array_replace($configuration,['channel_id'=>'-999','source_key'=>'max_ai'])),'manager_source_required') && $pdo->query('SELECT handling_mode FROM conversation_sources WHERE id=14')->fetchColumn() === 'ai');
$first = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','AaE53iyDMmw',$snapshot);
nativePostCheck('native publication receives an opaque short token and exact private snapshot', $first !== null && preg_match('/\Ap_[A-Za-z0-9_-]{24}\z/D',$first['start_payload']) === 1 && $first['snapshot']['text'] === $snapshot['text']);
$duplicate = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','AaE53iyDMmw',$snapshot);
nativePostCheck('native duplicate observation appends neither a publication nor a version', $duplicate['publication_id'] === $first['publication_id'] && !empty($duplicate['duplicate_event']) && (int)$pdo->query('SELECT COUNT(*) FROM post_versions')->fetchColumn() === 1 && (int)$pdo->query('SELECT COUNT(*) FROM post_observations')->fetchColumn() === 1);
nativePostCheck('native token resolution uses exact canonical source and scope', $registry->resolveToken('anytour','max','id9704048781_1_bot',$first['start_payload'])['source_key'] === 'max_anytour_msk1' && $registry->resolveToken('foreign','max','id9704048781_1_bot',$first['start_payload']) === null && $registry->resolveToken('anytour','telegram','Any_tour_bot',$first['start_payload']) === null && $registry->resolveToken('anytour','max','id9704048781_2_bot',$first['start_payload']) === null);
$insertIdentity = $pdo->prepare('INSERT INTO post_publications (post_channel_id,source_id,external_message_id,start_payload) VALUES (?,?,?,?)');
nativePostCheck('native publication token uniqueness rejects an exact duplicate', nativePostConstraint(fn()=>$insertIdentity->execute([(int)$configured['id'],11,'DuplicateToken',$first['start_payload']])));
// Explicit fixture tokens verify the actual binary collation independently of chance.
$upperToken = 'p_' . str_repeat('A',24); $lowerToken = 'p_' . str_repeat('a',24);
$insertIdentity->execute([(int)$configured['id'],11,'UppercaseToken',$upperToken]);
$insertIdentity->execute([(int)$configured['id'],11,'LowercaseToken',$lowerToken]);
nativePostCheck('native token index preserves case instead of unicode case folding', (int)$pdo->query("SELECT COUNT(*) FROM post_publications WHERE start_payload='".$upperToken."'")->fetchColumn() === 1 && (int)$pdo->query("SELECT COUNT(*) FROM post_publications WHERE start_payload='".$lowerToken."'")->fetchColumn() === 1);
nativePostCheck('native channel ownership FK rejects orphan publication writes', nativePostConstraint(fn()=>$insertIdentity->execute([999999,11,'OrphanPublication','p_'.str_repeat('B',24)])));
nativePostCheck('native platform/channel unique identity prevents another project claim', nativePostReject(fn()=>$registry->configureChannel(array_replace($configuration,['project_key'=>'foreign','expected_version'=>2])),'channel_identity_conflict'));
$before = $pdo->query('SELECT status,manager_id,source_id FROM conversations WHERE id=100')->fetch();
$entry = $registry->recordEntry(100,$first,'authenticated-start-1');
$entryDuplicate = $registry->recordEntry(100,$first,'authenticated-start-1');
nativePostCheck('native authenticated entry and canonical event are idempotent', $entry['entry_id'] === $entryDuplicate['entry_id'] && $entryDuplicate['duplicate'] && (int)$pdo->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn() === 1);
nativePostCheck('native context recording preserves manager/routing ownership', $pdo->query('SELECT status,manager_id,source_id FROM conversations WHERE id=100')->fetch() === $before);
nativePostCheck('native entries reject foreign projects and wrong conversation platform', $registry->recordEntry(200,$first,'wrong-project') === null && $registry->recordEntry(101,$first,'wrong-platform') === null);
$ownEdit = $snapshot; $ownEdit['metadata']['source_event_id']='own-button-edit';
$ownObserved = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','AaE53iyDMmw',$ownEdit);
nativePostCheck('native same-content self edits receive their own durable observation receipt', $ownObserved['version_id'] === $first['version_id'] && (int)$pdo->query('SELECT COUNT(*) FROM post_observations')->fetchColumn() === 2);
$changed = $snapshot; $changed['text']='Новая цена 140 000 ₽'; $changed['attachments'][0]['photo_id']='124'; $changed['metadata']=['source_event_id'=>'smm-edit','source_revision_ms'=>'1791972000002'];
$second = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','AaE53iyDMmw',$changed);
nativePostCheck('native content edits keep token identity and append immutable versions', $second['version_number'] === 2 && $second['start_payload'] === $first['start_payload'] && $second['version_id'] !== $first['version_id']);
nativePostCheck('native earlier image getter remains exact after a newer SMM photo is observed', $registry->versionForPublication($first['publication_id'],$first['version_id'])['snapshot']['attachments'][0]['photo_id'] === '123' && $registry->versionForPublication($first['publication_id'],$first['version_id'])['snapshot']['text'] === $snapshot['text']);
nativePostCheck('native manager entry continues to show its immutable original price', $registry->managerContext(100,'anytour')['current']['text'] === $snapshot['text']);
$oldReplay = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','AaE53iyDMmw',$ownEdit);
nativePostCheck('native replay of earlier same-body bot edit cannot restore older SMM content', !empty($oldReplay['duplicate_event']) && $oldReplay['version_id'] === $second['version_id']);
$oldUpdate = $snapshot; $oldUpdate['metadata']['source_event_id']='late-distinct-event';
$oldObservation = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','AaE53iyDMmw',$oldUpdate);
nativePostCheck('native revision ordering retains millisecond precision', !empty($oldObservation['stale_observation']) && $oldObservation['version_id'] === $second['version_id']);
nativePostCheck('native already-published channel cannot change the source behind tokens', nativePostReject(fn()=>$registry->configureChannel(array_replace($configuration,['source_key'=>'max_other','is_enabled'=>true,'expected_version'=>2])),'published_channel_source_immutable'));
$claim = $registry->claimPublication($second['publication_id'],$second['version_id']);
$secondPdo = new PDO($dsn,$user,$password,$options); $otherRegistry = new ChannelPostRegistryService($secondPdo);
nativePostCheck('native second connection cannot claim an already-reserved version', $claim !== null && $otherRegistry->claimPublication($second['publication_id'],$second['version_id']) === null);
nativePostCheck('native external write CAS succeeds once only', $registry->markExternalWriteStarted($second['publication_id'],$second['version_id'],$claim['claim_token']) && !$otherRegistry->markExternalWriteStarted($second['publication_id'],$second['version_id'],$claim['claim_token']));
nativePostCheck('native attempted API write cannot re-enter writable pending state', !$registry->finishPublication($second['publication_id'],$second['version_id'],$claim['claim_token'],'pending'));
$expire = $pdo->prepare("UPDATE post_versions SET claimed_at='2000-01-01 00:00:00' WHERE id=?"); $expire->execute([$second['version_id']]);
$unknown = $registry->pendingPublications('anytour','max','id9704048781_1_bot')[0];
nativePostCheck('native expiry update moves attempted writes to UNKNOWN without clearing proof', $unknown['state'] === 'unknown' && $unknown['write_attempts'] === 1 && $registry->claimPublication($second['publication_id'],$second['version_id']) === null);
$reconcile = $registry->claimPublication($second['publication_id'],$second['version_id'],true);
nativePostCheck('native UNKNOWN reconciliation never permits a second external write', $reconcile['reconcile_only'] && !$registry->markExternalWriteStarted($second['publication_id'],$second['version_id'],$reconcile['claim_token']));
nativePostCheck('native reconciliation commits a bounded safe receipt', $registry->finishPublication($second['publication_id'],$second['version_id'],$reconcile['claim_token'],'sent','',['verified'=>true,'http_results'=>[['operation'=>'get_message','http'=>200,'transport_error'=>0,'body'=>'PRIVATE-response']]]) && !str_contains(json_encode($registry->publication($second['publication_id'])['receipt']),'PRIVATE-response'));
$anotherSnapshot = $changed; $anotherSnapshot['text']='Другой пост'; $anotherSnapshot['metadata']['source_event_id']='other-publication';
$another = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','OtherPost',$anotherSnapshot);
nativePostCheck('native separate publications never share tokens or immutable version getter pairs', $another['start_payload'] !== $second['start_payload'] && $registry->versionForPublication($second['publication_id'],$another['version_id']) === null);
$a = $registry->recordEntry(102,$second); $b = $registry->recordEntry(102,$another); $aAgain = $registry->recordEntry(102,$second);
nativePostCheck('native starts lacking provider keys preserve A-to-B-to-A entry order', $a['entry_id'] < $b['entry_id'] && $b['entry_id'] < $aAgain['entry_id'] && $registry->managerContext(102,'anytour')['current']['entry_id'] === $aAgain['entry_id']);
$u = $registry->recordUnavailableEntry(102,'anytour','max'); $registry->recordEntry(102,$second); $uAgain = $registry->recordUnavailableEntry(102,'anytour','max');
nativePostCheck('native unavailable starts lacking keys get fresh current markers', $uAgain['entry_id'] > $u['entry_id'] && $registry->managerContext(102,'anytour')['current']['unavailable']);
$entryCount = (int)$pdo->query('SELECT COUNT(*) FROM post_entries')->fetchColumn();
$pdo->exec("CREATE TRIGGER channel_post_reject_event BEFORE INSERT ON conversation_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic event failure'");
$rolledBack = false; try { $registry->recordEntry(100,$second,'rollback-event'); } catch (PDOException $error) { $rolledBack = true; }
nativePostCheck('native event failure rolls back entry and receipt in the same transaction', $rolledBack && (int)$pdo->query('SELECT COUNT(*) FROM post_entries')->fetchColumn() === $entryCount);
$pdo->exec('DROP TRIGGER channel_post_reject_event');
nativePostCheck('native same-key retry after rollback records exactly one entry', $registry->recordEntry(100,$second,'rollback-event') !== null && (int)$pdo->query('SELECT COUNT(*) FROM post_entries')->fetchColumn() === $entryCount+1);
$pdo->exec("UPDATE conversation_sources SET is_active=0 WHERE id=11");
nativePostCheck('native retired source disables token entry and external work without removing history', $registry->resolveToken('anytour','max','id9704048781_1_bot',$first['start_payload']) === null && $registry->pendingPublications('anytour','max','id9704048781_1_bot') === [] && $registry->versionForPublication($first['publication_id'],$first['version_id'])['snapshot']['text'] === $snapshot['text']);
$pdo->exec("UPDATE conversation_sources SET is_active=1,handling_mode='ai' WHERE id=11");
nativePostCheck('native AI policy changes fail closed without modifying source configuration', $registry->publication($first['publication_id']) === null && $registry->pendingPublications('anytour','max','id9704048781_1_bot') === [] && $pdo->query('SELECT handling_mode FROM conversation_sources WHERE id=11')->fetchColumn() === 'ai');
$pdo->exec("UPDATE conversation_sources SET handling_mode='manager' WHERE id=11");
$tg = ['project_key'=>'anytour','platform'=>'telegram','bot_key'=>'Any_tour_bot','channel_id'=>'-10012345','source_key'=>'tg_anytour_msk','display_name'=>'ТГ тест','bot_url'=>'https://t.me/Any_tour_bot','is_enabled'=>true];
$registry->configureChannel($tg);
$tgPost = $registry->registerPublication('anytour','telegram','Any_tour_bot','-10012345','5',['text'=>'ТГ: предложение','attachments'=>[['type'=>'image','provider'=>'telegram','telegram_file_id'=>'saved-original-file-id']]]);
nativePostCheck('native Telegram uses same token protocol with its own exact bot/source scope', $tgPost !== null && $tgPost['source_key'] === 'tg_anytour_msk' && $registry->resolveToken('anytour','max','id9704048781_1_bot',$tgPost['start_payload']) === null && $registry->recordEntry(101,$tgPost,'telegram-start') !== null);
$maxClockSnapshot = ['text'=>'Latest MAX clock','metadata'=>['source_event_id'=>'clock-4','source_revision_ms'=>'1791974000004']];
$maxClockFirst = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','ClockPost',$maxClockSnapshot);
$maxClockSnapshot['metadata']=['source_event_id'=>'clock-6','source_revision_ms'=>'1791974000006'];
$maxClockSame = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','ClockPost',$maxClockSnapshot);
$maxClockSnapshot['text']='Older MAX clock'; $maxClockSnapshot['metadata']=['source_event_id'=>'clock-5','source_revision_ms'=>'1791974000005'];
$maxClockOld = $registry->registerPublication('anytour','max','id9704048781_1_bot','-80095447388179','ClockPost',$maxClockSnapshot);
$tgClockSnapshot = ['text'=>'Latest TG clock','metadata'=>['source_event_id'=>'tg-clock-1004','source_revision_ms'=>'1791974000000','source_sequence'=>'1004','source_sequence_scope'=>'telegram_update_id']];
$tgClockFirst = $registry->registerPublication('anytour','telegram','Any_tour_bot','-10012345','6',$tgClockSnapshot);
$tgClockSnapshot['metadata']['source_event_id']='tg-clock-1006'; $tgClockSnapshot['metadata']['source_sequence']='1006';
$tgClockSame = $registry->registerPublication('anytour','telegram','Any_tour_bot','-10012345','6',$tgClockSnapshot);
$tgClockSnapshot['text']='Older TG clock'; $tgClockSnapshot['metadata']['source_event_id']='tg-clock-1005'; $tgClockSnapshot['metadata']['source_sequence']='1005';
$tgClockOld = $registry->registerPublication('anytour','telegram','Any_tour_bot','-10012345','6',$tgClockSnapshot);
$tgClockSnapshot['text']='Later TG date'; $tgClockSnapshot['metadata']=['source_event_id'=>'tg-clock-reset','source_revision_ms'=>'1791974001000','source_sequence'=>'1','source_sequence_scope'=>'telegram_update_id'];
$tgClockLater = $registry->registerPublication('anytour','telegram','Any_tour_bot','-10012345','6',$tgClockSnapshot);
nativePostCheck('native accepted observation clock protects unchanged MAX/TG bodies and keeps date primary', $maxClockSame['version_id'] === $maxClockFirst['version_id'] && !empty($maxClockOld['stale_observation']) && $maxClockOld['snapshot']['text'] === 'Latest MAX clock' && $tgClockSame['version_id'] === $tgClockFirst['version_id'] && !empty($tgClockOld['stale_observation']) && $tgClockOld['snapshot']['text'] === 'Latest TG clock' && $tgClockLater['version_id'] !== $tgClockFirst['version_id'] && $tgClockLater['snapshot']['text'] === 'Later TG date');
$safe = $registry->managerContext(100,'anytour');
nativePostCheck('native manager projection contains no signed URLs/provider tokens/raw snapshot', !str_contains(json_encode($safe),'PRIVATE-token') && !str_contains(json_encode($safe),'cdn.example.com') && $registry->managerContext(100,'foreign')['current'] === null);
nativePostCheck('native admin configuration lists only its own bounded scope', count($registry->listChannels('anytour')) === 2 && $registry->listChannels('foreign') === []);

$nativeAlbumSnapshot = static function (string $mid, int $sequence, array $keyboard=[]): array {
    return ['text'=>'','format'=>'native','markup'=>[],'keyboard'=>$keyboard,
        'attachments'=>[['type'=>'image','provider'=>'telegram','telegram_file_id'=>'native-file-'.$mid,'file_unique_id'=>'native-unique-'.$mid]],
        'metadata'=>['capability'=>'supported','capability_reason'=>'','media_group_id'=>'native-group','actual_message_id'=>$mid,
            'source_event_id'=>'native-member-'.$mid.'-'.$sequence,'source_revision_ms'=>'1791972000000','source_sequence'=>(string)$sequence,'source_sequence_scope'=>'telegram_update_id']];
};
$nativeAlbumRegister = static fn(array $snapshot): array => $registry->registerPublication('anytour','telegram','Any_tour_bot','-10012345','group:native-group',$snapshot);
$nativeAlbum = $nativeAlbumRegister($nativeAlbumSnapshot('901',900));
$nativeMembers = $registry->memberDelivery();
$nativeAnchorClaim = $nativeMembers->claim($nativeAlbum['publication_id']);
$nativeAlbumRegister($nativeAlbumSnapshot('902',901,[[['text'=>'Foreign','callback_data'=>'foreign']]]));
nativePostCheck('native member row survives unrelated album assembly before write start', $nativeAnchorClaim !== null && $nativeAnchorClaim['external_message_id']==='901' && $nativeMembers->markStarted($nativeAnchorClaim));
nativePostCheck('native member start CAS rejects a second connection', !$otherRegistry->memberDelivery()->markStarted($nativeAnchorClaim));
nativePostCheck('native member response completes only its exact claimed observation', $nativeMembers->finish($nativeAnchorClaim,'sent','verified',['write_attempts'=>1,'content_preserved'=>true,'button_verified'=>true]));
$nativeClear = $nativeMembers->claim($nativeAlbum['publication_id']);
nativePostCheck('native foreign keyboard on another member receives a separate clear lease', $nativeClear !== null && $nativeClear['external_message_id']==='902' && $nativeClear['button_mode']==='clear_keyboard' && $nativeMembers->markStarted($nativeClear));
nativePostCheck('native ambiguous member write is durable', $nativeMembers->finish($nativeClear,'unknown','edit_outcome_unknown',['write_attempts'=>1]));
$nativeAlbumRegister($nativeAlbumSnapshot('903',902));
nativePostCheck('native next member never resets an ambiguous cleanup to writable', $otherRegistry->memberDelivery()->claim($nativeAlbum['publication_id']) === null && $registry->publication($nativeAlbum['publication_id'])['state']==='unknown');
$nativeAlbumRegister($nativeAlbumSnapshot('902',903));
nativePostCheck('native clean exact-member event resolves the group without another edit', $registry->publication($nativeAlbum['publication_id'])['state']==='sent' && !$nativeMembers->finish($nativeClear,'unknown','late',[]));

// Actual rollout seed/retry and independent-connection discovery fences.
$pdo->exec('DELETE FROM post_channel_reconciliation');
$rollout=(string)file_get_contents(dirname(__DIR__,2).'/migrations/040_channel_post_reconciliation.sql');
foreach($splitter->invoke($runner,$rollout)as $statement)$pdo->exec($statement);
$seed=$pdo->query('SELECT * FROM post_channel_reconciliation')->fetch();
nativePostCheck('actual040 rollout seeds only already-enabled MAX channels from the rollout time', $seed!==false && (int)$pdo->query('SELECT COUNT(*) FROM post_channel_reconciliation')->fetchColumn()===1 && (int)$seed['enabled_since_ms']>=(int)floor(microtime(true)*1000)-10000 && $seed['completed_through_ms']===$seed['enabled_since_ms']);
$pdo->exec('UPDATE post_channel_reconciliation SET completed_through_ms=completed_through_ms+1111');
$progress=$pdo->query('SELECT completed_through_ms FROM post_channel_reconciliation')->fetchColumn();
foreach($splitter->invoke($runner,$rollout)as $statement)$pdo->exec($statement);
nativePostCheck('actual040 retry preserves existing discovery progress', $pdo->query('SELECT completed_through_ms FROM post_channel_reconciliation')->fetchColumn()===$progress);
$state=new ChannelPostReconciliationState($pdo);$otherState=new ChannelPostReconciliationState($secondPdo);$scanNow=(int)floor(microtime(true)*1000)+20000;
$readBefore=$pdo->query('SELECT * FROM post_channel_reconciliation')->fetchAll();$state->claim('anytour','id9704048781_1_bot',$scanNow,false);
nativePostCheck('native discovery preview is a read-only query', $readBefore===$pdo->query('SELECT * FROM post_channel_reconciliation')->fetchAll());
$lease=$state->claim('anytour','id9704048781_1_bot',$scanNow);
nativePostCheck('native independent connection cannot acquire a reserved discovery page', $lease!==null&&$otherState->claim('anytour','id9704048781_1_bot',$scanNow)===null);
$currentChannel=$registry->channel('anytour','max','id9704048781_1_bot','-80095447388179');
$registry->configureChannel($configuration+['is_enabled'=>true,'expected_version'=>(int)$currentChannel['config_version']]);
nativePostCheck('native configuration revision invalidates the old discovery finish receipt', !$otherState->finish($lease,null));
$currentChannel=$registry->channel('anytour','max','id9704048781_1_bot','-80095447388179');
$provider=(require dirname(__DIR__).'/fixtures/channel_post_automation.php')['max'];$provider['timestamp']=$scanNow;$provider['body']['mid']='mid.native.discovered';
$discovered=$registry->registerProviderObservation('anytour','id9704048781_1_bot',$currentChannel,$provider,(int)$seed['enabled_since_ms']);
$otherDiscovered=$otherRegistry->registerProviderObservation('anytour','id9704048781_1_bot',$currentChannel,$provider,(int)$seed['enabled_since_ms']);
nativePostCheck('native competing provider reads create one publication and one immutable version', $discovered!==null&&$otherDiscovered['publication_id']===$discovered['publication_id']&&$otherDiscovered['version_id']===$discovered['version_id']);
$write=$registry->claimPublication($discovered['publication_id'],$discovered['version_id']);$registry->markExternalWriteStarted($discovered['publication_id'],$discovered['version_id'],$write['claim_token']);$registry->finishPublication($discovered['publication_id'],$discovered['version_id'],$write['claim_token'],'unknown');
$stillUnknown=$otherRegistry->registerProviderObservation('anytour','id9704048781_1_bot',$currentChannel,$provider,(int)$seed['enabled_since_ms']);
nativePostCheck('native provider discovery never resets an ambiguous provider write', $stillUnknown['state']==='unknown'&&$stillUnknown['version_id']===$discovered['version_id']&&$stillUnknown['write_attempts']===1);

// The same existing-identity media contract on real InnoDB and two sessions.
function nativeTransferReject(callable $operation, string $reason): bool
{
    try { $operation(); } catch (RuntimeException $error) { return $error->getMessage() === $reason; }
    return false;
}
function nativeTransferFixture(PDO $db, ChannelPostRegistryService $service, int $hotel): array
{
    $config = ['project_key'=>'anytour','platform'=>'telegram','bot_key'=>'anyru_bot',
        'channel_id'=>'-1001845835645','source_key'=>'tg_anytour_msk','display_name'=>'Large fixture',
        'bot_url'=>'https://t.me/anyru_bot','button_text'=>'Рассчитать на мои даты','is_enabled'=>true];
    if (!$service->channel('anytour','telegram','anyru_bot','-1001845835645')) {
        $service->configureChannel($config);
        $service->configureChannel($config+['expected_version'=>1]);
    }
    $sourceChannel = $service->channel('anytour','telegram','anyru_bot','-1002262666616')
        ?? $service->configureChannel(array_replace($config,['channel_id'=>'-1002262666616','display_name'=>'Source fixture']));
    $pairs = [17595=>['455',1003,'862',1726731731],358=>['65',211,'328',1705145228],
        393=>['85',247,'1083',1745392994],1260=>['548',1220,'288',1703918786]];
    [$sourceMid,$sourceId,$targetMid,$date] = $pairs[$hotel];
    $token = 'p_'.str_pad('nativeSource'.$hotel,24,'x');
    $db->prepare('INSERT INTO post_publications (id,post_channel_id,source_id,external_message_id,start_payload) VALUES (?,?,?,?,?)')
        ->execute([$sourceId,(int)$sourceChannel['id'],12,$sourceMid,$token]);
    $message = ['chat'=>['id'=>-1002262666616,'type'=>'channel','username'=>'any_toour'],'message_id'=>(int)$sourceMid,
        'date'=>1700000000,'caption'=>'Original source '.$hotel,
        'photo'=>[['file_id'=>'native-source-file-'.$hotel,'file_unique_id'=>'native-source-unique-'.$hotel,'width'=>1000,'height'=>1000]],
        'reply_markup'=>['inline_keyboard'=>[[['text'=>$config['button_text'],'url'=>$config['bot_url'].'?start='.$token]]]]];
    $snapshot = ChannelPostIncomingAdapter::telegramSnapshot($message);
    $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot);
    $snapshot['metadata']['hotel_catalog_id'] = $hotel;
    $snapshot['metadata']['source_event_id'] = 'native-transfer-source-'.$hotel;
    $source = $service->registerPublication('anytour','telegram','anyru_bot','-1002262666616',$sourceMid,$snapshot);
    $service->confirmObservedButton($sourceId,$source['version_id'],['verified'=>true,'button_verified'=>true]);
    $caption = 'Approved fresh hotel '.$hotel."\n123 456 ₽";
    $row = ['hotel_id'=>$hotel,'source_message_id'=>$sourceMid,'source_publication_id'=>$sourceId,
        'source_version_id'=>$source['version_id'],'source_content_hash'=>$source['content_hash'],
        'source_caption_sha256'=>hash('sha256',$message['caption']),
        'source_file_id_sha256'=>hash('sha256',$message['photo'][0]['file_id']),
        'source_file_unique_id_sha256'=>hash('sha256',$message['photo'][0]['file_unique_id']),
        'target_message_id'=>$targetMid,'target_published_unixtime'=>$date,'target_caption_sha256'=>hash('sha256','original target'),
        'target_photo_marker_sha256'=>hash('sha256','target-photo'),'target_config_version'=>2,
        'next_caption'=>$caption,'next_caption_sha256'=>hash('sha256',$caption),'button_text'=>$config['button_text'],
        'bot_url'=>$config['bot_url'],'price_record_id'=>hash('sha256','native-approved-quote-'.$hotel)];
    return [$row,hash('sha256','native-transfer-plan-'.$hotel),$message];
}
function nativeTransferResponse(array $reservation, array $row, array $source): array
{
    return ['http'=>200,'transport_error'=>false,'data'=>['ok'=>true,'result'=>[
        'chat'=>['id'=>-1001845835645,'type'=>'channel','username'=>'anytour'],'message_id'=>(int)$row['target_message_id'],
        'date'=>$row['target_published_unixtime'],'edit_date'=>1795396000,'caption'=>$row['next_caption'],'photo'=>$source['photo'],
        'reply_markup'=>['inline_keyboard'=>[[['text'=>$row['button_text'],'url'=>$reservation['button_url']]]]]]]];
}
function nativeTransferObserve(ChannelPostRegistryService $service, array $response, bool $confirm): array
{
    $event = ChannelPostIncomingAdapter::fromUpdate('telegram',['update_id'=>990000+(int)$response['data']['result']['message_id'],'edited_channel_post'=>$response['data']['result']]);
    $snapshot = $event['snapshot']; $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot);
    $post = $service->registerPublication('anytour','telegram','anyru_bot','-1001845835645',$event['external_message_id'],$snapshot);
    if ($confirm) $service->confirmObservedButton($post['publication_id'],$post['version_id'],['event_id'=>$event['source_event_id'],'verified'=>true]);
    return $service->publication($post['publication_id']);
}
$approveTransfer = static fn(array $row,string $digest): bool => true;
[$nativeTransferRow,$nativeTransferPlan,$nativeTransferSource] = nativeTransferFixture($pdo,$registry,17595);
$secondPdo->exec('SET SESSION innodb_lock_wait_timeout=1');
$competingReservationBlocked = false;
$reserveWithCompetitor = static function (array $row,string $digest) use ($otherRegistry,&$competingReservationBlocked,$approveTransfer): bool {
    try { $otherRegistry->reserveTelegramHotelTransfer($row,$digest,$approveTransfer); }
    catch (PDOException $error) { $competingReservationBlocked = (int)($error->errorInfo[1]??0) === 1205; }
    return $competingReservationBlocked;
};
$nativeReservation = $registry->reserveTelegramHotelTransfer($nativeTransferRow,$nativeTransferPlan,$reserveWithCompetitor);
nativePostCheck('native overlapping reservation sessions serialize at the canonical lock and allocate one identity only',
    $competingReservationBlocked && (int)$pdo->query("SELECT COUNT(*) FROM post_publications WHERE external_message_id='862' AND post_channel_id=".$nativeReservation['post_channel_id'])->fetchColumn()===1
    && nativeTransferReject(fn()=>$otherRegistry->reserveTelegramHotelTransfer($nativeTransferRow,$nativeTransferPlan,$approveTransfer),'hotel_transfer_identity_exists'));
nativePostCheck('native reserved identity creates no current version and cannot enter the ordinary queue or token route',
    $otherRegistry->publication($nativeReservation['publication_id'])===null
    && $otherRegistry->resolveToken('anytour','telegram','anyru_bot',$nativeReservation['start_payload'])===null
    && !in_array($nativeReservation['publication_id'],array_column($otherRegistry->pendingPublications('anytour','telegram','anyru_bot'),'publication_id'),true)
    && $otherRegistry->assertTelegramHotelTransferReservation($nativeReservation,$nativeTransferRow,$nativeTransferPlan)===$nativeReservation);
$nativeMediaResponse = nativeTransferResponse($nativeReservation,$nativeTransferRow,$nativeTransferSource);
$sourceSnapshotBefore = $pdo->query('SELECT snapshot_json FROM post_versions WHERE id='.$nativeTransferRow['source_version_id'])->fetchColumn();
$nativeTransferDone = $otherRegistry->completeTelegramHotelTransfer($nativeReservation,$nativeTransferRow,$nativeTransferPlan,$nativeMediaResponse);
$versionCountBeforeRepeat = (int)$pdo->query('SELECT COUNT(*) FROM post_versions')->fetchColumn();
$nativeTransferAgain = $registry->completeTelegramHotelTransfer($nativeReservation,$nativeTransferRow,$nativeTransferPlan,$nativeMediaResponse);
nativePostCheck('native independent completion is sent once, source immutable and a second connection completion read-only',
    $nativeTransferDone['state']==='sent' && $nativeTransferDone['write_attempts']===0 && $nativeTransferDone['snapshot']['metadata']['hotel_catalog_id']===17595
    && !isset($nativeTransferDone['receipt']['content_preserved']) && $nativeTransferAgain['already_completed']
    && $nativeTransferDone['version_id']===$nativeTransferAgain['version_id']
    && $versionCountBeforeRepeat===(int)$pdo->query('SELECT COUNT(*) FROM post_versions')->fetchColumn()
    && $sourceSnapshotBefore===$pdo->query('SELECT snapshot_json FROM post_versions WHERE id='.$nativeTransferRow['source_version_id'])->fetchColumn());
$lateNativeTransfer = nativeTransferObserve($otherRegistry,$nativeMediaResponse,true);
nativePostCheck('native late own webhook cannot replace hotel binding or create another button operation',
    $lateNativeTransfer['version_id']===$nativeTransferDone['version_id'] && $lateNativeTransfer['state']==='sent'
    && $lateNativeTransfer['snapshot']['metadata']['hotel_catalog_id']===17595);

[$nativeRaceRow,$nativeRacePlan,$nativeRaceSource] = nativeTransferFixture($pdo,$registry,358);
$nativeRaceReservation = $registry->reserveTelegramHotelTransfer($nativeRaceRow,$nativeRacePlan,$approveTransfer);
$nativeRaceResponse = nativeTransferResponse($nativeRaceReservation,$nativeRaceRow,$nativeRaceSource);
$nativeRacePost = nativeTransferObserve($otherRegistry,$nativeRaceResponse,true);
$pinnedBeforeAdoption = $otherRegistry->recordEntry(101,$nativeRacePost,'native-before-hotel-adoption');
$oldSnapshotBeforeAdoption = $pdo->query('SELECT snapshot_json FROM post_versions WHERE id='.$nativeRacePost['version_id'])->fetchColumn();
$clockBeforeAdoption = $pdo->query('SELECT observed_revision_ms,telegram_sequence FROM post_publications WHERE id='.$nativeRacePost['publication_id'])->fetch();
$nativeRaceDone = $registry->completeTelegramHotelTransfer($nativeRaceReservation,$nativeRaceRow,$nativeRacePlan,$nativeRaceResponse);
nativePostCheck('native competing webhook-first completion appends binding while retaining genuine clocks and pinned entry history',
    $nativeRaceDone['version_number']===2 && $nativeRaceDone['snapshot']['metadata']['hotel_catalog_id']===358
    && $clockBeforeAdoption===$pdo->query('SELECT observed_revision_ms,telegram_sequence FROM post_publications WHERE id='.$nativeRacePost['publication_id'])->fetch()
    && $oldSnapshotBeforeAdoption===$pdo->query('SELECT snapshot_json FROM post_versions WHERE id='.$nativeRacePost['version_id'])->fetchColumn()
    && $registry->managerContext(101,'anytour')['current']['version_id']===$nativeRacePost['version_id'] && $pinnedBeforeAdoption!==null);

[$nativeBusyRow,$nativeBusyPlan,$nativeBusySource] = nativeTransferFixture($pdo,$registry,393);
$nativeBusyReservation = $registry->reserveTelegramHotelTransfer($nativeBusyRow,$nativeBusyPlan,$approveTransfer);
$nativeBusyResponse = nativeTransferResponse($nativeBusyReservation,$nativeBusyRow,$nativeBusySource);
$nativeBusyPost = nativeTransferObserve($otherRegistry,$nativeBusyResponse,false);
$nativeBusyClaim = $otherRegistry->claimPublication($nativeBusyPost['publication_id'],$nativeBusyPost['version_id']);
nativePostCheck('native active zero-write claim is distinguished without stealing it or replacing the version',
    nativeTransferReject(fn()=>$registry->completeTelegramHotelTransfer($nativeBusyReservation,$nativeBusyRow,$nativeBusyPlan,$nativeBusyResponse),'hotel_transfer_native_claim_busy')
    && $registry->publication($nativeBusyPost['publication_id'])['claim_token']===$nativeBusyClaim['claim_token']);
$otherRegistry->finishPublication($nativeBusyPost['publication_id'],$nativeBusyPost['version_id'],$nativeBusyClaim['claim_token'],'sent','observed_in_channel_update',['verified'=>true]);
nativePostCheck('native completion-only reread succeeds after the observer commits its zero-write finish',
    $registry->completeTelegramHotelTransfer($nativeBusyReservation,$nativeBusyRow,$nativeBusyPlan,$nativeBusyResponse)['state']==='sent');

[$nativeUnknownRow,$nativeUnknownPlan,$nativeUnknownSource] = nativeTransferFixture($pdo,$registry,1260);
$nativeUnknownReservation = $registry->reserveTelegramHotelTransfer($nativeUnknownRow,$nativeUnknownPlan,$approveTransfer);
$nativeUnknownResponse = nativeTransferResponse($nativeUnknownReservation,$nativeUnknownRow,$nativeUnknownSource);
$nativeUnknownPost = nativeTransferObserve($otherRegistry,$nativeUnknownResponse,false);
$nativeUnknownClaim = $otherRegistry->claimPublication($nativeUnknownPost['publication_id'],$nativeUnknownPost['version_id']);
$otherRegistry->markExternalWriteStarted($nativeUnknownPost['publication_id'],$nativeUnknownPost['version_id'],$nativeUnknownClaim['claim_token']);
nativePostCheck('native completion cannot absorb an independently started write',
    nativeTransferReject(fn()=>$registry->completeTelegramHotelTransfer($nativeUnknownReservation,$nativeUnknownRow,$nativeUnknownPlan,$nativeUnknownResponse),'hotel_transfer_target_held'));
$otherRegistry->finishPublication($nativeUnknownPost['publication_id'],$nativeUnknownPost['version_id'],$nativeUnknownClaim['claim_token'],'unknown','native-unknown');
$unknownBeforeAdoption = $pdo->query('SELECT * FROM post_versions WHERE publication_id='.$nativeUnknownPost['publication_id'])->fetchAll();
nativePostCheck('native UNKNOWN is durable across completion attempts from another connection',
    nativeTransferReject(fn()=>$registry->completeTelegramHotelTransfer($nativeUnknownReservation,$nativeUnknownRow,$nativeUnknownPlan,$nativeUnknownResponse),'hotel_transfer_target_held')
    && $unknownBeforeAdoption===$pdo->query('SELECT * FROM post_versions WHERE publication_id='.$nativeUnknownPost['publication_id'])->fetchAll());

$reviewedChannel = '-68765999669267';
$reviewedChannelButton = '✈️ Рассчитать на мои даты';
$hotelDatesButton = ChannelPostRegistryService::REVIEWED_MAX_HOTEL_DATES_CTA;
$registry->configureChannel(array_replace($configuration, [
    'channel_id'=>$reviewedChannel, 'button_text'=>$reviewedChannelButton, 'is_enabled'=>true, 'expected_version'=>0,
]));
$reviewedMid = 'mid.ffffc1752b045fed01234567890abcde';
$otherMid = 'mid.ffffc1752b045fed01234567890abcdf';
$media = [
    'text'=>'Туры в тестовый отель', 'post_url'=>'https://max.ru/anytour/AbcDeF12345',
    'attachments'=>[['provider'=>'max','type'=>'video','video_id'=>'123','token'=>'fixture-token']],
    'metadata'=>['hotel_catalog_id'=>2222],
];
$lockName = ChannelPostRegistryService::reviewedMaxMediaLockName($reviewedMid);
$getLock = $pdo->prepare('SELECT GET_LOCK(?,0)');
$releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
nativePostCheck('reviewed MAX medium cannot be registered without its named lock',
    $otherRegistry->registerReviewedMaxMediaPublication($reviewedMid, $media) === null);
$getLock->execute([$lockName]);
nativePostCheck('explicit MAX editor acquires the named lock on its PDO', (int)$getLock->fetchColumn() === 1);
$getLock->closeCursor();
try {
    nativePostCheck('a separate MySQL session and a wrong MID cannot borrow editor authority',
        $otherRegistry->registerReviewedMaxMediaPublication($reviewedMid, $media) === null
        && $registry->registerReviewedMaxMediaPublication($otherMid, $media) === null);
    $reviewed = $registry->registerReviewedMaxMediaPublication($reviewedMid, $media);
    $pub = $reviewed['publication_id'];
    $version = $reviewed['version_id'];
    $publicationIds = array_column($otherRegistry->pendingPublications('anytour','max','id9704048781_1_bot',25), 'publication_id');
    nativePostCheck('reviewed MAX media is outside both ordinary discovery and a direct claim from a separate session',
        $reviewed['state']==='pending' && !in_array($pub,$publicationIds,true)
        && $otherRegistry->claimPublication($pub,$version) === null);
    nativePostCheck('reviewed registration never absorbs an existing publication',
        $registry->registerReviewedMaxMediaPublication($reviewedMid,$media) === null);
    $explicit = $registry->claimPublication($pub,$version);
    nativePostCheck('only the current owner can atomically claim and start the exact reviewed write',
        is_array($explicit) && !$otherRegistry->markExternalWriteStarted($pub,$version,$explicit['claim_token'])
        && $registry->markExternalWriteStarted($pub,$version,$explicit['claim_token']));
    $button = ChannelPostButtonTransport::buttonUrl($explicit);
    $observedMessage = ['recipient'=>['chat_id'=>(int)$reviewedChannel,'chat_type'=>'channel'],
        'timestamp'=>1796000000000,'url'=>$media['post_url'], 'body'=>[
            'mid'=>$reviewedMid,'text'=>$media['text'],'markup'=>[], 'attachments'=>[
                ['type'=>'video','payload'=>['id'=>'123','token'=>'fixture-token']],
                ['type'=>'inline_keyboard','payload'=>['buttons'=>[[[
                    'type'=>'link','text'=>$reviewedChannelButton,'url'=>$button,
                ]]]]],
            ],
        ],
    ];
    $webhook = (new ChannelPostAutomationService($otherRegistry))->receive('max',
        ['update_type'=>'message_edited','timestamp'=>1796000000000,'message'=>$observedMessage],
        'anytour','id9704048781_1_bot');
    nativePostCheck('matching reviewed MAX webhook is evidence only and cannot release write_started',
        ($webhook['state'] ?? '') === 'write_started' && ($webhook['reason'] ?? '') === 'button_confirmation_held'
        && $registry->publication($pub)['state'] === 'write_started');
    nativePostCheck('reviewed MAX sent completion rejects another session and missing exact readback proof',
        !$otherRegistry->finishPublication($pub,$version,$explicit['claim_token'],'sent','verified',
            ['verified'=>true,'write_attempts'=>1,'content_preserved'=>true,'button_verified'=>true])
        && !$registry->finishPublication($pub,$version,$explicit['claim_token'],'sent','verified',
            ['verified'=>true,'write_attempts'=>1,'content_preserved'=>true,'button_verified'=>true]));
    $registry->finishPublication($pub,$version,$explicit['claim_token'],'unknown','fixture_lost_ack');
    $later = $registry->registerPublication('anytour','max','id9704048781_1_bot',$reviewedChannel,$reviewedMid,
        array_replace($media,['text'=>'Новая нативная подпись для исходного MID']));
    $idsAfterObservation = array_column($otherRegistry->pendingPublications('anytour','max','id9704048781_1_bot',25), 'publication_id');
    nativePostCheck('late observations cannot move an ambiguous reviewed write onto the ordinary queue',
        $later['version_id'] !== $version && !in_array($pub,$idsAfterObservation,true)
        && $registry->claimPublication($pub,$later['version_id']) === null);
} finally {
    $releaseLock->execute([$lockName]);
    $releaseLock->closeCursor();
}


$singleMid = 'mid.ffffc1752b045fed01234567890abcab';
$singleLock = ChannelPostRegistryService::reviewedMaxMediaLockName($singleMid);
nativePostCheck('scoped single-video registration requires the exact MID lock',
    $registry->registerReviewedMaxMediaPublication($singleMid, $media, true) === null);
$getLock->execute([$singleLock]);
nativePostCheck('owner acquires the exact single-video lock', (int)$getLock->fetchColumn() === 1);
$getLock->closeCursor();
try {
    $single = $registry->registerReviewedMaxMediaPublication($singleMid, $media, true);
    nativePostCheck('one original video supports its own exact hotel CTA',
        is_array($single) && ChannelPostButtonTransport::buttonLabel($single) === $hotelDatesButton
        && $single['channel']['button_text'] === $reviewedChannelButton);
    $claim = $registry->claimPublication($single['publication_id'], $single['version_id']);
    nativePostCheck('single-video pilot marks one exact write',
        $registry->markExternalWriteStarted($single['publication_id'], $single['version_id'], $claim['claim_token']));
    $message = ['recipient'=>['chat_id'=>(int)$reviewedChannel,'chat_type'=>'channel'],
        'timestamp'=>1796000000000,'url'=>$media['post_url'], 'body'=>[
            'mid'=>$singleMid,'text'=>$media['text'],'markup'=>[], 'attachments'=>[
                ['type'=>'video','payload'=>['id'=>'123','token'=>'fixture-token']],
                ['type'=>'inline_keyboard','payload'=>['buttons'=>[[[
                    'type'=>'link','text'=>$hotelDatesButton,'url'=>ChannelPostButtonTransport::buttonUrl($claim),
                ]]]]],
            ],
        ],
    ];
    $proof = ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt(
        $claim, ChannelPostIncomingAdapter::maxSnapshot($message), 'scoped_media_button');
    $proof += ['verified'=>true,'write_attempts'=>1,'content_preserved'=>true,'button_verified'=>true];
    $wrongModeRejected = false;
    try {
        ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt(
            $claim, ChannelPostIncomingAdapter::maxSnapshot($message), 'media_caption');
    } catch (InvalidArgumentException $error) {
        $wrongModeRejected = $error->getMessage() === 'reviewed_max_media_readback_invalid';
    }
    nativePostCheck('single-video proof cannot be issued or accepted in another mode',
        $wrongModeRejected && !$registry->finishPublication($single['publication_id'], $single['version_id'],
            $claim['claim_token'], 'sent', 'verified', array_replace($proof, ['reviewed_readback_mode'=>'media_caption'])));
    nativePostCheck('single-video completion records the exact clip and scoped CTA',
        $registry->finishPublication($single['publication_id'], $single['version_id'], $claim['claim_token'],
            'sent', 'verified', $proof));
} finally {
    $releaseLock->execute([$singleLock]);
    $releaseLock->closeCursor();
}

$secondMaxChannel = ChannelPostRegistryService::REVIEWED_MAX_SECOND_CHANNEL;
$registry->configureChannel(array_replace($configuration, [
    'channel_id'=>$secondMaxChannel, 'button_text'=>$reviewedChannelButton, 'is_enabled'=>true, 'expected_version'=>0,
]));
$secondMaxMid = 'mid.ffffbe59992f6fed01234567890abcde';
$secondMaxUrl = 'https://max.ru/channel_anytoour/' . rtrim(strtr(base64_encode(hex2bin(substr($secondMaxMid,-16))), '+/', '-_'), '=');
$secondMaxMessage = [
    'recipient'=>['chat_id'=>(int)$secondMaxChannel,'chat_type'=>'channel'],
    'timestamp'=>1796000000000, 'url'=>$secondMaxUrl,
    'body'=>['mid'=>$secondMaxMid,'text'=>$media['text'],'markup'=>[],
        'attachments'=>[['type'=>'video','payload'=>['id'=>'123','token'=>'fixture-token']]]],
];
$secondMaxPhotoMid = 'mid.ffffbe59992f6fed01234567890abcdf';
$secondMaxPhoto = $secondMaxMessage;
$secondMaxPhoto['url'] = 'https://max.ru/channel_anytoour/' . rtrim(strtr(
    base64_encode(hex2bin(substr($secondMaxPhotoMid, -16))), '+/', '-_'), '=');
$secondMaxPhoto['body']['mid'] = $secondMaxPhotoMid;
$secondMaxPhoto['body']['attachments'] = [['type'=>'image','payload'=>['photo_id'=>'456','token'=>'photo-token']]];
$secondMaxPhotoSnapshot = ChannelPostIncomingAdapter::maxSnapshot($secondMaxPhoto);
$secondMaxPhotoSnapshot['metadata']['hotel_catalog_id'] = 920174;
nativePostCheck('second MAX photo requires its exact MID lock',
    $registry->registerReviewedMaxMediaPublication($secondMaxPhotoMid, $secondMaxPhotoSnapshot, true, $secondMaxChannel) === null);
$secondMaxPhotoLock = ChannelPostRegistryService::reviewedMaxMediaLockName($secondMaxPhotoMid, $secondMaxChannel);
$getLock->execute([$secondMaxPhotoLock]);
nativePostCheck('second MAX photo editor acquires its exact lock', (int)$getLock->fetchColumn() === 1);
$getLock->closeCursor();
try {
    $duplicatePhotoHotel = $secondMaxPhotoSnapshot;
    $duplicatePhotoHotel['metadata']['hotel_catalog_id'] = 2222;
    nativePostCheck('second MAX photo preserves canonical hotel uniqueness',
        $registry->registerReviewedMaxMediaPublication($secondMaxPhotoMid, $duplicatePhotoHotel, true, $secondMaxChannel) === null);
    $secondPhoto = $registry->registerReviewedMaxMediaPublication(
        $secondMaxPhotoMid, $secondMaxPhotoSnapshot, true, $secondMaxChannel);
    nativePostCheck('second MAX registers a native singleton photo using the existing fence',
        is_array($secondPhoto) && $secondPhoto['state'] === 'pending'
        && $secondPhoto['publication_button_text'] === ChannelPostRegistryService::REVIEWED_MAX_HOTEL_DATES_CTA);
} finally {
    $releaseLock->execute([$secondMaxPhotoLock]);
    $releaseLock->closeCursor();
}

$secondMaxOldMid = 'mid.ffffbe59992f6fed01234567890abce0';
$secondMaxOldPhoto = $secondMaxPhoto;
$secondMaxOldPhoto['url'] = 'https://max.ru/channel_anytoour/' . rtrim(strtr(
    base64_encode(hex2bin(substr($secondMaxOldMid, -16))), '+/', '-_'), '=');
$secondMaxOldPhoto['body']['mid'] = $secondMaxOldMid;
$secondMaxOldSnapshot = ChannelPostIncomingAdapter::maxSnapshot($secondMaxOldPhoto);
$oldUnbound = $registry->registerPublication('anytour', 'max', 'id9704048781_1_bot',
    $secondMaxChannel, $secondMaxOldMid, $secondMaxOldSnapshot);
nativePostCheck('existing unbound photo is eligible for an exact second MAX wave',
    is_array($oldUnbound) && ChannelPostRegistryService::reviewedMax2UnboundTarget($oldUnbound));
nativePostCheck('unknown prior write is ineligible for a second MAX wave',
    !ChannelPostRegistryService::reviewedMax2UnboundTarget(array_replace($oldUnbound, ['state'=>'unknown'])));
$oldTargetLock = ChannelPostRegistryService::reviewedMaxMediaLockName($secondMaxOldMid, $secondMaxChannel);
$getLock->execute([$oldTargetLock]);
nativePostCheck('existing unbound photo requires a target lock', (int)$getLock->fetchColumn() === 1);
$getLock->closeCursor();
try {
    $secondMaxOldSnapshot['metadata']['hotel_catalog_id'] = 920175;
    $secondMaxOldSnapshot['metadata']['reviewed_max2_wave_sha256'] = str_repeat('a', 64);
    $secondMaxOldSnapshot['metadata']['reviewed_max2_wave_previous_version_id'] = $oldUnbound['version_id'] + 1;
    nativePostCheck('existing unbound photo rejects a changed version',
        $registry->registerReviewedMaxMediaPublication($secondMaxOldMid, $secondMaxOldSnapshot, true, $secondMaxChannel) === null);
    $secondMaxOldSnapshot['metadata']['reviewed_max2_wave_previous_version_id'] = $oldUnbound['version_id'];
    $secondMaxRepurposed = $registry->registerReviewedMaxMediaPublication(
        $secondMaxOldMid, $secondMaxOldSnapshot, true, $secondMaxChannel);
    nativePostCheck('same old MAX2 publication receives a distinct reviewed version and canonical CTA',
        is_array($secondMaxRepurposed) && $secondMaxRepurposed['publication_id'] === $oldUnbound['publication_id']
        && $secondMaxRepurposed['version_id'] !== $oldUnbound['version_id']
        && $secondMaxRepurposed['publication_button_text'] === ChannelPostRegistryService::REVIEWED_MAX_HOTEL_DATES_CTA);
} finally {
    $releaseLock->execute([$oldTargetLock]);
    $releaseLock->closeCursor();
}

$secondMaxMedia = ChannelPostIncomingAdapter::maxSnapshot($secondMaxMessage);
$secondMaxMedia['metadata']['hotel_catalog_id'] = 920173;
$secondMaxLock = ChannelPostRegistryService::reviewedMaxMediaLockName($secondMaxMid,$secondMaxChannel);
nativePostCheck('second MAX channel requires its exact MID lock',
    $registry->registerReviewedMaxMediaPublication($secondMaxMid,$secondMaxMedia,true,$secondMaxChannel) === null);
$getLock->execute([$secondMaxLock]);
nativePostCheck('second MAX editor acquires its exact lock', (int)$getLock->fetchColumn() === 1);
$getLock->closeCursor();
try {
    $duplicateHotel = $secondMaxMedia;
    $duplicateHotel['metadata']['hotel_catalog_id'] = 2222;
    nativePostCheck('second MAX rejects a canonical TVID already bound on the first channel',
        $registry->registerReviewedMaxMediaPublication($secondMaxMid,$duplicateHotel,true,$secondMaxChannel) === null);
    $second = $registry->registerReviewedMaxMediaPublication($secondMaxMid,$secondMaxMedia,true,$secondMaxChannel);
    $id = $second['publication_id'];
    $ver = $second['version_id'];
    $queued = array_column($otherRegistry->pendingPublications('anytour','max','id9704048781_1_bot',25),'publication_id');
    nativePostCheck('second MAX video remains fenced from the ordinary queue and other PDO sessions',
        !in_array($id,$queued,true) && $otherRegistry->claimPublication($id,$ver) === null);
    $claim = $registry->claimPublication($id,$ver);
    nativePostCheck('second MAX exact editor owns the existing one-write path',
        is_array($claim) && $registry->markExternalWriteStarted($id,$ver,$claim['claim_token']));
    $secondMaxMessage['body']['attachments'][] = ['type'=>'inline_keyboard','payload'=>['buttons'=>[[[
        'type'=>'link','text'=>$hotelDatesButton,'url'=>ChannelPostButtonTransport::buttonUrl($claim),
    ]]]]];
    $wrongSource = $secondMaxMessage;
    $wrongSource['recipient']['chat_id'] = (int)$reviewedChannel;
    $wrongSourceRejected = false;
    try {
        ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt(
            $claim,ChannelPostIncomingAdapter::maxSnapshot($wrongSource),'scoped_media_button');
    } catch (InvalidArgumentException $error) {
        $wrongSourceRejected = $error->getMessage() === 'reviewed_max_media_readback_invalid';
    }
    nativePostCheck('second MAX receipt rejects the first channel even with the exact MID and video', $wrongSourceRejected);
    $proof = ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt(
        $claim,ChannelPostIncomingAdapter::maxSnapshot($secondMaxMessage),'scoped_media_button');
    nativePostCheck('second MAX completes with an exact proof of its original video and CTA',
        $registry->finishPublication($id,$ver,$claim['claim_token'],'sent','verified',
            $proof+['verified'=>true,'write_attempts'=>1,'content_preserved'=>true,'button_verified'=>true]));
    $secondMaxMessage['body']['text'] .= ' Caption changed after acceptance.';
    $nativeObservation = ChannelPostIncomingAdapter::maxSnapshot($secondMaxMessage);
    $nativeObservation['metadata']['source_event_id'] = 'fixture:max2:native-caption-after-acceptance';
    $nativeObservation['metadata']['source_revision_ms'] = '1796000001000';
    $observed = $registry->registerPublication('anytour','max','id9704048781_1_bot',$secondMaxChannel,
        $secondMaxMid,$nativeObservation);
    nativePostCheck('a later authenticated MAX2 snapshot preserves accepted TVID without another provider edit',
        $observed['snapshot']['metadata']['hotel_catalog_id'] === 920173
        && $observed['state'] === 'sent' && $observed['write_attempts'] === 0);
    $lostContext = $observed['snapshot'];
    unset($lostContext['metadata']['hotel_catalog_id'],$lostContext['metadata']['reviewed_max2_origin_version_id']);
    $stmt = $pdo->prepare('UPDATE post_versions SET snapshot_json=? WHERE id=?');
    $stmt->execute([json_encode($lostContext,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$observed['version_id']]);
    nativePostCheck('immutable MAX2 acceptance still reserves the MID and TVID when the current snapshot loses metadata',
        (int)$registry->reviewedMax2AcceptedVersion($id)['id'] === $ver
        && $registry->reviewedMaxHotelAlreadyBound(920173));
    $reuse = $secondMaxMedia;
    $reuse['metadata']['hotel_catalog_id'] = 920176;
    $reuse['metadata']['reviewed_max2_wave_sha256'] = str_repeat('b',64);
    $reuse['metadata']['reviewed_max2_wave_previous_version_id'] = $observed['version_id'];
    nativePostCheck('a previously accepted MID cannot be reserved for a different hotel',
        $registry->registerReviewedMaxMediaPublication($secondMaxMid,$reuse,true,$secondMaxChannel) === null);
    $channel2 = $registry->channel('anytour','max','id9704048781_1_bot',$secondMaxChannel);
    $unmatched = $secondMaxMessage;
    $unmatched['body']['attachments'][0]['payload']['id'] = '999';
    nativePostCheck('reconciliation refuses another clip without changing the saved version',
        $registry->registerProviderObservation('anytour','id9704048781_1_bot',$channel2,$unmatched,1,true) === null
        && $registry->publication($id)['version_id'] === $observed['version_id']);
    $restored = $registry->registerProviderObservation('anytour','id9704048781_1_bot',$channel2,$secondMaxMessage,1,true);
    nativePostCheck('reconciliation restores the lost binding using the original media and CTA',
        $restored['snapshot']['metadata']['hotel_catalog_id'] === 920173
        && $restored['snapshot']['metadata']['reviewed_max2_origin_version_id'] === $ver
        && $restored['write_attempts'] === 0);
} finally {
    $releaseLock->execute([$secondMaxLock]);
    $releaseLock->closeCursor();
}

$sentMid = 'mid.ffffc1752b045fed01234567890abcaa';
$sentMedia = array_replace($media, ['metadata'=>['hotel_catalog_id'=>2223]]);
$sentMedia['attachments'][] = ['provider'=>'max','type'=>'image','photo_id'=>'456','token'=>'fixture-photo'];
$sentLock = ChannelPostRegistryService::reviewedMaxMediaLockName($sentMid);
$getLock->execute([$sentLock]);
nativePostCheck('second reviewed MAX completion fixture owns its exact MID lock', (int)$getLock->fetchColumn() === 1);
$getLock->closeCursor();
try {
    nativePostCheck('generic snapshots cannot set the reviewed MAX hotel CTA',
        !isset($registry->registerPublication('anytour','max','id9704048781_1_bot',$reviewedChannel,$otherMid,
            array_replace($sentMedia, ['metadata'=>['reviewed_max_hotel_dates_button'=>true]]))['publication_button_text']));
    $sentReviewed = $registry->registerReviewedMaxMediaPublication($sentMid, $sentMedia, true);
    nativePostCheck('reviewed MAX CTA is scoped while the configured channel label remains intact',
        ChannelPostButtonTransport::buttonLabel($sentReviewed) === $hotelDatesButton
        && $sentReviewed['channel']['button_text'] === $reviewedChannelButton
        && $registry->channel('anytour','max','id9704048781_1_bot',$reviewedChannel)['button_text'] === $reviewedChannelButton);
    $sentClaim = $registry->claimPublication($sentReviewed['publication_id'],$sentReviewed['version_id']);
    nativePostCheck('second reviewed MAX fixture starts one exact write', is_array($sentClaim)
        && $registry->markExternalWriteStarted($sentReviewed['publication_id'],$sentReviewed['version_id'],$sentClaim['claim_token']));
    $sentButton = ChannelPostButtonTransport::buttonUrl($sentClaim);
    $sentMessage = ['recipient'=>['chat_id'=>(int)$reviewedChannel,'chat_type'=>'channel'],
        'timestamp'=>1796000000000,'url'=>$sentMedia['post_url'], 'body'=>[
            'mid'=>$sentMid,'text'=>$sentMedia['text'],'markup'=>[], 'attachments'=>[
                ['type'=>'video','payload'=>['id'=>'123','token'=>'fixture-token']],
                ['type'=>'image','payload'=>['photo_id'=>'456','token'=>'fixture-photo']],
                ['type'=>'inline_keyboard','payload'=>['buttons'=>[[[
                    'type'=>'link','text'=>$hotelDatesButton,'url'=>$sentButton,
                ]]]]],
            ],
        ],
    ];
    $sentSnapshot = ChannelPostIncomingAdapter::maxSnapshot($sentMessage);
    $wrongLabel = $sentMessage;
    $wrongLabel['body']['attachments'][2]['payload']['buttons'][0][0]['text'] = $reviewedChannelButton;
    $wrongLabelRefused = false;
    try {
        ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt(
            $sentReviewed, ChannelPostIncomingAdapter::maxSnapshot($wrongLabel), 'media_caption');
    } catch (InvalidArgumentException $error) {
        $wrongLabelRefused = $error->getMessage() === 'reviewed_max_media_readback_invalid';
    }
    nativePostCheck('scoped GET proof rejects the original configured label for this publication', $wrongLabelRefused);
    $readback = ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt(
        $registry->publication($sentReviewed['publication_id']), $sentSnapshot, 'media_caption');
    $scopedVideoModeRejected = false;
    try {
        ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt($sentClaim, $sentSnapshot, 'scoped_media_button');
    } catch (InvalidArgumentException $error) {
        $scopedVideoModeRejected = $error->getMessage() === 'reviewed_max_media_readback_invalid';
    }
    nativePostCheck('mixed media cannot use the single-video proof mode', $scopedVideoModeRejected);
    $readback += ['verified'=>true,'write_attempts'=>1,'content_preserved'=>true,'button_verified'=>true,
        'http_results'=>[
            ['operation'=>'bot_identity','http'=>200,'transport_error'=>0],
            ['operation'=>'channel_rights','http'=>200,'transport_error'=>0],
            ['operation'=>'current_post','http'=>200,'transport_error'=>0],
            ['operation'=>'append_button','http'=>200,'transport_error'=>0],
            ['operation'=>'verify_post','http'=>200,'transport_error'=>0],
        ]];
    nativePostCheck('reviewed MAX final readback stays bound to the owner session and current one-attempt version',
        !$otherRegistry->finishPublication($sentReviewed['publication_id'],$sentReviewed['version_id'],
            $sentClaim['claim_token'],'sent','verified',$readback)
        && !$registry->finishPublication($sentReviewed['publication_id'],$sentReviewed['version_id'],
            $sentClaim['claim_token'],'sent','verified',
            array_replace($readback, ['reviewed_button_text_sha256'=>hash('sha256', $reviewedChannelButton)]))
        && $registry->finishPublication($sentReviewed['publication_id'],$sentReviewed['version_id'],
            $sentClaim['claim_token'],'sent','verified',$readback));
    $sentFinal = $registry->publication($sentReviewed['publication_id']);
    nativePostCheck('reviewed MAX duplicate completion is read-only and does not record a second write',
        $sentFinal['state']==='sent' && $sentFinal['write_attempts']===1
        && !$registry->finishPublication($sentReviewed['publication_id'],$sentReviewed['version_id'],
            $sentClaim['claim_token'],'sent','verified',$readback));
    $goodEcho = (new ChannelPostAutomationService($otherRegistry))->receive('max',
        ['update_type'=>'message_edited','timestamp'=>1796000000001,'message'=>$sentMessage],
        'anytour','id9704048781_1_bot');
    $providerEcho = $otherRegistry->registerProviderObservation('anytour','id9704048781_1_bot',
        $sentFinal['channel'],$sentMessage,1796000000000);
    nativePostCheck('webhook and provider read preserve a completed scoped CTA and exact version',
        ($goodEcho['state'] ?? '') === 'sent' && $goodEcho['version_id'] === $sentFinal['version_id']
        && $providerEcho['version_id'] === $sentFinal['version_id']);
    $afterPrice = array_replace($sentSnapshot, ['text'=>'Новая цена у того же отеля']);
    $afterPrice['metadata']['source_event_id'] = 'fixture-price-scoped-cta';
    $afterPrice['metadata']['source_revision_ms'] = '1796000000002';
    $afterPrice['metadata']['observation_kind'] = 'authorized_admin_content_edit';
    $priceVersion = $otherRegistry->registerPublication('anytour','max','id9704048781_1_bot',
        $reviewedChannel,$sentMid,$afterPrice);
    nativePostCheck('PRICE successor and ordinary publication reads retain the original scoped CTA',
        $priceVersion['version_id'] !== $sentFinal['version_id']
        && $priceVersion['start_payload'] === $sentFinal['start_payload']
        && ChannelPostButtonTransport::buttonLabel($priceVersion) === $hotelDatesButton
        && $priceVersion['channel']['button_text'] === $reviewedChannelButton);
} finally {
    $releaseLock->execute([$sentLock]);
    $releaseLock->closeCursor();
}

$newPhotoMid = 'mid.ffffc1752b045fed01234567890abca9';
$newPhotoSlug = rtrim(strtr(base64_encode(hex2bin(substr($newPhotoMid, -16))), '+/', '-_'), '=');
$newPhotoUrl = 'https://max.ru/anytour/' . $newPhotoSlug;
$newPhotoMessage = [
    'recipient'=>['chat_id'=>(int)$reviewedChannel,'chat_type'=>'channel'],
    'timestamp'=>1796000000000, 'url'=>$newPhotoUrl, 'body'=>[
        'mid'=>$newPhotoMid, 'text'=>'Туры в новый тестовый отель', 'markup'=>[],
        'attachments'=>[['type'=>'image','payload'=>['photo_id'=>'789','token'=>'fixture-new-photo']]],
    ],
];
$newPhoto = ChannelPostIncomingAdapter::maxSnapshot($newPhotoMessage);
$newPhoto['metadata']['hotel_catalog_id'] = 2224;
$newPhotoLock = ChannelPostRegistryService::reviewedMaxMediaLockName($newPhotoMid);
nativePostCheck('one-photo publisher cannot register without its exact MID lock',
    $registry->registerReviewedMaxPhotoPublication($newPhotoMid, $newPhoto) === null);
$getLock->execute([$newPhotoLock]);
nativePostCheck('one-photo publisher holds the exact MID lock', (int)$getLock->fetchColumn() === 1);
$getLock->closeCursor();
try {
    $wrongChannel = $newPhoto;
    $wrongChannel['raw_body']['recipient']['chat_id'] = -80492244209683;
    $wrongChannelRejected = false;
    try {
        $registry->registerReviewedMaxPhotoPublication($newPhotoMid, $wrongChannel);
    } catch (InvalidArgumentException $error) {
        $wrongChannelRejected = $error->getMessage() === 'reviewed_max_photo_hotel_invalid';
    }
    nativePostCheck('new photo rejects an original from the small channel and a different DB session',
        $wrongChannelRejected && $otherRegistry->registerReviewedMaxPhotoPublication($newPhotoMid, $newPhoto) === null);
    $registeredPhoto = $registry->registerReviewedMaxPhotoPublication($newPhotoMid, $newPhoto);
    nativePostCheck('new photo uses the scoped CTA without changing the configured channel label',
        $registeredPhoto['state'] === 'pending'
        && ChannelPostButtonTransport::buttonLabel($registeredPhoto) === $hotelDatesButton
        && $registeredPhoto['channel']['button_text'] === $reviewedChannelButton
        && $registry->registerReviewedMaxPhotoPublication($newPhotoMid, $newPhoto) === null);
    $photoPublicationId = $registeredPhoto['publication_id'];
    $photoVersion = $registeredPhoto['version_id'];
    $claim = $registry->claimPublication($photoPublicationId, $photoVersion);
    nativePostCheck('new photo uses the existing once-only write fence',
        is_array($claim) && $registry->markExternalWriteStarted($photoPublicationId, $photoVersion, $claim['claim_token'])
        && !$registry->markExternalWriteStarted($photoPublicationId, $photoVersion, $claim['claim_token']));
    $newPhotoMessage['body']['attachments'][] = ['type'=>'inline_keyboard','payload'=>['buttons'=>[[[
        'type'=>'link', 'text'=>$hotelDatesButton,'url'=>ChannelPostButtonTransport::buttonUrl($claim),
    ]]]]];
    $observed = ChannelPostIncomingAdapter::maxSnapshot($newPhotoMessage);
    $readback = ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt($claim, $observed, 'existing_media_button');
    $http = array_map(static fn(string $operation): array => ['operation'=>$operation, 'http'=>200, 'transport_error'=>0],
        ['bot_identity', 'channel_rights', 'current_post', 'append_button', 'verify_post']);
    $readback += ['verified'=>true,'write_attempts'=>1,'content_preserved'=>true,'button_verified'=>true,'http_results'=>$http];
    nativePostCheck('ordinary one-photo completion still demands the original provider trace',
        !$registry->finishPublication($photoPublicationId, $photoVersion, $claim['claim_token'], 'sent', 'verified',
            array_replace($readback, ['http_results'=>[end($http)]])));
    $pdo->prepare("UPDATE post_versions SET claimed_at='2000-01-01 00:00:00' WHERE id=?")->execute([$photoVersion]);
    $registry->pendingPublications('anytour', 'max', 'id9704048781_1_bot');
    $expired = $registry->publication($photoPublicationId);
    nativePostCheck('expired original photo claim remains fenced from any provider retry',
        $expired['state'] === 'unknown' && $expired['error_reason'] === 'claim_expired' && $expired['write_attempts'] === 1
        && !$otherRegistry->confirmReviewedMaxPhotoButton($expired, $observed));
    nativePostCheck('one authenticated GET closes only the original expired photo version',
        $registry->confirmReviewedMaxPhotoButton($expired, $observed)
        && !$registry->confirmReviewedMaxPhotoButton($expired, $observed)
        && $registry->publication($photoPublicationId)['state'] === 'sent'
        && $registry->publication($photoPublicationId)['write_attempts'] === 1);
} finally {
    $releaseLock->execute([$newPhotoLock]);
    $releaseLock->closeCursor();
}

require_once dirname(__DIR__).'/fixtures/channel_post_zero_write_recovery.php';
runChannelPostZeroWriteRecoveryChecks($pdo, 'nativePostCheck', $secondPdo);
echo 'NATIVE CHANNEL POST MYSQL OK (' . $passed . " checks)\n";
