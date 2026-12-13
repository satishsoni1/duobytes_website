<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/sheet.php';
require __DIR__ . '/inc/wa_marketing.php';
require_login();
wa_schema();
$tmpFile = fn($k) => DATA_DIR . '/waupload_' . preg_replace('/[^a-f0-9]/', '', (string)$k) . '.json';
$valid = fn(string $w) => strlen($w) >= 11 && strlen($w) <= 15;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf(); $act = $_POST['act'] ?? '';
    try {
        if ($act === 'upload') {
            if (empty($_POST['consent'])) throw new RuntimeException('Please confirm that these contacts agreed to receive WhatsApp messages from you.');
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Please choose a file to upload.');
            if ($f['size'] > 15 * 1024 * 1024) throw new RuntimeException('File too large (max 15 MB).');
            $rows = read_sheet($f['tmp_name'], $f['name']);
            if (count($rows) < 2) throw new RuntimeException('The sheet needs a header row and at least one contact.');
            $key = bin2hex(random_bytes(8));
            file_put_contents($tmpFile($key), json_encode(['rows' => $rows, 'list_id' => (int)($_POST['list_id'] ?? 0),
                'list_name' => trim((string)($_POST['list_name'] ?? '')) ?: pathinfo($f['name'], PATHINFO_FILENAME)]));
            redirect('wa-contacts.php?map=' . $key);
        }
        if ($act === 'import') {
            $file = $tmpFile($_POST['key'] ?? '');
            if (!file_exists($file)) throw new RuntimeException('Upload expired, please upload again.');
            $d = json_decode(file_get_contents($file), true); $rows = $d['rows'];
            if (!empty($_POST['has_header'])) array_shift($rows);
            $col = []; foreach (array_keys(WA_CONTACT_FIELDS) as $k) $col[$k] = ($_POST['col'][$k] ?? '') === '' ? null : (int)$_POST['col'][$k];
            if ($col['phone'] === null) { flash('Choose the column that has the mobile number.', 'err'); redirect('wa-contacts.php?map=' . $_POST['key']); }
            $pdo = db(); $pdo->beginTransaction();
            if ($d['list_id']) $lid = $d['list_id'];
            else { q('INSERT INTO ' . t('wa_lists') . '(name) VALUES(?)', [mb_substr($d['list_name'], 0, 150)]); $lid = (int)$pdo->lastInsertId(); }
            $ins = $pdo->prepare('INSERT IGNORE INTO ' . t('wa_members') . '(list_id,wa_id,name,institution,city) VALUES(?,?,?,?,?)');
            $added = $dup = $bad = 0;
            foreach ($rows as $r) {
                $cell = fn($k) => $col[$k] === null ? null : mb_substr(trim((string)($r[$col[$k]] ?? '')), 0, 190);
                // a cell may hold several numbers separated by , ; or /
                foreach (preg_split('/[,;\/]+/', (string)$cell('phone'), -1, PREG_SPLIT_NO_EMPTY) as $ph) {
                    $w = wa_norm($ph);
                    if (!$valid($w)) { $bad++; continue; }
                    $ins->execute([$lid, $w, $cell('name'), $cell('institution'), $cell('city')]);
                    $ins->rowCount() ? $added++ : $dup++;
                }
            }
            $pdo->commit(); @unlink($file);
            flash("Imported $added WhatsApp contacts" . ($dup ? ", $dup duplicates skipped" : '') . ($bad ? ", $bad invalid / empty numbers skipped" : '') . '.');
            redirect('wa-contacts.php?list=' . $lid);
        }
        if ($act === 'from_email') {
            $src = (int)$_POST['email_list'];
            $name = q('SELECT name FROM ' . t('lists') . ' WHERE id=?', [$src])->fetchColumn();
            if (!$name) throw new RuntimeException('Choose an email list.');
            q('INSERT INTO ' . t('wa_lists') . '(name) VALUES(?)', [mb_substr($name . ' (WhatsApp)', 0, 150)]); $lid = (int)db()->lastInsertId();
            $ins = db()->prepare('INSERT IGNORE INTO ' . t('wa_members') . '(list_id,wa_id,name,institution,city) VALUES(?,?,?,?,?)');
            $added = 0;
            foreach (q('SELECT name,institution,city,phone FROM ' . t('contacts') . " WHERE list_id=? AND phone<>''", [$src]) as $c) {
                $w = wa_norm((string)$c['phone']); if (!$valid($w)) continue;
                $ins->execute([$lid, $w, $c['name'], $c['institution'], $c['city']]); $added += $ins->rowCount();
            }
            flash("Created a WhatsApp list with $added contacts that have a mobile number.");
            redirect('wa-contacts.php?list=' . $lid);
        }
        if ($act === 'add') {
            $w = wa_norm((string)$_POST['phone']); if (!$valid($w)) throw new RuntimeException('Enter a valid mobile number.');
            q('INSERT IGNORE INTO ' . t('wa_members') . '(list_id,wa_id,name,institution,city) VALUES(?,?,?,?,?)',
              [(int)$_POST['list'], $w, trim((string)$_POST['name']), trim((string)$_POST['institution']), trim((string)$_POST['city'])]);
            flash('Contact added.'); redirect('wa-contacts.php?list=' . (int)$_POST['list']);
        }
        if ($act === 'remove') { q('DELETE FROM ' . t('wa_members') . ' WHERE id=?', [(int)$_POST['id']]); flash('Contact removed.'); redirect('wa-contacts.php?list=' . (int)$_POST['list']); }
        if ($act === 'delete_list') { q('DELETE FROM ' . t('wa_lists') . ' WHERE id=?', [(int)$_POST['id']]); flash('List deleted.'); redirect('wa-contacts.php'); }
        if ($act === 'optout_add') {
            $w = wa_norm((string)$_POST['phone']); if (!$valid($w)) throw new RuntimeException('Enter a valid mobile number.');
            wa_opt_out($w, 'Added by admin'); flash('Number added to the opt-out list.'); redirect('wa-contacts.php?optouts=1');
        }
        if ($act === 'optout_del') { q('DELETE FROM ' . t('wa_optouts') . ' WHERE wa_id=?', [(string)$_POST['wa_id']]); flash('Removed from opt-outs.'); redirect('wa-contacts.php?optouts=1'); }
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); flash($e->getMessage(), 'err'); redirect('wa-contacts.php'); }
}

