<?php
/**
 * Neutral public address for emailed report links, so emails never show the API path.
 *
 *   /report/{64-char token}  → GET  /api/v1/reports/download?t={token}
 *   /report/renew            → POST /api/v1/reports/renew   (the "Email me a new link" form)
 *
 * The site's root .htaccess rewrites both addresses to this file (internal rewrite: the browser keeps
 * the /report/ address). This file only points the router at the matching API route.
 */

$isRenew = (($_GET['action'] ?? '') === 'renew');

if ($isRenew && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $_SERVER['REQUEST_URI'] = '/api/v1/reports/renew';
} else {
    // A GET to /report/renew has no token: the download route shows "Link not valid".
    $token = $isRenew ? '' : (string) ($_GET['t'] ?? '');
    $_GET  = ['t' => $token];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI']    = '/api/v1/reports/download?t=' . rawurlencode($token);
}

require __DIR__ . '/index.php';
