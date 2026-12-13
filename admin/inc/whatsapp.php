<?php
/* DuoBytes Admin – WhatsApp Cloud API (Meta): send, receive (webhook), inbox storage */
declare(strict_types=1);
require_once __DIR__ . '/smtp.php';   // encrypt_secret / decrypt_secret

const WA_FREE_WINDOW = 24 * 3600;     // Meta allows free-form replies only within 24h of the customer's last message

/* ---- schema (added on first use, keeps the original migration untouched) ---- */
function wa_schema(): void {
    static $done = false; if ($done) return; $done = true;
    $ver = (int)setting('wa_schema', '0');
    if ($ver >= 2) return;
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    if ($ver < 1) db()->exec('CREATE TABLE IF NOT EXISTS ' . t('wa_contacts') . "(wa_id VARCHAR(20) PRIMARY KEY, name VARCHAR(150),
        last_in DATETIME NULL, last_at DATETIME NULL, last_text VARCHAR(255), unread INT DEFAULT 0, INDEX ix_last(last_at)) $o;
      CREATE TABLE IF NOT EXISTS " . t('wa_messages') . "(id INT AUTO_INCREMENT PRIMARY KEY, wa_id VARCHAR(20) NOT NULL, dir CHAR(3) NOT NULL,
        type VARCHAR(20) DEFAULT 'text', body TEXT, wamid VARCHAR(128) NULL, status VARCHAR(20), error VARCHAR(500),
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_wamid(wamid), INDEX ix_chat(wa_id,id)) $o;");
    // v2: marketing – contact lists, opt-outs, campaigns
    db()->exec('CREATE TABLE IF NOT EXISTS ' . t('wa_lists') . "(id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP) $o;
      CREATE TABLE IF NOT EXISTS " . t('wa_members') . "(id INT AUTO_INCREMENT PRIMARY KEY, list_id INT NOT NULL, wa_id VARCHAR(20) NOT NULL,
        name VARCHAR(150), institution VARCHAR(200), city VARCHAR(100), UNIQUE KEY uq_list_wa(list_id,wa_id),
        FOREIGN KEY(list_id) REFERENCES " . t('wa_lists') . "(id) ON DELETE CASCADE) $o;
      CREATE TABLE IF NOT EXISTS " . t('wa_optouts') . "(wa_id VARCHAR(20) PRIMARY KEY, reason VARCHAR(255), at DATETIME DEFAULT CURRENT_TIMESTAMP) $o;
      CREATE TABLE IF NOT EXISTS " . t('wa_campaigns') . "(id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, list_id INT NULL,
        tpl_name VARCHAR(512) NOT NULL, tpl_lang VARCHAR(15) NOT NULL, tpl_json MEDIUMTEXT, mapping TEXT, header_media VARCHAR(600),
        status VARCHAR(20) DEFAULT 'draft', scheduled_at DATETIME NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        started_at DATETIME NULL, finished_at DATETIME NULL, INDEX ix_status(status,scheduled_at)) $o;
      CREATE TABLE IF NOT EXISTS " . t('wa_sends') . "(id INT AUTO_INCREMENT PRIMARY KEY, campaign_id INT NOT NULL, wa_id VARCHAR(20) NOT NULL,
        name VARCHAR(150), institution VARCHAR(200), city VARCHAR(100), status VARCHAR(20) DEFAULT 'queued', claim CHAR(16) NULL,
        wamid VARCHAR(128) NULL, error VARCHAR(500), sent_at DATETIME NULL,
        UNIQUE KEY uq_camp_wa(campaign_id,wa_id), INDEX ix_q(campaign_id,status), INDEX ix_wamid(wamid), INDEX ix_sent(sent_at),
        FOREIGN KEY(campaign_id) REFERENCES " . t('wa_campaigns') . "(id) ON DELETE CASCADE) $o;");
    set_setting('wa_schema', '2');
}

/* ---- config ---- */
function wa_configured(): bool { return setting('wa_phone_id') !== '' && setting('wa_token') !== ''; }
function wa_token(): string { $t = setting('wa_token'); return $t ? decrypt_secret($t) : ''; }
function wa_app_secret(): string { $t = setting('wa_app_secret'); return $t ? decrypt_secret($t) : ''; }
function wa_verify_token(): string {
    $v = setting('wa_verify_token');
    if (!$v) { $v = bin2hex(random_bytes(12)); set_setting('wa_verify_token', $v); }
    return $v;
}
function wa_graph(): string { return (getenv('WA_GRAPH_BASE') ?: 'https://graph.facebook.com') . '/' . (setting('wa_api_version', 'v23.0') ?: 'v23.0'); }   // WA_GRAPH_BASE: local testing only

/** Indian 10-digit numbers get 91 in front; everything else: digits only (country code required). */
function wa_norm(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    if (strlen($d) === 10) $d = '91' . $d;
    return $d;
}
function wa_pretty(string $waId): string {
    return (strlen($waId) === 12 && str_starts_with($waId, '91')) ? '+91 ' . substr($waId, 2, 5) . ' ' . substr($waId, 7) : '+' . $waId;
}

/* ---- Graph API call ---- */
/** $multipart: form fields (CURLFile allowed) sent as multipart/form-data instead of JSON. */
function wa_api(string $method, string $path, ?array $body = null, ?array $multipart = null): array {
    $tok = wa_token(); if (!$tok) throw new RuntimeException('Add the WhatsApp access token in Settings first.');
    $ch = curl_init(wa_graph() . '/' . ltrim($path, '/'));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . $tok], $multipart === null ? ['Content-Type: application/json'] : [])]);
    if ($multipart !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
    elseif ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
    if ($raw === false) throw new RuntimeException('Could not reach Meta: ' . $err);
    $j = json_decode((string)$raw, true) ?: [];
    if ($code >= 400 || isset($j['error'])) {
        $e = $j['error'] ?? [];
        $msg = trim(($e['error_user_msg'] ?? '') ?: ($e['error_data']['details'] ?? '') ?: ($e['message'] ?? "HTTP $code"));
        throw new RuntimeException('WhatsApp: ' . $msg . (isset($e['code']) ? " (code {$e['code']})" : ''));
    }
    return $j;
}