$lists = q('SELECT l.*, (SELECT COUNT(*) FROM ' . t('wa_members') . ' m WHERE m.list_id=l.id) n FROM ' . t('wa_lists') . ' l ORDER BY l.id DESC')->fetchAll();
$emailLists = q('SELECT l.id, l.name, (SELECT COUNT(*) FROM ' . t('contacts') . " c WHERE c.list_id=l.id AND c.phone<>'') n FROM " . t('lists') . ' l ORDER BY l.id DESC')->fetchAll();
page_head('WhatsApp', 'whatsapp.php');
echo wa_tabs('wa-contacts.php');

/* ---- step 2: map columns ---- */
if (isset($_GET['map']) && file_exists($tmpFile($_GET['map']))):
    $d = json_decode(file_get_contents($tmpFile($_GET['map'])), true); $hdr = $d['rows'][0]; $guess = guess_columns($hdr);
    if ($guess['phone'] === null) foreach ($d['rows'][1] ?? [] as $i => $v) if (preg_match('/^\+?[\d\s-]{10,16}$/', trim((string)$v))) { $guess['phone'] = $i; break; } ?>
<section class="card"><h2>Match the columns</h2>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="act" value="import"><input type="hidden" name="key" value="<?= e($_GET['map']) ?>">
    <div class="maprow"><?php foreach (WA_CONTACT_FIELDS as $k => $l): ?><label><?= $l ?><?= $k === 'phone' ? ' *' : '' ?><select name="col[<?= $k ?>]"><option value="">— none —</option>
      <?php foreach ($hdr as $i => $h): ?><option value="<?= $i ?>" <?= $guess[$k] === $i ? 'selected' : '' ?>><?= e($h !== '' ? $h : 'Column ' . ($i + 1)) ?></option><?php endforeach; ?></select></label><?php endforeach; ?></div>
    <label class="check"><input type="checkbox" name="has_header" value="1" checked> First row is a header</label>
    <div class="scroll"><table class="tbl small"><?php foreach (array_slice($d['rows'], 0, 6) as $r): ?><tr><?php foreach ($r as $v): ?><td><?= e($v) ?></td><?php endforeach; ?></tr><?php endforeach; ?></table></div>
    <p class="muted small"><?= count($d['rows']) - 1 ?> rows. 10-digit Indian numbers get +91 added; numbers from other countries need the country code.</p>
    <div class="actions"><button class="btn">Import contacts</button><a href="wa-contacts.php" class="btn ghost">Cancel</a></div>
  </form>
