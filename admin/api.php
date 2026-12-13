<?php
/* JSON endpoints for the admin UI (login + CSRF required) */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/mailer.php';
require __DIR__ . '/inc/wa_marketing.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (empty($_SESSION['uid'])) { http_response_code(401); exit(json_encode(['error' => 'Logged out – please log in again.'])); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('{}'); }
check_csrf();
$_SESSION['last'] = time();
$in = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$act = $in['act'] ?? '';
$sample = ['name' => 'Mrs. Sharma', 'institution' => 'Sunrise Public School', 'city' => 'Pune', 'email' => 'principal@example.com'];

try {
    switch ($act) {
        case 'preview': {   // render subject+html with sample or a real contact
            $c = ['name' => 'Preview', 'slug' => 'preview', 'subject' => (string)$in['subject'], 'html' => (string)$in['html']];
            $row = $sample;
            if (!empty($in['campaign'])) { $r = q('SELECT * FROM ' . t('sends') . ' WHERE campaign_id=? ORDER BY id LIMIT 1', [(int)$in['campaign']])->fetch(); if ($r) $row = $r; }
            $m = message_for($c, $row, false);
            echo json_encode($m); break;
        }
        case 'send_test': {
            $to = trim((string)$in['to']); if (!valid_email($to)) throw new RuntimeException('Enter a valid email address.');
            $c = ['name' => 'Test', 'slug' => 'test', 'subject' => '[TEST] ' . (string)$in['subject'], 'html' => (string)$in['html']];
            $m = message_for($c, $sample + ['email' => $to], false);
            $smtp = smtp_from_settings(); send_mail($smtp, $to, '', $m['subject'], $m['html'], false); $smtp->quit();
            echo json_encode(['ok' => true, 'msg' => "Test email sent to $to – check inbox (and spam)."]); break;
        }
        case 'test_smtp': {
            $smtp = smtp_from_settings(); $smtp->connect(); $smtp->quit();
            echo json_encode(['ok' => true, 'msg' => 'Connected and logged in to ' . setting('smtp_host', 'smtp.gmail.com') . ' successfully.']); break;
        }
        case 'start': case 'pause': {
            $cid = (int)$in['id'];
            if ($act === 'start') {
                if (!setting('smtp_user') || !setting('smtp_pass')) throw new RuntimeException('Set up Gmail SMTP in Settings first.');
                q('UPDATE ' . t('sends') . " SET status='queued' WHERE campaign_id=? AND status='sending'", [$cid]); // recover interrupted
                q('UPDATE ' . t('campaigns') . " SET status='running', started_at=COALESCE(started_at,NOW()) WHERE id=?", [$cid]);
            } else q('UPDATE ' . t('campaigns') . " SET status='paused' WHERE id=? AND status='running'", [$cid]);
            echo json_encode(campaign_stats($cid) + ['today' => sent_today(), 'limit' => (int)setting('daily_limit', '400')]); break;
        }
        case 'send_next': {
            @set_time_limit(60);
            echo json_encode(send_next((int)$in['id'])); break;
        }
        case 'stats': echo json_encode(campaign_stats((int)$in['id']) + ['today' => sent_today(), 'limit' => (int)setting('daily_limit', '400')]); break;
        /* ---- WhatsApp ---- */
        case 'wa_chats': {
            wa_schema();
            $rows = q('SELECT wa_id,name,last_at,last_text,unread,last_in FROM ' . t('wa_contacts') . ' ORDER BY last_at DESC LIMIT 300')->fetchAll();
            foreach ($rows as &$r) { $r['pretty'] = wa_pretty($r['wa_id']); $r['open'] = $r['last_in'] && time() - strtotime($r['last_in']) < WA_FREE_WINDOW; }
            echo json_encode(['chats' => $rows, 'unread' => array_sum(array_column($rows, 'unread'))]); break;
        }
        case 'wa_thread': {
            wa_schema(); $w = wa_norm((string)$in['wa_id']);
            $after = (int)($in['after'] ?? 0);
            $msgs = q('SELECT id,dir,type,body,status,error,created_at FROM ' . t('wa_messages') . ' WHERE wa_id=? AND id>? ORDER BY id DESC LIMIT 200', [$w, $after])->fetchAll();
            if (!empty($in['read'])) wa_mark_read($w);
            $c = q('SELECT name FROM ' . t('wa_contacts') . ' WHERE wa_id=?', [$w])->fetch();
            // statuses of already-shown outgoing messages may have changed
            $st = q('SELECT id,status,error FROM ' . t('wa_messages') . " WHERE wa_id=? AND dir='out' ORDER BY id DESC LIMIT 40", [$w])->fetchAll();
            echo json_encode(['wa_id' => $w, 'pretty' => wa_pretty($w), 'name' => $c['name'] ?? '', 'window' => wa_window_left($w),
                              'messages' => array_reverse($msgs), 'statuses' => $st]); break;
        }
        case 'wa_send': {
            if (!wa_configured()) throw new RuntimeException('Set up WhatsApp in Settings first.');
            $w = wa_norm((string)$in['wa_id']); wa_schema();
            if (wa_window_left($w) <= 0) throw new RuntimeException('The 24-hour reply window is closed for this number. Send an approved template instead.');
            echo json_encode(wa_send_text($w, (string)$in['text'])); break;
        }
        case 'wa_templates': echo json_encode(['templates' => wa_templates()]); break;
        case 'wa_tick': {   // campaign page sends while it is open (cron does the same in the background)
            @set_time_limit(60); wa_schema();
            echo json_encode(wa_campaign_tick((int)$in['id'], 15.0)); break;
        }
        case 'wa_send_template': {
            if (!wa_configured()) throw new RuntimeException('Set up WhatsApp in Settings first.');
            $w = wa_norm((string)$in['wa_id']);
            if (strlen($w) < 11 || strlen($w) > 15) throw new RuntimeException('Enter the mobile number with country code, e.g. 98XXXXXXXX or 9198XXXXXXXX.');
            echo json_encode(wa_send_template($w, (string)$in['name'], (string)$in['lang'], (array)($in['params'] ?? []), (string)($in['preview'] ?? ''))); break;
        }
        case 'wa_test': {
            $r = wa_api('GET', setting('wa_phone_id') . '?fields=display_phone_number,verified_name,quality_rating,code_verification_status');
            $msg = 'Connected: ' . ($r['verified_name'] ?? '') . ' · ' . ($r['display_phone_number'] ?? '') . ' · quality ' . ($r['quality_rating'] ?? 'n/a');
            $saved = setting('wa_waba_id');
            try { $w = wa_find_waba($saved); if ($w === $saved) $msg .= ' · Business Account ID OK'; else { set_setting('wa_waba_id', $w); $msg .= " · Business Account ID set to $w" . ($saved ? " (the saved $saved was not the WhatsApp account)" : ''); } }
            catch (Throwable $e) { $msg .= ' · ' . $e->getMessage(); }
            // the WhatsApp account must have our app subscribed, or Meta never calls the webhook
            try {
                $w = wa_waba(); $app = wa_app_id();
                $subs = array_map(fn($a) => (string)($a['whatsapp_business_api_data']['id'] ?? $a['id'] ?? ''), wa_api('GET', "$w/subscribed_apps")['data'] ?? []);
                if (in_array($app, $subs, true)) $msg .= ' · App subscribed to the WhatsApp account ✓';
                else { wa_api('POST', "$w/subscribed_apps"); $msg .= ' · App was NOT subscribed to the WhatsApp account – subscribed it now ✓ (incoming messages should start arriving)'; }
            } catch (Throwable $e) { $msg .= ' · Could not check the app subscription: ' . $e->getMessage(); }
            $h = json_decode((string)setting('wa_hook_last'), true);
            $msg .= ' · Webhook: ' . ($h ? 'last call ' . date('d M, h:i A', strtotime($h['at'])) . ' – ' . $h['result'] : 'Meta has never called it yet (check Callback URL, Verify and save, and the "messages" field)');
            echo json_encode(['ok' => true, 'msg' => $msg]); break;
        }
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']);
    }
} catch (Throwable $ex) {
    http_response_code(200);
    echo json_encode(['error' => $ex->getMessage()]);
}
