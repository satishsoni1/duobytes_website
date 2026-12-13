/* DuoBytes Admin UI */
const CSRF = document.querySelector('meta[name=csrf]')?.content || '';
const $ = s => document.querySelector(s);
async function api(data) {
  const r = await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF }, body: JSON.stringify(data) });
  if (r.status === 401) { location.href = 'login.php?expired=1'; throw new Error('Logged out'); }
  return r.json();
}
const sleep = ms => new Promise(r => setTimeout(r, ms));

/* ---------- Template / campaign editor: live preview + test send ---------- */
if ($('#prev')) {
  let t;
  const refresh = async () => {
    const res = await api({ act: 'preview', subject: $('#subj').value, html: $('#html').value, campaign: window.CAMPAIGN_ID || 0 });
    if (res.error) return;
    $('#subjPrev').textContent = res.subject;
    $('#prev').srcdoc = res.html;
  };
  ['#subj', '#html'].forEach(s => $(s).addEventListener('input', () => { clearTimeout(t); t = setTimeout(refresh, 500); }));
  refresh();
  $('#testForm')?.addEventListener('submit', async e => {
    e.preventDefault(); const m = $('#testMsg'); m.className = 'small'; m.textContent = 'Sending…';
    const res = await api({ act: 'send_test', to: $('#testTo').value, subject: $('#subj').value, html: $('#html').value });
    m.className = 'small ' + (res.error ? 'err-t' : 'ok-t'); m.textContent = res.error || res.msg;
  });
}

/* ---------- Settings: test SMTP ---------- */
$('#testSmtp')?.addEventListener('click', async () => {
  const m = $('#smtpMsg'); m.className = 'small'; m.textContent = 'Connecting… (save settings first if you changed them)';
  const res = await api({ act: 'test_smtp' });
  m.className = 'small ' + (res.error ? 'err-t' : 'ok-t'); m.textContent = res.error || res.msg;
});

/* ---------- Campaign runner ---------- */
const run = $('#run');
if (run) {
  const id = +run.dataset.id, dmin = +run.dataset.dmin, dmax = +run.dataset.dmax;
  let running = false, timer = null;
  const badge = s => ({ draft: 'grey', running: 'blue', paused: 'amber', completed: 'green' }[s] || 'grey');
  const msg = (t, cls = '') => { const m = $('#runMsg'); m.className = 'small ' + cls; m.textContent = t; };
  const log = (t, cls = '') => { const d = document.createElement('div'); d.className = cls; d.textContent = new Date().toLocaleTimeString() + '  ' + t; $('#log').prepend(d); };
  const paint = s => {
    if (!s || s.total === undefined) return;
    document.querySelectorAll('#kv b').forEach(b => b.textContent = s[b.dataset.k] ?? b.textContent);
    $('#barFill').style.width = (s.total ? Math.round((s.sent + s.failed + s.skipped) * 100 / s.total) : 0) + '%';
    $('#status').innerHTML = `<span class="badge ${badge(s.status)}">${s.status[0].toUpperCase() + s.status.slice(1)}</span>`;
    const q = document.querySelector('.quota b'); if (q && s.today !== undefined) q.textContent = s.today;
  };
  const stop = (text, cls) => { running = false; clearTimeout(timer); msg(text, cls); $('#btnStart').disabled = false; $('#btnStart').textContent = 'Resume sending'; window.onbeforeunload = null; };

  async function loop() {
    if (!running) return;
    let res;
    try { res = await api({ act: 'send_next', id }); } catch (e) { log('Network error – retrying in 30s', 'err-t'); timer = setTimeout(loop, 30000); return; }
    if (res.error && !res.last) { stop(res.error, 'err-t'); return; }
    paint(res);
    if (res.last) log(`${res.last.status.toUpperCase()}  ${res.last.email}${res.last.error ? ' – ' + res.last.error : ''}`, res.last.status === 'sent' ? 'ok-t' : res.last.status === 'failed' ? 'err-t' : '');
    if (res.stopped) {
      if (res.stopped === 'completed') { stop('✔ Campaign completed.', 'ok-t'); $('#btnStart').disabled = true; $('#btnStart').textContent = 'Completed'; }
      else if (res.stopped === 'limit') stop(`Daily limit reached (${res.today}/${res.limit}). Paused – press Resume tomorrow.`, 'warn-t');
      else if (res.stopped === 'error') stop('Paused because of an account/SMTP problem: ' + res.error, 'err-t');
      else stop('Paused.', '');
      return;
    }
    const wait = (dmin + Math.random() * (dmax - dmin)) * 1000;
    msg(`Sending… next email in ${Math.round(wait / 1000)}s. Keep this tab open. (${res.queued} left, ${res.today}/${res.limit} today)`);
    timer = setTimeout(loop, wait);
  }

  $('#btnStart').addEventListener('click', async () => {
    if (!confirm('Start sending this campaign now?')) return;
    const res = await api({ act: 'start', id });
    if (res.error) { msg(res.error, 'err-t'); return; }
    paint(res); running = true; $('#btnStart').disabled = true; $('#btnStart').textContent = 'Sending…';
    window.onbeforeunload = () => 'Sending is in progress. Leaving will pause it.';
    log('Started'); loop();
  });
  $('#btnPause').addEventListener('click', async () => {
    running = false; clearTimeout(timer);
    paint(await api({ act: 'pause', id })); stop('Paused. Press Resume to continue – already-sent contacts will not get it again.');
    log('Paused');
  });
  // if page reloaded while campaign marked running, show it as paused-able
  setInterval(async () => { if (!running) paint(await api({ act: 'stats', id })); }, 30000);
}

