<?php
declare(strict_types=1);
// Local stand-in for Apache and .htaccess, used only by run-local.ps1. Never upload this file.
if (PHP_SAPI !== 'cli-server') exit;
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path === '/api' || str_starts_with($path, '/api/')) {
    require dirname(__DIR__) . '/backend/public/api/index.php';
    return;
}
$web = realpath((string) getenv('AXIONTEL_WEB'));
if (!pathinfo($path, PATHINFO_EXTENSION) && !str_ends_with($path, '/')) { header("Location: $path/", true, 301); return; }
$f = realpath($web . $path . (str_ends_with($path, '/') ? 'index.html' : ''));
// The resolved path must stay inside the web folder.
if (!$f || !is_file($f) || !str_starts_with($f, $web . DIRECTORY_SEPARATOR) || str_contains($path, '/.')) {
    http_response_code(404);
    $f = "$web/404.html";
}
$types = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'css' => 'text/css', 'svg' => 'image/svg+xml', 'txt' => 'text/plain', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2', 'json' => 'application/json'];
header('Content-Type: ' . ($types[pathinfo($f, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
readfile($f);
