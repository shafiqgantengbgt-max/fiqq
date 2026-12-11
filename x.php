<?php
/**
 * ============================================================
 *  verify.php - Endpoint Validasi License Keys
 * ============================================================
 *  - PHP murni (tidak butuh Composer)
 *  - Berkomunikasi langsung dengan Supabase REST API via cURL
 *  - SELALU mengembalikan HTTP 200 + JSON untuk semua kondisi
 *    (sukses maupun gagal) supaya APK/klien bisa parsing JSON
 *    tanpa terkena error 4xx/5xx.
 *
 *  Request yang diterima (POST):
 *    - JSON body : {"key":"KEY-XXXX-XXXX","hwid":"device-id"}
 *    - form-data : $_POST['key'] dan $_POST['hwid']
 *
 *  Response (selalu HTTP 200, Content-Type: application/json):
 *    - {"valid":true,  "message":"Success",        "expires_at":"..."}
 *    - {"valid":true,  "message":"Device registered","expires_at":"..."}
 *    - {"valid":false, "message":"Key tidak ditemukan"}
 *    - {"valid":false, "message":"Key diblokir"}
 *    - {"valid":false, "message":"Key kedaluwarsa"}
 *    - {"valid":false, "message":"Max devices reached"}
 *    - {"valid":false, "message":"HWID wajib diisi"}
 *    - {"valid":false, "message":"..."}
 * ============================================================
 */

// ============================================================
// KONFIGURASI - Isi langsung atau set via environment variable
// ============================================================
// 1) Project Settings > API > Project URL
// 2) Project Settings > API > service_role key (DISARANKAN, bypass RLS)
//    atau anon key (jika policy RLS sudah dibuka untuk anon).
define('SUPABASE_URL',  getenv('SUPABASE_URL')        ?: 'https://mdbskyfbgrtcfvdmtwie.supabase.co');
define('SUPABASE_KEY', getenv('SUPABASE_SERVICE_KEY') ?: 'sb_secret_qMnm0XydGKiYo7SXBSEZWw_8tQy8pcU');

// ============================================================
// Header & helper respons
// ============================================================
// KIRIM HTTP 200 OK untuk SEMUA kondisi (penting!)
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function respond($payload) {
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================================
// Helper: kirim request ke Supabase REST API via cURL
// ============================================================
function supabaseRequest($endpoint, $method = 'GET', $body = null, $queryParams = []) {
    $url = rtrim(SUPABASE_URL, '/') . '/rest/v1/' . $endpoint;
    if (!empty($queryParams)) {
        // Build query string (key=value&key=value)
        $url .= '?' . http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST,   $method);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT,  10);
    curl_setopt($ch, CURLOPT_TIMEOUT,        20);

    $headers = [
        'apikey: '          . SUPABASE_KEY,
        'Authorization: Bearer ' . SUPABASE_KEY,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    // Prefer: return=representation agar response PATCH/DELETE mengembalikan row
    if ($method !== 'GET') {
        $headers[] = 'Prefer: return=representation';
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    return [
        'data'      => json_decode($response, true),
        'http_code' => $httpCode,
        'raw'       => $response,
        'error'     => $curlErr,
    ];
}

// ============================================================
// 1) Ambil input dari JSON body atau form-data
// ============================================================
$inputKey  = null;
$inputHwid = null;

$rawBody  = file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);

if (is_array($jsonBody)) {
    // JSON request
    if (isset($jsonBody['key']))  $inputKey  = $jsonBody['key'];
    if (isset($jsonBody['hwid'])) $inputHwid = $jsonBody['hwid'];
} elseif (isset($_POST['key'])) {
    // form-data / x-www-form-urlencoded
    $inputKey  = $_POST['key'];
    $inputHwid = isset($_POST['hwid']) ? $_POST['hwid'] : null;
}

if (empty($inputKey)) {
    respond(['valid' => false, 'message' => 'Key tidak boleh kosong']);
}
$key  = trim($inputKey);
$hwid = $inputHwid !== null ? trim($inputHwid) : '';

// ============================================================
// 2) Cari key di Supabase
// ============================================================
$lookup = supabaseRequest('license_keys', 'GET', null, [
    'key_string' => 'eq.' . $key,
    'limit'      => 1,
]);

if (!empty($lookup['error'])) {
    respond(['valid' => false, 'message' => 'Gagal terhubung ke server: ' . $lookup['error']]);
}
if ($lookup['http_code'] !== 200 || !is_array($lookup['data']) || count($lookup['data']) === 0) {
    respond(['valid' => false, 'message' => 'Key tidak ditemukan']);
}

$row = $lookup['data'][0];

// ============================================================
// 3) Cek apakah key diblokir
// ============================================================
if (!empty($row['is_banned'])) {
    respond(['valid' => false, 'message' => 'Key diblokir']);
}

// ============================================================
// 4) Cek apakah key sudah kedaluwarsa
// ============================================================
$expiresAt = isset($row['expires_at']) ? $row['expires_at'] : null;
$expiresTs = $expiresAt ? strtotime($expiresAt) : false;

if ($expiresTs === false) {
    respond(['valid' => false, 'message' => 'Format expired tidak valid']);
}
if (time() > $expiresTs) {
    respond(['valid' => false, 'message' => 'Key kedaluwarsa']);
}

// ============================================================
// 5) Bila hwid_enabled = false -> sukses langsung
// ============================================================
if (empty($row['hwid_enabled'])) {
    respond([
        'valid'      => true,
        'message'    => 'Success',
        'expires_at' => $expiresAt
    ]);
}

// ============================================================
// 6) hwid_enabled = true -> wajib ada hwid
// ============================================================
if ($hwid === '') {
    respond(['valid' => false, 'message' => 'HWID wajib diisi']);
}

$registeredHwids = isset($row['registered_hwids']) ? $row['registered_hwids'] : [];
if (!is_array($registeredHwids)) {
    $registeredHwids = [];
}
$maxDevices = isset($row['max_devices']) ? (int)$row['max_devices'] : 1;

// 6a. Bila hwid sudah terdaftar -> sukses
if (in_array($hwid, $registeredHwids, true)) {
    respond([
        'valid'      => true,
        'message'    => 'Success',
        'expires_at' => $expiresAt
    ]);
}

// 6b. Cek kapasitas perangkat
if (count($registeredHwids) >= $maxDevices) {
    respond(['valid' => false, 'message' => 'Max devices reached']);
}

// 6c. Tambahkan hwid baru ke array
$newHwids = array_merge($registeredHwids, [$hwid]);

$patch = supabaseRequest('license_keys', 'PATCH', [
    'registered_hwids' => $newHwids,
], [
    'key_string' => 'eq.' . $key,
]);

if (!empty($patch['error'])) {
    respond(['valid' => false, 'message' => 'Gagal mendaftarkan perangkat: ' . $patch['error']]);
}
if ($patch['http_code'] < 200 || $patch['http_code'] >= 300) {
    respond(['valid' => false, 'message' => 'Gagal mendaftarkan perangkat (HTTP ' . $patch['http_code'] . ')']);
}

respond([
    'valid'      => true,
    'message'    => 'Device registered',
    'expires_at' => $expiresAt
]);
