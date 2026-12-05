<?php
/**
 * Traceroute Backend for OmniTools
 * 安全に出力バッファを制御し、純粋なJSONのみを返却します。
 */
ob_start();
error_reporting(0);
ini_set('display_errors', 0);
ini_set('max_execution_time', 120); // 処理時間を十分に確保

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");
header("Content-Type: application/json; charset=UTF-8");

// --- SSRF対策 (2026-12-05) ---
// 診断系エンドポイントは管理者認証を必須とする。認証は admin_api.php と
// 同じ仕組み（security.php の X-Admin-Token 検証）を使う。
require_once __DIR__ . '/security.php';
$ctx = run_security_check(true);
if (!$ctx['is_admin']) {
    ob_clean();
    http_response_code(401);
    echo json_encode(['error' => 'Admin authentication required']);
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
            ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
            ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
            ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24],
            ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ];
        foreach ($ranges as $r) {
            if (ip_bin_in_cidr($bin, inet_pton($r[0]), $r[1])) return true;
        }
        return false;
    }
    // IPv4-mapped IPv6 (::ffff:0:0/96) は一律拒否
    if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") return true;
    $ranges6 = [
        ['::', 128], ['::1', 128], ['64:ff9b::', 96], ['100::', 64],
        ['2001::', 32], ['2001:db8::', 32], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
    ];
    foreach ($ranges6 as $r) {
        if (ip_bin_in_cidr($bin, inet_pton($r[0]), $r[1])) return true;
    }
    return false;
}

$host = $_GET['host'] ?? '';

// 1. Validation
if (empty($host)) {
    ob_clean();
    http_response_code(400);
    echo json_encode(['error' => 'Host is required']);
    exit;
}

// Remove protocol and path
$host = preg_replace('#^https?://#', '', $host);
$host = explode('/', $host)[0];

// Validate format
if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && !filter_var($host, FILTER_VALIDATE_IP)) {
    ob_clean();
    http_response_code(400);
    echo json_encode(['error' => 'Invalid hostname or IP']);
    exit;
}

// 解決後IPの検証（SSRF対策）: 宛先がプライベート/予約済み帯なら拒否する。
// 実行時は再解決による差し替えを防ぐため、検証済みの公開IPを直接使う。
$targetIps = [];
if (filter_var($host, FILTER_VALIDATE_IP)) {
    $targetIps = [$host];
} else {
    $a = gethostbynamel($host);
    if ($a) $targetIps = array_merge($targetIps, $a);
    $aaaa = @dns_get_record($host, DNS_AAAA);
    if ($aaaa) {
        foreach ($aaaa as $rec) {
            if (!empty($rec['ipv6'])) $targetIps[] = $rec['ipv6'];
        }
    }
}
if (empty($targetIps)) {
    ob_clean();
    http_response_code(400);
    echo json_encode(['error' => 'Could not resolve host']);
    exit;
}
foreach ($targetIps as $tip) {
    if (ip_is_private_or_reserved($tip)) {
        ob_clean();
        http_response_code(403);
        echo json_encode(['error' => 'Private or reserved IP addresses are not allowed']);
        exit;
    }
}
$targetIp = $targetIps[0];

// 2. OS Detection & Command Setup
$isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
$maxHops = 20; // Limit hops
$escapedHost = escapeshellarg($targetIp);
$command = "";

if ($isWindows) {
    // Windows: tracert
    $command = "tracert -d -h $maxHops -w 100 $escapedHost";
} else {
    // Linux: Find traceroute binary
    $binary = '';
    $possiblePaths = ['/usr/sbin/traceroute', '/usr/bin/traceroute', '/bin/traceroute', '/usr/local/bin/traceroute'];
    foreach ($possiblePaths as $p) {
        if (@file_exists($p) && @is_executable($p)) {
            $binary = $p;
            break;
        }
    }
    if (empty($binary)) {
        $binary = 'traceroute';
    }
    // -n: no DNS lookup, -m: max hops, -w: timeout, -q: queries per hop
    $command = "$binary -n -m $maxHops -w 1 -q 1 $escapedHost 2>&1";
}

// 3. Execute
$output = [];
$returnVar = 0;
@exec($command, $output, $returnVar);

// 4. Parse Output
$hops = [];
foreach ($output as $line) {
    $line = trim($line);
    if (empty($line)) continue;
    
    // Extract IP
    if (preg_match('/(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})/', $line, $ipMatch)) {
        $ip = $ipMatch[1];
        
        // Extract Hop Number
        preg_match('/^\s*(\d+)/', $line, $hopMatch);
        $hopNum = $hopMatch[1] ?? count($hops) + 1;

        // Extract RTT
        $rtt = '*';
        if (preg_match('/([\d\.<]+)\s*ms/', $line, $rttMatch)) {
            $rtt = $rttMatch[1] . ' ms';
        }

        $hops[] = [
            'hop' => (int)$hopNum,
            'ip' => $ip,
            'rtt' => $rtt
        ];
    }
}

// 5. Error Handling
if (empty($hops)) {
    ob_clean();
    http_response_code(500);
    echo json_encode(['error' => '経路情報を取得できませんでした。サーバー設定を確認してください。']);
    exit;
}

ob_clean();
echo json_encode([
    'host' => $host,
    'hops' => $hops,
    'status' => 'success'
]);
exit;