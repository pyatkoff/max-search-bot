<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli') return;

header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    return;
}

$paths = [
    '/feed/hotel-posts-max.xml' => 'hotel-posts-max.xml',
    '/feed/hotel-posts-all.xml' => 'hotel-posts-all.xml',
    '/feed/hotel-posts-telegram.xml' => 'hotel-posts-telegram.xml',
];
$file = $paths[explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0]] ?? null;
if ($file === null) {
    http_response_code(404);
    return;
}

try {
    require_once dirname(__DIR__) . '/services/HotelOfferFeed.php';
    $path = __DIR__ . '/' . $file;
    if (!is_file($path) || is_link($path)) throw new RuntimeException('template');
    $template = @file_get_contents($path, false, null, 0, 4000001);
    if ($template === false || strlen($template) > 4000000) throw new RuntimeException('read');
    $telegram = $file !== 'hotel-posts-max.xml';
    [$body, $snapshot, $supplement] = HotelOfferFeed::response($template, $file);
    header('Content-Type: application/xml; charset=UTF-8');
    if ($telegram) header('X-AnyTour-Telegram-Revision: ' . $snapshot['revision']);
    if ($file !== 'hotel-posts-telegram.xml') {
        header('X-AnyTour-Price-Revision: ' . (($telegram || $supplement !== null) ? $snapshot['maxRevision'] : $snapshot['revision']));
        if ($supplement !== null) header('X-AnyTour-Max-Supplement-Revision: ' . $supplement);
    }
    if ($method === 'GET') echo $body;
} catch (Throwable $failure) {
    http_response_code(503);
    header('Retry-After: 30');
}
