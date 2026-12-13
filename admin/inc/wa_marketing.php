<?php
/* DuoBytes Admin – WhatsApp marketing: templates, flows, media, contact lists, campaigns & scheduler */
declare(strict_types=1);
require_once __DIR__ . '/whatsapp.php';

const WA_CONTACT_FIELDS = ['name' => 'Name', 'institution' => 'Hospital / organisation', 'city' => 'City', 'phone' => 'Mobile number'];

/** Tab bar shown on every WhatsApp page. */
function wa_tabs(string $cur): string {
    $tabs = ['whatsapp.php' => 'Inbox', 'wa-campaigns.php' => 'Campaigns', 'wa-contacts.php' => 'Contacts', 'wa-templates.php' => 'Templates', 'wa-flows.php' => 'Flows'];
    $h = '<nav class="tabs-s wa-tabs">';
    foreach ($tabs as $f => $l) $h .= '<a href="' . $f . '" class="' . ($f === $cur ? 'on' : '') . '">' . $l . '</a>';
    return $h . '</nav>';
}

/* ---------- media ---------- */
function wa_app_id(): string {
    $a = setting('wa_app_id');
    if (!$a) { $a = (string)(wa_api('GET', 'debug_token?input_token=' . rawurlencode(wa_token()))['data']['app_id'] ?? ''); if ($a) set_setting('wa_app_id', $a); }
    if (!$a) throw new RuntimeException('Could not read the Meta App ID from the access token.');
    return $a;
}
/** Uploads a sample file for a template header (Resumable Upload API) and returns its handle. */
function wa_upload_handle(string $path, string $mime, string $name): string {
    $len = filesize($path);
    $s = wa_api('POST', wa_app_id() . '/uploads?file_name=' . rawurlencode($name) . "&file_length=$len&file_type=" . rawurlencode($mime));
    $ch = curl_init(wa_graph() . '/' . $s['id']);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_POST => true, CURLOPT_POSTFIELDS => file_get_contents($path),
        CURLOPT_HTTPHEADER => ['Authorization: OAuth ' . wa_token(), 'file_offset: 0', 'Content-Type: application/octet-stream']]);
    $j = json_decode((string)curl_exec($ch), true) ?: [];
    if (empty($j['h'])) throw new RuntimeException('Header file upload failed: ' . ($j['error']['message'] ?? 'no handle returned'));
    return $j['h'];
}
/** Uploads a file for sending (e.g. a campaign header image) and returns its WhatsApp media ID. */
function wa_upload_media(string $path, string $mime, string $name): string {
    $r = wa_api('POST', setting('wa_phone_id') . '/media', null, ['messaging_product' => 'whatsapp', 'type' => $mime, 'file' => new CURLFile($path, $mime, $name)]);
    return (string)$r['id'];
}
function wa_check_upload(array $f, array $allowed, int $maxMb): void {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('File upload failed.');
    if ($f['size'] > $maxMb * 1024 * 1024) throw new RuntimeException("File too large (max $maxMb MB).");
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!in_array($mime, $allowed, true)) throw new RuntimeException("This file type ($mime) is not allowed here.");
}
const WA_MEDIA_TYPES = ['IMAGE' => [['image/jpeg', 'image/png'], 5], 'VIDEO' => [['video/mp4'], 16], 'DOCUMENT' => [['application/pdf'], 100]];

/* ---------- templates ---------- */
function wa_template_create(array $payload): array { return wa_api('POST', wa_waba() . '/message_templates', $payload); }
function wa_template_delete(string $name, string $id = ''): void {
    wa_api('DELETE', wa_waba() . '/message_templates?name=' . rawurlencode($name) . ($id ? '&hsm_id=' . rawurlencode($id) : ''));
}

/* ---------- flows ---------- */
const WA_FLOW_CATEGORIES = ['LEAD_GENERATION' => 'Lead generation', 'APPOINTMENT_BOOKING' => 'Appointment booking', 'CONTACT_US' => 'Contact us',
    'CUSTOMER_SUPPORT' => 'Customer support', 'SURVEY' => 'Survey', 'SIGN_UP' => 'Sign up', 'SIGN_IN' => 'Sign in', 'OTHER' => 'Other'];
