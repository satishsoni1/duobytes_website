<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/wa_marketing.php';
require_login();
wa_schema();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf(); $act = $_POST['act'] ?? ''; $id = preg_replace('/\D/', '', (string)($_POST['id'] ?? ''));
    try {
        $json = (string)($_POST['json'] ?? '');
        if (in_array($act, ['create', 'update'], true) && !is_array(json_decode($json, true))) throw new RuntimeException('The Flow JSON is not valid JSON: ' . json_last_error_msg());
        if ($act === 'create') {
            $name = trim((string)$_POST['name']); if ($name === '') throw new RuntimeException('Give the Flow a name.');
            $cats = array_values(array_intersect((array)($_POST['cats'] ?? []), array_keys(WA_FLOW_CATEGORIES))) ?: ['OTHER'];
            $r = wa_flow_create($name, $cats, $json);
            $errs = wa_flow_errors($r);
            flash('Flow created as a draft.' . ($errs ? ' Fix these before publishing: ' . $errs : ' Preview it, then publish.'), $errs ? 'warn' : 'ok');
            redirect('wa-flows.php?id=' . ($r['id'] ?? ''));
        }
        if ($act === 'update') { $r = wa_flow_update_json($id, $json); $errs = wa_flow_errors($r); flash($errs ? 'Saved with errors: ' . $errs : 'Flow JSON saved.', $errs ? 'warn' : 'ok'); redirect("wa-flows.php?id=$id"); }
        if ($act === 'publish') { wa_api('POST', "$id/publish"); flash('Flow published. It can no longer be edited – clone it to make changes.'); redirect("wa-flows.php?id=$id"); }
        if ($act === 'deprecate') { wa_api('POST', "$id/deprecate"); flash('Flow deprecated – it can no longer be sent.'); redirect('wa-flows.php'); }
        if ($act === 'delete') { wa_api('DELETE', $id); flash('Draft Flow deleted.'); redirect('wa-flows.php'); }
        if ($act === 'clone') {
            $src = wa_api('GET', "$id?fields=name,categories"); $r = wa_flow_create(mb_substr($src['name'], 0, 180) . ' v' . date('dHi'), $src['categories'] ?? ['OTHER'], wa_flow_json($id));
            flash('Copy created as a draft.'); redirect('wa-flows.php?id=' . ($r['id'] ?? ''));
        }
    } catch (Throwable $e) { flash($e->getMessage(), 'err'); $_SESSION['flow_json'] = $json ?? ''; redirect('wa-flows.php' . ($id ? "?id=$id" : '?new=1')); }
}

$badge = fn($s) => '<span class="badge ' . (['PUBLISHED' => 'green', 'DRAFT' => 'amber', 'DEPRECATED' => 'grey', 'BLOCKED' => 'red', 'THROTTLED' => 'red'][$s] ?? 'grey') . '">' . e(ucfirst(strtolower($s))) . '</span>';
page_head('WhatsApp', 'whatsapp.php');
echo wa_tabs('wa-flows.php');
$keep = $_SESSION['flow_json'] ?? ''; unset($_SESSION['flow_json']);

/* ---- one flow ---- */
if (!empty($_GET['id'])):
    $id = preg_replace('/\D/', '', (string)$_GET['id']);
    try { $f = wa_api('GET', "$id?fields=id,name,status,categories,validation_errors,preview.invalidate(false)"); $json = $keep ?: wa_flow_json($id); }
    catch (Throwable $e) { echo '<div class="alert err">' . e($e->getMessage()) . '</div>'; page_foot(); exit; }
    $draft = $f['status'] === 'DRAFT'; $errs = wa_flow_errors($f); ?>
