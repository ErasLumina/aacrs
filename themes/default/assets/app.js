/* AACRS default theme — front-end behaviour.
   Talks to the JSON API over HTTP (same endpoints the C++ client uses). The
   API base URL is injected by the server into window.AACRS_API_BASE. The
   bearer token is kept in a cookie (aacrs_token) and sent as a Bearer header
   on every call — the API reads the token from the header, not the cookie. */

(function () {
  'use strict';

  // API base URL, injected server-side (defaults to same origin).
  const API_BASE = (window.AACRS_API_BASE || '').replace(/\/$/, '');

  // Read the token cookie (set by the login handler).
  function token() {
    const m = document.cookie.match(/(?:^|;\s*)aacrs_token=([^;]+)/);
    return m ? m[1] : null;
  }

  // --- API helper ---
  async function api(method, path, body) {
    const headers = { 'Accept': 'application/json' };
    const t = token();
    if (t) headers['Authorization'] = 'Bearer ' + t;
    // No credentials: the token travels in the Authorization header, not a
    // cookie, so cross-origin (webapp host → API host) needs no cookie CORS.
    const opts = { method, headers };
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    const res = await fetch(API_BASE + path, opts);
    let data = null;
    try { data = await res.json(); } catch (e) { /* non-JSON */ }
    if (!res.ok) {
      const msg = (data && data.message) ? data.message : ('HTTP ' + res.status);
      throw new Error(msg);
    }
    return (data && data.data !== undefined) ? data.data : data;
  }

  function flash(msg, isError) {
    let el = document.getElementById('flash');
    if (!el) {
      el = document.createElement('div');
      el.id = 'flash';
      document.querySelector('.content').prepend(el);
    }
    el.className = 'alert ' + (isError ? 'alert-error' : '');
    el.style.background = isError ? '#fdecec' : '#e9f6ee';
    el.style.color = isError ? '#8a2b2b' : '#1c6b3c';
    el.style.border = '1px solid ' + (isError ? '#f0c4c4' : '#bfe6cd');
    el.textContent = msg;
    setTimeout(() => { el.remove(); }, 4000);
  }

  // --- Logout ---
  // Call the webapp route (not the raw API): it clears the HttpOnly token
  // cookie server-side and redirects to /app/login. The raw API reads the
  // token from the Authorization header, which the browser can't set from an
  // HttpOnly cookie, so hitting /auth/logout directly would be a no-op.
  const logoutBtn = document.getElementById('logout-btn');
  if (logoutBtn) {
    logoutBtn.addEventListener('click', () => {
      window.location.href = '/app/logout';
    });
  }

  // --- New case form ---
  const newCaseForm = document.getElementById('new-case-form');
  if (newCaseForm) {
    newCaseForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const fd = new FormData(newCaseForm);
      const payload = {};
      fd.forEach((v, k) => {
        // Support nested parties[role][field]
        const m = k.match(/^parties\[([a-z_]+)\]\[([a-z_]+)\]$/);
        if (m) {
          payload.parties = payload.parties || {};
          payload.parties[m[1]] = payload.parties[m[1]] || {};
          payload.parties[m[1]][m[2]] = v;
        } else {
          payload[k] = v;
        }
      });
      // Coerce numbers.
      if (payload.estimated_cost !== '') payload.estimated_cost = Number(payload.estimated_cost);
      else delete payload.estimated_cost;
      // Drop empty party sub-objects.
      if (payload.parties) {
        for (const role in payload.parties) {
          const p = payload.parties[role];
          if (!Object.values(p).some(x => x !== '')) delete payload.parties[role];
        }
        if (!Object.keys(payload.parties).length) delete payload.parties;
      }
      try {
        const data = await api('POST', '/cases', payload);
        window.location.href = '/app/cases/' + data.id;
      } catch (e) {
        flash('Could not create case: ' + e.message, true);
      }
    });
  }

  // --- Advisory lock actions (hold / release / force-hold) ---
  document.querySelectorAll('[data-action="hold"],[data-action="release"],[data-action="force-hold"]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const action = btn.dataset.action;
      const caseId = btn.dataset.case;
      const body = (action === 'force-hold') ? { force: true } : {};
      try {
        if (action === 'release') {
          await api('POST', '/cases/' + caseId + '/release', body);
        } else {
          await api('POST', '/cases/' + caseId + '/hold', body);
        }
        window.location.reload();
      } catch (e) {
        flash(e.message, true);
      }
    });
  });

  // --- Add note ---
  const noteForm = document.getElementById('add-note-form');
  if (noteForm) {
    noteForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const caseId = noteForm.dataset.case;
      const body = noteForm.querySelector('textarea[name=body]').value.trim();
      if (!body) { flash('Note cannot be empty.', true); return; }
      try {
        await api('POST', '/cases/' + caseId + '/notes', { body });
        window.location.reload();
      } catch (e) {
        flash('Could not add note: ' + e.message, true);
      }
    });
  }

  // --- Clinical details (upsert) ---
  const clinicalForm = document.getElementById('clinical-form');
  if (clinicalForm) {
    clinicalForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const caseId = clinicalForm.dataset.case;
      const fd = new FormData(clinicalForm);
      const payload = {};
      fd.forEach((v, k) => { payload[k] = v; });
      // Coerce age to a number (or null when empty).
      if (payload.age !== '') payload.age = Number(payload.age);
      else delete payload.age;
      try {
        await api('POST', '/cases/' + caseId + '/clinical', payload);
        flash('Clinical details saved.');
        window.location.reload();
      } catch (e) {
        flash('Could not save clinical: ' + e.message, true);
      }
    });
  }

  // --- Authorization (Section 3, upsert) ---
  const authForm = document.getElementById('authorization-form');
  if (authForm) {
    authForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const caseId = authForm.dataset.case;
      const fd = new FormData(authForm);
      const payload = {};
      fd.forEach((v, k) => { payload[k] = v; });
      // Checkbox: absent when unchecked -> send explicit false.
      payload.authorized = fd.get('authorized') === '1';
      try {
        await api('POST', '/cases/' + caseId + '/authorization', payload);
        flash('Authorization saved.');
        window.location.reload();
      } catch (e) {
        flash('Could not save authorization: ' + e.message, true);
      }
    });
  }

  // --- Add expense (with provider auto-fill) ---
  const expForm = document.getElementById('add-expense-form');
  if (expForm) {
    const caseId = expForm.dataset.case;
    const searchInput = document.getElementById('provider-search');
    const results = document.getElementById('provider-results');
    let debounce = null;

    // Provider autocomplete.
    if (searchInput) {
      searchInput.addEventListener('input', () => {
        clearTimeout(debounce);
        const q = searchInput.value.trim();
        if (q.length < 2) { results.classList.remove('open'); results.innerHTML = ''; return; }
        debounce = setTimeout(async () => {
          try {
            const data = await api('GET', '/providers?q=' + encodeURIComponent(q));
            const items = data.items || [];
            if (!items.length) { results.classList.remove('open'); results.innerHTML = ''; return; }
            // Build with DOM APIs (textContent) — never innerHTML with server
            // data, so a provider name can't inject markup (stored XSS).
            const frag = document.createDocumentFragment();
            items.slice(0, 8).forEach(p => {
              const item = document.createElement('div');
              item.className = 'pr-item';
              item.dataset.id = p.id;
              item.dataset.name = p.name || '';
              item.dataset.practice = p.practice_number || '';
              const name = document.createElement('div');
              name.className = 'pr-name';
              name.textContent = p.name || '';
              const meta = document.createElement('div');
              meta.className = 'pr-meta';
              meta.textContent = (p.type || '') + ' · ' + (p.practice_number || '');
              item.append(name, meta);
              frag.append(item);
            });
            results.replaceChildren(frag);
            results.classList.add('open');
            results.querySelectorAll('.pr-item').forEach(item => {
              item.addEventListener('click', () => {
                document.getElementById('provider-id').value = item.dataset.id;
                document.getElementById('provider-name').value = item.dataset.name;
                document.getElementById('practice-number').value = item.dataset.practice;
                searchInput.value = item.dataset.name;
                results.classList.remove('open');
              });
            });
          } catch (e) { /* ignore autocomplete errors */ }
        }, 250);
      });
      document.addEventListener('click', (ev) => {
        if (!expForm.contains(ev.target)) results.classList.remove('open');
      });
    }

    expForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const fd = new FormData(expForm);
      const payload = {};
      fd.forEach((v, k) => { payload[k] = v; });
      if (payload.provider_id === '') delete payload.provider_id;
      if (payload.amount !== '') payload.amount = Number(payload.amount); else delete payload.amount;
      payload.invoiced = payload.invoiced === '1';
      try {
        await api('POST', '/cases/' + caseId + '/expenses', payload);
        window.location.reload();
      } catch (e) {
        flash('Could not add expense: ' + e.message, true);
      }
    });
  }

  // --- Delete expense ---
  document.querySelectorAll('[data-action="del-expense"]').forEach(btn => {
    btn.addEventListener('click', async () => {
      if (!confirm('Delete this expense line?')) return;
      const caseId = btn.dataset.case;
      const expenseId = btn.dataset.expense;
      try {
        await api('DELETE', '/cases/' + caseId + '/expenses/' + expenseId);
        window.location.reload();
      } catch (e) {
        flash('Could not delete expense: ' + e.message, true);
      }
    });
  });

  // --- Add provider ---
  const provForm = document.getElementById('add-provider-form');
  if (provForm) {
    provForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const fd = new FormData(provForm);
      const payload = {};
      fd.forEach((v, k) => { payload[k] = v; });
      try {
        await api('POST', '/providers', payload);
        window.location.reload();
      } catch (e) {
        flash('Could not add provider: ' + e.message, true);
      }
    });
  }
})();
