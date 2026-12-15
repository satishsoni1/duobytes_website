<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/wa_marketing.php';
require_login();
wa_schema();
$LANGS = ['en' => 'English', 'en_US' => 'English (US)', 'en_GB' => 'English (UK)', 'hi' => 'Hindi', 'mr' => 'Marathi', 'gu' => 'Gujarati', 'kn' => 'Kannada', 'ta' => 'Tamil', 'te' => 'Telugu'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf(); $act = $_POST['act'] ?? '';
    try {
        if ($act === 'delete') { wa_template_delete((string)$_POST['name'], (string)$_POST['id']); flash('Template deleted.'); redirect('wa-templates.php'); }
        if ($act === 'create') {
            $P = fn($k) => trim((string)($_POST[$k] ?? ''));
            $name = $P('name');
            if (!preg_match('/^[a-z0-9_]{1,512}$/', $name)) throw new RuntimeException('Template name: lowercase letters, numbers and _ only (e.g. hms_abdm_demo).');
            $body = str_replace("\r\n", "\n", (string)($_POST['body'] ?? ''));
            if (trim($body) === '') throw new RuntimeException('The message body is required.');
            $comp = [];
            $ht = $P('header_type');
            if ($ht === 'TEXT') {
                $h = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $P('header_text')];
                if ($h['text'] === '') throw new RuntimeException('Enter the header text.');
                if (str_contains($h['text'], '{{1}}')) $h['example'] = ['header_text' => [$P('header_example') ?: 'Sample']];
                $comp[] = $h;
            } elseif (isset(WA_MEDIA_TYPES[$ht])) {
                [$types, $max] = WA_MEDIA_TYPES[$ht]; $f = $_FILES['header_file'] ?? [];
                wa_check_upload($f, $types, $max);
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
                $comp[] = ['type' => 'HEADER', 'format' => $ht, 'example' => ['header_handle' => [wa_upload_handle($f['tmp_name'], $mime, $f['name'])]]];
            }
            $b = ['type' => 'BODY', 'text' => $body];
            preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
            if (preg_match('/\{\{(?!\d+\}\})[^{}]*\}\}/', $body, $bad)) throw new RuntimeException("Write variables as {{1}}, {{2}} … with no spaces or words inside the braces – found {$bad[0]}.");
            if ($m[1]) {
                $used = array_unique(array_map('intval', $m[1])); sort($used); $n = max($used);
                if ($used !== range(1, $n)) throw new RuntimeException('Number the variables 1, 2, 3 … with no gaps – the body uses {{' . implode('}}, {{', $used) . '}} but not {{' . implode('}}, {{', array_diff(range(1, $n), $used)) . '}}. Renumber them (e.g. change {{3}} to {{2}}).');
                $ex = [];
                for ($i = 1; $i <= $n; $i++) {
                    $v = trim((string)($_POST['ex'][$i] ?? ''));
                    if ($v === '' || !preg_match('/[\p{L}\p{N}]/u', $v)) throw new RuntimeException("Give a realistic example value for {{{$i}}} (letters or numbers, e.g. a hospital name) – Meta needs it to review the template.");
                    $ex[] = $v;
                }
                $b['example'] = ['body_text' => [$ex]];
            }
            $comp[] = $b;
            if ($P('footer') !== '') $comp[] = ['type' => 'FOOTER', 'text' => $P('footer')];
            $btns = [];
            foreach ((array)($_POST['btn'] ?? []) as $bt) {
                $type = (string)($bt['type'] ?? ''); $text = trim((string)($bt['text'] ?? '')); $val = trim((string)($bt['value'] ?? ''));
                if ($type === '' ) continue;
                if ($text === '') throw new RuntimeException('Every button needs a label.');
                if ($type === 'QUICK_REPLY') $btns[] = ['type' => 'QUICK_REPLY', 'text' => $text];
                if ($type === 'URL') {
                    if (!preg_match('#^https://#', $val)) throw new RuntimeException('Website buttons need a link starting with https://');
                    $x = ['type' => 'URL', 'text' => $text, 'url' => $val];
                    if (str_contains($val, '{{1}}')) $x['example'] = [str_replace('{{1}}', 'demo', $val)];
                    $btns[] = $x;
                }
                if ($type === 'PHONE_NUMBER') { $ph = wa_norm($val); if (strlen($ph) < 11) throw new RuntimeException('Enter the phone number for the call button.'); $btns[] = ['type' => 'PHONE_NUMBER', 'text' => $text, 'phone_number' => '+' . $ph]; }
                if ($type === 'FLOW') {
                    $fid = (string)($bt['flow'] ?? ''); if ($fid === '') throw new RuntimeException('Choose the Flow for the Flow button.');
                    $btns[] = ['type' => 'FLOW', 'text' => $text, 'flow_id' => $fid, 'flow_action' => 'navigate', 'navigate_screen' => wa_flow_first_screen(wa_flow_json($fid)) ?: 'DETAILS'];
                }
            }
            if ($btns) $comp[] = ['type' => 'BUTTONS', 'buttons' => $btns];
            $r = wa_template_create(['name' => $name, 'language' => $P('language') ?: 'en', 'category' => $P('category') === 'UTILITY' ? 'UTILITY' : 'MARKETING', 'components' => $comp]);
            flash("Template \"$name\" submitted – status: " . ($r['status'] ?? 'PENDING') . '. Meta usually reviews within minutes to a few hours.');
            redirect('wa-templates.php');
        }
    } catch (Throwable $e) { flash($e->getMessage(), 'err'); $_SESSION['tpl_form'] = $_POST; redirect('wa-templates.php#new'); }
}

