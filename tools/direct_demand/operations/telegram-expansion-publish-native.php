<?php
declare(strict_types=1);

const NEW_POST_BLOCKED = true;

function expansionBatch(string $input): void
{
    echo json_encode(['state' => 'hold', 'reason' => 'new_post_blocked',
        'provider_writes' => 0, 'xml_files_written' => 0], JSON_THROW_ON_ERROR), "\n";
    exit(2);
}