function wa_flows(): array { return wa_api('GET', wa_waba() . '/flows?fields=id,name,status,categories,validation_errors&limit=100')['data'] ?? []; }
function wa_flow_errors(array $r): string {
    return implode('; ', array_map(fn($e) => ($e['error'] ?? '') . ': ' . ($e['message'] ?? '') . (isset($e['line_start']) ? " (line {$e['line_start']})" : ''), $r['validation_errors'] ?? []));
}
function wa_flow_create(string $name, array $cats, string $json): array {
    return wa_api('POST', wa_waba() . '/flows', ['name' => $name, 'categories' => $cats, 'flow_json' => $json, 'publish' => false]);
}
function wa_flow_update_json(string $id, string $json): array {
    $tmp = tempnam(sys_get_temp_dir(), 'flow'); file_put_contents($tmp, $json);
    try { return wa_api('POST', "$id/assets", null, ['name' => 'flow.json', 'asset_type' => 'FLOW_JSON', 'file' => new CURLFile($tmp, 'application/json', 'flow.json')]); }
    finally { @unlink($tmp); }
}
function wa_flow_json(string $id): string {
    $a = wa_api('GET', "$id/assets")['data'][0]['download_url'] ?? '';
    if (!$a) return '';
    $ch = curl_init($a); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    return (string)curl_exec($ch);
}
function wa_flow_first_screen(string $json): string { return (string)(json_decode($json, true)['screens'][0]['id'] ?? ''); }

/* ---------- campaigns ---------- */
/** Value for one template variable: a contact field (with fallback) or fixed text. */
function wa_map_value(array $m, array $row): string {
    $src = $m['src'] ?? 'text'; $fallback = trim((string)($m['text'] ?? ''));
    $v = $src === 'text' ? $fallback : trim((string)($src === 'phone' ? wa_pretty((string)$row['wa_id']) : ($row[$src] ?? '')));
    if ($v === '') $v = $fallback !== '' ? $fallback : '-';
    return mb_substr(preg_replace('/[\r\n\t]+| {5,}/', ' ', $v), 0, 900);   // Meta rejects newlines/tabs/5+ spaces in parameters
}
/** Builds the send-time components of a template for one contact, plus a readable preview. */
function wa_build_components(array $tpl, array $map, array $row, string $media, int $campaignId): array {
    $comp = []; $sub = fn(string $t, array $vals) => preg_replace_callback('/\{\{(\d+)\}\}/', fn($x) => $vals[(int)$x[1] - 1] ?? $x[0], $t);
    $hv = [];
    if ($tpl['header'] === 'TEXT' && $tpl['header_vars']) {
        for ($i = 0; $i < $tpl['header_vars']; $i++) $hv[] = wa_map_value($map['header'][$i] ?? [], $row);
        $comp[] = ['type' => 'header', 'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => $v], $hv)];
    } elseif ($tpl['media_header']) {
        if ($media === '') throw new RuntimeException('This template needs a header ' . strtolower($tpl['header']) . '.');
        $t = strtolower($tpl['header']);
        $obj = str_starts_with($media, 'id:') ? ['id' => substr($media, 3)] : ['link' => $media];
        if ($t === 'document') $obj['filename'] = 'DuoBytes.pdf';
        $comp[] = ['type' => 'header', 'parameters' => [['type' => $t, $t => $obj]]];
    }
    $bv = [];
    for ($i = 0; $i < $tpl['vars']; $i++) $bv[] = wa_map_value($map['body'][$i] ?? [], $row);
    if ($bv) $comp[] = ['type' => 'body', 'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => $v], $bv)];
    foreach ($tpl['buttons'] as $b) {
        if ($b['type'] === 'URL' && $b['url_var'])
            $comp[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string)$b['index'], 'parameters' => [['type' => 'text', 'text' => wa_map_value($map['url'] ?? [], $row)]]];
        if ($b['type'] === 'FLOW')
            $comp[] = ['type' => 'button', 'sub_type' => 'flow', 'index' => (string)$b['index'], 'parameters' => [['type' => 'action', 'action' => ['flow_token' => 'campaign-' . $campaignId]]]];
    }
    $preview = trim(($tpl['header'] === 'TEXT' ? $sub($tpl['header_text'], $hv) . "\n" : ($tpl['media_header'] ? '[' . strtolower($tpl['header']) . "]\n" : '')) . $sub($tpl['body'], $bv));
    return [$comp, $preview];
}
function wa_send_components(string $to, string $name, string $lang, array $comp, string $preview): string {
    $tpl = ['name' => $name, 'language' => ['code' => $lang]];
    if ($comp) $tpl['components'] = $comp;
    $r = wa_api('POST', setting('wa_phone_id') . '/messages', ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $tpl]);
    $wamid = (string)($r['messages'][0]['id'] ?? '');
    wa_store($to, 'out', 'template', $preview, $wamid ?: null, 'sent');
    return $wamid;
}
/** Unique people messaged by campaigns in the last 24 hours (Meta's messaging limit counts these). */
function wa_sent_24h(): int {
    return (int)q('SELECT COUNT(DISTINCT wa_id) FROM ' . t('wa_sends') . ' WHERE sent_at >= NOW() - INTERVAL 1 DAY')->fetchColumn();
}
function wa_daily_limit(): int { return max(1, (int)setting('wa_daily_limit', '250')); }

