<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const FIREBASE_DB_URL = 'https://pax-mods-default-rtdb.firebaseio.com';
const SUB_TITLE     = 'PAX MODS';
const TELEGRAM_URL  = 'https://t.me/paxmods';

function send_plain(string $text, int $code = 200, array $extraHeaders = []): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('profile-title: base64:' . base64_encode(SUB_TITLE));
    header('support-url: ' . TELEGRAM_URL);
    foreach ($extraHeaders as $h) {
        header($h);
    }
    echo $text;
    exit;
}

function firebase_get(string $path): ?array {
    $url = rtrim(FIREBASE_DB_URL, '/') . '/' . ltrim($path, '/');

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    $ctx = stream_context_create([
        'http' => [
            'method'  => 'GET',
            'timeout' => 8,
            'header'  => "Accept: application/json\r\n",
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

// دعم طلب تشفير رابط Happ إذا تم استدعاؤه بـ ?encrypt_url=...
if (!empty($_GET['encrypt_url'])) {
    header('Content-Type: application/json; charset=utf-8');
    $targetUrl = trim((string) $_GET['encrypt_url']);
    $happLink  = 'happ://add/' . rawurlencode($targetUrl) . '?name=' . rawurlencode(SUB_TITLE);
    echo json_encode(['ok' => true, 'happ_link' => $happLink], JSON_UNESCAPED_SLASHES);
    exit;
}

$key = strtoupper(trim((string) ($_GET['key'] ?? '')));
if ($key === '' || preg_match('/[.#$\[\]\/]/', $key)) {
    send_plain("# PAX MODS — INVALID KEY\n# Please provide a valid access key.", 400);
}

// التحقق من حالة الصيانة العامة إن وجدت
$maint = firebase_get('maintenance.json');
if (is_array($maint) && !empty($maint['enabled'])) {
    $allowed = array_map('strtoupper', (array) ($maint['allowed_logins'] ?? []));
    if (!in_array($key, $allowed, true)) {
        $msg = (string) ($maint['message'] ?? 'Service under maintenance');
        send_plain("# PAX MODS — MAINTENANCE\n# {$msg}", 503);
    }
}

// قراءة بيانات المفتاح من Firebase
$record = firebase_get('keys/' . rawurlencode($key) . '.json');
if (!$record) {
    send_plain("# PAX MODS — KEY NOT FOUND\n# Access key is invalid.", 404);
}

$status = strtolower((string) ($record['status'] ?? 'active'));
if ($status === 'revoked') {
    send_plain("# PAX MODS — KEY REVOKED\n# This access key has been revoked.", 403);
}

if (!empty($record['expires_at'])) {
    $expTs = strtotime((string) $record['expires_at']);
    if ($expTs !== false && $expTs <= time()) {
        send_plain("# PAX MODS — KEY EXPIRED\n# This access key has expired.", 403);
    }
}

$aimEnabled = !empty($record['features']['aimpoint']['enabled']);
$aimState   = $aimEnabled ? 'AIMPOINT_ON' : 'AIMPOINT_OFF';

// بناء محتوى الاشتراك (يمكنك إضافة روابط أو إعدادات البروكسي الخاصة بك هنا)
$subscriptionLines = [
    "# " . SUB_TITLE . " | KEY: {$key} | {$aimState}",
    "# Support: " . TELEGRAM_URL,
];

$rawSubscription = implode("\n", $subscriptionLines) . "\n";
$encodedBase64   = base64_encode($rawSubscription);

send_plain($encodedBase64, 200);
