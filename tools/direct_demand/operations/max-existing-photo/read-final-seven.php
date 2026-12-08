<?php
declare(strict_types=1);

define('MAX_FINAL_SEVEN_LIBRARY_ONLY', true);
require __DIR__.'/prepare-new-photos.php';

$out = ['ok'=>false, 'provider_writes'=>0, 'db_writes'=>0, 'rows'=>[]];
$pdo = null;
ob_start();
try {
    [, , $plans] = readFinalSevenArtifact($argv[1] ?? '');
    $application = (string)getenv('MAX_APPLICATION_SHA');
    requireProof(getcwd() === APP && preg_match('/\A[a-f0-9]{40}\z/D',$application) === 1
        && trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $application,
        'installed_application_changed');
    require_once APP.'/config.php';
    require_once APP.'/services/ChannelPostRuntime.php';
    require_once APP.'/services/ChannelPostEntryService.php';
    require_once APP.'/services/ChannelPostAutomationService.php';
    $pdo = ConversationDb::connection();
    requireProof($pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED, READ ONLY') !== false
        && $pdo->beginTransaction(), 'read_only_snapshot_unavailable');
    $registry = new ChannelPostRegistryService($pdo);
    foreach ($plans as $plan) {
        $tv = $plan['hotel_id'];
        $file = OP_ROOT.'/issue1566-main-max-hotel-'.$tv.'-v1/publication.json';
        $row = ['hotel_id'=>$tv, 'public_readback_verified'=>false];
        try {
            requireProof(is_file($file) && !is_link($file), 'original_receipt_not_present');
            $receipt = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            $mid = $receipt['mid'] ?? '';
            requireProof(preg_match('/\Amid\.ffffc1752b045fed[0-9a-f]{16}\z/D', $mid) === 1, 'original_mid_unconfirmed');
            $row['mid'] = $mid;
            $slug = rtrim(strtr(base64_encode(hex2bin(substr($mid, -16))), '+/', '-_'), '=');
            $url = 'https://max.ru/anytour/'.$slug;
            $row['url'] = $url;
            requireProof(($receipt['state'] ?? '') === 'published_native_verified' && $receipt['post_url'] === $url
                && ($receipt['post_write_attempts'] ?? null) === 1
                && ($receipt['hotel_id'] ?? null) === $tv, 'original_receipt_requires_reconciliation');
            $stored = $registry->publication((int)$receipt['publication_id']);
            requireProof(is_array($stored) && ($stored['state'] ?? '') === 'sent'
                && ($stored['external_message_id'] ?? '') === $mid
                && (int)($stored['version_id'] ?? 0) === (int)$receipt['version_id']
                && (int)($stored['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $tv,
                'public_registry_mismatch');
            $native = readMax('/messages/'.$mid);
            $snapshot = ChannelPostIncomingAdapter::maxSnapshot($native);
            $photo = $snapshot['attachments'][0] ?? [];
            $buttonUrl = ChannelPostButtonTransport::buttonUrl($stored);
            $buttonLabel = ChannelPostButtonTransport::buttonLabel($stored);
            requireProof(($native['body']['mid'] ?? '') === $mid
                && (string)($native['recipient']['chat_id'] ?? '') === MAIN_CHANNEL
                && ($native['recipient']['chat_type'] ?? '') === 'channel'
                && ($snapshot['post_url'] ?? '') === $url
                && (int)($native['timestamp'] ?? 0) > 0
                && ($snapshot['text'] ?? '') === $plan['caption_without_price']
                && count($snapshot['attachments'] ?? []) === 1 && ($photo['type'] ?? '') === 'image'
                && !empty($photo['photo_id'])
                && hash_equals($receipt['photo_id_sha256'], hash('sha256', (string)$photo['photo_id']))
                && $buttonLabel === CTA && $buttonUrl !== ''
                && ChannelPostIncomingAdapter::containsOnlyButton($snapshot, $buttonUrl, $buttonLabel),
                'independent_native_content_mismatch');
            $context = ChannelPostEntryService::resolve('max', $stored['start_payload'], $registry);
            requireProof((int)($context['publication_id'] ?? 0) === (int)$receipt['publication_id']
                && (int)($context['version_id'] ?? 0) === (int)$receipt['version_id']
                && (int)($context['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $tv,
                'public_button_context_mismatch');
            $row['public_readback_verified'] = true;
            $row['publication_id'] = (int)$receipt['publication_id'];
            $row['version_id'] = (int)$receipt['version_id'];
            $row['published_ms'] = (int)$native['timestamp'];
        } catch (RuntimeException $error) {
            $reason = $error->getMessage();
            $row['reason'] = preg_match('/\A[a-z_]{3,76}\z/D',$reason) ? $reason : 'readback_unconfirmed';
        }
        $out['rows'][] = $row;
    }
    $pdo->rollBack();
    requireProof(trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $application, 'installed_application_changed');
    $out['ok'] = true;
    $out['application_sha'] = $application;
    $out['accepted'] = count(array_filter($out['rows'],static fn (array $candidate): bool => $candidate['public_readback_verified']));
    $out['observed_at'] = gmdate(DATE_ATOM);
} catch (Throwable $error) {
    $message = $error->getMessage();
    $out['reason'] = preg_match('/\A[a-z_]{3,76}\z/D',$message) ? $message : 'independent_readback_unconfirmed';
} finally {
    if ($pdo !== null && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
ob_end_clean();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($out['ok'] ? 0 : 2);
