<?php
// MYT-07: スピードテストは無認証・無制限だったため、管理者認証を必須とし
// サイズ上限を設ける。他の診断系エンドポイント（traceroute 等）と
// 同じ仕組み（security.php の X-Admin-Token 検証）を使う。
ini_set('max_execution_time', 120);

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-Admin-Token");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/security.php';
$ctx = run_security_check(true);
if (!$ctx['is_admin']) {
    http_response_code(401);
    echo json_encode(['error' => 'Admin authentication required']);
    exit;
}

const SPEED_TEST_MAX_BYTES = 10 * 1024 * 1024; // 10 MB

$action = $_GET['action'] ?? '';

if ($action === 'download') {
    // Size in MB, default 5MB, max 10MB
    $sizeMB = isset($_GET['size']) ? intval($_GET['size']) : 5;
    if ($sizeMB > 10) $sizeMB = 10;
    if ($sizeMB < 1) $sizeMB = 1;

    $bytes = $sizeMB * 1024 * 1024;

    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . $bytes);
    header('Cache-Control: no-cache, no-store, must-revalidate');

    // Output chunks to avoid memory exhaustion
    $chunkSize = 1024 * 1024; // 1MB chunks
    $data = openssl_random_pseudo_bytes($chunkSize);

    for ($i = 0; $i < $sizeMB; $i++) {
        echo $data;
        flush();
    }
} elseif ($action === 'upload') {
    // アップロードは全体をメモリに載せず、ストリームで読みながら数える。
    // 上限 (10MB) を超えたら 413 で明示的に拒否する。
    $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
    if ($contentLength > SPEED_TEST_MAX_BYTES) {
        http_response_code(413);
        echo json_encode(['error' => 'Upload too large (max 10 MB)']);
        exit;
    }

    $stream = fopen('php://input', 'rb');
    $received = 0;
    while (!feof($stream)) {
        $chunk = fread($stream, 64 * 1024);
        if ($chunk === false) break;
        $received += strlen($chunk);
        if ($received > SPEED_TEST_MAX_BYTES) {
            fclose($stream);
            http_response_code(413);
            echo json_encode(['error' => 'Upload too large (max 10 MB)']);
            exit;
        }
    }
    fclose($stream);

    echo json_encode([
        'status' => 'ok',
        'received_bytes' => $received
    ]);
} else {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid action']);
}
?>