/* ---- storage ---- */
function wa_touch_contact(string $waId, ?string $name, string $dir, string $preview): void {
    $preview = mb_substr($preview, 0, 250);
    q('INSERT INTO ' . t('wa_contacts') . '(wa_id,name,last_at,last_text,last_in,unread) VALUES(?,?,NOW(),?,?,?)
       ON DUPLICATE KEY UPDATE name=COALESCE(VALUES(name),name), last_at=NOW(), last_text=VALUES(last_text),
       last_in=IF(?=\'in\',NOW(),last_in), unread=unread+?',
      [$waId, $name, $preview, $dir === 'in' ? date('Y-m-d H:i:s') : null, $dir === 'in' ? 1 : 0, $dir, $dir === 'in' ? 1 : 0]);
}
function wa_store(string $waId, string $dir, string $type, string $body, ?string $wamid, string $status, ?string $error = null, ?string $name = null): int {
    wa_schema();
    try {
        q('INSERT INTO ' . t('wa_messages') . '(wa_id,dir,type,body,wamid,status,error) VALUES(?,?,?,?,?,?,?)',
          [$waId, $dir, $type, $body, $wamid, $status, $error]);
    } catch (PDOException $e) { if ($e->getCode() === '23000') return 0; throw $e; }   // duplicate webhook delivery
    $id = (int)db()->lastInsertId();
    wa_touch_contact($waId, $name, $dir, $body);
    return $id;
}

/** Seconds left in the 24-hour customer-service window (0 = closed: only approved templates can be sent). */
function wa_window_left(string $waId): int {
    $last = q('SELECT last_in FROM ' . t('wa_contacts') . ' WHERE wa_id=?', [$waId])->fetchColumn();
    return $last ? max(0, WA_FREE_WINDOW - (time() - strtotime((string)$last))) : 0;
}

/* ---- sending ---- */
function wa_send_text(string $to, string $text): array {
    wa_schema(); $to = wa_norm($to); $text = trim($text);
    if ($text === '') throw new RuntimeException('Type a message first.');
    $r = wa_api('POST', setting('wa_phone_id') . '/messages', ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
        'to' => $to, 'type' => 'text', 'text' => ['preview_url' => true, 'body' => $text]]);
    $wamid = $r['messages'][0]['id'] ?? null;
    wa_store($to, 'out', 'text', $text, $wamid, 'sent');
    return ['ok' => true, 'wamid' => $wamid];
}
function wa_send_template(string $to, string $name, string $lang, array $params, string $preview): array {
    wa_schema(); $to = wa_norm($to);
    $tpl = ['name' => $name, 'language' => ['code' => $lang]];
    if ($params) $tpl['components'] = [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], array_values($params))]];
    $r = wa_api('POST', setting('wa_phone_id') . '/messages', ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $tpl]);
    $wamid = $r['messages'][0]['id'] ?? null;
    wa_store($to, 'out', 'template', $preview ?: "[template: $name]", $wamid, 'sent');
    return ['ok' => true, 'wamid' => $wamid];
}
function wa_mark_read(string $waId): void {
    q('UPDATE ' . t('wa_contacts') . ' SET unread=0 WHERE wa_id=?', [$waId]);
    $last = q('SELECT wamid FROM ' . t('wa_messages') . " WHERE wa_id=? AND dir='in' AND status<>'read' ORDER BY id DESC LIMIT 1", [$waId])->fetchColumn();
    if (!$last) return;
    q('UPDATE ' . t('wa_messages') . " SET status='read' WHERE wa_id=? AND dir='in'", [$waId]);
    try { wa_api('POST', setting('wa_phone_id') . '/messages', ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $last]); } catch (Throwable $e) {}
}
/** Approved templates of the WhatsApp Business Account, with the number of {{n}} body variables. */
/** Finds the WhatsApp Business Account (WABA) that owns our phone number.
    $hint may be a WABA ID or a Business portfolio ID (people often paste the business_id by mistake). */
