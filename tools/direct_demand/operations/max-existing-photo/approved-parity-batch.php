<?php
declare(strict_types=1);

const NEW_POST_BLOCKED = true;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

echo json_encode(['status' => 'hold', 'reason' => 'new_post_blocked',
    'provider_writes' => 0], JSON_THROW_ON_ERROR), "\n";
exit(2);
