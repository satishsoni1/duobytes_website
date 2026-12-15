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
    $('#wa').classList.add('open');
    cur = id; lastId = 0; lastDay = ''; $('#waMsgs').innerHTML = '<p class="muted small wa-empty">Loading…</p>';
    history.replaceState(null, '', '?to=' + id); renderChats(); await loadThread(true); loadChats();
  };

  $('#waChats').addEventListener('click', e => { const a = e.target.closest('.wa-chat'); if (a) open(a.dataset.id); });
  $('#waBack').addEventListener('click', () => { $('#wa').classList.remove('open'); cur = null; history.replaceState(null, '', location.pathname); renderChats(); });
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
  $('#waText').addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey && !matchMedia('(pointer:coarse)').matches) { e.preventDefault(); send(); } });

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

/* ---------- WhatsApp helpers ---------- */
const waEsc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const waFmt = s => waEsc(s).replace(/\*([^*\n]+)\*/g, '<b>$1</b>').replace(/_([^_\n]+)_/g, '<i>$1</i>').replace(/~([^~\n]+)~/g, '<s>$1</s>').replace(/\n/g, '<br>');
const waVars = s => Math.max(0, ...[...String(s).matchAll(/\{\{(\d+)\}\}/g)].map(m => +m[1]));
const waSub = (s, vals) => String(s).replace(/\{\{(\d+)\}\}/g, (m, n) => vals[n - 1] || m);
const SAMPLE_ROW = { name: 'Dr. Mehta', institution: 'City Care Hospital', city: 'Pune', phone: '+91 98123 45678' };
function waBubble(o) {
  let h = '';
  if (o.header) h += `<div class="wa-h">${o.headerMedia ? `<div class="wa-media">${waEsc(o.header)}</div>` : '<b>' + waEsc(o.header) + '</b>'}</div>`;
  h += `<div>${waFmt(o.body || '')}</div>`;
  if (o.footer) h += `<small class="wa-f">${waEsc(o.footer)}</small>`;
  if (o.buttons?.length) h += '<div class="wa-btns">' + o.buttons.map(b => `<span>${waEsc(b)}</span>`).join('') + '</div>';
  return h;
}

