import { AutoConfig, AutoModel, AutoTokenizer, env } from './assets/runtime/transformers.min.js';

const runtime = new URL('./assets/runtime/', import.meta.url);
const wasm = env.backends.onnx.wasm;
env.allowLocalModels = false;
env.remoteHost = new URL('./assets/model/', import.meta.url).href;
// Some tokenizer helpers omit revision when resolving sidecar files.
env.useBrowserCache = false;
const isHtml = response => response?.headers.get('Content-Type')?.toLowerCase().includes('text/html');
const download = env.fetch;
let needsVerification = false;
let networkError = false;
async function fetchAsset(...args) {
  let response;
  try { response = await download(...args); }
  catch (error) { networkError = true; throw error; }
  if (isHtml(response)) {
    const html = await response.text();
    needsVerification ||= html.includes('id="anubis_challenge"') || html.includes('/.within.website/x/cmd/anubis/');
    throw new Error('El sitio devolvió HTML durante la descarga del modelo.');
  }
  return response;
}

// The public proxy sometimes closes long HTTP/2 responses mid-body. Read
// large, immutable files in bounded byte ranges, caching only the whole file.
async function rangedAsset(url, options) {
  const size = 1024 * 1024;
  let offset = 0;
  let total;
  let first;
  async function part() {
    const end = Math.min(offset + size, total ?? Infinity) - 1;
    const headers = new Headers(options.headers);
    headers.set('Range', 'bytes=' + offset + '-' + end);
    for (let attempt = 0; ; attempt++) {
      try {
        const response = first ?? await fetchAsset(url, { ...options, headers, cache: 'no-store' });
        first = null;
        const range = /^bytes (\d+)-(\d+)\/(\d+)$/.exec(response.headers.get('Content-Range') || '');
        if (!range || response.status !== 206 || Number(range[1]) !== offset ||
            Number(range[2]) !== Math.min(end, total - 1) || Number(range[3]) !== total) {
          throw new Error('Rango de descarga inesperado.');
        }
        const bytes = new Uint8Array(await response.arrayBuffer());
        if (bytes.length !== Number(range[2]) - offset + 1) throw new Error('Descarga incompleta.');
        offset += bytes.length;
        return bytes;
      } catch (error) {
        if (attempt === 2 || needsVerification || options.signal?.aborted) { networkError = true; throw error; }
      }
    }
  }
  const headers = new Headers(options.headers);
  headers.set('Range', 'bytes=0-' + (size - 1));
  first = await fetchAsset(url, { ...options, headers, cache: 'no-store' });
  if (first.status !== 206) return first;
  const match = /^bytes 0-\d+\/(\d+)$/.exec(first.headers.get('Content-Range') || '');
  if (!match || !Number.isSafeInteger(total = Number(match[1])) || total <= 0) {
    throw new Error('Tamaño de descarga desconocido.');
  }
  const contentType = first.headers.get('Content-Type') || 'application/octet-stream';
  return new Response(new ReadableStream({
    async pull(controller) {
      controller.enqueue(await part());
      if (offset === total) controller.close();
    },
  }), { headers: { 'Content-Type': contentType, 'Content-Length': String(total) } });
}

env.fetch = (input, options = {}) => {
  const url = new URL(input instanceof Request ? input.url : input, location.href);
  if (!(input instanceof Request) && url.origin === location.origin && (options.method ?? 'GET') === 'GET'
      && !new Headers(options.headers).has('Range') && /\/(?:tokenizer\.json|[^/]+\.onnx_data|[^/]+\.wasm)$/.test(url.pathname)) {
    return rangedAsset(url.href, options);
  }
  return fetchAsset(input, options);
};

// Validate a cache entry when the library requests it. A separate sweep would
// open the large weights a second time on devices with a small memory budget.
async function openModelCache() {
  const cache = await caches.open(env.cacheKey);
  env.customCache = {
    async match(key) {
      const response = await cache.match(key);
      if (!response) return undefined;
      if (!isHtml(response)) return response;
      if (new URL(key, location.href).href.startsWith(new URL('./assets/', location.href).href)) await cache.delete(key);
    },
    put: (key, response) => cache.put(key, response),
  };
  env.useCustomCache = true;
  return cache;
}
wasm.numThreads = 1;
let encoder;
let tokenizer;

