<?php
// admin_api.php
// セキュリティチェックロジックを security.php に委譲

require_once __DIR__ . '/security.php';

// APIモードでセキュリティチェック実行
$ctx = run_security_check(true);

// コンテキスト変数を展開
$now = $ctx['now'];
$ip = $ctx['ip'];
$config = $ctx['config'];
$blocked = $ctx['blocked'];
$is_admin = $ctx['is_admin'];
$tokens = $ctx['tokens'];

// ログイン失敗記録用のファイル (ブログとは別に管理)
$FAILURES_FILE = $DATA_DIR . '/admin_login_failures.json';

// 出力バッファリング開始（security.php以前の出力防止のため再度確認）
if (ob_get_length()) ob_clean();

// MinimalSMTPクラスは security.php で定義済みのため削除

// --- Helpers ---
// get_server_stats は API 固有のためここに定義
function get_server_stats() {
    $stats = ['cpu' => 0, 'mem' => ['total' => 0, 'used' => 0, 'percent' => 0], 'disk' => ['total' => 0, 'used' => 0, 'percent' => 0]];

    // --- Memory (Linux /proc/meminfo) ---
    if (@is_readable('/proc/meminfo')) {
        $meminfo = file_get_contents('/proc/meminfo');
        $total = 0; $avail = 0;
        if (preg_match('/MemTotal:\s+(\d+)/', $meminfo, $matches)) $total = $matches[1] * 1024;
        if (preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $matches)) $avail = $matches[1] * 1024;
        
        if ($total > 0) {
            $used = $total - $avail;
            $stats['mem'] = [
                'total' => $total,
                'used' => $used,
                'percent' => round(($used / $total) * 100, 1)
            ];
        }
    }

    // --- CPU (Linux /proc/stat) ---
    if (@is_readable('/proc/stat')) {
        $stat1 = file_get_contents('/proc/stat');
        usleep(100000); // 0.1s
        $stat2 = file_get_contents('/proc/stat');

        $get_cpu_info = function($source) {
            if (preg_match('/^cpu\s+(.*)/m', $source, $matches)) {
                $parts = preg_split('/\s+/', trim($matches[1]));
                $total_time = array_sum($parts);
                $idle_time = $parts[3]; 
                return ['total' => $total_time, 'idle' => $idle_time];
            }
            return null;
        };

        $info1 = $get_cpu_info($stat1);
        $info2 = $get_cpu_info($stat2);

        if ($info1 && $info2) {
            $total_delta = $info2['total'] - $info1['total'];
            $idle_delta = $info2['idle'] - $info1['idle'];
            if ($total_delta > 0) {
                $usage = ($total_delta - $idle_delta) / $total_delta;
                $stats['cpu'] = round($usage * 100, 1);
            }
        }
    } else {
        $load = sys_getloadavg();
        if ($load) $stats['cpu'] = min(100, round($load[0] * 10)); 
    }

    // --- Disk ---
    $disk_total = @disk_total_space('.');
    $disk_free = @disk_free_space('.');
    if ($disk_total !== false) {
        $stats['disk']['total'] = $disk_total; 
        $stats['disk']['used'] = $disk_total - $disk_free;
        $stats['disk']['percent'] = round(($stats['disk']['used'] / $disk_total) * 100, 1);
    }
    return $stats;
}

// --- Action Router ---
$action = $_GET['action'] ?? '';
$input = json_decode(file_get_contents('php://input'), true);
$response = ['status' => 'error'];

