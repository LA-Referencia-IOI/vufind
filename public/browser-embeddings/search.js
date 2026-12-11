const status = document.querySelector('[data-vector-status]');
const panels = Array.from(document.querySelectorAll('[data-vector-panel]'))
  .filter(panel => panel.dataset.modelInput);
const words = JSON.parse(status.dataset.messages);
const message = status.querySelector('[role=status]');
const meter = status.querySelector('[data-meter]');
const progress = meter.querySelector('progress');
const transfer = meter.querySelector('small');
const formatMB = new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: 1 });
const retry = status.querySelector('[data-retry]');
const stop = status.querySelector('[data-stop]');
const report = status.querySelector('[data-report-link]');
const { model, revision, modelId, queryPrefix = '' } = JSON.parse(status.dataset.modelConfig);
const cacheKey = 'vufind:browser-vector:last';
const pendingKey = 'vufind:browser-vector:pending';
const completed = new Set();
const vectors = new Map();
let computedHere = false;
let client;
let stage;
let backend;
let started;
let active = false;

function valid(vector) {
  return Array.isArray(vector) && vector.length === 512 && vector.every(Number.isFinite)
    && Math.abs(vector.reduce((sum, n) => sum + n * n, 0) - 1) < 0.002;
}

function fail(code) { return Object.assign(new Error(code), { code }); }

function showStage(name, event = {}) {
  stage = name;
  status.dataset.stage = name;
  if (message.textContent !== words[name]) message.textContent = words[name];
  meter.hidden = false;
  if (name === 'download' && Number.isFinite(event.total) && event.total > 0 && Number.isFinite(event.bytes)) {
    const bytes = Math.min(event.total, Math.max(0, event.bytes));
    progress.max = event.total;
    progress.value = bytes;
    transfer.textContent = words.transfer.replace('{loaded}', formatMB.format(bytes / 1e6))
      .replace('{total}', formatMB.format(event.total / 1e6))
      .replace('{percent}', Math.floor(100 * bytes / event.total));
  } else {
    progress.removeAttribute('value');
    transfer.textContent = '';
  }
}

async function payload(query) {
  const identity = JSON.stringify([model, revision, modelId, queryPrefix, 'q8', 'retrieval-query', 512, 1, query]);
  let vector;
  try {
    const saved = JSON.parse(sessionStorage.getItem(cacheKey));
    if (saved?.identity === identity && valid(saved.vector)) vector = saved.vector;
  } catch { /* Storage is optional. */ }
  if (!vector) {
    showStage('loading');
    try { sessionStorage.setItem(pendingKey, JSON.stringify({ query, time: Date.now() })); } catch {}
    try {
      const { createEmbedder } = await import('./client.js?v=6');
      client ??= createEmbedder({ device: 'auto', precision: 'q8', model, revision, modelId, queryPrefix });
      stop.hidden = false;
      const result = await client.embed(query, { onProgress(event) {
        backend = event.backend || backend;
        const phase = ['cache', 'infer', 'download', 'prepare'].includes(event.stage) ? event.stage : 'loading';
        showStage(phase, event);
      } });
      computedHere = true;
      vector = Array.from(result.vector);
      if (!valid(vector)) throw fail('invalid');
      try { sessionStorage.setItem(cacheKey, JSON.stringify({ identity, vector })); } catch {}
    } finally {
      stop.hidden = true;
      try { sessionStorage.removeItem(pendingKey); } catch {}
    }
  }
  return { query, model, revision, modelId, task: 'retrieval-query', precision: 'q8', vector };
}

// VuFind fragments can request the same dependencies as the initial document or another panel.
const scripts = new Map(Array.from(document.scripts).filter(s => s.src).map(s => [s.src, Promise.resolve()]));
async function renderFragment(target, html) {
  const fragment = document.createElement('template');
  fragment.innerHTML = html;
  for (const tag of fragment.content.querySelectorAll('script[src]')) {
    const src = new URL(tag.getAttribute('src'), location.href);
    if (src.origin !== location.origin) throw fail('access');
    if (!scripts.has(src.href)) {
      scripts.set(src.href, new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = src.href;
        script.nonce = VuFind.getCspNonce();
        script.onload = resolve;
        script.onerror = () => { scripts.delete(src.href); reject(fail('network')); };
        document.head.appendChild(script);
      }));
    }
    await scripts.get(src.href);
    tag.remove();
  }
  VuFind.setInnerHtml(target, fragment.innerHTML);
  VuFind.initResultScripts(target);
}