/* ---------- WhatsApp: template builder ---------- */
if ($('#tplForm')) {
  const ht = $('#tHt'), rows = [...document.querySelectorAll('.btn-row')];
  const exVals = Object.assign({}, window.WA_OLD_EX || {});
  const icon = { FLOW: '📋 ', URL: '↗ ', PHONE_NUMBER: '📞 ', QUICK_REPLY: '↩ ' };
  const sync = () => {
    const t = ht.value;
    document.querySelector('.h-text').hidden = t !== 'TEXT';
    document.querySelector('.h-file').hidden = !['IMAGE', 'VIDEO', 'DOCUMENT'].includes(t);
    $('#tHfile').accept = { IMAGE: 'image/jpeg,image/png', VIDEO: 'video/mp4', DOCUMENT: 'application/pdf' }[t] || '';
    // example inputs for {{n}}
    document.querySelectorAll('#tEx input').forEach(i => exVals[i.dataset.n] = i.value);
    const n = waVars($('#tBody').value);
    const used = new Set([...$('#tBody').value.matchAll(/\{\{(\d+)\}\}/g)].map(m => +m[1]));
    $('#tEx').innerHTML = Array.from({ length: n }, (_, i) => `<label>Example for {{${i + 1}}}${used.has(i + 1) ? '' : ` <small style="color:#b42318">– {{${i + 1}}} is not in the body: renumber the variables 1, 2, 3 … with no gaps</small>`}<input name="ex[${i + 1}]" data-n="${i + 1}" value="${waEsc(exVals[i + 1] || '')}" required></label>`).join('');
    rows.forEach(r => {
      const ty = r.querySelector('.bType').value;
      r.querySelector('.bVal').hidden = !['URL', 'PHONE_NUMBER'].includes(ty);
      r.querySelector('.bVal').placeholder = ty === 'PHONE_NUMBER' ? '+91 99228 02400' : 'https://www.duobytes.in/hms/';
      r.querySelector('.bFlow').hidden = ty !== 'FLOW';
      r.querySelector('.bText').hidden = !ty;
    });
    preview();
  };
  const preview = () => {
    const ex = [...document.querySelectorAll('#tEx input')].map(i => i.value);
    $('#tPrev').innerHTML = waBubble({
      header: ht.value === 'TEXT' ? $('#tHtext').value : (ht.value !== 'NONE' ? `[${ht.value.toLowerCase()}]` : ''), headerMedia: !['TEXT', 'NONE'].includes(ht.value),
      body: waSub($('#tBody').value, ex) || 'Your message…', footer: $('#tFoot').value,
      buttons: rows.map(r => r.querySelector('.bType').value ? icon[r.querySelector('.bType').value] + (r.querySelector('.bText').value || 'Button') : '').filter(Boolean)
    });
  };
  $('#tplForm').addEventListener('input', e => { if (e.target.id === 'tBody') return sync(); preview(); });
  $('#tplForm').addEventListener('change', sync);
  $('#tplSample').addEventListener('click', () => {
    $('#tName').value = 'hms_abdm_pmjay_demo'; $('#tCat').value = 'MARKETING'; $('#tLang').value = 'en';
    ht.value = 'TEXT'; $('#tHtext').value = 'ABDM & PM-JAY ready HMS';
    $('#tBody').value = 'Hello {{1}},\n\nIs *{{2}}* ready for ABDM and PM-JAY?\n\nDuoBytes HMS gives your hospital:\n✅ ABHA registration with Scan & Share\n✅ Health records shared with patient consent (ABDM M1–M3)\n✅ PM-JAY pre-auth to claim payment, including NHCX\n✅ OPD, IPD, billing, pharmacy and lab on one system\n\nBook a free 30-minute demo – we will show it on your own departments and packages.';
    $('#tFoot').value = 'DuoBytes Technologies · Reply STOP to unsubscribe';
    exVals[1] = 'Dr. Mehta'; exVals[2] = 'City Care Hospital';
    const flow = (window.WA_FLOWS || [])[0];
    const set = (i, ty, text, val) => { const r = rows[i]; r.querySelector('.bType').value = ty; r.querySelector('.bText').value = text; r.querySelector('.bVal').value = val || ''; if (ty === 'FLOW') r.querySelector('.bFlow').value = flow.id; };
    if (flow) { set(0, 'FLOW', 'Book free demo'); set(1, 'URL', 'Visit website', 'https://www.duobytes.in/hms/'); }
    else { set(0, 'URL', 'Book free demo', 'https://www.duobytes.in/hms/#demo'); set(1, 'PHONE_NUMBER', 'Call us', '+91 99228 02400'); }
    set(2, '', '', '');
    sync();
  });
  sync();
}

