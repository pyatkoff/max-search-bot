<?php
declare(strict_types=1);

require_once __DIR__ . '/../integrations/ChannelPostApiTransport.php';

$blockedCalls = [
    ['telegram', 'POST', 'sendPhoto'],
    ['telegram', 'POST', 'sendMessage'],
    ['telegram', 'POST', 'sendVideo'],
    ['telegram', 'POST', 'sendMediaGroup'],
    ['telegram', 'POST', 'copyMessage'],
    ['telegram', 'POST', 'forwardMessages'],
    ['max', 'POST', '/messages'],
    ['max', 'POST', '/messages/'],
];
foreach ($blockedCalls as [$platform, $http, $path]) {
    $response = ChannelPostApiTransport::buttonRequest($platform, $http, $path, [], null);
    if (($response['reason'] ?? null) !== 'new_post_blocked' || $response['http'] !== 0) {
        throw new RuntimeException("Channel send was not blocked: {$platform} {$path}");
    }
}
$existingMessageCalls = [
    ['telegram', 'POST', 'editMessageText'],
    ['telegram', 'POST', 'editMessageCaption'],
    ['telegram', 'POST', 'editMessageMedia'],
    ['telegram', 'POST', 'editMessageReplyMarkup'],
    ['telegram', 'POST', 'getChat'],
    ['max', 'PUT', '/messages'],
    ['max', 'GET', '/messages/mid.test'],
];
foreach ($existingMessageCalls as [$platform, $http, $path]) {
    if (ChannelPostWritePolicy::blockReason($platform, $http, $path) !== null) {
        throw new RuntimeException("Existing-message operation was blocked: {$platform} {$path}");
    }
}
echo "Channel write policy: OK\n";
