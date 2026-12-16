<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/services/Manager3WorkspaceAssets.php';
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'],true)) {
    http_response_code(405); header('Allow: GET, HEAD'); exit;
}
$file = $_GET['asset'] ?? '';
$version = $_GET['release'] ?? '';
$sha = $_GET['sha'] ?? '';
$bytes = is_string($file) && is_string($version) && is_string($sha)
    ? Manager3WorkspaceAssets::asset(dirname(__DIR__,2),$version,$file,$sha,$profile) : null;
if ($bytes === null) { header('Cache-Control: no-store'); http_response_code(404); exit; }
header('X-Manager3-Profile: '.$profile);
header('Content-Type: '.(str_ends_with($file,'.css') ? 'text/css' : 'application/javascript').'; charset=utf-8');
header('Cache-Control: public, max-age=31536000, immutable');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') echo $bytes;
