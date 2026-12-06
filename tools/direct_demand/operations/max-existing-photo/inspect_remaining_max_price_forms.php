<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

function originalFormUrls(array $snapshot): array
{
    $links = [];
    foreach ($snapshot['markup'] ?? [] as $node) {
        $url = $node['url'] ?? $node['href'] ?? '';
        if (is_string($url) && preg_match('~\Ahttps://anytour\.online/poisk-turov(?:-tg|-max)?/[a-z0-9]{6,24}/?\z~D', $url) === 1) {
            $links[] = $url;
        }
    }
    return array_values(array_unique($links));
}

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
        $urls = ['https://max.ru/anytour/AaFPJSwJBSM','https://max.ru/anytour/AaFjm7BjeYs','https://max.ru/anytour/AaFyqszcDKo','https://max.ru/anytour/AaF3Y4A0Yv4','https://max.ru/anytour/AaGCnl6Maj4','https://max.ru/anytour/AaGG91tMXWs','https://max.ru/anytour/AaGR3PcJD8A','https://max.ru/anytour/AaGhmzvvDxE','https://max.ru/anytour/AaGmFwHVbjQ','https://max.ru/anytour/AaHPsYhRIPU','https://max.ru/anytour/AaHvBzGLJO4','https://max.ru/anytour/AaH0T8FxUBw','https://max.ru/anytour/AaH-VnhNeZc','https://max.ru/anytour/AaIIhTCyOzA','https://max.ru/anytour/AaINjejRDNQ','https://max.ru/anytour/AaIsxRZBEIE','https://max.ru/anytour/AaI26qsoduY','https://max.ru/anytour/AaI8Bb-eS9g'];
        foreach ($urls as $url) {
            try {
                $tail = base64_decode(strtr(basename($url), '-_', '+/') . '=', true);
                maxEditNeed(is_string($tail) && strlen($tail) === 8, 'invalid_public_slug');
                $mid = 'mid.ffffc1752b045fed' . bin2hex($tail);
                maxEditNeed(maxEditUrl($mid, MAIN_MAX) === $url, 'invalid_public_url');
                $id = maxEditExistingPublication($pdo, $mid);
                $publication = $registry->publication((int)$id);
                maxEditNeed(($publication['external_message_id'] ?? '') === $mid
                    && ($publication['state'] ?? '') === 'sent', 'publication_identity_unconfirmed');
                if ((int)($publication['snapshot']['metadata']['hotel_catalog_id'] ?? 0) > 0) {
                    $rows[] = ['url'=>$url,'status'=>'already_bound'];
                    continue;
                }

                $snapshot = maxEditRead($mid, MAIN_MAX)['snapshot'];
                $header = preg_split('/\R/u', trim((string)$snapshot['text']), 2)[0] ?? '';
                $rows[] = [
                    'url'=>$url, 'status'=>'read', 'publication_id'=>(int)$id, 'version_id'=>(int)$publication['version_id'],
                    'header'=>mb_substr($header, 0, 120), 'forms'=>originalFormUrls($snapshot),
                    'media'=>array_values(array_intersect(array_column($snapshot['attachments'] ?? [], 'type'), ['image','video'])),
                    'button_verified'=>ChannelPostIncomingAdapter::containsOnlyButton(
                        $snapshot, ChannelPostButtonTransport::buttonUrl($publication), ChannelPostButtonTransport::buttonLabel($publication)
                    ),
                ];
            } catch (Throwable $e) {
                $reason = $e->getMessage();
                $rows[] = ['url'=>$url,'status'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D', $reason) ? $reason : 'native_address_read_failed'];
            }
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
