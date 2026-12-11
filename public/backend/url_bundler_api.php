<?php
/**
 * URL Bundler API
 * 複数のURLをJSONとして保存し、IDを発行する
 */

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Content-Type: application/json; charset=UTF-8");

// データ保存ディレクトリ
$DATA_DIR = __DIR__ . '/data/url_bundles';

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

// MYT-04: バンドルIDは新規発行分から128bitにする。従来の32bit ID
// （8桁16進数）は既存バンドルの読み取り互換のため get でのみ許可する。
function bundle_valid_id($id, $allowLegacy) {
    if (!is_string($id)) return false;
    if (preg_match('/^[a-f0-9]{32}$/', $id)) return true;
    return $allowLegacy && preg_match('/^[a-f0-9]{8}$/', $id) === 1;
}

// 削除トークンを持たない既存バンドル（移行前）の削除は管理者のみ。
// admin_api と同じ active_tokens.json + X-Admin-Token で判定する。
function bundle_is_admin() {
    $tokensFile = __DIR__ . '/data/active_tokens.json';
    if (!file_exists($tokensFile)) return false;
    $tokens = json_decode(file_get_contents($tokensFile), true) ?: [];
    $token = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    return $token !== '' && isset($tokens[$token]) && $tokens[$token] > time();
}

// --- Action: Save Bundle ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (empty($input['urls']) || !is_array($input['urls'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid URLs data']);
        exit;
    }

    // URLのバリデーションとフィルタリング
    $validUrls = [];
    foreach ($input['urls'] as $url) {
        $url = trim($url);
        // http/httpsがない場合、https://を付与して検証
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        
        if (filter_var($url, FILTER_VALIDATE_URL)) {
            $validUrls[] = $url;
        }
    }

    if (empty($validUrls)) {
        http_response_code(400);
        echo json_encode(['error' => 'No valid URLs provided']);
        exit;
    }

    // ID生成 (128bit) と削除トークン生成 (256bit, ハッシュのみ保存)
    $id = bin2hex(random_bytes(16));
    $deleteToken = bin2hex(random_bytes(32));
    $filename = $DATA_DIR . '/' . $id . '.json';
    
    // 保存期間設定 (デフォルト365日, 最大365日)
    $expireDays = isset($input['expire_days']) ? intval($input['expire_days']) : 365;
    if ($expireDays < 1) $expireDays = 1;
    if ($expireDays > 365) $expireDays = 365;
    
    $expireSeconds = $expireDays * 24 * 60 * 60;

    // データ構築（削除トークンは平文を保存せず SHA-256 ハッシュのみ）
    $data = [
        'id' => $id,
        'title' => $input['title'] ?? 'URLまとめ',
        'urls' => $validUrls,
        'auto_redirect' => !empty($input['auto_redirect']), // 自動リダイレクト設定
        'delete_token_hash' => hash('sha256', $deleteToken),
        'created_at' => time(),
        'expires_at' => time() + $expireSeconds
    ];

    if (file_put_contents($filename, json_encode($data, JSON_UNESCAPED_UNICODE))) {
        // 削除トークンはこの作成レスポンスで一度だけ返す
        echo json_encode([
            'status' => 'success',
            'id' => $id,
            'delete_token' => $deleteToken,
            'count' => count($validUrls),
            'expires_at' => date('Y-m-d H:i:s', $data['expires_at'])
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save file']);
    }
    exit;
}

// --- Action: Get Bundle ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get') {
    $id = $_GET['id'] ?? '';

    // IDのバリデーション (新規32桁 / 既存8桁の両方を許可)
    if (!bundle_valid_id($id, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid ID format']);
        exit;
    }

    $filename = $DATA_DIR . '/' . $id . '.json';

    if (file_exists($filename)) {
        $content = json_decode(file_get_contents($filename), true);
        // 削除トークンのハッシュは外部に出さない
        unset($content['delete_token_hash']);

        // 期限切れチェック
        if (isset($content['expires_at']) && $content['expires_at'] < time()) {
            @unlink($filename);
            http_response_code(404);
            echo json_encode(['error' => 'Expired']);
            exit;
        }

        echo json_encode($content);
    } else {
        http_response_code(404);
        echo json_encode(['error' => 'Not Found']);
    }
    exit;
}

// --- Action: Delete Bundle ---
if (($_SERVER['REQUEST_METHOD'] === 'POST' || $_SERVER['REQUEST_METHOD'] === 'DELETE') && $action === 'delete') {
    // POST body または GETパラメータからIDを取得
    $input = json_decode(file_get_contents('php://input'), true);
    $id = $input['id'] ?? $_GET['id'] ?? '';
    $deleteToken = $input['delete_token'] ?? '';

    // IDのバリデーション
    if (!bundle_valid_id($id, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid ID format']);
        exit;
    }

    $filename = $DATA_DIR . '/' . $id . '.json';

    if (file_exists($filename)) {
        // MYT-04: 削除には作成時に発行した削除トークンが必須。
        // トークンを持たない既存バンドルは管理者トークンでのみ削除できる。
        $record = json_decode(file_get_contents($filename), true) ?: [];
        if (!empty($record['delete_token_hash'])) {
            $suppliedHash = is_string($deleteToken) && $deleteToken !== ''
                ? hash('sha256', $deleteToken) : '';
            if ($suppliedHash === '' || !hash_equals($record['delete_token_hash'], $suppliedHash)) {
                http_response_code(403);
                echo json_encode(['error' => 'Delete token required']);
                exit;
            }
        } elseif (!bundle_is_admin()) {
            http_response_code(403);
            echo json_encode(['error' => 'Admin authentication required for legacy bundles']);
            exit;
        }

        if (@unlink($filename)) {
            echo json_encode(['status' => 'success', 'message' => 'Deleted']);
        } else {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to delete']);
        }
    } else {
        // 既に無い場合は成功とみなす（冪等性）
        echo json_encode(['status' => 'success', 'message' => 'Already deleted or not found']);
    }
    exit;
}

// Default
http_response_code(400);
echo json_encode(['error' => 'Invalid action']);
?>