</section>
<?php page_foot(); exit; endif;

/* ---- opt-outs ---- */
if (isset($_GET['optouts'])):
    $rows = q('SELECT * FROM ' . t('wa_optouts') . ' ORDER BY at DESC LIMIT 1000')->fetchAll(); ?>
<section class="card"><div class="card-h"><h2>Opt-outs (<?= count($rows) ?>)</h2><a href="wa-contacts.php" class="btn sm ghost">← Lists</a></div>
  <p class="muted small">Campaigns never send to these numbers. People are added automatically when they reply STOP, tap "Stop promotions" or block marketing messages in WhatsApp.</p>
  <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="optout_add"><input name="phone" placeholder="Mobile number" required><button class="btn sm">Add</button></form>
  <div class="scroll"><table class="tbl"><tr><th>Number</th><th>Reason</th><th>Since</th><th></th></tr>
  <?php foreach ($rows as $r): ?><tr><td><?= e(wa_pretty($r['wa_id'])) ?></td><td><?= e($r['reason']) ?></td><td class="muted small"><?= e(date('d M Y, H:i', strtotime($r['at']))) ?></td>
    <td><form method="post" onsubmit="return confirm('Allow messages to this number again? Only do this if they asked to opt back in.')"><?= csrf_field() ?><input type="hidden" name="act" value="optout_del"><input type="hidden" name="wa_id" value="<?= e($r['wa_id']) ?>"><button class="link">Remove</button></form></td></tr><?php endforeach; ?>
  </table></div>
</section>
<?php page_foot(); exit; endif;

/* ---- one list ---- */
if (isset($_GET['list']) && ($L = q('SELECT * FROM ' . t('wa_lists') . ' WHERE id=?', [(int)$_GET['list']])->fetch())):
    $pg = max(1, (int)($_GET['p'] ?? 1)); $per = 100; $s = trim((string)($_GET['s'] ?? ''));
    $where = 'list_id=?' . ($s !== '' ? ' AND (wa_id LIKE ? OR name LIKE ? OR institution LIKE ? OR city LIKE ?)' : '');
    $args = [$L['id']]; if ($s !== '') { $like = '%' . $s . '%'; array_push($args, $like, $like, $like, $like); }
    $total = (int)q('SELECT COUNT(*) FROM ' . t('wa_members') . " WHERE $where", $args)->fetchColumn();
    $rows = q('SELECT m.*, (o.wa_id IS NOT NULL) opted FROM ' . t('wa_members') . ' m LEFT JOIN ' . t('wa_optouts') . " o ON o.wa_id=m.wa_id WHERE $where ORDER BY m.id LIMIT $per OFFSET " . (($pg - 1) * $per), $args)->fetchAll(); ?>