$err = ''; $tpls = []; $flows = [];
try { $tpls = wa_templates(true); } catch (Throwable $e) { $err = $e->getMessage(); }
try { $flows = array_values(array_filter(wa_flows(), fn($f) => $f['status'] === 'PUBLISHED')); } catch (Throwable $e) {}
$old = $_SESSION['tpl_form'] ?? []; unset($_SESSION['tpl_form']);
$o = fn($k, $d = '') => e($old[$k] ?? $d);
$badge = fn($s) => '<span class="badge ' . (['APPROVED' => 'green', 'PENDING' => 'amber', 'REJECTED' => 'red', 'PAUSED' => 'amber', 'DISABLED' => 'red'][$s] ?? 'grey') . '">' . e(ucfirst(strtolower($s))) . '</span>';
page_head('WhatsApp', 'whatsapp.php');
echo wa_tabs('wa-templates.php');
if ($err): ?><div class="alert err"><?= e($err) ?> <a href="settings.php">Settings</a></div><?php endif; ?>

<section class="card"><div class="card-h"><h2>Message templates (<?= count($tpls) ?>)</h2><a href="#new" class="btn sm">New template</a></div>
  <p class="muted small">Only approved templates can start a conversation or run a campaign. Marketing templates are charged per message by Meta.</p>
  <div class="scroll"><table class="tbl stack-m"><tr><th>Name</th><th>Language</th><th>Category</th><th>Status</th><th>Message</th><th></th></tr>
  <?php foreach ($tpls as $t): ?><tr><td><b><?= e($t['name']) ?></b></td><td><?= e($t['lang']) ?></td><td class="small"><?= e(ucfirst(strtolower($t['category']))) ?></td>
    <td><?= $badge($t['status']) ?><?= $t['reason'] && $t['reason'] !== 'NONE' ? '<br><small class="err-t">' . e($t['reason']) . '</small>' : '' ?><?= $t['quality'] && $t['quality'] !== 'UNKNOWN' ? '<br><small class="muted">quality ' . e(strtolower($t['quality'])) . '</small>' : '' ?></td>
    <td class="small tpl-txt"><?= $t['header'] !== 'NONE' ? '<b>' . e($t['header'] === 'TEXT' ? $t['header_text'] : '[' . strtolower($t['header']) . ']') . '</b><br>' : '' ?><?= nl2br(e(mb_strimwidth($t['body'], 0, 220, '…'))) ?>
      <?php if ($t['buttons']): ?><br><?php foreach ($t['buttons'] as $b): ?><span class="badge grey"><?= e($b['text']) ?></span> <?php endforeach; endif; ?></td>
    <td class="small"><?php if ($t['status'] === 'APPROVED'): ?><a href="wa-campaigns.php?new=1&tpl=<?= urlencode($t['name'] . '|' . $t['lang']) ?>">Campaign</a><br><?php endif; ?>
      <form method="post" onsubmit="return confirm('Delete template <?= e($t['name']) ?>? A deleted name cannot be reused for 30 days.')"><?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="name" value="<?= e($t['name']) ?>"><input type="hidden" name="id" value="<?= e($t['id']) ?>"><button class="link danger">Delete</button></form></td></tr>
  <?php endforeach; ?></table></div>
