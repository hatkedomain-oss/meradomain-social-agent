'use strict';
const csrfToken = () => document.querySelector('meta[name="csrf"]')?.content || '';

async function postApi(params) {
  const data = new FormData();
  Object.entries(params).forEach(([k, v]) => data.set(k, v));
  data.set('csrf', csrfToken());
  const response = await fetch('api.php', { method: 'POST', body: data });
  let result;
  try { result = await response.json(); } catch { throw Error('Server returned an invalid response. Check host timeout/logs.'); }
  if (!response.ok) throw Error(result.error || result.message || 'Request failed.');
  return result;
}

const research = document.querySelector('#research');
research?.addEventListener('submit', async e => {
  e.preventDefault();
  const button = document.querySelector('#find'), status = document.querySelector('#research-status');
  button.disabled = true;
  status.textContent = 'Researching public sources. This can take up to two minutes…';
  const data = new FormData(research);
  data.set('csrf', csrfToken());
  data.set('action', 'discover');
  try {
    const response = await fetch('api.php', { method: 'POST', body: data });
    let result;
    try { result = await response.json(); } catch { throw Error('The server did not return a result. Check your host time limit and API usage before retrying.'); }
    if (!response.ok) throw Error(result.error || 'Research failed.');
    status.textContent = result.message;
    setTimeout(() => location.reload(), 1500);
  } catch (error) {
    status.textContent = error.message;
  } finally {
    button.disabled = false;
  }
});

function filter() {
  const search = (document.querySelector('#filter')?.value || '').toLowerCase();
  const stage = document.querySelector('#stage-filter')?.value || '';
  document.querySelectorAll('.lead').forEach(el => {
    el.hidden = !(el.dataset.search.includes(search) && (!stage || el.dataset.stage === stage));
  });
}
document.querySelector('#filter')?.addEventListener('input', filter);
document.querySelector('#stage-filter')?.addEventListener('change', filter);

document.querySelectorAll('.copy').forEach(button => button.addEventListener('click', async () => {
  const field = button.parentElement.querySelector('.draft');
  try {
    await navigator.clipboard.writeText(field.value);
    button.textContent = 'Copied ✓';
  } catch {
    field.focus(); field.select();
    button.textContent = 'Text selected—copy manually';
  }
}));

// Single-lead AJAX actions (Enrich, Send Email, Send WhatsApp, Verify Reply)
document.querySelectorAll('.js-action').forEach(btn => {
  btn.addEventListener('click', async () => {
    const action = btn.dataset.action;
    const id = btn.dataset.id;
    const card = btn.closest('.lead');
    const feedback = card?.querySelector('.js-card-msg') || document.querySelector('#auto-status');
    const orig = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Working…';
    try {
      const payload = { action, id };
      if (action === 'send_email' && btn.dataset.followup) payload.is_followup = '1';
      if (action === 'verify_reply') {
        const replyField = card?.querySelector('.js-reply-input');
        payload.reply_text = replyField?.value || '';
      }
      const res = await postApi(payload);
      if (feedback) { feedback.textContent = res.message || 'Done.'; feedback.hidden = false; }
      setTimeout(() => location.reload(), 1000);
    } catch (err) {
      if (feedback) { feedback.textContent = 'Error: ' + err.message; feedback.hidden = false; }
      btn.disabled = false;
      btn.textContent = orig;
    }
  });
});

// Batch automation runner (sequential AJAX to stay safely under cPanel timeouts)
async function runBatch(selector, action, label, extra = {}) {
  const cards = Array.from(document.querySelectorAll(selector));
  const statusEl = document.querySelector('#auto-status');
  if (!cards.length) {
    if (statusEl) statusEl.textContent = `No matching prospects found for "${label}".`;
    return;
  }
  const btns = document.querySelectorAll('.js-batch');
  btns.forEach(b => b.disabled = true);
  let okCount = 0, errCount = 0;
  for (let i = 0; i < cards.length; i++) {
    const id = cards[i].dataset.id;
    const name = cards[i].dataset.company || ('#' + id);
    if (statusEl) statusEl.textContent = `${label} (${i + 1}/${cards.length}): ${name}…`;
    try {
      await postApi({ action, id, ...extra });
      okCount++;
    } catch (e) {
      errCount++;
      if (statusEl) statusEl.textContent = `${label} (${i + 1}/${cards.length}): ${name} skipped (${e.message})`;
    }
  }
  if (statusEl) statusEl.textContent = `Finished ${label}: ${okCount} succeeded, ${errCount} skipped. Refreshing…`;
  setTimeout(() => location.reload(), 1200);
}

document.querySelector('#batch-enrich')?.addEventListener('click', () => {
  runBatch('.lead[data-enriched="0"]', 'enrich', 'Enrich & Audit');
});
document.querySelector('#batch-email')?.addEventListener('click', () => {
  runBatch('.lead[data-email-ready="1"]', 'send_email', 'Send Outreach Email');
});
document.querySelector('#batch-followup')?.addEventListener('click', () => {
  runBatch('.lead[data-followup-due="1"]', 'send_email', 'Send Follow-up Email', { is_followup: '1' });
});

document.querySelector('#test-email-btn')?.addEventListener('click', async e => {
  const btn = e.currentTarget;
  const out = document.querySelector('#settings-status');
  btn.disabled = true;
  if (out) out.textContent = 'Sending test email…';
  try {
    const res = await postApi({ action: 'test_email' });
    if (out) out.textContent = res.message || 'Test email sent!';
  } catch (err) {
    if (out) out.textContent = 'Error: ' + err.message;
  } finally {
    btn.disabled = false;
  }
});

document.querySelectorAll('form[data-confirm]').forEach(form => {
  form.addEventListener('submit', e => {
    if (!confirm(form.dataset.confirm || 'Are you sure?')) e.preventDefault();
  });
});
