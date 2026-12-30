// Progressive enhancement: local draft, autosave and WebMCP. The form works without this file.
(() => {
  'use strict';

  const form = document.getElementById('survey-form');
  if (!form) return;

  const $ = (id) => document.getElementById(id);
  const text = JSON.parse(form.dataset.text);
  const endpoint = form.getAttribute('action');
  const storageKey = `marksurvey:${new URL(endpoint, location.href).pathname}`;
  const tokenInput = form.querySelector('[name="_token"]');
  const status = $('ms-status');
  const controls = () => [...form.querySelectorAll('input[name], select[name], textarea[name]')]
    .filter((el) => el.type !== 'hidden' && !el.closest('.ms-extra'));
  const isBox = (el) => el.type === 'checkbox' || el.type === 'radio';
  const say = (message) => { if (status.textContent !== message) status.textContent = message; };

  // --- Local draft -------------------------------------------------------

  // Consent is never stored: it has to be given again for every submission.
  const collect = () => {
    const values = {};
    for (const el of controls()) {
      if (el.hasAttribute('data-consent')) continue;
      if (isBox(el)) {
        if (el.checked) (values[el.name] ??= []).push(el.value);
      } else if (el.value !== '') {
        (values[el.name] ??= []).push(el.value);
      }
    }
    return values;
  };
  const readDraft = () => {
    try { return JSON.parse(localStorage.getItem(storageKey)) ?? null; } catch { return null; }
  };
  const writeDraft = () => {
    try { localStorage.setItem(storageKey, JSON.stringify({ token: tokenInput.value, values: collect() })); } catch { /* storage may be blocked */ }
  };
  const addLink = (box) => {
    const inputs = box.querySelectorAll('input');
    if (inputs.length >= Number(form.dataset.maxLinks)) return null;
    const next = inputs[0].cloneNode();
    next.id = inputs[0].id.replace(/\d+$/, String(inputs.length));
    next.value = '';
    next.setAttribute('aria-label', text.link_n.replace('{n}', String(inputs.length + 1)));
    box.append(next);
    if (inputs.length + 1 >= Number(form.dataset.maxLinks)) box.nextElementSibling.hidden = true;
    return next;
  };
  const setValues = (name, values) => {
    let targets = controls().filter((el) => el.name === name && !el.hasAttribute('data-consent'));
    if (!targets.length) return false;
    if (isBox(targets[0])) {
      for (const el of targets) el.checked = values.includes(el.value);
      return true;
    }
    const box = targets[0].closest('.ms-links');
    while (box && targets.length < values.length) {
      const extra = addLink(box);
      if (!extra) break;
      targets.push(extra);
    }
    targets.forEach((el, i) => { el.value = values[i] ?? ''; });
    return true;
  };

  const draft = readDraft();
  if (draft && /^[0-9a-f]{32}$/.test(draft.token ?? '')) {
    tokenInput.value = draft.token;
    if (form.dataset.serverValues === '0' && draft.values && typeof draft.values === 'object') {
      for (const [name, values] of Object.entries(draft.values)) {
        if (Array.isArray(values)) setValues(name, values.map(String));
      }
    }
  }

  for (const button of form.querySelectorAll('.ms-add-link')) {
    const box = button.previousElementSibling;
    button.hidden = box.querySelectorAll('input').length >= Number(form.dataset.maxLinks);
    button.addEventListener('click', () => addLink(box)?.focus());
  }

  // --- Validation hints --------------------------------------------------

  // The browser checks the fields and shows the hint; only its text is replaced, in the language of the survey.
  // The click comes before the check, also when the form is sent with Enter.
  form.querySelector('[type="submit"]').addEventListener('click', () => {
    for (const el of controls()) {
      el.setCustomValidity('');
      if (el.validity.valueMissing) el.setCustomValidity(el.dataset.missing ?? '');
      else if (el.validity.typeMismatch) el.setCustomValidity(el.dataset.mismatch ?? '');
    }
    // Safari would cut the field off at the top of the window; a field already in view does not move.
    controls().find((el) => !el.validity.valid)?.scrollIntoView({ block: 'nearest' });
  });
  // In the capture phase, because Firefox checks right on the field whether the hint can be closed.
  form.addEventListener('input', (event) => {
    for (const el of controls()) if (el.name === event.target.name) el.setCustomValidity('');
  }, true);

  // --- Autosave ----------------------------------------------------------

  let lastSent = JSON.stringify(collect());
  let running = false;
  let queued = false;
  let timer = 0;
  let submitting = false;

  const autosave = async (leaving = false) => {
    writeDraft();
    if (form.dataset.autosave !== '1' || submitting) return;
    const snapshot = JSON.stringify(collect());
    if (snapshot === lastSent) return;
    if (running && !leaving) { queued = true; return; }
    running = true;
    lastSent = snapshot;
    try {
      const body = new URLSearchParams();
      for (const [name, value] of new FormData(form)) if (typeof value === 'string') body.append(name, value);
      body.append('_action', 'autosave');
      const response = await fetch(endpoint, {
        method: 'POST', body, keepalive: leaving, credentials: 'same-origin', headers: { Accept: 'application/json' },
      });
      const result = await response.json();
      if (!response.ok) throw new Error(String(response.status));
      say(result.completed ? text.not_saved_completed : text.saved);
    } catch {
      lastSent = '';
      say(text.save_failed);
    } finally {
      running = false;
      if (queued) { queued = false; schedule(); }
    }
  };
  const schedule = () => { clearTimeout(timer); timer = setTimeout(autosave, 400); };

  form.addEventListener('input', writeDraft);
  form.addEventListener('focusout', schedule);
  form.addEventListener('change', schedule);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') { clearTimeout(timer); autosave(true); }
  });
  form.addEventListener('submit', (event) => {
    if (submitting) { event.preventDefault(); return; }
    submitting = true;
    clearTimeout(timer);
    writeDraft();
  });
  // The page can come back from the back/forward cache after a submission.
  window.addEventListener('pageshow', (event) => { if (event.persisted) submitting = false; });

  const clear = $('ms-clear');
  if (clear) clear.hidden = false;
  clear?.addEventListener('click', () => {
    if (!confirm(text.clear_confirm)) return;
    for (const el of controls()) { if (isBox(el)) el.checked = false; else el.value = ''; }
    try { localStorage.removeItem(storageKey); } catch { /* storage may be blocked */ }
    // A fresh token starts a new response instead of editing the previous one.
    tokenInput.value = [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, '0')).join('');
    clearTimeout(timer);
    lastSent = JSON.stringify(collect());
    say(text.cleared);
  });

  if (form.dataset.autosave === '1') say(text.local_draft);
  $('ms-errors')?.focus();

  // --- WebMCP ------------------------------------------------------------

  const tool = JSON.parse($('ms-agent-schema').textContent);
  const execute = async (input) => {
    const filled = [];
    const rejected = [];
    for (const [name, value] of Object.entries(input ?? {})) {
      const schema = Object.hasOwn(tool.inputSchema.properties, name) ? tool.inputSchema.properties[name] : null;
      const list = (Array.isArray(value) ? value : [value]).filter((v) => v !== null && v !== undefined).map(String);
      const allowed = (schema?.oneOf ?? schema?.items?.oneOf)?.map((option) => option.const);
      const inRange = schema?.minimum === undefined
        || list.every((v) => v !== '' && Number(v) >= schema.minimum && Number(v) <= schema.maximum);
      const fits = list.every((v) => v.length <= (schema?.maxLength ?? schema?.items?.maxLength ?? Infinity));
      if (!schema || !fits || !inRange || (allowed && !list.every((v) => allowed.includes(v)))) {
        rejected.push(name);
        continue;
      }
      // Fields with several values are called "key[]" in the form.
      const done = setValues(schema.type === 'array' ? `${name}[]` : name, schema.type === 'boolean' ? (value === true ? ['1'] : []) : list);
      (done ? filled : rejected).push(name);
    }
    autosave();
    if ($('ms-agent-status')) $('ms-agent-status').textContent = text.agent_filled;
    return { filled, rejected, submitted: false, next: 'Ask the user to review the answers, give consent and press Submit.' };
  };
  // The December 2026 draft registers on window.toolManager; the origin trial uses modelContext.registerTool.
  const register = async () => {
    const { name, ...forModel } = tool;
    if (typeof window.toolManager?.registerTool === 'function') {
      await window.toolManager.registerTool({ name, naturalLanguageProperties: forModel, execute });
      return true;
    }
    const legacy = [document.modelContext, navigator.modelContext].find((c) => typeof c?.registerTool === 'function');
    if (!legacy) return false;
    await legacy.registerTool({ name, ...forModel, execute });
    return true;
  };
  register().then((available) => {
    const panel = $('ms-agent');
    if (!available || !panel) return;
    panel.hidden = false;
    $('ms-agent-copy').addEventListener('click', async () => {
      const prompt = $('ms-agent-prompt');
      try {
        await navigator.clipboard.writeText(prompt.value);
        $('ms-agent-status').textContent = text.agent_copied;
      } catch {
        prompt.hidden = false;
        prompt.select();
        $('ms-agent-status').textContent = text.agent_copy_failed;
      }
    });
  }).catch(() => { /* WebMCP is optional */ });
})();
