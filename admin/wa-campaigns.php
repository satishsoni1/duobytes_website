<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/wa_marketing.php';
require_login();
wa_schema();
$C = t('wa_campaigns'); $S = t('wa_sends');

/** campaign settings from the form: template, variable mapping, header media */
function wa_campaign_form(array $P, array $F): array {
    [$tn, $tl] = array_pad(explode('|', (string)($P['tpl'] ?? ''), 2), 2, '');
    $tpl = null; foreach (wa_templates() as $t) if ($t['name'] === $tn && $t['lang'] === $tl) $tpl = $t;
    if (!$tpl) throw new RuntimeException('Choose an approved template.');
    $clean = fn($a) => array_map(fn($m) => ['src' => in_array($m['src'] ?? '', ['name', 'institution', 'city', 'phone', 'text'], true) ? $m['src'] : 'text', 'text' => trim((string)($m['text'] ?? ''))], (array)$a);
    $map = ['body' => $clean($P['map']['body'] ?? []), 'header' => $clean($P['map']['header'] ?? []), 'url' => $clean([$P['map']['url'] ?? []])[0]];
    foreach (array_merge($map['body'], $map['header']) as $m) if ($m['src'] === 'text' && $m['text'] === '') throw new RuntimeException('Fill in the fixed text for every variable (or pick a contact field).');
    $media = '';
    if ($tpl['media_header']) {
        if (!empty($F['media']['name'])) {
            [$types, $max] = WA_MEDIA_TYPES[$tpl['header']]; wa_check_upload($F['media'], $types, $max);
            $media = 'id:' . wa_upload_media($F['media']['tmp_name'], (new finfo(FILEINFO_MIME_TYPE))->file($F['media']['tmp_name']), $F['media']['name']);
        } elseif (preg_match('#^https://\S+$#', trim((string)($P['media_url'] ?? '')))) $media = trim((string)$P['media_url']);
        elseif (!empty($P['media_keep'])) $media = (string)$P['media_keep'];
        else throw new RuntimeException('This template has ' . ($tpl['header'] === 'IMAGE' ? 'an image' : 'a ' . strtolower($tpl['header'])) . ' header – upload the file or give an https:// link.');
    }
    return [$tpl, $map, $media];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf(); $act = $_POST['act'] ?? ''; $id = (int)($_POST['id'] ?? 0);
    try {
        if ($act === 'limit') { set_setting('wa_daily_limit', (string)max(1, min(100000, (int)$_POST['limit']))); flash('Daily limit saved.'); redirect('wa-campaigns.php'); }
        if ($act === 'test') {
            [$tpl, $map, $media] = wa_campaign_form($_POST, $_FILES);
            $to = wa_norm((string)$_POST['test_to']); if (strlen($to) < 11) throw new RuntimeException('Enter your mobile number for the test.');
            $row = ['wa_id' => $to, 'name' => 'Dr. Mehta', 'institution' => 'City Care Hospital', 'city' => 'Pune'];
            [$comp, $prev] = wa_build_components($tpl, $map, $row, $media, 0);
            wa_send_components($to, $tpl['name'], $tpl['lang'], $comp, '[TEST] ' . $prev);
            $_SESSION['camp_form'] = $_POST + ['media_keep' => $media];
            flash('Test sent to ' . wa_pretty($to) . ' (sample contact: Dr. Mehta, City Care Hospital, Pune).'); redirect('wa-campaigns.php?new=1');
        }
        if ($act === 'create') {
            [$tpl, $map, $media] = wa_campaign_form($_POST, $_FILES);
            $name = trim((string)$_POST['name']) ?: $tpl['name'] . ' – ' . date('d M');
            $lid = (int)$_POST['list']; if (!q('SELECT 1 FROM ' . t('wa_lists') . ' WHERE id=?', [$lid])->fetchColumn()) throw new RuntimeException('Choose a contact list.');
            $when = trim((string)($_POST['when'] ?? 'now')); $at = null;
            if ($when === 'later') {
                $at = strtotime((string)$_POST['at']); if (!$at || $at < time() - 60) throw new RuntimeException('Pick a date and time in the future.');
                $at = date('Y-m-d H:i:s', $at);
            }
            $pdo = db(); $pdo->beginTransaction();
            q("INSERT INTO $C(name,list_id,tpl_name,tpl_lang,tpl_json,mapping,header_media,status,scheduled_at,started_at) VALUES(?,?,?,?,?,?,?,?,?,?)",
              [mb_substr($name, 0, 150), $lid, $tpl['name'], $tpl['lang'], json_encode($tpl), json_encode($map), $media, $at ? 'scheduled' : 'running', $at, $at ? null : date('Y-m-d H:i:s')]);
            $cid = (int)$pdo->lastInsertId();
            q("INSERT IGNORE INTO $S(campaign_id,wa_id,name,institution,city,status,error) SELECT ?, m.wa_id, m.name, m.institution, m.city,
                 IF(o.wa_id IS NULL,'queued','skipped'), IF(o.wa_id IS NULL,NULL,'Opted out') FROM " . t('wa_members') . ' m LEFT JOIN ' . t('wa_optouts') . ' o ON o.wa_id=m.wa_id WHERE m.list_id=? ORDER BY m.id', [$cid, $lid]);
            $pdo->commit();
            flash($at ? 'Campaign scheduled for ' . date('d M Y, h:i A', strtotime($at)) . '. Make sure the cron job is set up (see below).' : 'Campaign started.');
            redirect("wa-campaigns.php?id=$cid");
        }
        if ($act === 'start') { q("UPDATE $S SET status='queued', claim=NULL WHERE campaign_id=? AND status='sending'", [$id]); q("UPDATE $C SET status='running', started_at=COALESCE(started_at,NOW()) WHERE id=? AND status IN ('paused','draft','scheduled')", [$id]); redirect("wa-campaigns.php?id=$id"); }
        if ($act === 'pause') { q("UPDATE $C SET status='paused' WHERE id=? AND status IN ('running','scheduled')", [$id]); flash('Campaign paused.'); redirect("wa-campaigns.php?id=$id"); }
        if ($act === 'retry') { $n = q("UPDATE $S SET status='queued', error=NULL, claim=NULL WHERE campaign_id=? AND status='failed'", [$id])->rowCount(); q("UPDATE $C SET status='paused', finished_at=NULL WHERE id=? AND status='completed'", [$id]); flash("$n failed messages queued again. Press Resume to send."); redirect("wa-campaigns.php?id=$id"); }
        if ($act === 'delete') { q("DELETE FROM $C WHERE id=?", [$id]); flash('Campaign deleted.'); redirect('wa-campaigns.php'); }
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); flash($e->getMessage(), 'err'); if (in_array($act, ['create', 'test'], true)) { $_SESSION['camp_form'] = $_POST; redirect('wa-campaigns.php?new=1'); } redirect('wa-campaigns.php' . ($id ? "?id=$id" : '')); }
}