self.onmessage = async ({ data: { id, query, backend, precision, model, revision, modelId } }) => {
  const progress = (stage, extra = {}) => self.postMessage({ id, type: 'progress', stage, ...extra });
  try {
    if (!model || !modelId || !/^[a-f0-9]{40}$/.test(revision)) throw new Error('Invalid model configuration');
    env.remotePathTemplate = revision + '/';
    const start = performance.now();
    if (!encoder) {
      progress('load');
      if (backend === 'webgpu' && !await self.navigator.gpu?.requestAdapter()) {
        throw new Error('El navegador no ofrece un adaptador WebGPU al motor local.');
      }
      const cache = await openModelCache().catch(() => null);
      const name = precision === 'q8' ? 'model_quantized' : 'model_q4';
      const weight = new URL('./assets/model/' + revision + '/onnx/' + name + '.onnx_data', import.meta.url);
      const cached = cache && (await cache.keys(weight.href)).length > 0;
      const basename = backend === 'wasm' ? 'ort-wasm-simd-threaded' : 'ort-wasm-simd-threaded.asyncify';
      wasm.wasmPaths = {
        wasm: new URL(basename + '.wasm', runtime).href,
        mjs: new URL(basename + '.mjs', runtime).href,
      };
      let lastUpdate = 0;
      const options = { revision, progress_callback(event) {
        // Only this file has a useful, stable byte total. The tokenizer and
        // ONNX graph may finish independently while the large weights are loading.
        if (!event.file?.endsWith(name + '.onnx_data')) return;
        if (event.status === 'done') progress('prepare');
        if (event.status !== 'progress') return;
        const now = performance.now();
        if (lastUpdate === 0 || now - lastUpdate >= 150 || event.loaded === event.total) {
          lastUpdate = now;
          progress('download', { file: event.file, bytes: event.loaded, total: event.total });
        }
      }};
      const config = await AutoConfig.from_pretrained(modelId, options);
      config.vision_config = null;
      config.audio_config = null;
      tokenizer = await AutoTokenizer.from_pretrained(modelId, options);
      // Without a progress_callback Transformers.js uses Response.arrayBuffer()
      // directly. Avoid pumping cached weights chunk by chunk through JS on WebKit.
      if (cached) progress('cache');
      const modelOptions = cached ? { revision } : options;
      encoder = await AutoModel.from_pretrained(modelId, { ...modelOptions, config, device: backend, dtype: precision });
    }
    const ready = performance.now();
    progress('infer');
    const inputs = await tokenizer('task: search result | query: ' + query);
    if (inputs.input_ids.dims[1] > 512) {
      self.postMessage({ id, type: 'error', inputError: true, message: 'La consulta supera los 512 tokens del piloto.' });
      return;
    }
    const { sentence_embedding: embedding } = await encoder(inputs);
    if (embedding.dims.join(',') !== '1,768') throw new Error('El modelo devolvió una forma inesperada.');
    const vector = Float32Array.from(embedding.data.slice(0, 512));
    const norm = Math.hypot(...vector);
    if (!Number.isFinite(norm) || norm === 0) throw new Error('El vector devuelto es inválido.');
    for (let i = 0; i < vector.length; i++) vector[i] /= norm;
    const result = {
      vector, model, revision, dimensions: 512, task: 'retrieval-query',
      device: backend, precision, loadMs: ready - start, inferenceMs: performance.now() - ready,
    };
    self.postMessage({ id, type: 'result', result }, [vector.buffer]);
  } catch (error) {
    const message = error.message || String(error);
    const memory = /out of memory|allocation failed|bad_alloc|not enough memory|array buffer allocation/i.test(message);
    self.postMessage({ id, type: 'error', accessError: needsVerification,
      localKind: memory ? 'memory' : networkError ? 'network' : 'unavailable', message });
  }
};