if ($action === 'login') {
    // MYT-06: 管理者パスワードが未設定（admin_config.json が無い/空）の
    // 間はログイン自体を無効化する。デフォルトパスワードは存在しない。
    if (empty($config['password_hash'])) {
        http_response_code(503);
        header("Content-Type: application/json; charset=UTF-8");
        echo json_encode(['error' => '管理者パスワードが未設定です。サーバ上で admin_config.json を設定してください。']);
        exit;
    }
    $failures = load_json($FAILURES_FILE);
    $maxAttempts = 3;
    $blockDuration = 30 * 60; // 30分

    if (isset($failures[$ip])) {
        if (($now - $failures[$ip]['last_attempt']) >= $blockDuration) {
            unset($failures[$ip]);
            save_json($FAILURES_FILE, $failures);
        }
    }

    if (password_verify($input['password'] ?? '', $config['password_hash'])) {
        if (isset($failures[$ip])) {
            unset($failures[$ip]);
            save_json($FAILURES_FILE, $failures);
        }

        $token = bin2hex(random_bytes(16));
        $tokens[$token] = $now + 86400;
        save_json($GLOBALS['TOKENS_FILE'], $tokens);
        $response = ['token' => $token];
    } else {
        if (!isset($failures[$ip])) {
            $failures[$ip] = ['count' => 0, 'last_attempt' => 0];
        }
        $failures[$ip]['count']++;
        $failures[$ip]['last_attempt'] = $now;
        
        $attemptsLeft = $maxAttempts - $failures[$ip]['count'];

        if ($attemptsLeft <= 0) {
            $blocked = load_json($GLOBALS['BLOCKED_IPS_FILE']);
            $reason = 'Main Admin Login Failed (3 attempts)';
            $blocked[$ip] = [
                'expiry' => $now + $blockDuration,
                'time' => date('Y-m-d H:i:s'),
                'reason' => $reason
            ];
            save_json($GLOBALS['BLOCKED_IPS_FILE'], $blocked);
            
            unset($failures[$ip]);
            save_json($FAILURES_FILE, $failures);

            // メール通知
            if (!empty($config['alert_email']) && !empty($config['smtp_host'])) {
                $smtp = new MinimalSMTP($config['smtp_host'], $config['smtp_port'], $config['smtp_user'], $config['smtp_pass']);
                $body = "Security Alert: Admin Login Failed\n\nIP: {$ip}\nReason: {$reason}\nTime: " . date('Y-m-d H:i:s');
                $smtp->send($config['alert_email'], "[OmniTools Security] Admin Blocked", $body);
            }

            http_response_code(403);
            $response = ['error' => 'ログイン試行回数が上限を超えました。IPアドレスを一時的にブロックしました。'];
        } else {
            save_json($FAILURES_FILE, $failures);
            http_response_code(401); 
            $response = ['error' => "パスワードが違います（あと{$attemptsLeft}回でブロック）"];
        }
    }
} 
elseif ($action === 'log_access') {
    $logs = load_json($GLOBALS['ACCESS_LOG_FILE']);
    array_unshift($logs, ['timestamp' => microtime(true), 'date' => date('Y-m-d H:i:s'), 'ip' => $ip, 'path' => $input['path'] ?? '/', 'status' => $input['status'] ?? 200]);
    save_json($GLOBALS['ACCESS_LOG_FILE'], array_slice($logs, 0, 1000));
    $response = ['status' => 'ok'];
}
elseif ($action === 'send') {
    $msgs = load_json($GLOBALS['MESSAGES_FILE']);
    $msgs[] = [
        'id' => uniqid(), 'timestamp' => date('Y-m-d H:i:s'), 'ip' => $ip,
        'name' => $input['name']??'NoName', 'contact' => $input['contact']??'', 'message' => $input['message']??''
    ];
    save_json($GLOBALS['MESSAGES_FILE'], $msgs);
    
    if (!empty($config['alert_email']) && !empty($config['smtp_host'])) {
        $smtp = new MinimalSMTP($config['smtp_host'], $config['smtp_port'], $config['smtp_user'], $config['smtp_pass']);
        $smtp->send($config['alert_email'], "Contact from " . ($input['name']??'User'), $input['message']??'');
    }
    $response = ['status' => 'ok'];
}
// --- Admin Only Actions ---
elseif ($is_admin) {
    if ($action === 'fetch_dashboard') {
        $logs = load_json($GLOBALS['ACCESS_LOG_FILE']);
        $today = date('Y-m-d');
        $today_pv = count(array_filter($logs, function($l) use ($today) { return strpos($l['date'], $today) === 0; }));
        $response = [
            'stats' => ['total_pv' => count($logs), 'today_pv' => $today_pv, 'recent_logs' => array_slice($logs, 0, 200)], 
            'blocked_ips' => $blocked,
            'messages' => load_json($GLOBALS['MESSAGES_FILE']),
            'server_resources' => get_server_stats(),
            'config' => [
                'smtp_host' => $config['smtp_host'], 'smtp_port' => $config['smtp_port'],
                'smtp_user' => $config['smtp_user'], 'alert_email' => $config['alert_email'],
                'dos_patterns' => $config['dos_patterns'], 'dos_notify_enabled' => $config['dos_notify_enabled']
            ]
        ];
    }
    elseif ($action === 'update_settings') {
        if (!empty($input['new_password'])) {
            $config['password_hash'] = password_hash($input['new_password'], PASSWORD_DEFAULT);
        }
        foreach(['smtp_host', 'smtp_port', 'smtp_user', 'alert_email', 'dos_patterns', 'dos_notify_enabled'] as $k) {
            if (isset($input[$k])) $config[$k] = $input[$k];
        }
        if (!empty($input['smtp_pass'])) $config['smtp_pass'] = $input['smtp_pass'];
        
        save_json($GLOBALS['CONFIG_FILE'], $config);
        $response = ['status' => 'ok'];
    }
    elseif ($action === 'test_email') {
        $smtp = new MinimalSMTP($input['smtp_host'], $input['smtp_port'], $input['smtp_user'], $input['smtp_pass'] ?: $config['smtp_pass']);
        $res = $smtp->send($input['alert_email'], "OmniTools SMTP Test", "これはSMTP設定のテストメールです。\n正常に送信されました。");
        if ($res === true) $response = ['status' => '成功'];
        else { http_response_code(400); $response = ['status' => 'error', 'error' => $res]; }
    }
    elseif ($action === 'unblock_ip') {
        if (isset($blocked[$input['ip']])) {
            unset($blocked[$input['ip']]);
            save_json($GLOBALS['BLOCKED_IPS_FILE'], $blocked);
        }
        $response = ['status' => 'ok'];
    }
    elseif ($action === 'import_data') {
        if (isset($input['messages'])) save_json($GLOBALS['MESSAGES_FILE'], $input['messages']);
        if (isset($input['logs'])) save_json($GLOBALS['ACCESS_LOG_FILE'], $input['logs']);
        $response = ['status' => 'ok'];
    }
    elseif ($action === 'fetch_url_bundles') {
        $dir = __DIR__ . '/data/url_bundles';
        $list = [];
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.json') as $f) {
                $content = json_decode(file_get_contents($f), true);
                if ($content) {
                    $list[] = [
                        'id' => $content['id'] ?? basename($f, '.json'),
                        'title' => $content['title'] ?? 'No Title',
                        'count' => count($content['urls'] ?? []),
                        'created_at' => isset($content['created_at']) ? date('Y-m-d H:i', $content['created_at']) : '-',
                        'expires_at' => isset($content['expires_at']) ? date('Y-m-d H:i', $content['expires_at']) : '-'
                    ];
                }
            }
            usort($list, function($a, $b) { return $b['created_at'] <=> $a['created_at']; });
        }
        $response = ['status' => 'ok', 'data' => $list];
    }
    elseif ($action === 'delete_url_bundle') {
        $id = $input['id'] ?? '';
        if (preg_match('/^[a-f0-9]{8}$/', $id)) {
            $f = __DIR__ . '/data/url_bundles/' . $id . '.json';
            if (file_exists($f)) {
                unlink($f);
                $response = ['status' => 'ok'];
            } else {
                $response = ['status' => 'error', 'message' => 'Not found'];
            }
        } else {
            $response = ['status' => 'error', 'message' => 'Invalid ID'];
        }
    }
} else {
    if ($action !== 'log_access' && $action !== 'login' && $action !== 'send') {
        http_response_code(403); $response = ['error' => 'Unauthorized'];
    }
}

// JSON出力
header("Content-Type: application/json; charset=UTF-8");
echo json_encode($response);
exit;
?>
