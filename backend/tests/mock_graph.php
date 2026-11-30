<?php
// Stand-in for graph.facebook.com, used only by tests/run.php.
$path = preg_replace('#^/v[\d.]+#', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$body = json_decode(file_get_contents('php://input'), true) ?: [];
file_put_contents(getenv('MOCK_LOG'), json_encode([$_SERVER['REQUEST_METHOD'], $path, $body]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
$out = function ($d, $c = 200) { http_response_code($c); echo json_encode($d); };
$err = fn($code, $http) => $out(['error' => ['code' => $code, 'message' => "mock error $code"]], $http);
$tok = substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7);
if ($path === '/blob') { header('Content-Type: image/svg+xml'); echo '<svg onload="alert(1)"/>'; return; }
if ($path === '/debug_token') { $t = $_GET['input_token']; return $out(['data' => ['is_valid' => $t !== 'BAD', 'app_id' => $t === 'OTHERAPP' ? '999' : '111', 'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management']]]); }
if ($path === '/oauth/access_token') return $_GET['code'] === 'GOODCODE' ? $out(['access_token' => 'TOK']) : $err(100, 400);
if ($path === '/111') return $tok === '111|shh' ? $out(['id' => '111', 'name' => 'Mock App']) : $err(101, 400);
if (preg_match('#^/(\d+)/messages$#', $path)) {
    $to = $body['to'] ?? $body['recipient'] ?? '';
    if (str_ends_with($to, '0001')) return $err(131026, 400);
    if (str_ends_with($to, '0002')) return $err(130429, 429);
    if (str_ends_with($to, '0003')) { http_response_code(500); echo 'boom'; return; }
    return $out(['messages' => [['id' => 'wamid.' . bin2hex(random_bytes(8))]]]);
}
if (preg_match('#^/(\d+)/media$#', $path)) return $out(['id' => '777']);
if ($path === '/777') return $out(['url' => 'http://127.0.0.1:8098/blob', 'mime_type' => 'image/svg+xml', 'file_size' => 20]);
if ($path === '/778') return $out(['url' => 'https://evil.example/x', 'mime_type' => 'image/png']);
if (preg_match('#^/(\d+)/subscribed_apps$#', $path)) return $out($_SERVER['REQUEST_METHOD'] === 'GET' ? ['data' => [['whatsapp_business_api_data' => ['id' => '111']]]] : ['success' => true]);
if (preg_match('#^/(\d+)/phone_numbers$#', $path, $m)) return $out(['data' => [['id' => $m[1] . '1', 'display_phone_number' => '+91 90000 00000', 'verified_name' => 'Mock', 'quality_rating' => 'GREEN']]]);
if (preg_match('#^/(\d+)/message_templates$#', $path, $m)) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') return $out(['id' => '5009', 'status' => 'PENDING']);
    return $out(['data' => [
        ['id' => '5001', 'name' => 'promo', 'language' => 'en_US', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, use {{2}}']]],
        ['id' => '5002', 'name' => 'pending_one', 'language' => 'en_US', 'category' => 'MARKETING', 'status' => 'PENDING', 'components' => [['type' => 'BODY', 'text' => 'x']]],
        ['id' => '5003', 'name' => 'update', 'language' => 'en_US', 'category' => 'UTILITY', 'status' => 'APPROVED', 'parameter_format' => 'NAMED', 'components' => [['type' => 'BODY', 'text' => 'Hi {{first}}']]],
    ]]);
}
if (preg_match('#^/\d+1$#', $path)) return $out(['id' => ltrim($path, '/'), 'messaging_limit_tier' => 'TIER_1K']);
if (preg_match('#^/(\d+)$#', $path, $m)) return $out(['id' => $m[1], 'name' => 'Mock Business']);
$err(100, 404);