page_head('WhatsApp', 'whatsapp.php');
echo wa_tabs('wa-campaigns.php');
function wa_status_badge(string $s): string {
    $c = ['read' => 'green', 'delivered' => 'blue', 'sent' => 'grey', 'failed' => 'red', 'skipped' => 'amber', 'queued' => 'grey', 'sending' => 'blue'][$s] ?? 'grey';
    return '<span class="badge ' . $c . '">' . e(ucfirst($s === 'queued' ? 'waiting' : $s)) . '</span>';
}
$statusBadge = fn($s) => badge($s === 'scheduled' ? 'queued' : $s) . ($s === 'scheduled' ? ' <small class="muted">scheduled</small>' : '');

/* ---------- one campaign ---------- */
if (!empty($_GET['id']) && ($c = q("SELECT c.*, l.name list_name FROM $C c LEFT JOIN " . t('wa_lists') . ' l ON l.id=c.list_id WHERE c.id=?', [(int)$_GET['id']])->fetch())):
    $st = wa_campaign_stats((int)$c['id']); $tpl = json_decode($c['tpl_json'], true);
    $f = $_GET['f'] ?? ''; $fw = ['failed' => " AND (s.status='failed' OR m.status='failed')", 'replied' => " AND EXISTS(SELECT 1 FROM " . t('wa_messages') . " i WHERE i.wa_id=s.wa_id AND i.dir='in' AND i.created_at>=s.sent_at)", 'queued' => " AND s.status IN ('queued','sending')"][$f] ?? '';
    $rows = q("SELECT s.*, m.status mstatus, m.error merror FROM $S s LEFT JOIN " . t('wa_messages') . " m ON m.wamid=s.wamid WHERE s.campaign_id=? $fw ORDER BY s.sent_at IS NULL, s.sent_at DESC, s.id LIMIT 300", [$c['id']])->fetchAll();
    $pct = $st['total'] ? round(100 * ($st['total'] - $st['queued']) / $st['total']) : 0; ?>
