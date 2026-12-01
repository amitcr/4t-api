<?php
/**
 * Neutral public address for report links, so emails and the browser never show the API path.
 *
 *   /report/{64-char token}  → GET /api/v1/reports/download?t={token}  (the PDF, shown in the browser)
 *
 * The site's root .htaccess rewrites the address to this file (internal rewrite: the browser keeps
 * the /report/ address). This file only points the router at the API route.
 */

$token = (string) ($_GET['t'] ?? '');
$_GET  = ['t' => $token];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/api/v1/reports/download?t=' . rawurlencode($token);

require __DIR__ . '/index.php';