async function loadPanel(panel, body) {
  const url = new URL(panel.dataset.url || location.href, location.href);
  if (panel.dataset.url) {
    const source = new URLSearchParams(location.search);
    for (const [key, value] of source) {
      if (/^filter(?:\[\d*\])?$/.test(key) || key === 'sort') url.searchParams.append(key, value);
    }
  }
  const response = await fetch(url, {
    method: 'POST', credentials: 'same-origin', mode: 'same-origin', redirect: 'manual', cache: 'no-store',
    headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
  });
  if (response.type === 'opaqueredirect' || [401, 403].includes(response.status)) throw fail('access');
  if (!response.ok) throw fail(response.status === 422 ? 'invalid' : 'unavailable');
  const kind = response.headers.get('X-VuFind-Vector');
  if (kind === 'navigate') {
    const { url: destination } = await response.json();
    if (typeof destination !== 'string' || !destination) throw fail('access');
    const target = new URL(destination, location.href);
    if (!['http:', 'https:'].includes(target.protocol) || target.origin !== location.origin) throw fail('access');
    location.assign(target.href);
    return;
  }
  if (kind !== 'results' || !response.headers.get('Content-Type')?.startsWith('text/html')) throw fail('access');
  const html = await response.text();
  const target = panel.closest('.combined-list') || panel;
  await renderFragment(target, html);
  completed.add(panel);
}

function showError(code, panel = 'both') {
  meter.hidden = true;
  status.dataset.stage = 'error';
  message.textContent = words[code] || words.unavailable;
  const url = new URL(status.dataset.report, location.href);
  const browser = /Firefox|FxiOS/.test(navigator.userAgent) ? 'Firefox' : /Edg/.test(navigator.userAgent) ? 'Edge'
    : /Chrome|CriOS/.test(navigator.userAgent) ? 'Chrome' : /Safari/.test(navigator.userAgent) ? 'Safari' : 'unknown';
  for (const [k,v] of Object.entries({ failure: code, browser, stage, panel, backend: backend || 'unknown',
    elapsed: String(Math.min(86400, Math.round((Date.now() - started) / 1000))), revision })) url.searchParams.set(k, v);
  report.href = url.href;
  report.hidden = retry.hidden = false;
}

async function search() {
  if (active) return;
  active = true;
  started = Date.now();
  report.hidden = retry.hidden = true;
  let failedPanel = 'both';
  try {
    const pending = panels.filter(p => !completed.has(p));
    // Both combined sections normally share this query. Keep distinct queries isolated.
    const requests = [];
    for (const panel of pending) {
      const query = panel.dataset.modelInput;
      if (!vectors.has(query)) vectors.set(query, await payload(query));
      requests.push([panel, vectors.get(query)]);
    }
    showStage('search');
    const results = await Promise.allSettled(requests.map(([panel, body]) => loadPanel(panel, body)));
    const failed = results.findIndex(r => r.status === 'rejected');
    if (failed >= 0) {
      if (results.filter(r => r.status === 'rejected').length === 1) failedPanel = requests[failed][0].dataset.vectorPanel;
      throw results[failed].reason;
    }
    meter.hidden = true;
    status.dataset.stage = 'ready';
    message.textContent = computedHere ? words.ready : words.reused;
  } catch (e) {
    showError(e.accessError ? 'access' : e.name === 'AbortError' ? 'stopped' : e.localKind || (Object.hasOwn(words, e.code) ? e.code : 'unavailable'), failedPanel);
  } finally { active = false; stop.hidden = true; }
}
stop.addEventListener('click', () => client?.cancel());
retry.addEventListener('click', search);
// Submitting the search form is an explicit new attempt, even for the same text.
document.querySelector('#searchForm')?.addEventListener('submit', () => {
  try { sessionStorage.removeItem(pendingKey); } catch {}
});
if (panels.length) {
  let interrupted = false;
  try {
    const last = JSON.parse(sessionStorage.getItem(pendingKey));
    interrupted = last?.time > 0 && Date.now() - last.time < 3600000
      && panels.some(panel => panel.dataset.modelInput === last.query);
    sessionStorage.removeItem(pendingKey);
  } catch {}
  if (interrupted) {
    started = Date.now(); stage = 'loading'; showError('interrupted');
  } else {
    search();
  }
}
