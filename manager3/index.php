<?php
declare(strict_types=1);
// The canonical Manager cookie is scoped to /manager/. Never start a session here.
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)) {
    http_response_code(405); header('Allow: GET, HEAD'); exit;
}
header('Location: /manager/manager3-preview.php', true, 302);
exit;
