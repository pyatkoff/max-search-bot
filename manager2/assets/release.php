<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2).'/services/Manager2WorkspaceAssets.php';
$version = $_GET['release'] ?? null;
$file = $_GET['asset'] ?? null;
$asset = is_string($version) && is_string($file)
    ? Manager2WorkspaceAssets::asset(dirname(__DIR__, 2), $version, $file) : null;
if ($asset === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    return;
}
header('Content-Type: '.(str_ends_with($file, '.css') ? 'text/css' : 'text/javascript').'; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=31536000, immutable');
echo $asset;