<section class="card"><div class="card-h"><h2><?= e($L['name']) ?> <span class="muted">(<?= number_format($total) ?>)</span></h2>
  <div class="actions"><a href="wa-campaigns.php?new=1&list=<?= $L['id'] ?>" class="btn sm">Send a campaign</a><a href="wa-contacts.php" class="btn sm ghost">← Lists</a></div></div>
  <form class="inline" method="get"><input type="hidden" name="list" value="<?= $L['id'] ?>"><input name="s" value="<?= e($s) ?>" placeholder="Search number, name, hospital, city"><button class="btn sm ghost">Search</button></form>
  <div class="scroll"><table class="tbl"><tr><th>Mobile</th><th>Name</th><th>Hospital / organisation</th><th>City</th><th></th></tr>
  <?php foreach ($rows as $r): ?><tr><td><a href="whatsapp.php?to=<?= e($r['wa_id']) ?>"><?= e(wa_pretty($r['wa_id'])) ?></a> <?= $r['opted'] ? '<span class="badge red">opted out</span>' : '' ?></td><td><?= e($r['name']) ?></td><td><?= e($r['institution']) ?></td><td><?= e($r['city']) ?></td>
    <td><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="remove"><input type="hidden" name="id" value="<?= $r['id'] ?>"><input type="hidden" name="list" value="<?= $L['id'] ?>"><button class="link danger">Remove</button></form></td></tr><?php endforeach; ?>
  </table></div>
  <?php if ($total > $per): ?><div class="pager"><?php for ($i = 1; $i <= ceil($total / $per); $i++): ?><a href="?list=<?= $L['id'] ?>&p=<?= $i ?>&s=<?= urlencode($s) ?>" class="<?= $i === $pg ? 'on' : '' ?>"><?= $i ?></a><?php endfor; ?></div><?php endif; ?>
  <h3>Add a contact</h3>
  <form method="post" class="row-add"><?= csrf_field() ?><input type="hidden" name="act" value="add"><input type="hidden" name="list" value="<?= $L['id'] ?>">
    <input name="phone" placeholder="Mobile *" required><input name="name" placeholder="Name"><input name="institution" placeholder="Hospital / organisation"><input name="city" placeholder="City"><button class="btn sm">Add</button></form>
  <form method="post" onsubmit="return confirm('Delete this list and its contacts? Campaign history is kept.')" style="margin-top:16px"><?= csrf_field() ?><input type="hidden" name="act" value="delete_list"><input type="hidden" name="id" value="<?= $L['id'] ?>"><button class="btn sm ghost danger">Delete list</button></form>
</section>
<?php page_foot(); exit; endif;

/* ---- overview ---- */
$optN = (int)q('SELECT COUNT(*) FROM ' . t('wa_optouts'))->fetchColumn(); ?>
<div class="grid2">
<section class="card"><div class="card-h"><h2>WhatsApp contact lists</h2><a href="?optouts=1" class="btn sm ghost">Opt-outs (<?= $optN ?>)</a></div>
  <?php if (!$lists): ?><p class="muted">No lists yet. Upload an Excel / CSV file with mobile numbers.</p><?php else: ?>
  <div class="scroll"><table class="tbl"><tr><th>List</th><th>Contacts</th><th>Created</th><th></th></tr>
  <?php foreach ($lists as $l): ?><tr><td><a href="?list=<?= $l['id'] ?>"><?= e($l['name']) ?></a></td><td><?= number_format((int)$l['n']) ?></td><td class="muted small"><?= e(date('d M Y', strtotime($l['created_at']))) ?></td>
    <td><a href="wa-campaigns.php?new=1&list=<?= $l['id'] ?>" class="small">Send campaign</a></td></tr><?php endforeach; ?></table></div><?php endif; ?>
</section>
<div>
<section class="card"><h2>Upload Excel / CSV</h2>
  <form method="post" enctype="multipart/form-data" class="stack"><?= csrf_field() ?><input type="hidden" name="act" value="upload">
    <label>File (.xlsx or .csv)<input type="file" name="file" accept=".xlsx,.csv,.txt" required></label>
    <div class="row2"><label>New list name<input name="list_name" placeholder="e.g. Pune hospitals – Dec 2026"></label>
      <label>…or add to list<select name="list_id"><option value="0">— new list —</option><?php foreach ($lists as $l): ?><option value="<?= $l['id'] ?>"><?= e($l['name']) ?></option><?php endforeach; ?></select></label></div>
    <label class="check"><input type="checkbox" name="consent" value="1" required> These people agreed to receive WhatsApp messages from DuoBytes (Meta requires opt-in).</label>
    <p class="muted small">Columns: mobile number (required), name, hospital / organisation, city. <a href="assets/sample-wa-contacts.csv">Download a sample</a>.</p>
    <button class="btn">Upload</button></form>
</section>
<?php if ($emailLists): ?><section class="card"><h2>Use an email contact list</h2>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="act" value="from_email">
    <label>Email list<select name="email_list"><?php foreach ($emailLists as $l): ?><option value="<?= $l['id'] ?>"><?= e($l['name']) ?> – <?= (int)$l['n'] ?> with mobile</option><?php endforeach; ?></select></label>
    <p class="muted small">Copies contacts that have a phone number into a new WhatsApp list. Only use contacts who agreed to WhatsApp messages.</p>
    <button class="btn ghost">Create WhatsApp list</button></form>
</section><?php endif; ?>
</div></div>
<?php page_foot();
