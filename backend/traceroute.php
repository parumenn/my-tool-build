<?php
// Increase execution time for traceroute (it takes time)
ini_set('max_execution_time', 90);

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
    http_response_code(400);
    echo json_encode(['error' => 'Host is required']);
    exit;
}

// Remove protocol and path
$host = preg_replace('#^https?://#', '', $host);
$host = explode('/', $host)[0];

// Validate format
if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && !filter_var($host, FILTER_VALIDATE_IP)) {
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
    http_response_code(400);
    echo json_encode(['error' => 'Could not resolve host']);
    exit;
}
foreach ($targetIps as $tip) {
    if (ip_is_private_or_reserved($tip)) {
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
    
    // Common paths
    $possiblePaths = ['/usr/sbin/traceroute', '/usr/bin/traceroute', '/bin/traceroute', '/usr/local/bin/traceroute'];
    foreach ($possiblePaths as $p) {
        if (file_exists($p) && is_executable($p)) {
            $binary = $p;
            break;
        }
    }

    // Try `which` if not found in common paths
    if (empty($binary)) {
        $which = trim(shell_exec('which traceroute 2>/dev/null'));
        if (!empty($which) && is_executable($which)) {
            $binary = $which;
        }
    }

    // Fallback
    if (empty($binary)) {
        $binary = 'traceroute';
    }

    // -n: no DNS lookup (faster), -m: max hops, -w: timeout (sec), -q: queries per hop
    // 2>&1 to capture stderr
    $command = "$binary -n -m $maxHops -w 1 -q 1 $escapedHost 2>&1";
}

// 3. Execute
$output = [];
$returnVar = 0;
exec($command, $output, $returnVar);

// 4. Parse Output
$hops = [];
foreach ($output as $line) {
    $line = trim($line);
    if (empty($line)) continue;
    
    // Parse Logic
    // Linux:  " 1  192.168.1.1  0.123 ms"
    
    // Extract IP
    if (preg_match('/(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})/', $line, $ipMatch)) {
        $ip = $ipMatch[1];
        
        // Extract Hop Number
        preg_match('/^\s*(\d+)/', $line, $hopMatch);
        $hopNum = $hopMatch[1] ?? count($hops) + 1;

        // Extract RTT
        $rtt = '';
        if (preg_match('/([\d\.<]+)\s*ms/', $line, $rttMatch)) {
            $rtt = $rttMatch[1] . ' ms';
        } elseif (strpos($line, '*') !== false) {
            $rtt = '*';
        }

        $hops[] = [
            'hop' => (int)$hopNum,
            'ip' => $ip,
            'rtt' => $rtt
        ];
    }
}

// 5. Error Handling / Empty Result
if (empty($hops)) {
    // If no hops, check if command failed completely
    if ($returnVar === 127 || (count($output) === 0 && $returnVar !== 0) || (count($output) > 0 && strpos($output[0], 'not found') !== false)) {
        http_response_code(500);
        echo json_encode([
            'error' => 'Traceroute command failed or not installed.',
            'detail' => 'Please run: sudo apt-get install traceroute (or inetutils-traceroute)',
            'debug_cmd' => $command,
            'output' => $output
        ]);
        exit;
    }
}

echo json_encode([
    'host' => $host,
    'hops' => $hops,
    'method' => 'System Command (exec)'
]);
?>