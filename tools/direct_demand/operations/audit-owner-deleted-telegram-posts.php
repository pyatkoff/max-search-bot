<?php
declare(strict_types=1);

require getcwd() . '/config.php';
require_once getcwd() . '/services/ChannelPostRuntime.php';
require_once getcwd() . '/services/PromotedHotelPriceWriter.php';

function auditIncident(string $input): void
{
    $plan = json_decode($input, true, 16, JSON_THROW_ON_ERROR);
    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    $select = $pdo->prepare("SELECT id FROM post_publications WHERE post_channel_id=6 AND external_message_id=?");
    $rows = [];
    foreach ($plan['remove'] as $offer => $url) {
        $mid = basename($url);
        $tv = (int)substr($offer, 3);
        if (!ctype_digit($mid) || (int)$mid < 1820 || (int)$mid > 1834 || $url !== 'https://t.me/anytour/' . $mid) {
            throw new RuntimeException('unexpected_target');
        }
        $select->execute([$mid]);
        $ids = $select->fetchAll(PDO::FETCH_COLUMN);
        $select->closeCursor();
        $row = count($ids) === 1 ? $registry->publication((int)$ids[0]) : null;
        $registryOk = is_array($row) && $row['snapshot']['post_url'] === $url
            && (int)($row['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $tv;
        $state = 'inconclusive';
        try {
            $body = PromotedHotelPriceWriter::publicBytes($url . '?embed=1&mode=tme', 1000000);
            $state = preg_match('~data-post=["\x27]anytour/' . $mid . '["\x27]~', $body) === 1 ? 'present' : 'absent_in_public_widget';
        } catch (Throwable) { }
        $rows[] = ['mid' => (int)$mid, 'tvid' => $tv, 'registry_identity_verified' => $registryOk,
            'historical_registry_state' => $row['state'] ?? null, 'public_readback' => $state];
    }
    $control = PromotedHotelPriceWriter::publicBytes('https://t.me/anytour/1141?embed=1&mode=tme', 1000000);
    $controlOk = preg_match('~data-post=["\x27]anytour/1141["\x27]~', $control) === 1;
    echo json_encode(['provider_writes' => 0, 'reference_widget_visible' => $controlOk, 'rows' => $rows], JSON_THROW_ON_ERROR) . "\n";
    if (!$controlOk || count($rows) !== 15) exit(2);
}