<section class="card" id="waRun" data-id="<?= $c['id'] ?>" data-status="<?= e($c['status']) ?>">
  <div class="card-h"><h2><?= e($c['name']) ?> <span id="cStatus"><?= $statusBadge($c['status']) ?></span></h2>
    <div class="actions">
      <?php if (in_array($c['status'], ['paused', 'draft', 'scheduled'], true)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="start"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn sm"><?= $c['status'] === 'scheduled' ? 'Send now' : 'Resume' ?></button></form><?php endif; ?>
      <?php if (in_array($c['status'], ['running', 'scheduled'], true)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="pause"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn sm ghost">Pause</button></form><?php endif; ?>
      <?php if ($st['failed']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="retry"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn sm ghost">Retry failed</button></form><?php endif; ?>
      <form method="post" onsubmit="return confirm('Delete this campaign and its report?')"><?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn sm ghost danger">Delete</button></form>
    </div></div>
  <p class="muted small">Template <b><?= e($c['tpl_name']) ?></b> (<?= e($c['tpl_lang']) ?>) · list <?= e($c['list_name'] ?? '(deleted)') ?>
    <?= $c['scheduled_at'] ? ' · scheduled ' . e(date('d M Y, h:i A', strtotime($c['scheduled_at']))) : '' ?><?= $c['started_at'] ? ' · started ' . e(date('d M, h:i A', strtotime($c['started_at']))) : '' ?><?= $c['finished_at'] ? ' · finished ' . e(date('d M, h:i A', strtotime($c['finished_at']))) : '' ?></p>
  <div class="bar"><i id="cBar" style="width:<?= $pct ?>%"></i></div>
  <div class="kv" id="cKv">
    <?php foreach (['total' => 'Contacts', 'sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'replied' => 'Replied', 'failed' => 'Failed'] as $k => $l): ?><div><span><?= $l ?></span><b data-k="<?= $k ?>"><?= number_format($st[$k]) ?></b></div><?php endforeach; ?>
  </div>
  <p class="small"><span id="cNote" class="warn-t"></span> <span class="muted">Waiting: <b data-k="queued"><?= $st['queued'] ?></b> · skipped (opted out): <b data-k="skipped"><?= $st['skipped'] ?></b> · campaign messages to unique people in last 24 h: <b data-k="today"><?= $st['today'] ?></b> / <?= $st['limit'] ?></span></p>
  <?php if ($c['status'] === 'running'): ?><p class="small muted">Sending from this page while it is open; the cron job continues if you close it.</p><?php endif; ?>
  <div class="log" id="cLog"></div>
</section>
<section class="card"><div class="card-h"><h2>Messages</h2><div class="tabs-s"><?php foreach (['' => 'All', 'replied' => 'Replied', 'failed' => 'Failed', 'queued' => 'Waiting'] as $k => $l): ?><a href="?id=<?= $c['id'] ?>&f=<?= $k ?>" class="<?= $f === $k ? 'on' : '' ?>"><?= $l ?></a><?php endforeach; ?></div></div>
  <div class="scroll"><table class="tbl small"><tr><th>Mobile</th><th>Name</th><th>Hospital</th><th>Status</th><th>Sent</th><th>Error</th></tr>
  <?php foreach ($rows as $r): $s = $r['status'] === 'sent' ? ($r['mstatus'] ?: 'sent') : $r['status']; ?>
    <tr><td><a href="whatsapp.php?to=<?= e($r['wa_id']) ?>"><?= e(wa_pretty($r['wa_id'])) ?></a></td><td><?= e($r['name']) ?></td><td><?= e($r['institution']) ?></td>
      <td><?= wa_status_badge($s) ?></td><td><?= $r['sent_at'] ? e(date('d M, H:i', strtotime($r['sent_at']))) : '' ?></td><td class="err-t" style="white-space:normal"><?= e($r['error'] ?: $r['merror']) ?></td></tr>
  <?php endforeach; ?></table></div>
  <p class="muted small">Showing up to 300. Delivered/read ticks need the webhook set up in Meta.</p>
</section>
<script>window.WA_TPL_BODY = <?= json_encode($tpl['body'] ?? '') ?>;</script>
<?php page_foot(); exit; endif;

/* ---------- new campaign ---------- */
if (isset($_GET['new'])):
    $old = $_SESSION['camp_form'] ?? []; unset($_SESSION['camp_form']);
    $lists = q('SELECT l.id, l.name, (SELECT COUNT(*) FROM ' . t('wa_members') . ' m WHERE m.list_id=l.id) n FROM ' . t('wa_lists') . ' l ORDER BY l.id DESC')->fetchAll();
    $tpls = []; try { $tpls = wa_templates(); } catch (Throwable $e) { echo '<div class="alert err">' . e($e->getMessage()) . '</div>'; }
    $selTpl = $old['tpl'] ?? ($_GET['tpl'] ?? ''); $selList = (int)($old['list'] ?? ($_GET['list'] ?? 0)); ?>
<?php if (!$lists): ?><div class="alert warn">No WhatsApp contact lists yet. <a href="wa-contacts.php">Upload contacts</a> first.</div><?php endif; ?>
<?php if (!$tpls): ?><div class="alert warn">No approved templates yet. <a href="wa-templates.php#new">Create one</a> and wait for Meta's approval.</div><?php endif; ?>
<div class="editor">
<section class="card"><h2>New WhatsApp campaign</h2>
  <form method="post" enctype="multipart/form-data" class="stack" id="campForm"><?= csrf_field() ?><input type="hidden" name="act" value="create" id="campAct">
    <?php if (!empty($old['media_keep'])): ?><input type="hidden" name="media_keep" value="<?= e($old['media_keep']) ?>"><?php endif; ?>
    <label>Campaign name<input name="name" value="<?= e($old['name'] ?? '') ?>" placeholder="e.g. ABDM demo – Pune hospitals"></label>
    <div class="row2"><label>Contact list<select name="list" required><?php foreach ($lists as $l): ?><option value="<?= $l['id'] ?>" <?= $selList === (int)$l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?> (<?= (int)$l['n'] ?>)</option><?php endforeach; ?></select></label>
      <label>Template<select name="tpl" id="cTpl" required><option value="">Choose…</option><?php foreach ($tpls as $t): $k = $t['name'] . '|' . $t['lang']; ?><option value="<?= e($k) ?>" <?= $selTpl === $k ? 'selected' : '' ?>><?= e($t['name']) ?> (<?= e($t['lang']) ?>, <?= e(strtolower($t['category'])) ?>)</option><?php endforeach; ?></select></label></div>
    <div id="cMedia" class="stack" hidden><label>Header <span id="cMediaType"></span> – upload<input type="file" name="media"></label><label>…or public https:// link<input name="media_url" value="<?= e($old['media_url'] ?? '') ?>" placeholder="https://www.duobytes.in/hms/assets/…"></label>
      <?php if (!empty($old['media_keep'])): ?><p class="small ok-t">Using the file from your test send unless you choose another.</p><?php endif; ?></div>
    <div id="cMap" class="stack"></div>
    <fieldset><legend>When</legend>
      <label class="check"><input type="radio" name="when" value="now" <?= ($old['when'] ?? 'now') === 'now' ? 'checked' : '' ?>> Send now</label>
      <label class="check"><input type="radio" name="when" value="later" <?= ($old['when'] ?? '') === 'later' ? 'checked' : '' ?>> Schedule for <input type="datetime-local" name="at" value="<?= e($old['at'] ?? date('Y-m-d\T10:00', strtotime('+1 day'))) ?>" style="width:auto"></label>
      <p class="muted small">India time. Scheduled campaigns need the cron job (see Campaigns page). Best results: weekdays 10 AM – 1 PM.</p></fieldset>
    <div class="inline"><input name="test_to" id="cTestTo" value="<?= e($old['test_to'] ?? '') ?>" placeholder="Your mobile for a test"><button type="button" class="btn ghost" id="cTest">Send test</button></div>
    <div class="actions"><button class="btn" id="cGo">Create campaign</button><a href="wa-campaigns.php" class="btn ghost">Cancel</a></div>
  </form>
</section>
<section class="card"><h2>Preview</h2><div class="wa-prev"><div class="wa-m out" id="cPrev"><span class="muted">Choose a template</span></div></div>
  <p class="muted small">Preview uses a sample contact: Dr. Mehta, City Care Hospital, Pune.</p></section>
</div>
<script>window.WA_TPLS = <?= json_encode(array_column(array_map(fn($t) => [$t['name'] . '|' . $t['lang'], $t], $tpls), 1, 0)) ?>; window.WA_MAP_OLD = <?= json_encode($old['map'] ?? new stdClass()) ?>;</script>
<?php page_foot(); exit; endif;

/* ---------- list ---------- */
$camps = q("SELECT c.*, l.name list_name FROM $C c LEFT JOIN " . t('wa_lists') . ' l ON l.id=c.list_id ORDER BY c.id DESC LIMIT 100')->fetchAll();
$last = setting('wa_cron_last'); ?>
<section class="card"><div class="card-h"><h2>WhatsApp campaigns</h2><a href="?new=1" class="btn sm">New campaign</a></div>
  <?php if (!$camps): ?><p class="muted">No campaigns yet. Steps: <a href="wa-contacts.php">upload contacts</a> → <a href="wa-templates.php#new">create a template</a> and get it approved → create a campaign.</p><?php else: ?>
  <div class="scroll"><table class="tbl"><tr><th>Campaign</th><th>List</th><th>Template</th><th>Status</th><th>Sent / Delivered / Read / Replied</th><th>Failed</th></tr>
  <?php foreach ($camps as $c): $s = wa_campaign_stats((int)$c['id']); ?><tr><td><a href="?id=<?= $c['id'] ?>"><?= e($c['name']) ?></a><br><small class="muted"><?= e(date('d M Y', strtotime($c['created_at']))) ?></small></td><td><?= e($c['list_name']) ?></td><td class="small"><?= e($c['tpl_name']) ?></td>
    <td><?= $statusBadge($c['status']) ?><?= $c['status'] === 'scheduled' ? '<br><small class="muted">' . e(date('d M, h:i A', strtotime($c['scheduled_at']))) . '</small>' : '' ?></td>
    <td><?= $s['sent'] ?> / <?= $s['delivered'] ?> / <?= $s['read'] ?> / <?= $s['replied'] ?> <small class="muted">of <?= $s['total'] ?></small></td><td><?= $s['failed'] ?: '' ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
</section>
<div class="grid2">
<section class="card"><h2>Scheduler (cron job)</h2>
  <p class="small">Scheduled campaigns – and running ones after you close the browser – are sent by a cron job. In Hostinger hPanel › Advanced › <b>Cron Jobs</b>, add a job that runs <b>every minute</b>:</p>
  <p><code style="word-break:break-all">php <?= e(__DIR__) ?>/wa-cron.php</code></p>
  <p class="small muted">If your plan only allows URLs: <code style="word-break:break-all"><?= e(admin_url()) ?>/wa-cron.php?key=<?= e(wa_cron_key()) ?></code></p>
  <p class="small"><?= $last ? 'Last run: <b>' . e(date('d M, h:i:s A', strtotime($last))) . '</b>' . (time() - strtotime($last) > 180 ? ' <span class="warn-t">(not running in the last 3 minutes)</span>' : ' <span class="ok-t">✓ running</span>') : '<span class="warn-t">The cron job has not run yet.</span>' ?></p>
</section>
<section class="card"><h2>Sending limit</h2>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="act" value="limit">
    <label>Max. people per 24 hours<input type="number" name="limit" min="1" value="<?= wa_daily_limit() ?>"></label>
    <p class="muted small">Match your number's Meta messaging limit (WhatsApp Manager › Account tools › Messaging limits). New numbers start at 250; Meta raises it as you send good-quality messages. Campaigns wait automatically when the limit is reached.</p>
    <button class="btn sm">Save</button></form>
</section>
</div>
<?php page_foot();