/* ---------- WhatsApp: new campaign ---------- */
if ($('#campForm')) {
  const tpls = window.WA_TPLS || {}, old = window.WA_MAP_OLD || {};
  const FIELDS = [['name', 'Contact name'], ['institution', 'Hospital / organisation'], ['city', 'City'], ['phone', 'Mobile number'], ['text', 'Fixed text']];
  const guess = i => [{ src: 'name', text: 'Sir/Madam' }, { src: 'institution', text: 'your hospital' }][i] || { src: 'text', text: '' };
  const row = (key, i, label, def) => {
    const o = (key === 'url' ? old.url : old[key]?.[i]) || def;
    const nm = key === 'url' ? 'map[url]' : `map[${key}][${i}]`;
    return `<div class="map-row"><span>${label}</span><select name="${nm}[src]">${FIELDS.map(([v, l]) => `<option value="${v}" ${o.src === v ? 'selected' : ''}>${l}</option>`).join('')}</select>
      <input name="${nm}[text]" value="${waEsc(o.text || '')}" placeholder="${o.src === 'text' ? 'Text' : 'If empty, use…'}"></div>`;
  };
  const build = () => {
    const t = tpls[$('#cTpl').value];
    $('#cMedia').hidden = !t?.media_header; if (t?.media_header) $('#cMediaType').textContent = t.header.toLowerCase();
    let h = '';
    if (t) {
      for (let i = 0; i < t.header_vars; i++) h += row('header', i, `Header {{${i + 1}}}`, { src: 'text', text: '' });
      for (let i = 0; i < t.vars; i++) h += row('body', i, `{{${i + 1}}}`, guess(i));
      if (t.buttons.some(b => b.type === 'URL' && b.url_var)) h += row('url', 0, 'Link end', { src: 'text', text: '' });
      if (h) h = '<p class="small"><b>Fill the variables</b> <span class="muted">– from each contact, with a fallback if their field is empty</span></p>' + h;
    }
    $('#cMap').innerHTML = h; preview();
  };
  const val = (key, i) => {
    const s = document.querySelector(`[name="map[${key}][${i}][src]"]`)?.value, x = document.querySelector(`[name="map[${key}][${i}][text]"]`)?.value || '';
    return s === 'text' ? x : (SAMPLE_ROW[s] || x);
  };
  const preview = () => {
    const t = tpls[$('#cTpl').value];
    if (!t) { $('#cPrev').innerHTML = '<span class="muted">Choose a template</span>'; return; }
    const hv = Array.from({ length: t.header_vars }, (_, i) => val('header', i)), bv = Array.from({ length: t.vars }, (_, i) => val('body', i));
    $('#cPrev').innerHTML = waBubble({ header: t.header === 'TEXT' ? waSub(t.header_text, hv) : (t.media_header ? `[${t.header.toLowerCase()}]` : ''), headerMedia: t.media_header,
      body: waSub(t.body, bv), footer: t.footer, buttons: t.buttons.map(b => b.text) });
  };
  $('#cTpl').addEventListener('change', build);
  $('#campForm').addEventListener('input', preview); $('#campForm').addEventListener('change', e => { if (e.target.id !== 'cTpl') preview(); });
  $('#cTest').addEventListener('click', () => { if (!$('#cTestTo').value.trim()) return alert('Enter your mobile number for the test.'); $('#campAct').value = 'test'; $('#campForm').requestSubmit(); });
  $('#cGo').addEventListener('click', e => {
    $('#campAct').value = 'create';
    const later = document.querySelector('[name=when][value=later]').checked;
    if (!confirm(later ? 'Schedule this campaign?' : 'Start sending this campaign now to everyone in the list?')) e.preventDefault();
  });
  build();
}

/* ---------- WhatsApp: campaign runner ---------- */
if ($('#waRun')) {
  const box = $('#waRun'), id = +box.dataset.id;
  const put = r => {
    document.querySelectorAll('#waRun [data-k]').forEach(el => { if (r[el.dataset.k] !== undefined) el.textContent = Number(r[el.dataset.k]).toLocaleString('en-IN'); });
    if (r.total) $('#cBar').style.width = Math.round(100 * (r.total - r.queued) / r.total) + '%';
    $('#cNote').textContent = r.note || r.error || '';
    for (const [k, num, msg] of r.log || []) $('#cLog').insertAdjacentHTML('afterbegin', `<div class="${k === 'ok' ? 'ok-t' : k === 'err' ? 'err-t' : ''}">${k === 'ok' ? '✓' : k === 'err' ? '✕' : '–'} +${waEsc(num)} ${waEsc(msg)}</div>`);
  };
  (async () => {
    if (box.dataset.status !== 'running') return;
    while (true) {
      if (document.hidden) { await sleep(3000); continue; }
      const r = await api({ act: 'wa_tick', id }); put(r);
      if (r.error) { await sleep(15000); continue; }
      if (r.status !== 'running') { await sleep(1200); location.reload(); return; }
      await sleep(r.note ? 60000 : (r.log?.length ? 300 : 5000));
    }
  })();
}
