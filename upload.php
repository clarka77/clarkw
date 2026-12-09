<?php
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');

// Configuration (prefer getenv(...) or a protected config file outside web root)
$appKey       = getenv('DROPBOX_APP_KEY') ?: 'k68piz1yqcweta8';
$appSecret    = getenv('DROPBOX_APP_SECRET') ?: '55e9ea2aln9g8cl';
$refreshToken = getenv('DROPBOX_REFRESH_TOKEN') ?: 'UwVFdb5xFZ8AAAAAAAAAARfrlNVp5YBObI-wP0rS4t6O6SvVuiDlw4Po5XexqQn8';

// Destination path in Dropbox:
// - For "App folder" access: starts at your app folder root (e.g., "/submissions")
// - For "Full Dropbox" access: starts at your Dropbox root (e.g., "/scan7-uploads")
$dropboxFolder = '/submissions';

// Max file size in bytes (e.g., 25 MB)
$maxBytes = 25 * 1024 * 1024;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

if (!isset($_FILES['pdf_file']) || $_FILES['pdf_file']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    exit('No file uploaded or upload error occurred.');
}

$tmpPath      = $_FILES['pdf_file']['tmp_name'];
$originalName = basename((string) $_FILES['pdf_file']['name']);
$fileSize     = (int) $_FILES['pdf_file']['size'];

if ($fileSize <= 0 || $fileSize > $maxBytes) {
    http_response_code(400);
    exit('Invalid or oversized PDF file.');
}

// Verify extension and actual file header (%PDF-)
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
$fh  = fopen($tmpPath, 'rb');
$header = $fh ? fread($fh, 5) : '';
if ($fh) {
    fclose($fh);
}

if ($ext !== 'pdf' || $header !== '%PDF-') {
    http_response_code(400);
    exit('Only valid PDF files are allowed.');
}

// Sanitize filename
$safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName);
if ($safeName === '' || $safeName === null) {
    $safeName = 'document.pdf';
}
if (!str_ends_with(strtolower($safeName), '.pdf')) {
    $safeName .= '.pdf';
}

// 1. Exchange refresh token for a fresh access token
$tokenCh = curl_init('https://api.dropbox.com/oauth2/token');
curl_setopt_array($tokenCh, [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POSTFIELDS     => http_build_query([
        'grant_type'    => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id'     => $appKey,
        'client_secret' => $appSecret,
    ]),
]);
$tokenRaw  = curl_exec($tokenCh);
$tokenCode = curl_getinfo($tokenCh, CURLINFO_HTTP_CODE);
curl_close($tokenCh);

$tokenData = json_decode((string) $tokenRaw, true);
if ($tokenCode !== 200 || empty($tokenData['access_token'])) {
    http_response_code(502);
    exit('Failed to authenticate with Dropbox.');
}
$accessToken = (string) $tokenData['access_token'];

// 2. Upload file content to Dropbox (/2/files/upload)
$dropboxPath = rtrim($dropboxFolder, '/') . '/' . date('Y-m-d_His') . '_' . $safeName;
$apiArg = json_encode([
    'path'       => $dropboxPath,
    'mode'       => 'add',
    'autorename' => true,
    'mute'       => false,
], JSON_UNESCAPED_SLASHES);

$fileData = file_get_contents($tmpPath);
if ($fileData === false) {
    http_response_code(500);
    exit('Could not read uploaded file.');
}

$uploadCh = curl_init('https://content.dropboxapi.com/2/files/upload');
curl_setopt_array($uploadCh, [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POSTFIELDS     => $fileData,
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer ' . $accessToken,
        'Content-Type: application/octet-stream',
        'Dropbox-API-Arg: ' . $apiArg,
    ],
]);

$uploadRaw  = curl_exec($uploadCh);
$uploadCode = curl_getinfo($uploadCh, CURLINFO_HTTP_CODE);
curl_close($uploadCh);

if ($uploadCode !== 200) {
    http_response_code(502);
    exit("Dropbox upload failed (HTTP $uploadCode): $uploadRaw");
}

$uploadedMeta = json_decode((string) $uploadRaw, true);
echo "Success! Uploaded to: " . ($uploadedMeta['path_display'] ?? $dropboxPath) . "\n";
