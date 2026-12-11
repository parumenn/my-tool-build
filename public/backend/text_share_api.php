<?php
/**
 * TextShare API
 * テキストデータの保存、取得、自動削除を行います。
 */

// MYT-12: 保存サイズと保存頻度に明示的な上限を設ける
// （従来は実質無制限で、ディスク枯渇に悪用できた）
ini_set('memory_limit', '256M');
ini_set('max_execution_time', 60);

const TEXT_SHARE_MAX_BYTES = 1048576; // 1 MB / save
const TEXT_SHARE_RATE_LIMIT = 10;     // saves per hour per IP
const TEXT_SHARE_RATE_WINDOW = 3600;  // 1 hour

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Content-Type: application/json; charset=UTF-8");

// データ保存ディレクトリ
$DATA_DIR = __DIR__ . '/data/text_share';

// ディレクトリ作成と保護
if (!file_exists($DATA_DIR)) {
    if (!mkdir($DATA_DIR, 0777, true) && !is_dir($DATA_DIR)) {
        http_response_code(500);
        echo json_encode(['error' => 'Storage directory creation failed']);
        exit;
    }
    // ディレクトリリスティング防止
    @file_put_contents($DATA_DIR . '/.htaccess', "Order Deny,Allow\nDeny from all");
}

$action = $_GET['action'] ?? '';

/**
 * ガベージコレクション (期限切れファイルの削除)
 * アクセスがあるたびに 10% の確率で実行
 */
function cleanup_expired_files($dir) {
    if (rand(1, 10) !== 1) return;
    
    $now = time();
    $files = glob($dir . '/*.json');
    foreach ($files as $file) {
        $content = json_decode(file_get_contents($file), true);
        if (!$content || !isset($content['expires_at']) || $content['expires_at'] < $now) {
            @unlink($file);
        }
    }
}

/**
 * MYT-12: IP単位の保存レート制限（ファイルカウンタ方式）
 * security.php と同じ方針で、偽装可能なヘッダは使わず
 * CF-Connecting-IP（Cloudflare が上書きする値）を優先する。
 */
function text_share_client_ip() {
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return trim(explode(',', $_SERVER['HTTP_CF_CONNECTING_IP'])[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function text_share_rate_ok($dir) {
    $file = $dir . '/.rate_limit.json';
    $ip = text_share_client_ip();
    $now = time();
    $data = file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
    $times = array_values(array_filter($data[$ip] ?? [], function($t) use ($now) {
        return $t > $now - TEXT_SHARE_RATE_WINDOW;
    }));
    if (count($times) >= TEXT_SHARE_RATE_LIMIT) {
        $data[$ip] = $times;
        file_put_contents($file, json_encode($data), LOCK_EX);
        return false;
    }
    $times[] = $now;
    $data[$ip] = $times;
    // 肥大化防止: ウィンドウ外のIPエントリを掃除
    foreach ($data as $k => $v) {
        if (empty($v) || end($v) <= $now - TEXT_SHARE_RATE_WINDOW) unset($data[$k]);
    }
    file_put_contents($file, json_encode($data), LOCK_EX);
    return true;
}

// --- Action: Save Text ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save') {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > TEXT_SHARE_MAX_BYTES + 65536) {
        http_response_code(413);
        echo json_encode(['error' => 'Text too large (max 1 MB)']);
        exit;
    }
    $input = json_decode($raw, true);

    if (empty($input['text'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Text content is empty']);
        exit;
    }

    if (strlen($input['text']) > TEXT_SHARE_MAX_BYTES) {
        http_response_code(413);
        echo json_encode(['error' => 'Text too large (max 1 MB)']);
        exit;
    }

    if (!text_share_rate_ok($DATA_DIR)) {
        http_response_code(429);
        echo json_encode(['error' => 'Too many saves. Please try again later.']);
        exit;
    }

    // 期間設定 (デフォルト2日, 最大7日)
    $days = isset($input['days']) ? intval($input['days']) : 2;
    if ($days < 1) $days = 1;
    if ($days > 7) $days = 7;

    // ID生成 (ランダム16文字)
    $id = bin2hex(random_bytes(8));
    $filename = $DATA_DIR . '/' . $id . '.json';
    
    // データ構築
    $data = [
        'id' => $id,
        'text' => $input['text'],
        'created_at' => time(),
        'expires_at' => time() + ($days * 86400)
    ];

    if (file_put_contents($filename, json_encode($data, JSON_UNESCAPED_UNICODE))) {
        // 保存成功時にGC実行のチャンス
        cleanup_expired_files($DATA_DIR);
        
        echo json_encode([
            'status' => 'success',
            'id' => $id,
            'expires_at' => date('Y-m-d H:i:s', $data['expires_at'])
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save file']);
    }
    exit;
}

// --- Action: Get Text ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get') {
    $id = $_GET['id'] ?? '';
    
    // IDのバリデーション (英数字のみ)
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid ID format']);
        exit;
    }

    $filename = $DATA_DIR . '/' . $id . '.json';

    if (file_exists($filename)) {
        $content = json_decode(file_get_contents($filename), true);
        
        // 期限チェック
        if ($content['expires_at'] < time()) {
            // 期限切れなら削除して404
            @unlink($filename);
            http_response_code(404);
            echo json_encode(['error' => 'Expired']);
        } else {
            echo json_encode([
                'text' => $content['text'],
                'created_at' => date('Y-m-d H:i:s', $content['created_at']),
                'expires_at' => date('Y-m-d H:i:s', $content['expires_at'])
            ]);
        }
    } else {
        http_response_code(404);
        echo json_encode(['error' => 'Not Found']);
    }
    exit;
}

// Default
http_response_code(400);
echo json_encode(['error' => 'Invalid action']);
?>