<?php
declare(strict_types=1);

use AnyTour\ExistingPostBatch\TelegramMainHotelRevisionEvidence;
use function AnyTour\ExistingPostBatch\applyAdmittedTelegramMainHotelBindingPacket;
use function AnyTour\ExistingPostBatch\observeTelegramSourceBindingPublic;
use function AnyTour\ExistingPostBatch\parseTelegramMainHotelCatalogueEvidence;
use function AnyTour\ExistingPostBatch\restoreTelegramMainHotelBindingPacket;
use function AnyTour\ExistingPostBatch\restoreTelegramHotelSourceBinding;
use function AnyTour\ExistingPostBatch\telegramMainRevisionLocalCheck;

require_once dirname(__DIR__, 2).'/tools/check_telegram_main_hotel_binding_inputs.php';

function telegramRevisionFixtureJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Observe both an approved caption edit and the subsequent PRICE edit through the registry. */
function telegramRevisionFixtureHistory(ChannelPostRegistryService $registry, array $old, array $row, string $operation): array
{
    $id = $old['publication_id'];
    $body = 'A quiet beach with a garden.';
    $price = "💰 От 190 000 ₽ за двоих\n✈️ Вылет из Москвы 15.12.2026 · 7 ночей\n👥 2 взрослых\n🛏 Стандарт\n🍽 Всё включено\nЦена найдена мониторингом 01.12.2026, 13:45 МСК. Стоимость и наличие могут измениться.";
    $snap = $old['snapshot'];
    $snap['metadata']['caption_correction_operation'] = $operation;
    $snap['metadata']['observation_kind'] = 'authorized_admin_content_edit';
    $versions = [];
    foreach ([$operation.':telegram:'.$id => $body, 'promoted-price:'.$id.':200' => $body."\n\n".$price] as $event => $text) {
        $snap['text'] = $snap['raw_body']['caption'] = $text;
        $snap['metadata']['source_event_id'] = $event;
        $snap['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snap);
        $new = $registry->registerPublication('anytour', 'telegram', 'anyru_bot', $old['channel_id'], $old['message_id'], $snap);
        $registry->confirmObservedButton($id, $new['version_id'], ['verified'=>true,'button_verified'=>true]);
        $versions[] = $registry->publication($id);
    }
    [$approved, $current] = $versions;
    unset($row['identity_publication_id'], $row['identity_version_id'], $row['identity_content_hash']);
    $captionHash = hash('sha256', $current['snapshot']['text']);
    $row = array_replace($row, ['identity_kind'=>'revision','source_version_id'=>$current['version_id'],
        'source_content_hash'=>$current['content_hash'],'source_public_caption_sha256'=>$captionHash]);
    $shared = ['platform'=>'telegram','source_key'=>'tg_anytour_msk','publication_id'=>$id,'hotel_id'=>$row['hotel_id'],
        'post_url'=>$snap['post_url'],'message_id'=>$row['source_message_id'],'photo_signature'=>'telegram:'.$snap['attachments'][0]['file_unique_id'],
        'button_url_sha256'=>$row['source_button_sha256']];
    $oldHash = hash('sha256', $old['snapshot']['text']);
    $bodyHash = hash('sha256', $body);
    $manifest = $shared + ['version_id'=>$old['version_id'],'old_text'=>$old['snapshot']['text'],'old_text_sha256'=>$oldHash,
        'new_text'=>$body,'new_text_sha256'=>$bodyHash,'approved_copy_sha256'=>$bodyHash,'config_version'=>(int)$old['channel']['config_version']];
    $original = $shared + ['previous_version_id'=>$old['version_id'],'version_id'=>$approved['version_id'],'previous_text_sha256'=>$oldHash,
        'text_sha256'=>$bodyHash,'caption_correction_operation'=>$operation,'state'=>'sent','body_photo_button_verified'=>true,
        'formatting_verified'=>true,'existing_message_reused'=>true,'existing_token_resolves_to_current_version'=>true,'button_text'=>$old['channel']['button_text']];
    $native = ['mid'=>$row['source_message_id'],'publication_id'=>$id,'current_version_id'=>$current['version_id'],'native_state'=>'sent',
        'hotel_id'=>null,'hotel_id_state'=>'missing','historical_hotel_hint'=>$row['hotel_id'],'status'=>'native_structure_matches_missing_hotel_id',
        'reasons'=>[],'canonical_url_matches'=>true,'one_expected_button'=>true,'self_token_current'=>true,'single_native_photo'=>true,
        'native_claim_held_or_unknown'=>false,'content_journal'=>'absent','media_journal'=>'absent','media_operation_directory_observed'=>false,
        'content_sha256'=>$current['content_hash'],'caption_sha256'=>$captionHash,'native_photo_sha256'=>$row['source_photo_sha256'],
        'button_sha256'=>$row['source_button_sha256'],'fresh_public_and_hotel_identity_verified'=>false,'route_verified'=>false,'write_admission'=>false,
        'keyboard_diagnostic'=>['status'=>'matches','row_count'=>1,'button_count'=>1,'label_matches'=>true,'url_matches'=>true,'type_matches'=>true]];
    return [$row, $manifest, $original, $native, $current];
}

function telegramRevisionFixtureApi(array $pin, string $branch, string $workflow, string $jobName, string $artifactName, int $bytes): array
{
    $run = $pin['run_id'];
    $repo = ['id'=>1342493152,'full_name'=>'pyatkoff/max-search-bot'];
    $completed = ['status'=>'completed','conclusion'=>'success'];
    return [
        'actions/runs/'.$run => $completed + ['id'=>$run,'run_attempt'=>1,'event'=>'push','head_branch'=>$branch,'path'=>$workflow,
            'head_sha'=>$pin['head_sha'],'repository'=>$repo,'head_repository'=>$repo,'actor'=>['id'=>226193297,'login'=>'pyatkoff'],'triggering_actor'=>['id'=>226193297,'login'=>'pyatkoff']],
        'actions/runs/'.$run.'/attempts/1/jobs?per_page=100' => ['total_count'=>1,'jobs'=>[$completed+['id'=>$pin['job_id'],
            'name'=>$jobName,'run_attempt'=>1,'head_sha'=>$pin['head_sha'],'run_id'=>$run,'steps'=>[$completed+['name'=>$jobName === 'registry' ? 'Read admitted Telegram pairs without provider writes' : 'Edit the authorized pair and verify it','number'=>1]]]]],
        'actions/runs/'.$run.'/artifacts?per_page=100' => ['total_count'=>1,'artifacts'=>[['id'=>$pin['artifact_id'],'name'=>$artifactName,
            'size_in_bytes'=>$bytes,'digest'=>'sha256:'.$pin['sha256'],'expired'=>false,'workflow_run'=>['id'=>$run,'repository_id'=>1342493152,
                'head_repository_id'=>1342493152,'head_branch'=>$branch,'head_sha'=>$pin['head_sha']]]]],
    ];
}

function runTelegramMainHotelRevisionBindingRegression(): void
{
    $dir = sys_get_temp_dir().'/tg-revision-binding-'.bin2hex(random_bytes(12));
    mkdir($dir.'/config', 0700, true);
    try {
        mkdir($dir.'/originals/303', 0700, true);
        $originalZip = $dir.'/originals/303/original.zip';
        $manifestFile = $dir.'/originals/303/manifest.json';
        [$pdo, $registry, $packet, $current] = telegramMainBindingFixture(ratedTitles:true);
        $packet['rows'] = array_slice($packet['rows'], 0, 4);
        $operation = 'commercial-caption-fixture';
        $manifestRows = $originalRows = $nativeRows = $targets = $hints = $duplicates = $publicFiles = [];
        foreach ([0, 1] as $index) {
            $row = $packet['rows'][$index];
            $mid = $row['source_message_id'];
            $id = $row['source_publication_id'];
            [$packet['rows'][$index], $manifestRows[], $originalRows[], $nativeRows[], $current[$id]] =
                telegramRevisionFixtureHistory($registry, $current[$id], $row, $operation);
            $url = $current[$id]['snapshot']['post_url'];
            $targets[] = ['hotel_id'=>$row['hotel_id'],'platform'=>'telegram','publication_id'=>$id,'url'=>$url];
            $hints[$mid] = $row['hotel_id'];
            $duplicates[] = ['hotel_id'=>$row['hotel_id'],'status'=>'clear','matches'=>[],'matches_truncated'=>false,'match_count'=>0,'ambiguous_count'=>0];
            $widget = telegramMainBindingFixturePublic($packet['rows'][$index], $current[$id]);
            mkdir($dir.'/public/'.$mid, 0700, true);
            foreach (['archive_html'=>'https://t.me/s/anytour?before='.((int)$mid+1),'embed_html'=>$url.'?embed=1&mode=tme'] as $key=>$address) {
                $publicFiles[$mid][$key] = $dir.'/public/'.$mid.'/'.($key === 'archive_html' ? 'archive.html' : 'embed.html');
                file_put_contents($publicFiles[$mid][$key], $widget($address));
            }
        }
        $git = 'git -C '.escapeshellarg($dir);
        file_put_contents($dir.'/config/promoted_hotel_price_targets.json', telegramRevisionFixtureJson($targets));
        exec($git.' init -q && '.$git.' add config && '.$git.' -c user.name=Fixture -c user.email=fixture@example.invalid commit -qm fixture && '.$git.' rev-parse HEAD', $lines, $rc);
        if ($rc !== 0 || count($lines) !== 1) throw new RuntimeException('fixture commit failed');
        $app = $packet['application_sha'] = $lines[0];
        $channel = ['registry_id'=>6,'chat_id'=>'-1001845835645','source_key'=>'tg_anytour_msk','bot_key'=>'anyru_bot','handle'=>'anytour'];
        $excluded = ['1763','1784','1787','1788','1790'];
        $request = ['schema'=>2,'operation'=>'telegram_main_hotel_missing_tvid_observation_v1','issue'=>1566,'channel'=>$channel,
            'mids'=>array_column($nativeRows,'mid'),'excluded_pr1790_mids'=>$excluded,'historical_hotel_hints'=>$hints,
            'duplicate_hotel_ids'=>array_values($hints),'include_keyboard_diagnostics'=>true];
        $requestBytes = telegramRevisionFixtureJson($request);
        $requestHash = hash('sha256', $requestBytes);
        $time = $packet['observed_at'] - 1740;
        $mode = 'approved_existing_caption_quality_revision';
        $manifestBytes = telegramRevisionFixtureJson(['schema_version'=>1,'operation'=>$operation,'expected_installed_sha'=>$app,
            'update_kind'=>$mode,'button_text'=>$originalRows[0]['button_text'],'row_count'=>count($manifestRows),'rows'=>$manifestRows]);
        $manifestHash = hash('sha256', $manifestBytes);
        $originalBytes = telegramRevisionFixtureJson(['ok'=>true,'operation'=>$operation,'installed_sha'=>$app,'mode'=>$mode,
            'manifest_sha256'=>$manifestHash,'posts'=>$originalRows,'verified_posts'=>count($originalRows),'new_posts_created'=>0,
            'button_write_attempts'=>0,'configuration_write_attempts'=>0])."\n";
        $receipt = ['schema'=>1,'issue'=>1566,'operation'=>$request['operation'],'application_sha'=>$app,'observed_main_sha'=>$app,
            'native_run_id'=>201,'native_run_attempt'=>1,'read_only'=>true,'write_admission'=>false,'route_status'=>'not_checked','ok'=>true,
            'scope_read_complete'=>true,'resource_budget'=>['allowed'=>true],'request_sha256'=>$requestHash,'channel'=>$channel+['config_version'=>$packet['channel_config_version']],
            'excluded_pr1790_mids'=>$excluded,'rows'=>$nativeRows,'rows_observed'=>count($nativeRows),'rows_with_unavailable_native_observation'=>0,
            'counts'=>['native_structure_matches_missing_hotel_id'=>count($nativeRows)],'hotel_duplicate_observations'=>$duplicates,
            'production_writes'=>0,'provider_writes'=>0,'provider_requests'=>0,'bot_starts'=>0,'finished_at_utc'=>gmdate(DATE_ATOM,$time)];
        file_put_contents($manifestFile, $manifestBytes);
        file_put_contents($dir.'/request.json', $requestBytes);
        (new PharData($originalZip))->addFromString('result.json', $originalBytes);
        (new PharData($dir.'/native.zip'))->addFromString('registry.json', telegramRevisionFixtureJson($receipt));
        $native = ['run_id'=>201,'job_id'=>202,'artifact_id'=>203,'sha256'=>hash_file('sha256',$dir.'/native.zip')];
        $packet['evidence'] = $native;
        $native += ['head_sha'=>str_repeat('e',40),'request_sha256'=>$requestHash];
        $original = ['run_id'=>301,'job_id'=>302,'artifact_id'=>303,'sha256'=>hash_file('sha256',$originalZip),
            'head_sha'=>str_repeat('f',40),'manifest_sha256'=>$manifestHash,'workflow_path'=>'.github/workflows/approved-caption-fixture.yml',
            'artifact_name'=>'approved-caption-fixture','step'=>'Edit the authorized pair and verify it'];
        $descriptor = ['schema'=>1,'operation'=>'telegram_main_hotel_revision_identity_v1','application_sha'=>$app,
            'channel_config_version'=>$packet['channel_config_version'],'native'=>$native,'originals'=>[$original],
            'rows'=>array_map(static fn(array $r):array=>['source_message_id'=>$r['mid'],'original_artifact_id'=>303], $nativeRows)];
        $evidenceBytes = telegramRevisionFixtureJson($descriptor);
        $evidenceHash = $packet['revision_evidence_sha256'] = hash('sha256', $evidenceBytes);
        [$packet, $catalogueBytes, $catalogueHash] = telegramMainBindingCatalogueFixturePackets($packet, [2]);
        [$plan, $digest, $bytes] = telegramMainBindingFixturePacket($packet);
        $catalogue = parseTelegramMainHotelCatalogueEvidence($catalogueBytes, $catalogueHash, $plan);
        $files = ['request'=>$dir.'/request.json','native'=>$dir.'/native.zip','originals'=>[303=>['zip'=>$originalZip,'manifest'=>$manifestFile]],
            'public'=>$publicFiles];
        $api = telegramRevisionFixtureApi($native, 'ops/1566-telegram-46-native-read-20261123', '.github/workflows/read-1566-telegram-46-20261123.yml',
            'registry','issue-1566-telegram-native-observation',filesize($files['native']))
            + telegramRevisionFixtureApi($original, 'audit/approved-caption-fixture', $original['workflow_path'],'apply',$original['artifact_name'],filesize($files['originals'][303]['zip']));
        $readApi = static fn(string $path):array => $api[$path] ?? throw new LogicException('unexpected GitHub fixture path '.$path);
        $issue = static fn(array $input, array $data, string $pin, int $at, callable $reader): TelegramMainHotelRevisionEvidence =>
            TelegramMainHotelRevisionEvidence::fromApprovedPublisher($dir,$evidenceBytes,$pin,$input,$data,$at,$reader);
        $proof = $issue($plan,$files,$evidenceHash,$time,$readApi);
        file_put_contents($dir.'/revision.json', $evidenceBytes);
        file_put_contents($dir.'/github.json', telegramRevisionFixtureJson(['descriptor_sha256'=>$evidenceHash,
            'responses'=>$api,'unavailable_runs'=>[],'write_admission'=>false]));
        $localProof = telegramMainRevisionLocalCheck($dir, $plan, $dir, $evidenceHash, $time);
        $rejects = static fn(callable $f):bool => telegramMainBindingFixtureRejects($f);
        postCheck('revision issuer requires independent descriptor approval', $rejects(static fn()=>$issue($plan,$files,str_repeat('0',64),$time,$readApi)));
        postCheck('revision issuer rejects expired native observation', $rejects(static fn()=>$issue($plan,$files,$evidenceHash,$time+1800,$readApi)));
        $foreignApi = $api;
        $foreignApi['actions/runs/301']['head_repository']['id']++;
        $forkEvidence = $issue($plan,$files,$evidenceHash,$time,static fn(string $path):array=>$foreignApi[$path]);
        postCheck('original successful run on a fork cannot supply historical identity',
            $rejects(static fn()=>$forkEvidence->forRow($plan['rows'][0])));
        postCheck('revision binding cannot authenticate a swapped ZIP', $rejects(static fn()=>
            $issue($plan,array_replace($files,['native'=>$originalZip]),$evidenceHash,$time,$readApi)));
        $mids = array_column($packet['rows'],'source_message_id');
        $read = static function(array $r) use ($mids, $current): array {
            return observeTelegramSourceBindingPublic($r, telegramMainBindingFixturePublic($r, $current[$r['source_publication_id']]), true, $mids);
        };
        $guard = static fn(array $row, callable $work): array => $work();
        $before = telegramMainBindingFixtureTables($pdo);
        $localPreview = restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$read,null,$catalogue,revisionEvidence:$localProof);
        postCheck('collector CHECK bundle verifies combined historical, catalogue and sibling rows without database writes',
            array_column($localPreview,'state') === ['ready','ready','ready','ready'] && $before === telegramMainBindingFixtureTables($pdo));
        $publisherRequired = 'hotel_source_binding_revision_publisher_required';
        postCheck('local CHECK evidence cannot enter the admitted publisher apply function',
            manualPostThrows(static fn()=>applyAdmittedTelegramMainHotelBindingPacket($dir,$app,$digest,$bytes,$catalogueBytes,$catalogueHash,$localProof),
                $publisherRequired));
        $forbidReadOrGuard = static fn()=>throw new LogicException('CHECK evidence reached a public lookup or writer guard');
        postCheck('local CHECK evidence cannot open a guarded batch even for its exact approved rows',
            manualPostThrows(static fn()=>restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$forbidReadOrGuard,$forbidReadOrGuard,
                $catalogue,revisionEvidence:$localProof), $publisherRequired) && $before === telegramMainBindingFixtureTables($pdo));
        $row = $plan['rows'][0];
        $channel = $current[$row['source_publication_id']]['channel'];
        $pdo->beginTransaction();
        try {
            postCheck('local CHECK evidence cannot write a historical row inside an existing editor transaction',
                manualPostThrows(static fn()=>restoreTelegramHotelSourceBinding($pdo,$registry,$channel,$row,$digest,true,true,$catalogue,$localProof,
                    $forbidReadOrGuard), $publisherRequired) && $before === telegramMainBindingFixtureTables($pdo));
        } finally {
            $pdo->rollBack();
        }
        postCheck('only admitted revision evidence can reach the publisher runtime',
            manualPostThrows(static fn()=>applyAdmittedTelegramMainHotelBindingPacket($dir,$app,$digest,$bytes,$catalogueBytes,$catalogueHash),
                'hotel_source_binding_revision_evidence_required'));
        postCheck('valid receipt alone cannot invoke apply on a foreign runtime',
            manualPostThrows(static fn()=>applyAdmittedTelegramMainHotelBindingPacket($dir,$app,$digest,$bytes,$catalogueBytes,$catalogueHash,$proof),
                'transfer_runtime_identity_changed'));
        $renamed = $plan;
        $renamed['rows'][0]['hotel_id'] += 1000;
        postCheck('revision capability is bound to the admitted hotel and scope',
            $rejects(static fn()=>$proof->forRow($renamed['rows'][0])) && $before === telegramMainBindingFixtureTables($pdo));
        $preview = restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$read,null,$catalogue,revisionEvidence:$proof);
        postCheck('verified historical, catalogue and sibling rows preview without registry writes',
            array_column($preview,'state') === ['ready','ready','ready','ready'] && $before === telegramMainBindingFixtureTables($pdo));
        $targetFile = $dir.'/config/promoted_hotel_price_targets.json';
        $targetBytes = file_get_contents($targetFile);
        file_put_contents($targetFile, $targetBytes."\n");
        postCheck('writer rereads the installed target file under guard and detects drift', $rejects(static fn()=>$proof->forRow($plan['rows'][0])));
        file_put_contents($targetFile, $targetBytes);
        $changedPublic = static function (array $row) use ($read,$current,$mids): array {
            if ($row['source_message_id'] !== $mids[0]) return $read($row);
            $widget = telegramMainBindingFixturePublic($row,$current[$row['source_publication_id']]);
            $drift = static fn(string $url):string=>str_replace('quiet beach','<a href="https://example.invalid/">quiet beach</a>',$widget($url));
            return observeTelegramSourceBindingPublic($row,$drift,true,$mids);
        };
        $changed = restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$changedPublic,null,$catalogue,revisionEvidence:$proof);
        postCheck('a new caption link with unchanged text holds only its own MID',
            array_column($changed,'state') === ['held','ready','ready','ready'] && $changed[0]['reason'] === 'public_caption_link_unverified'
            && $before === telegramMainBindingFixtureTables($pdo));
        $expired = restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$read,null,$catalogue,
            clock:static fn():int=>$proof->expiresAt(),revisionEvidence:$proof);
        postCheck('native evidence expiring before the plan holds only revision rows',
            array_column($expired,'state') === ['held','held','ready','ready']
            && $expired[0]['reason'] === 'hotel_source_binding_revision_evidence_expired' && $before === telegramMainBindingFixtureTables($pdo));
        $first = $plan['rows'][0];
        $second = $plan['rows'][1];
        $temps = $pdo->prepare('UPDATE post_observations SET version_id=? WHERE publication_id=? AND version_id=?');
        $temps->execute([$manifestRows[0]['version_id'],$first['source_publication_id'],$originalRows[0]['version_id']]);
        $routes = static fn():array=>[$pdo->query('SELECT * FROM conversation_sources ORDER BY id')->fetchAll(),$pdo->query('SELECT * FROM post_channels ORDER BY id')->fetchAll()];
        $routing = $routes();
        $result = restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$read,$guard,$catalogue,revisionEvidence:$proof);
        postCheck('writer holds changed native history and commits independent historical, catalogue and sibling rows',
            array_column($result,'state') === ['held','restored','restored','restored']
            && $registry->publication($first['source_publication_id']) === $current[$first['source_publication_id']]);
        $originalCurrent = $current[$second['source_publication_id']];
        $bound = $registry->resolveToken('anytour','telegram','anyru_bot',$originalCurrent['start_payload']);
        $expected = $originalCurrent['snapshot'];
        $expected['title'] = $second['hotel_title'];
        $expected['metadata']['hotel_catalog_id'] = $second['hotel_id'];
        postCheck('historical binding preserves native photo, short caption, URL, sole button and token with zero Telegram writes',
            $bound['snapshot'] === $expected && $bound['content_hash'] === $second['source_content_hash']
            && $bound['receipt']['identity_kind'] === 'revision' && $bound['receipt']['revision_evidence_sha256'] === $evidenceHash
            && $bound['receipt']['write_attempts'] === 0 && $bound['receipt']['request_count'] === 0
            && (int)$pdo->query('SELECT SUM(write_attempts) FROM post_versions')->fetchColumn() === 0 && $routing === $routes());
        $after = telegramMainBindingFixtureTables($pdo);
        $replayed = restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$read,$guard,$catalogue,revisionEvidence:$proof);
        postCheck('replay of mixed packet preserves first receipts and never adds a second hotel version',
            array_column($replayed,'state') === ['held','already_restored','already_restored','already_restored'] && $after === telegramMainBindingFixtureTables($pdo));
        $pdo->prepare('UPDATE post_observations SET version_id=? WHERE publication_id=? AND source_event_key=?')
            ->execute([$originalRows[0]['version_id'],$first['source_publication_id'],hash('sha256',$operation.':telegram:'.$first['source_publication_id'])]);
        $race = static function (array $row, callable $work) use ($pdo, $registry, $first, $current): array {
            if ($row['source_message_id'] === $first['source_message_id']) {
                $main = $current[$first['source_publication_id']]['channel'];
                telegramMainBindingFixturePublication($pdo,$registry,$main,'anytour',559990,'An existing duplicate','duplicate_photo',
                    ['logical_id'=>'commercial-fixture-'.$first['hotel_id'].'-v1']);
            }
            return $work();
        };
        $raced = restoreTelegramMainHotelBindingPacket($pdo,$registry,$plan,$digest,$read,$race,$catalogue,revisionEvidence:$proof);
        postCheck('revision writer rechecks occupied hotel after public read and allows unrelated replays',
            array_column($raced,'state') === ['held','already_restored','already_restored','already_restored']
            && $raced[0]['reason'] === 'hotel_source_binding_duplicate_hotel'
            && $registry->publication($first['source_publication_id']) === $current[$first['source_publication_id']]);
    } finally {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        rmdir($dir);
    }
}