function wa_campaign_stats(int $cid): array {
    $r = q('SELECT COUNT(*) total, SUM(s.status=\'queued\' OR s.status=\'sending\') queued, SUM(s.status=\'sent\' AND (m.status IS NULL OR m.status<>\'failed\')) sent,
              SUM(s.status=\'sent\' AND m.status IN (\'delivered\',\'read\')) delivered, SUM(s.status=\'sent\' AND m.status=\'read\') `read`,
              SUM(s.status=\'failed\' OR m.status=\'failed\') failed, SUM(s.status=\'skipped\') skipped,
              SUM(s.status=\'sent\' AND EXISTS(SELECT 1 FROM ' . t('wa_messages') . ' i WHERE i.wa_id=s.wa_id AND i.dir=\'in\' AND i.created_at >= s.sent_at)) replied
            FROM ' . t('wa_sends') . ' s LEFT JOIN ' . t('wa_messages') . ' m ON m.wamid=s.wamid WHERE s.campaign_id=?', [$cid])->fetch();
    $c = q('SELECT status, scheduled_at FROM ' . t('wa_campaigns') . ' WHERE id=?', [$cid])->fetch() ?: ['status' => '', 'scheduled_at' => null];
    return array_map('intval', $r) + ['status' => $c['status'], 'scheduled_at' => $c['scheduled_at'], 'today' => wa_sent_24h(), 'limit' => wa_daily_limit()];
}

/** Sends queued messages of a running campaign for up to $budget seconds. Safe to run from the browser and cron at once. */
function wa_campaign_tick(int $cid, float $budget = 20.0): array {
    $end = microtime(true) + $budget; $log = []; $note = '';
    $c = q('SELECT * FROM ' . t('wa_campaigns') . ' WHERE id=?', [$cid])->fetch();
    if (!$c || $c['status'] !== 'running') return ['log' => $log, 'note' => ''] + wa_campaign_stats($cid);
    $tpl = json_decode((string)$c['tpl_json'], true); $map = json_decode((string)$c['mapping'], true) ?: [];
    while (microtime(true) < $end) {
        if (wa_sent_24h() >= wa_daily_limit()) { $note = 'Daily limit of ' . wa_daily_limit() . ' people reached – sending continues automatically when the 24-hour window frees up.'; break; }
        $claim = bin2hex(random_bytes(8));
        $st = q('UPDATE ' . t('wa_sends') . " SET status='sending', claim=? WHERE campaign_id=? AND status='queued' ORDER BY id LIMIT 1", [$claim, $cid]);
        if (!$st->rowCount()) {
            if (!(int)q('SELECT COUNT(*) FROM ' . t('wa_sends') . " WHERE campaign_id=? AND status IN ('queued','sending')", [$cid])->fetchColumn())
                q('UPDATE ' . t('wa_campaigns') . " SET status='completed', finished_at=NOW() WHERE id=? AND status='running'", [$cid]);
            break;
        }
        $row = q('SELECT * FROM ' . t('wa_sends') . ' WHERE claim=?', [$claim])->fetch();
        if (wa_opted_out($row['wa_id'])) {
            q('UPDATE ' . t('wa_sends') . " SET status='skipped', error='Opted out' WHERE id=?", [$row['id']]); $log[] = ['skip', $row['wa_id'], 'opted out']; continue;
        }
        try {
            [$comp, $preview] = wa_build_components($tpl, $map, $row, (string)$c['header_media'], $cid);
            $wamid = wa_send_components($row['wa_id'], $c['tpl_name'], $c['tpl_lang'], $comp, $preview);
            q('UPDATE ' . t('wa_sends') . " SET status='sent', wamid=?, sent_at=NOW(), error=NULL WHERE id=?", [$wamid, $row['id']]);
            $log[] = ['ok', $row['wa_id'], $row['name'] ?: ''];
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            // account-level problems: put the row back and pause, so the whole list is not marked failed
            if (preg_match('/\(code (190|10|200|131031|131042|132001|132000|132012|132015|132016|133010|130429|131048|131056)\)/', $msg, $m)) {
                q('UPDATE ' . t('wa_sends') . " SET status='queued', claim=NULL WHERE id=?", [$row['id']]);
                if (!in_array($m[1], ['130429', '131048', '131056'], true)) q('UPDATE ' . t('wa_campaigns') . " SET status='paused' WHERE id=?", [$cid]);
                $note = (in_array($m[1], ['130429', '131048', '131056'], true) ? 'Meta asked us to slow down – will retry shortly. ' : 'Campaign paused: ') . $msg;
                break;
            }
            q('UPDATE ' . t('wa_sends') . " SET status='failed', error=? WHERE id=?", [mb_substr($msg, 0, 500), $row['id']]);
            $log[] = ['err', $row['wa_id'], $msg];
        }
        usleep(120000);   // ~8 messages a second, well under Cloud API limits
    }
    return ['log' => $log, 'note' => $note] + wa_campaign_stats($cid);
}

/** Cron: start due scheduled campaigns, then send for running ones. */
function wa_cron_run(float $budget = 50.0): array {
    $lock = (int)db()->query("SELECT GET_LOCK('" . t('wa_cron') . "', 0)")->fetchColumn();
    if (!$lock) return ['skipped' => 'another run is in progress'];
    try {
        q('UPDATE ' . t('wa_campaigns') . " SET status='running', started_at=COALESCE(started_at,NOW()) WHERE status='scheduled' AND scheduled_at <= NOW()");
        $end = microtime(true) + $budget; $done = [];
        foreach (q('SELECT id FROM ' . t('wa_campaigns') . " WHERE status='running' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            $left = $end - microtime(true); if ($left < 2) break;
            $r = wa_campaign_tick((int)$cid, $left); $done[$cid] = count($r['log']) . ' processed' . ($r['note'] ? ' – ' . $r['note'] : '');
            if (str_starts_with($r['note'], 'Daily limit')) break;
        }
        set_setting('wa_cron_last', date('Y-m-d H:i:s'));
        return $done;
    } finally { db()->query("SELECT RELEASE_LOCK('" . t('wa_cron') . "')"); }
}
function wa_cron_key(): string { $k = setting('wa_cron_key'); if (!$k) { $k = bin2hex(random_bytes(16)); set_setting('wa_cron_key', $k); } return $k; }