<section class="card"><div class="card-h"><h2><?= e($f['name']) ?> <?= $badge($f['status']) ?></h2>
  <div class="actions"><?php if (!empty($f['preview']['preview_url'])): ?><a class="btn sm ghost" target="_blank" rel="noopener" href="<?= e($f['preview']['preview_url']) ?>">Open preview ↗</a><?php endif; ?>
    <?php if ($draft): ?><form method="post" onsubmit="return confirm('Publish this Flow? Published Flows cannot be edited.')"><?= csrf_field() ?><input type="hidden" name="act" value="publish"><input type="hidden" name="id" value="<?= e($id) ?>"><button class="btn sm" <?= $errs ? 'disabled title="Fix the errors first"' : '' ?>>Publish</button></form>
      <form method="post" onsubmit="return confirm('Delete this draft?')"><?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= e($id) ?>"><button class="btn sm ghost danger">Delete</button></form>
    <?php else: ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="clone"><input type="hidden" name="id" value="<?= e($id) ?>"><button class="btn sm ghost">Make an editable copy</button></form>
      <?php if ($f['status'] === 'PUBLISHED'): ?><form method="post" onsubmit="return confirm('Deprecate? Templates using this Flow stop working.')"><?= csrf_field() ?><input type="hidden" name="act" value="deprecate"><input type="hidden" name="id" value="<?= e($id) ?>"><button class="btn sm ghost danger">Deprecate</button></form><?php endif; endif; ?>
    <a href="wa-flows.php" class="btn sm ghost">← All Flows</a></div></div>
  <p class="muted small">ID <?= e($id) ?> · <?= e(implode(', ', array_map(fn($c) => WA_FLOW_CATEGORIES[$c] ?? $c, $f['categories'] ?? []))) ?></p>
  <?php if ($errs): ?><div class="alert warn"><?= e($errs) ?></div><?php endif; ?>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="act" value="update"><input type="hidden" name="id" value="<?= e($id) ?>">
    <label>Flow JSON<textarea name="json" rows="24" <?= $draft ? '' : 'readonly' ?>><?= e($json) ?></textarea></label>
    <?php if ($draft): ?><div class="actions"><button class="btn">Save JSON</button><span class="muted small">Design visually in WhatsApp Manager › Flows, or edit here.</span></div><?php endif; ?>
  </form>
</section>
<?php page_foot(); exit; endif;

/* ---- list + create ---- */
$flows = []; $err = '';
try { $flows = wa_flows(); } catch (Throwable $e) { $err = $e->getMessage(); }
$sample = file_get_contents(__DIR__ . '/inc/flow-hms-demo.json'); ?>
<?php if ($err): ?><div class="alert err"><?= e($err) ?></div><?php endif; ?>
<div class="grid2">
<section class="card"><h2>WhatsApp Flows (<?= count($flows) ?>)</h2>
  <p class="muted small">Flows are forms inside WhatsApp – demo bookings, enquiries, surveys. Send them with a template that has an "Open Flow" button. Answers arrive in the Inbox.</p>
  <div class="scroll"><table class="tbl"><tr><th>Name</th><th>Status</th><th>Category</th></tr>
  <?php foreach ($flows as $f): ?><tr><td><a href="?id=<?= e($f['id']) ?>"><?= e($f['name']) ?></a></td><td><?= $badge($f['status']) ?></td><td class="small"><?= e(implode(', ', array_map(fn($c) => WA_FLOW_CATEGORIES[$c] ?? $c, $f['categories'] ?? []))) ?></td></tr><?php endforeach; ?>
  </table></div>
</section>
<section class="card"><h2>New Flow</h2>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="act" value="create">
    <label>Name<input name="name" value="HMS demo booking" required></label>
    <fieldset><legend>Categories</legend><?php foreach (WA_FLOW_CATEGORIES as $k => $l): ?><label class="check"><input type="checkbox" name="cats[]" value="<?= $k ?>" <?= in_array($k, ['LEAD_GENERATION', 'APPOINTMENT_BOOKING'], true) ? 'checked' : '' ?>> <?= $l ?></label><?php endforeach; ?></fieldset>
    <label>Flow JSON <small class="muted">(pre-filled: ABDM &amp; PM-JAY demo booking form)</small><textarea name="json" rows="14"><?= e($keep ?: $sample) ?></textarea></label>
    <button class="btn">Create draft</button></form>
</section>
</div>
<?php page_foot();
