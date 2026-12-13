<?php
/* WhatsApp Cloud API webhook – public URL that Meta calls. Set it as the Callback URL in
   Meta Developers > your app > WhatsApp > Configuration, with the Verify token shown in Admin > Settings. */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/wa_marketing.php';
header('Cache-Control: no-store');

if (!configured()) { http_response_code(503); exit; }

/** Remembers what the last webhook call was, so Admin › Settings can show it (diagnostics). */
function hook_log(string $result): void {
    try { set_setting('wa_hook_last', json_encode(['at' => date('Y-m-d H:i:s'), 'result' => $result, 'ip' => client_ip()])); } catch (Throwable $e) {}
}

// 1) Verification handshake (GET) – PHP turns "hub.mode" into "hub_mode"
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals(wa_verify_token(), (string)($_GET['hub_verify_token'] ?? ''))) {
        hook_log('verified by Meta'); header('Content-Type: text/plain'); echo (string)($_GET['hub_challenge'] ?? ''); exit;
    }
    hook_log('verification failed – the Verify token in Meta does not match Admin › Settings'); http_response_code(403); exit('Forbidden');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

// 2) Events (POST) – reject anything not signed with the App Secret
$raw = (string)file_get_contents('php://input');
$secret = wa_app_secret();
$sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $sig)) {
    hook_log($secret === '' ? 'rejected – App secret is not saved in Admin › Settings' : 'rejected – wrong App secret in Admin › Settings (signature does not match)');
    http_response_code(401); exit('Bad signature');
}

try {
    $payload = json_decode($raw, true) ?: [];
    wa_handle_webhook($payload);
    $v = $payload['entry'][0]['changes'][0]['value'] ?? []; $pid = (string)($v['metadata']['phone_number_id'] ?? '');
    hook_log($pid !== '' && $pid !== setting('wa_phone_id') ? "ignored – event for another phone number ID ($pid)"
        : 'OK – ' . (isset($v['messages']) ? count($v['messages']) . ' message(s)' : (isset($v['statuses']) ? 'status update' : ($payload['entry'][0]['changes'][0]['field'] ?? 'event'))));
} catch (Throwable $e) {
    error_log('wa-webhook: ' . $e->getMessage()); hook_log('error – ' . $e->getMessage());
    http_response_code(500); exit;   // Meta retries later
}
http_response_code(200); echo 'OK';
