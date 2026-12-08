<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Office Assistant (test chat)</title>
<style>
  :root { --bg: #efeae2; --head: #075e54; --me: #d9fdd3; --them: #ffffff; --text: #111b21; --muted: #667781; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 15px/1.4 system-ui, "Segoe UI", sans-serif; color: var(--text); background: #d1d7db; }
  .app { max-width: 820px; height: 100vh; margin: 0 auto; display: flex; flex-direction: column; background: var(--bg); }
  header { background: var(--head); color: #fff; padding: 12px 16px; display: flex; align-items: center; gap: 12px; }
  header .who { flex: 1; }
  header .name { font-weight: 600; }
  header .status { font-size: 13px; opacity: .85; min-height: 1em; }
  header select { max-width: 230px; background: transparent; color: #fff; border: 1px solid rgba(255,255,255,.5); border-radius: 6px; padding: 5px 6px; font: inherit; font-size: 13px; }
  header select option { color: #111b21; }
  #past { background: #dbeafe; color: #1e3a8a; font-size: 13px; padding: 6px 16px; }
  #past[hidden] { display: none; }
  #past a { color: inherit; font-weight: 600; }
  header button { background: transparent; color: #fff; border: 1px solid rgba(255,255,255,.5); border-radius: 6px; padding: 5px 10px; cursor: pointer; }
  .note { background: #fff3c4; color: #5c4b00; font-size: 13px; padding: 6px 16px; }
  #log { flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 6px; }
  .msg { max-width: 80%; padding: 7px 10px 18px; border-radius: 8px; position: relative; white-space: pre-wrap; word-wrap: break-word; box-shadow: 0 1px .5px rgba(0,0,0,.13); }
  .in { align-self: flex-end; background: var(--me); }
  .out { align-self: flex-start; background: var(--them); }
  .time { position: absolute; right: 8px; bottom: 3px; font-size: 11px; color: var(--muted); }
  form { display: flex; gap: 8px; padding: 10px 12px; background: #f0f2f5; }
  textarea { flex: 1; resize: none; border: 0; border-radius: 8px; padding: 10px; font: inherit; min-height: 44px; max-height: 160px; }
  form button { border: 0; border-radius: 22px; padding: 0 18px; background: var(--head); color: #fff; font-weight: 600; cursor: pointer; }
  form button:disabled { opacity: .5; cursor: default; }
  form .attach { background: transparent; color: var(--muted); font-size: 22px; padding: 0 6px; }
  #files { display: none; }
  #chosen { font-size: 13px; color: var(--muted); padding: 0 16px 6px; background: #f0f2f5; }
  #chosen:empty { display: none; }
  #runs { background: #f0f2f5; }
  #runs:empty { display: none; }
  .run { font-size: 13px; color: #1f2937; padding: 6px 16px; border-top: 1px solid #dfe3e8; }
  .run .bar { height: 6px; background: #d9dde3; border-radius: 3px; margin-top: 4px; overflow: hidden; }
  .run .bar div { height: 6px; background: #16a34a; transition: width .5s; }
  .run.stalled { color: #b91c1c; }
  .run.stalled .bar div { background: #b91c1c; }
  .files { margin-top: 6px; display: flex; flex-direction: column; gap: 4px; }
  .files a { display: block; background: rgba(0,0,0,.05); border-radius: 6px; padding: 6px 8px; color: #027eb5; text-decoration: none; white-space: normal; }
  .files a:hover { text-decoration: underline; }
  .files .row { display: flex; gap: 4px; }
  .files .row a:first-child { flex: 1; }
  .files details .row { margin-top: 4px; }
  .files summary { cursor: pointer; color: #027eb5; padding: 4px 2px; }
</style>
</head>
<body>
<div class="app">
  <header>
    <div class="who">
      <div class="name">Office Assistant</div>
      <div class="status" id="status"></div>
    </div>
    <a href="/dashboard" style="color:#fff;font-size:13px;margin-right:4px">Dashboard</a>
    <select id="chats" title="Earlier chats are kept; choose one to read it"></select>
    <button type="button" id="copy" title="Copy this chat as text">Copy</button>
    <button type="button" id="reset" title="Start a new conversation; this one is kept">New chat</button>
  </header>
  <div class="note">Test chat standing in for WhatsApp. Messages go to Claude and the ComSec worker on this PC.</div>
  <div id="past" hidden>You are reading an earlier chat. It cannot be continued. <a href="#" id="back">Back to the current chat</a></div>
  <div id="log" aria-live="polite"></div>
  <div id="runs"></div>
  <div id="chosen"></div>
  <form id="form">
    <button type="button" class="attach" id="attach" title="Attach photos or PDFs">&#128206;</button>
    <input type="file" id="files" multiple accept="image/jpeg,image/png,image/gif,image/webp,application/pdf,.docx,.doc">
    <textarea id="body" placeholder="Type a message" rows="1"></textarea>
    <button id="send" type="submit">Send</button>
  </form>
</div>
<script>
const log = document.getElementById('log');
const statusEl = document.getElementById('status');
const body = document.getElementById('body');
const files = document.getElementById('files');
const chosen = document.getElementById('chosen');
const csrf = document.querySelector('meta[name="csrf-token"]').content;
let lastId = 0, conversation = null;
// The earlier chat being read, or null for the current one.
let viewing = null;
const chats = document.getElementById('chats');

async function loadChats() {
  try {
    const data = await (await fetch('/chat/history', {headers: {Accept: 'application/json'}})).json();
    chats.innerHTML = '';
    data.chats.forEach(c => {
      const option = document.createElement('option');
      option.value = c.current ? '' : c.id;
      option.textContent = (c.current ? 'Current chat' : c.started) + (c.first ? ': ' + c.first : '') + ' (' + c.messages + ')';
      chats.appendChild(option);
    });
    chats.value = viewing === null ? '' : viewing;
  } catch (e) {}
}

function show(id) {
  viewing = id;
  log.innerHTML = ''; lastId = 0; conversation = null;
  document.getElementById('past').hidden = viewing === null;
  document.getElementById('form').style.display = viewing === null ? '' : 'none';
  chats.value = viewing === null ? '' : viewing;
  poll();
}

chats.addEventListener('change', () => show(chats.value === '' ? null : chats.value));
document.getElementById('back').addEventListener('click', e => { e.preventDefault(); show(null); });
document.getElementById('copy').addEventListener('click', async () => {
  // The chat as plain text, to paste when reporting what the assistant did.
  const text = [...log.querySelectorAll('.msg')].map(m => (m.classList.contains('in') ? 'Staff' : 'Assistant') + ' (' + m.dataset.at + '):\n' + m.dataset.body
    + (m.dataset.files ? '\n[' + m.dataset.files + ']' : '')).join('\n\n');
  try { await navigator.clipboard.writeText(text); document.getElementById('copy').textContent = 'Copied'; }
  catch (e) { prompt('Copy the chat:', text); }
  setTimeout(() => { document.getElementById('copy').textContent = 'Copy'; }, 1500);
});

function bold(text) {
  // WhatsApp-style *bold*, after escaping HTML.
  const escaped = text.replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  return escaped.replace(/\*([^*\n]+)\*/g, '<b>$1</b>');
}

function add(m) {
  const div = document.createElement('div');
  div.className = 'msg ' + m.direction;
  const time = new Date(m.created_at).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
  div.innerHTML = bold(m.body) + '<span class="time">' + time + '</span>';
  div.dataset.body = m.body;
  div.dataset.at = new Date(m.created_at).toLocaleString([], {day: 'numeric', month: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit'});
  div.dataset.files = [...(m.attachments || []).map(a => a.name), ...(m.document ? [m.document.title] : []), ...(m.bundle ? [m.bundle.title] : [])].join('; ');
  // Each row is one or more links side by side: [[url, label], ...].
  const rows = [];
  (m.attachments || []).forEach(a => rows.push([[a.url, '\u{1F4CE} ' + a.name]]));
  if (m.document) {
    rows.push([[m.document.pdf, '\u{1F4C4} Open PDF']]);
    rows.push([[m.document.docx, '\u{1F4DD} Download Word file']]);
  }
  if (m.bundle) {
    rows.push([[m.bundle.pdf, '\u{1F4DA} All PDFs in one file (to check and print)']]);
    rows.push([[m.bundle.zip, '\u{1F5C2}\u{FE0F} All Word files (zip, to edit)']]);
  }
  const addRows = (box, rows) => rows.forEach(row => {
    const line = document.createElement('div');
    line.className = 'row';
    row.forEach(([url, label]) => {
      const a = document.createElement('a');
      a.href = url; a.target = '_blank'; a.rel = 'noopener'; a.textContent = label;
      line.appendChild(a);
    });
    box.appendChild(line);
  });
  if (rows.length) {
    const box = document.createElement('div');
    box.className = 'files';
    addRows(box, rows);
    // A set's own files, folded away: the two links above are what is usually needed.
    if (m.bundle && m.bundle.documents.length) {
      const more = document.createElement('details');
      const summary = document.createElement('summary');
      summary.textContent = 'Show the ' + m.bundle.documents.length + ' files';
      more.appendChild(summary);
      addRows(more, m.bundle.documents.map(d => [[d.pdf, '\u{1F4C4} ' + d.title + (d.copy ? ' (' + d.copy + ')' : '')], [d.docx, '\u{1F4DD} Word']]));
      box.appendChild(more);
    }
    div.insertBefore(box, div.querySelector('.time'));
  }
  log.appendChild(div);
  log.scrollTop = log.scrollHeight;
}

// A bar for each form run under way: its step and how far it is.
function showRuns(runs) {
  const box = document.getElementById('runs');
  box.innerHTML = '';
  runs.forEach(run => {
    const div = document.createElement('div');
    div.className = 'run' + (run.stalled ? ' stalled' : '');
    const label = document.createElement('div');
    label.textContent = run.title + ' (' + run.companies + (run.companies === 1 ? ' company' : ' companies') + '): '
      + (run.stalled ? 'no progress since ' + (run.last_progress_at || run.started_at) + ', it may have stopped. Last step: ' : '')
      + run.step + ' \u00b7 ' + run.percent + '%';
    const bar = document.createElement('div');
    bar.className = 'bar';
    const fill = document.createElement('div');
    fill.style.width = run.percent + '%';
    bar.appendChild(fill);
    div.appendChild(label); div.appendChild(bar);
    box.appendChild(div);
  });
}

// One poll at a time: two at once (the timer and the one after sending) each added the
// same new messages, so they showed twice.
let polling = false, pollAgain = false;
async function poll() {
  if (polling) { pollAgain = true; return; }
  polling = true;
  const asked = viewing;
  try {
    const r = await fetch('/chat/messages?after=' + lastId + (viewing === null ? '' : '&conversation=' + viewing), {headers: {Accept: 'application/json'}});
    const data = await r.json();
    // The chat shown was changed while this was on its way: drop it.
    if (asked !== viewing) return;
    if (conversation !== null && data.conversation !== conversation) { log.innerHTML = ''; lastId = 0; }
    conversation = data.conversation;
    data.messages.forEach(m => { if (m.id > lastId) { add(m); lastId = m.id; } });
    showRuns(data.runs || []);
    statusEl.textContent = data.status === 'working' ? 'working…' : (data.status === 'error' ? 'error (see last message)' : 'online');
  } catch (e) {
    statusEl.textContent = 'backend not reachable';
  } finally {
    polling = false;
    if (pollAgain) { pollAgain = false; poll(); }
  }
}

document.getElementById('form').addEventListener('submit', async e => {
  e.preventDefault();
  const text = body.value.trim();
  if (!text && !files.files.length) return;
  const data = new FormData();
  data.append('body', text);
  for (const f of files.files) data.append('files[]', f);
  const send = document.getElementById('send');
  // Enter pressed twice quickly must not send the message twice.
  if (send.disabled) return;
  send.disabled = true;
  try {
    const r = await fetch('/chat/messages', {
      method: 'POST',
      headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf},
      body: data,
    });
    if (!r.ok) {
      const err = await r.json().catch(() => ({}));
      alert('Not sent: ' + (err.message || r.status));
      return;
    }
    body.value = ''; files.value = ''; chosen.textContent = '';
  } finally {
    send.disabled = false;
  }
  poll();
});

document.getElementById('attach').addEventListener('click', () => files.click());
files.addEventListener('change', () => {
  chosen.textContent = files.files.length ? '\u{1F4CE} ' + [...files.files].map(f => f.name).join(', ') : '';
});
body.addEventListener('keydown', e => {
  if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); document.getElementById('form').requestSubmit(); }
});

document.getElementById('reset').addEventListener('click', async () => {
  if (!confirm('Start a new chat? The assistant will not remember this one, but it is kept: choose it from the list at the top to read it again.')) return;
  await fetch('/chat/reset', {method: 'POST', headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf}});
  show(null); loadChats();
});

poll();
loadChats();
setInterval(poll, 2000);
</script>
</body>
</html>
