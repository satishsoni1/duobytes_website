<?php
/* WhatsApp Cloud API webhook – public URL that Meta calls. Set it as the Callback URL in
   Meta Developers > your app > WhatsApp > Configuration, with the Verify token shown in Admin > Settings. */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/whatsapp.php';
header('Cache-Control: no-store');

if (!configured()) { http_response_code(503); exit; }

// 1) Verification handshake (GET) – PHP turns "hub.mode" into "hub_mode"
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals(wa_verify_token(), (string)($_GET['hub_verify_token'] ?? ''))) {
        header('Content-Type: text/plain'); echo (string)($_GET['hub_challenge'] ?? ''); exit;
    }
    http_response_code(403); exit('Forbidden');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

// 2) Events (POST) – reject anything not signed with the App Secret
$raw = (string)file_get_contents('php://input');
$secret = wa_app_secret();
$sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $sig)) { http_response_code(401); exit('Bad signature'); }

try {
    wa_handle_webhook(json_decode($raw, true) ?: []);
} catch (Throwable $e) {
    error_log('wa-webhook: ' . $e->getMessage());
    http_response_code(500); exit;   // Meta retries later
}
http_response_code(200); echo 'OK';
