<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/wa_marketing.php';
require_login();
wa_schema();
page_head('WhatsApp', 'whatsapp.php');
echo wa_tabs('whatsapp.php');
if (!wa_configured()): ?>
<div class="alert warn">WhatsApp is not connected yet. <a href="settings.php">Add the Phone number ID and access token in Settings</a>.</div>
<?php else: $hook = json_decode((string)setting('wa_hook_last'), true);
  if (!$hook || !str_starts_with((string)$hook['result'], 'OK')): ?>
<div class="alert warn"><b>Incoming messages and delivery ticks are not reaching this portal yet.</b>
  <?= $hook ? 'Last call from Meta: ' . e(date('d M, h:i A', strtotime($hook['at']))) . ' – ' . e($hook['result']) . '.' : 'Meta has never called the webhook.' ?>
  Go to <a href="settings.php">Settings › WhatsApp › Test connection</a> – it checks and fixes the app subscription and tells you what is missing.</div>
<?php endif; endif; ?>
<div class="wa" id="wa" data-open="<?= e(wa_norm((string)($_GET['to'] ?? ''))) ?>">
  <aside class="wa-list card">
    <div class="wa-new"><input id="waSearch" placeholder="Search or new number (98XXXXXXXX)"><button class="btn sm" id="waNew">New chat</button></div>
    <div id="waChats" class="wa-chats"><p class="muted small">Loading…</p></div>
  </aside>
  <section class="wa-thread card">
    <div class="wa-head"><button type="button" class="wa-back" id="waBack" aria-label="Back to chats">←</button><div class="wa-who"><b id="waName">Select a chat</b><span id="waNum" class="muted small"></span></div><span id="waWin" class="badge grey" hidden></span></div>
    <div class="wa-msgs" id="waMsgs"><p class="muted small wa-empty">Messages from customers to +91 99228 02400 appear here.</p></div>
    <form class="wa-compose" id="waForm" hidden>
      <textarea id="waText" rows="2" placeholder="Type a reply…"></textarea>
      <button class="btn" id="waSend">Send</button>
    </form>
    <div class="wa-tpl" id="waTpl" hidden>
      <p class="small warn-t" id="waTplNote">The 24-hour reply window is closed. WhatsApp only allows an approved template to start or restart a chat.</p>
      <div class="inline"><select id="tplSel"><option value="">Choose an approved template…</option></select><button class="btn ghost sm" type="button" id="tplLoad">Reload</button></div>
      <p class="small muted" id="tplBody"></p>
      <div id="tplVars" class="stack"></div>
      <div class="actions"><button class="btn" type="button" id="tplSend" disabled>Send template</button><span class="small" id="tplMsg"></span></div>
    </div>
  </section>
</div>
<?php page_foot();