function wa_find_waba(string $hint = ''): string {
    $phone = setting('wa_phone_id'); $note = [];
    $owns = function (string $waba) use ($phone, &$note): bool {
        try { $ph = wa_api('GET', $waba . '/phone_numbers?fields=id&limit=100'); }
        catch (Throwable $e) { $note[] = "$waba: " . preg_replace('/^WhatsApp: /', '', $e->getMessage()); return false; }
        foreach ($ph['data'] ?? [] as $n) if ((string)$n['id'] === $phone) return true;
        $note[] = "$waba: number not in this account"; return false;
    };
    $tried = [];
    $try = function (array $ids) use ($owns, &$tried): ?string {
        foreach ($ids as $id) { $id = (string)$id; if ($id === '' || isset($tried[$id])) continue; $tried[$id] = 1; if ($owns($id)) return $id; }
        return null;
    };
    $list = function (string $path) use (&$note): array {
        try { return array_column(wa_api('GET', $path)['data'] ?? [], 'id'); }
        catch (Throwable $e) { $note[] = explode('?', $path)[0] . ': ' . preg_replace('/^WhatsApp: /', '', $e->getMessage()); return []; }
    };
    $wabas = []; $bizs = [];
    try {
        foreach (wa_api('GET', 'debug_token?input_token=' . rawurlencode(wa_token()))['data']['granular_scopes'] ?? [] as $sc) {
            $ids = $sc['target_ids'] ?? [];
            if (str_starts_with((string)$sc['scope'], 'whatsapp_business')) $wabas = array_merge($wabas, $ids);
            if ($sc['scope'] === 'business_management') $bizs = array_merge($bizs, $ids);
        }
    } catch (Throwable $e) {}
    // 1) the hint itself, and WABAs granted to the token
    if ($hint !== '') $wabas[] = $hint;
    if ($w = $try($wabas)) return $w;
    // 2) WABAs assigned to the system user
    if ($w = $try($list('me/assigned_whatsapp_business_accounts?fields=id&limit=100'))) return $w;
    // 3) WABAs owned by / shared with a business (the hint may be the Business portfolio ID)
    if ($hint !== '') array_unshift($bizs, $hint);
    $bizs = array_merge($bizs, $list('me/businesses?fields=id&limit=50'));
    foreach (array_unique(array_map('strval', $bizs)) as $biz) foreach (['owned_whatsapp_business_accounts', 'client_whatsapp_business_accounts'] as $edge)
        if ($w = $try($list("$biz/$edge?fields=id&limit=100"))) return $w;
    throw new RuntimeException('Could not find the WhatsApp Business Account automatically. Details: ' . implode(' | ', array_slice(array_unique($note), 0, 6)));
}
function wa_waba(): string {
    $w = setting('wa_waba_id');
    if (!$w) { $w = wa_find_waba(); set_setting('wa_waba_id', $w); }
    return $w;
}
/** Parses a Meta template into what the admin needs: body, variables, header, buttons. */
function wa_tpl_info(array $tp): array {
    $i = ['name' => $tp['name'], 'lang' => $tp['language'], 'category' => $tp['category'] ?? '', 'status' => $tp['status'] ?? '',
          'id' => $tp['id'] ?? '', 'reason' => $tp['rejected_reason'] ?? '', 'quality' => $tp['quality_score']['score'] ?? '',
          'body' => '', 'vars' => 0, 'header' => 'NONE', 'header_text' => '', 'header_vars' => 0, 'footer' => '', 'buttons' => [], 'media_header' => false];
    $nvars = function (string $t): int { preg_match_all('/\{\{(\d+)\}\}/', $t, $m); return $m[1] ? max(array_map('intval', $m[1])) : 0; };
    foreach ($tp['components'] ?? [] as $c) {
        if ($c['type'] === 'BODY') { $i['body'] = (string)$c['text']; $i['vars'] = $nvars($i['body']); }
        if ($c['type'] === 'FOOTER') $i['footer'] = (string)($c['text'] ?? '');
        if ($c['type'] === 'HEADER') {
            $i['header'] = $c['format'] ?? 'TEXT';
            if ($i['header'] === 'TEXT') { $i['header_text'] = (string)($c['text'] ?? ''); $i['header_vars'] = $nvars($i['header_text']); }
            else $i['media_header'] = true;
        }
        if ($c['type'] === 'BUTTONS') foreach ($c['buttons'] ?? [] as $k => $bt)
            $i['buttons'][] = ['index' => $k, 'type' => $bt['type'], 'text' => $bt['text'] ?? '', 'url' => $bt['url'] ?? '',
                               'url_var' => isset($bt['url']) && str_contains($bt['url'], '{{1}}'), 'phone' => $bt['phone_number'] ?? '', 'flow_id' => $bt['flow_id'] ?? ''];
    }
    return $i;
}
/** Templates of the WhatsApp Business Account (approved only unless $all). */
function wa_templates(bool $all = false): array {
    $waba = setting('wa_waba_id');
    $get = fn($w) => wa_api('GET', $w . '/message_templates?fields=id,name,language,status,category,components,rejected_reason,quality_score&limit=250');
    try {
        if (!$waba) throw new RuntimeException('(code 100)');
        $r = $get($waba);
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), '(code 100)')) throw $e;   // 100 = the saved ID is not a WhatsApp Business Account
        $found = wa_find_waba((string)$waba);
        set_setting('wa_waba_id', $found);
        $r = $get($found);
    }
    $out = [];
    foreach ($r['data'] ?? [] as $tp) if ($all || ($tp['status'] ?? '') === 'APPROVED') $out[] = wa_tpl_info($tp);
    return $out;
}

