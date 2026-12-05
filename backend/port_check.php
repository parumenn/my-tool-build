<?php
// Security headers
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");
header("Content-Type: application/json; charset=UTF-8");

// --- SSRF対策 (2026-12-05) ---
// 診断系エンドポイントは管理者認証を必須とする。認証は admin_api.php と
// 同じ仕組み（security.php の X-Admin-Token 検証）を使う。
require_once __DIR__ . '/security.php';
$ctx = run_security_check(true);
if (!$ctx['is_admin']) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Admin authentication required']);
    exit;
}

// バイナリIPが CIDR 範囲内か判定する
function ip_bin_in_cidr($bin, $base, $bits) {
    $full = intdiv($bits, 8);
    $rem = $bits % 8;
    if ($full > 0 && substr($bin, 0, $full) !== substr($base, 0, $full)) return false;
    if ($rem === 0) return true;
    $mask = (0xFF << (8 - $rem)) & 0xFF;
    return (ord($bin[$full]) & $mask) === (ord($base[$full]) & $mask);
}

// プライベート/予約済みIP帯かどうか（IPv4 / IPv6 / IPv4射影IPv6 対応）
function ip_is_private_or_reserved($ip) {
    $bin = @inet_pton($ip);
    if ($bin === false) return true; // パース不能は安全側に倒す
    if (strlen($bin) === 4) {
        $ranges = [
            ['0.0.0.0', 8],       // "this" network
            ['10.0.0.0', 8],      // private
            ['100.64.0.0', 10],   // CGNAT shared
            ['127.0.0.0', 8],     // loopback
            ['169.254.0.0', 16],  // link-local
            ['172.16.0.0', 12],   // private
            ['192.0.0.0', 24],    // IETF protocol assignments
            ['192.0.2.0', 24],    // TEST-NET-1
            ['192.168.0.0', 16],  // private
            ['198.18.0.0', 15],   // benchmarking
            ['198.51.100.0', 24], // TEST-NET-2
            ['203.0.113.0', 24],  // TEST-NET-3
            ['224.0.0.0', 4],     // multicast
            ['240.0.0.0', 4],     // reserved
        ];
        foreach ($ranges as $r) {
            if (ip_bin_in_cidr($bin, inet_pton($r[0]), $r[1])) return true;
        }
        return false;
    }
    // IPv4-mapped IPv6 (::ffff:0:0/96) は一律拒否（別表記での内部指定を防ぐ）
    if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") return true;
    $ranges6 = [
        ['::', 128],        // unspecified
        ['::1', 128],       // loopback
        ['64:ff9b::', 96],  // NAT64 well-known prefix
        ['100::', 64],      // discard-only
        ['2001::', 32],     // Teredo
        ['2001:db8::', 32], // documentation
        ['fc00::', 7],      // unique local
        ['fe80::', 10],     // link-local
        ['ff00::', 8],      // multicast
    ];
    foreach ($ranges6 as $r) {
        if (ip_bin_in_cidr($bin, inet_pton($r[0]), $r[1])) return true;
    }
    return false;
}

// Get parameters
$target_ip = $_GET['ip'] ?? '';
$target_port = intval($_GET['port'] ?? 0);

// Basic Validation
if (empty($target_ip)) {
    // If no IP provided, use the requester's IP (X-Forwarded-For 考慮済みの値)
    $target_ip = $ctx['ip'];
}

// Validate IP format
if (!filter_var($target_ip, FILTER_VALIDATE_IP)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid IP address']);
    exit;
}

// プライベート/予約済み宛先は認証済みでも拒否する（SSRF・内部スキャン防止）
if (ip_is_private_or_reserved($target_ip)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Private or reserved IP addresses are not allowed']);
    exit;
}

// Validate Port
if ($target_port < 1 || $target_port > 65535) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid port number']);
    exit;
}

// Check Port using fsockopen
// Timeout set to 3 seconds to prevent long hangs
$connection = @fsockopen($target_ip, $target_port, $errno, $errstr, 3);

if (is_resource($connection)) {
    fclose($connection);
    echo json_encode([
        'status' => 'open',
        'ip' => $target_ip,
        'port' => $target_port,
        'message' => 'Port is open'
    ]);
} else {
    echo json_encode([
        'status' => 'closed',
        'ip' => $target_ip,
        'port' => $target_port,
        'message' => 'Port is closed or filtered',
        'error' => $errstr
    ]);
}
?>