/* ---------- Settings: test WhatsApp ---------- */
$('#testWa')?.addEventListener('click', async () => {
  const m = $('#waMsg'); m.className = 'small'; m.textContent = 'Checking… (save first if you changed anything)';
  const res = await api({ act: 'wa_test' });
  m.className = 'small ' + (res.error ? 'err-t' : 'ok-t'); m.textContent = res.error || res.msg;
});

/* ---------- WhatsApp inbox ---------- */
if ($('#wa')) {
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const tick = { sent: '✓', delivered: '✓✓', read: '✓✓ read', failed: '✕ failed', received: '' };
  let cur = null, lastId = 0, chats = [], templates = null, lastDay = '';
  const fmtT = d => d.slice(11, 16), fmtD = d => new Date(d.replace(' ', 'T')).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });

  const renderChats = () => {
    const f = $('#waSearch').value.trim().toLowerCase().replace(/\s+/g, '');
    const list = chats.filter(c => !f || (c.name || '').toLowerCase().includes(f) || c.wa_id.includes(f.replace(/\D/g, '') || '~'));
    $('#waChats').innerHTML = list.length ? list.map(c => `<a class="wa-chat ${c.wa_id === cur ? 'on' : ''}" data-id="${c.wa_id}">
      <b>${esc(c.name || c.pretty)} <small>${c.last_at ? fmtT(c.last_at) : ''}</small></b>
      <p>${c.name ? esc(c.pretty) + ' · ' : ''}${esc(c.last_text)}${+c.unread ? `<span class="n">${c.unread}</span>` : ''}</p></a>`).join('')
      : '<p class="muted small" style="padding:14px">No chats yet. Type a number above and press New chat.</p>';
  };
  const loadChats = async () => { const r = await api({ act: 'wa_chats' }); if (!r.error) { chats = r.chats; renderChats(); } };

  const addMsgs = msgs => {
    const box = $('#waMsgs'); if (!lastId) box.innerHTML = '';
    const atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 60;
    for (const m of msgs) {
      const day = m.created_at.slice(0, 10);
      if (day !== lastDay) { box.insertAdjacentHTML('beforeend', `<div class="wa-day">${fmtD(m.created_at)}</div>`); lastDay = day; }
      box.insertAdjacentHTML('beforeend', `<div class="wa-m ${m.dir} ${m.type === 'template' ? 't' : ''}" id="m${m.id}">${esc(m.body)}<small class="${m.status === 'failed' ? 'err-t' : ''}" title="${esc(m.error)}">${fmtT(m.created_at)} ${m.dir === 'out' ? tick[m.status] || '' : ''}</small></div>`);
      lastId = Math.max(lastId, +m.id);
    }
    if (!box.children.length) box.innerHTML = '<p class="muted small wa-empty">No messages yet. Start with an approved template.</p>';
    if (atBottom || msgs.length) box.scrollTop = box.scrollHeight;
  };
  const setWindow = secs => {
    const w = $('#waWin'); w.hidden = false;
    if (secs > 0) { w.className = 'badge green'; w.textContent = `Reply window: ${Math.floor(secs / 3600)}h ${Math.floor(secs % 3600 / 60)}m left`; }
    else { w.className = 'badge amber'; w.textContent = 'Template only'; }
    $('#waForm').hidden = secs <= 0; $('#waTpl').hidden = secs > 0;
    if (secs <= 0 && !templates) loadTemplates();
  };
  const loadThread = async (first = false) => {
    if (!cur) return;
    const r = await api({ act: 'wa_thread', wa_id: cur, after: lastId, read: 1 });
    if (r.error) return;
    if (first) { $('#waName').textContent = r.name || r.pretty; $('#waNum').textContent = r.name ? r.pretty : ''; }
    addMsgs(r.messages);
    for (const s of r.statuses) { const el = document.querySelector(`#m${s.id} small`); if (el) { el.textContent = el.textContent.slice(0, 5) + ' ' + (tick[s.status] || ''); el.title = s.error || ''; el.className = s.status === 'failed' ? 'err-t' : ''; } }
    setWindow(r.window);
  };
  const open = async id => {
    cur = id; lastId = 0; lastDay = ''; $('#waMsgs').innerHTML = '<p class="muted small wa-empty">Loading…</p>';
    history.replaceState(null, '', '?to=' + id); renderChats(); await loadThread(true); loadChats();
  };

  $('#waChats').addEventListener('click', e => { const a = e.target.closest('.wa-chat'); if (a) open(a.dataset.id); });
  $('#waSearch').addEventListener('input', renderChats);
  $('#waNew').addEventListener('click', () => {
    let d = $('#waSearch').value.replace(/\D/g, ''); if (d.length === 11 && d[0] === '0') d = d.slice(1); if (d.length === 10) d = '91' + d;
    if (d.length < 11 || d.length > 15) return alert('Enter a mobile number, e.g. 98XXXXXXXX (India) or with country code.');
    $('#waSearch').value = ''; open(d);
  });

  const send = async () => {
    const t = $('#waText').value.trim(); if (!t || !cur) return;
    $('#waSend').disabled = true;
    const r = await api({ act: 'wa_send', wa_id: cur, text: t });
    $('#waSend').disabled = false;
    if (r.error) return alert(r.error);
    $('#waText').value = ''; loadThread(); loadChats();
  };
  $('#waForm').addEventListener('submit', e => { e.preventDefault(); send(); });
  $('#waText').addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); } });

  /* templates */
  async function loadTemplates() {
    $('#tplMsg').textContent = 'Loading templates…';
    const r = await api({ act: 'wa_templates' });
    $('#tplMsg').className = 'small ' + (r.error ? 'err-t' : ''); $('#tplMsg').textContent = r.error || '';
    templates = r.templates || [];
    $('#tplSel').innerHTML = '<option value="">Choose an approved template…</option>' + templates.map((t, i) =>
      `<option value="${i}" ${t.media_header ? 'disabled' : ''}>${esc(t.name)} (${esc(t.lang)}, ${esc(t.category.toLowerCase())})${t.media_header ? ' – has media header, not supported here' : ''}</option>`).join('');
  }
  $('#tplLoad').addEventListener('click', loadTemplates);
  const tplPreview = () => {
    const t = templates?.[$('#tplSel').value]; if (!t) return '';
    return t.body.replace(/\{\{(\d+)\}\}/g, (_, n) => document.querySelector(`#tv${n}`)?.value || `{{${n}}}`);
  };
  $('#tplSel').addEventListener('change', () => {
    const t = templates?.[$('#tplSel').value];
    $('#tplVars').innerHTML = t ? Array.from({ length: t.vars }, (_, i) => `<label>Variable {{${i + 1}}}<input id="tv${i + 1}" required></label>`).join('') : '';
    $('#tplBody').textContent = t ? t.body : ''; $('#tplSend').disabled = !t;
  });
  $('#tplVars').addEventListener('input', () => { $('#tplBody').textContent = tplPreview(); });
  $('#tplSend').addEventListener('click', async () => {
    const t = templates?.[$('#tplSel').value]; if (!t || !cur) return;
    const params = Array.from({ length: t.vars }, (_, i) => document.querySelector(`#tv${i + 1}`).value.trim());
    if (params.some(p => !p)) return alert('Fill every template variable.');
    $('#tplSend').disabled = true; $('#tplMsg').textContent = 'Sending…';
    const r = await api({ act: 'wa_send_template', wa_id: cur, name: t.name, lang: t.lang, params, preview: tplPreview() });
    $('#tplSend').disabled = false;
    $('#tplMsg').className = 'small ' + (r.error ? 'err-t' : 'ok-t'); $('#tplMsg').textContent = r.error || 'Sent.';
    if (!r.error) { loadThread(); loadChats(); }
  });

  loadChats().then(() => { const o = $('#wa').dataset.open; if (o) open(o); });
  setInterval(() => { if (!document.hidden) { loadChats(); loadThread(); } }, 5000);
}