</section>

<div class="editor" id="new">
<section class="card"><div class="card-h"><h2>New template</h2><button type="button" class="btn sm ghost" id="tplSample">Use HMS ABDM / PM-JAY sample</button></div>
  <form method="post" enctype="multipart/form-data" class="stack" id="tplForm"><?= csrf_field() ?><input type="hidden" name="act" value="create">
    <div class="row3"><label>Name<input name="name" id="tName" value="<?= $o('name') ?>" placeholder="hms_abdm_demo" pattern="[a-z0-9_]+" required></label>
      <label>Category<select name="category" id="tCat"><option value="MARKETING">Marketing</option><option value="UTILITY" <?= ($old['category'] ?? '') === 'UTILITY' ? 'selected' : '' ?>>Utility</option></select></label>
      <label>Language<select name="language" id="tLang"><?php foreach ($LANGS as $k => $l): ?><option value="<?= $k ?>" <?= ($old['language'] ?? 'en') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label></div>
    <div class="row2"><label>Header<select name="header_type" id="tHt"><?php foreach (['NONE' => 'None', 'TEXT' => 'Text', 'IMAGE' => 'Image (JPG/PNG, 5 MB)', 'VIDEO' => 'Video (MP4, 16 MB)', 'DOCUMENT' => 'PDF document'] as $k => $l): ?><option value="<?= $k ?>" <?= ($old['header_type'] ?? 'NONE') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
      <label class="h-text">Header text <small class="muted">(max 60)</small><input name="header_text" id="tHtext" maxlength="60" value="<?= $o('header_text') ?>"></label>
      <label class="h-file" hidden>Sample file <small class="muted">(for review; campaigns can use another)</small><input type="file" name="header_file" id="tHfile"></label></div>
    <label>Message body <small class="muted">– use {{1}}, {{2}} for personal details such as name or hospital; *bold*, _italic_</small><textarea name="body" id="tBody" rows="8" maxlength="1024" required><?= $o('body') ?></textarea></label>
    <div id="tEx" class="row2"></div>
    <label>Footer <small class="muted">(optional, max 60)</small><input name="footer" id="tFoot" maxlength="60" value="<?= $o('footer', 'Reply STOP to unsubscribe') ?>"></label>
    <fieldset><legend>Buttons (optional)</legend>
      <?php for ($i = 0; $i < 3; $i++): $ob = $old['btn'][$i] ?? []; ?><div class="btn-row">
        <select name="btn[<?= $i ?>][type]" class="bType"><?php foreach (['' => '—', 'FLOW' => 'Open Flow (form)', 'URL' => 'Visit website', 'PHONE_NUMBER' => 'Call phone', 'QUICK_REPLY' => 'Quick reply'] as $k => $l): ?><option value="<?= $k ?>" <?= ($ob['type'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
        <input name="btn[<?= $i ?>][text]" class="bText" maxlength="25" placeholder="Button label" value="<?= e($ob['text'] ?? '') ?>">
        <input name="btn[<?= $i ?>][value]" class="bVal" placeholder="https://… or phone" value="<?= e($ob['value'] ?? '') ?>">
        <select name="btn[<?= $i ?>][flow]" class="bFlow" hidden><option value="">Choose a published Flow…</option><?php foreach ($flows as $f): ?><option value="<?= e($f['id']) ?>" <?= ($ob['flow'] ?? '') === $f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?></option><?php endforeach; ?></select>
      </div><?php endfor; ?>
      <p class="muted small">Flow buttons need a published Flow (Flows tab). Put quick replies together and website/call/Flow buttons together.</p>
    </fieldset>
    <div class="actions"><button class="btn">Submit to Meta for approval</button></div>
  </form>
</section>
<section class="card"><h2>Preview</h2>
  <div class="wa-prev"><div class="wa-m out" id="tPrev"></div></div>
  <p class="muted small">Tips for approval: say who you are, keep it relevant to the person, no all-caps or misleading claims, and give a way to opt out. Variables can't be the first or last word of the message.</p>
</section>
</div>
<script>window.WA_OLD_EX = <?= json_encode($old['ex'] ?? new stdClass()) ?>; window.WA_FLOWS = <?= json_encode(array_map(fn($f) => ['id' => $f['id'], 'name' => $f['name']], $flows)) ?>;</script>
<?php page_foot();