/* ---- opt-outs ---- */
function wa_opted_out(string $waId): bool { return (bool)q('SELECT 1 FROM ' . t('wa_optouts') . ' WHERE wa_id=?', [$waId])->fetchColumn(); }
function wa_opt_out(string $waId, string $reason): void { q('INSERT IGNORE INTO ' . t('wa_optouts') . '(wa_id,reason) VALUES(?,?)', [$waId, mb_substr($reason, 0, 250)]); }

/* ---- incoming webhook ---- */
function wa_msg_text(array $m): string {
    $t = $m['type'] ?? 'unknown';
    return match ($t) {
        'text' => (string)($m['text']['body'] ?? ''),
        'button' => (string)($m['button']['text'] ?? ''),
        'interactive' => ($m['interactive']['type'] ?? '') === 'nfm_reply'
            ? wa_flow_text($m['interactive']['nfm_reply'] ?? [])
            : (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '[interactive reply]'),
        'image', 'video', 'document', 'audio', 'sticker' => '[' . $t . ']' . (($c = $m[$t]['caption'] ?? $m[$t]['filename'] ?? '') ? ' ' . $c : ''),
        'location' => '[location] ' . trim(($m['location']['name'] ?? '') . ' ' . ($m['location']['address'] ?? '') . ' ' . ($m['location']['latitude'] ?? '') . ',' . ($m['location']['longitude'] ?? '')),
        'contacts' => '[contact card] ' . ($m['contacts'][0]['name']['formatted_name'] ?? ''),
        'reaction' => '[reaction] ' . ($m['reaction']['emoji'] ?? ''),
        default => '[' . $t . ' message]',
    };
}
/** A completed WhatsApp Flow (form) -> readable lines, e.g. "Hospital: City Care". */
function wa_flow_text(array $nfm): string {
    $data = json_decode((string)($nfm['response_json'] ?? ''), true);
    if (!is_array($data)) return '[form submitted]';
    unset($data['flow_token']);
    $caps = ['pmjay' => 'PM-JAY', 'abha' => 'ABHA', 'abdm' => 'ABDM', 'nhcx' => 'NHCX', 'opd' => 'OPD', 'ipd' => 'IPD', 'mjpjay' => 'MJPJAY', 'am' => 'AM', 'pm' => 'PM', 'tpa' => 'TPA'];
    $nice = fn($v) => preg_replace_callback('/\\b[a-z]+\\b/i', fn($w) => $caps[strtolower($w[0])] ?? $w[0], ucfirst(str_replace('_', ' ', (string)$v)));
    $lines = ['📋 Form reply' . (!empty($nfm['name']) && $nfm['name'] !== 'flow' ? ' – ' . $nfm['name'] : '')];
    foreach ($data as $k => $v) $lines[] = $nice($k) . ': ' . (is_array($v) ? implode(', ', array_map($nice, $v)) : $nice($v));
    return implode("\n", $lines);
}
function wa_handle_webhook(array $payload): void {
    wa_schema();
    $rank = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];
    foreach ($payload['entry'] ?? [] as $entry) foreach ($entry['changes'] ?? [] as $ch) {
        $v = $ch['value'] ?? [];
        if (($v['metadata']['phone_number_id'] ?? '') !== setting('wa_phone_id')) continue;   // another number on the same app
        $names = [];
        foreach ($v['contacts'] ?? [] as $c) $names[$c['wa_id']] = $c['profile']['name'] ?? null;
        foreach ($v['messages'] ?? [] as $m) {
            $from = (string)$m['from'];
            $txt = wa_msg_text($m);
            wa_store($from, 'in', (string)($m['type'] ?? 'text'), $txt, (string)$m['id'], 'received', null, $names[$from] ?? null);
            $kw = strtolower(trim($txt));
            if (in_array($kw, ['stop', 'unsubscribe', 'stop promotions', 'stop messages', 'opt out', 'band karo', 'बंद करो', 'बंद'], true)) wa_opt_out($from, 'Replied "' . trim($txt) . '"');
            elseif (in_array($kw, ['start', 'subscribe', 'resume promotions'], true)) q('DELETE FROM ' . t('wa_optouts') . ' WHERE wa_id=?', [$from]);
        }
        foreach ($v['statuses'] ?? [] as $s) {
            $new = (string)$s['status'];
            $cur = q('SELECT status FROM ' . t('wa_messages') . ' WHERE wamid=?', [$s['id']])->fetchColumn();
            if ($cur === false || ($rank[$new] ?? 0) <= ($rank[$cur] ?? 0)) continue;
            $err = isset($s['errors'][0]) ? implode(' – ', array_unique(array_filter([trim((string)($s['errors'][0]['title'] ?? '')), trim((string)($s['errors'][0]['error_data']['details'] ?? $s['errors'][0]['message'] ?? ''))]))) ?: null : null;
            q('UPDATE ' . t('wa_messages') . ' SET status=?, error=COALESCE(?,error) WHERE wamid=?', [$new, $err ? mb_substr($err, 0, 500) : null, $s['id']]);
            if ((int)($s['errors'][0]['code'] ?? 0) === 131050) wa_opt_out((string)($s['recipient_id'] ?? ''), 'Stopped marketing messages in WhatsApp');
        }
    }
}
