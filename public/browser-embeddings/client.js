// One shared inference for consumers of the same query on this page.
const clients = new Map();
const idleMs = 90000;
// () -> v128 with i8x16.splat. Both shipped ONNX runtimes use WASM SIMD.
const simdProbe = Uint8Array.of(0,97,115,109,1,0,0,0,1,5,1,96,0,1,123,3,2,1,0,10,8,1,6,0,65,0,253,15,11);

function localError(message, kind = 'unavailable') {
  return Object.assign(new Error(message), { localKind: kind });
}

function preferredBackend() {
  const ios = /iPad|iPhone|iPod/.test(navigator.userAgent)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  return !ios && navigator.gpu ? 'webgpu' : 'wasm';
}

export function createEmbedder({ device = 'auto', precision = 'q4',
  model, revision, modelId, queryPrefix = '' } = {}) {
  if (!model || !revision || !modelId) throw new Error('Browser model configuration is required');
  if (typeof queryPrefix !== 'string') throw new Error('Invalid query prefix');
  if (!['auto', 'wasm', 'webgpu'].includes(device)) throw new Error('Motor desconocido');
  if (!['q4', 'q8'].includes(precision)) throw new Error('Precisión desconocida');
  let worker;
  let cancelActive;
  let generation = 0;
  let nextId = 0;
  let selected = device;
  let queue = Promise.resolve();
  const queries = new Map();

  function stop() {
    worker?.terminate();
    worker = undefined;
  }

  function run(query, notify, backend) {
    return new Promise((resolve, reject) => {
      worker ??= new Worker(new URL('./worker.js?v=7', import.meta.url), { type: 'module' });
      const id = ++nextId;
      let alarm;
      let stage = 'start';
      function finish(callback, value) {
        clearTimeout(alarm);
        cancelActive = undefined;
        worker.onmessage = worker.onerror = worker.onmessageerror = null;
        callback(value);
      }
      function arm() {
        clearTimeout(alarm);
        alarm = setTimeout(() => {
          const phase = { start: 'iniciar el motor', download: 'leer los archivos', cache: 'cargar el modelo guardado', infer: 'calcular el vector' };
          finish(reject, localError('Pasaron 90 segundos sin avance al ' + (phase[stage] || 'preparar el modelo') + '.', 'timeout'));
        }, idleMs);
      }
      cancelActive = () => finish(reject, new DOMException('Cálculo local detenido.', 'AbortError'));
      worker.onerror = event => finish(reject, localError(event.message || 'El navegador no pudo iniciar el motor local.'));
      worker.onmessageerror = () => finish(reject, localError('El navegador no pudo leer la respuesta del motor local.'));
      worker.onmessage = ({ data }) => {
        if (data.id !== id) return;
        if (data.type === 'progress') {
          stage = data.stage;
          arm();
          notify({ ...data, backend });
        } else if (data.type === 'result') finish(resolve, data.result);
        else finish(reject, Object.assign(new Error(data.message), {
          inputError: data.inputError, accessError: data.accessError, localKind: data.localKind,
        }));
      };
      arm();
      try { worker.postMessage({ id, query, backend, precision, model, revision, modelId, queryPrefix }); }
      catch (error) { finish(reject, error); }
    });
  }

  function embed(query, { onProgress } = {}) {
    if (typeof query !== 'string' || !query || Array.from(query).length > 2000) {
      return Promise.reject(new Error('Escribe una consulta de hasta 2000 caracteres.'));
    }
    const previous = queries.get(query);
    if (previous) {
      if (onProgress) previous.listeners.add(onProgress);
      return previous.promise;
    }
    const listeners = new Set(onProgress ? [onProgress] : []);
    const notify = event => listeners.forEach(listener => listener(event));
    const token = generation;
    const promise = queue.then(async () => {
      if (token !== generation) throw new DOMException('Cálculo local detenido.', 'AbortError');
      if (typeof Worker !== 'function') throw localError('Este navegador no admite Web Workers.', 'unsupported');
      if (typeof WebAssembly !== 'object' || !WebAssembly.validate(simdProbe)) {
        throw localError('Este navegador no admite WebAssembly con SIMD, que necesita el modelo Q8.', 'unsupported');
      }
      let backend = selected;
      if (backend === 'auto') backend = preferredBackend();
      for (;;) {
        try {
          notify({ stage: 'start', backend });
          const result = await run(query, notify, backend);
          selected = backend;
          return result;
        } catch (error) {
          if (error.inputError) throw error;
          stop();
          if (error.name === 'AbortError' || token !== generation || error.accessError || error.localKind === 'network') throw error;
          if (device !== 'auto' || backend !== 'webgpu') throw error;
          notify({ stage: 'fallback', message: error.message });
          backend = selected = 'wasm';
        }
      }
    }).finally(() => { if (queries.get(query)?.promise === promise) queries.delete(query); });
    queue = promise.catch(() => {});
    queries.set(query, { promise, listeners });
    return promise;
  }

  function cancel() {
    generation++;
    queries.clear();
    cancelActive?.();
    stop();
  }
  return { embed, cancel, async dispose() { await queue; stop(); } };
}

export function embedQuery(text, { device = 'auto', precision = 'q4', onProgress, model, revision, modelId, queryPrefix = '' } = {}) {
  const key = JSON.stringify([device, precision, model, revision, modelId, queryPrefix]);
  if (!clients.has(key)) clients.set(key, createEmbedder({ device, precision, model, revision, modelId, queryPrefix }));
  return clients.get(key).embed(text, { onProgress });
}

export async function releaseEmbedder(device = 'auto', precision = 'q4', { model, revision, modelId, queryPrefix = '' } = {}) {
  const key = JSON.stringify([device, precision, model, revision, modelId, queryPrefix]);
  const client = clients.get(key);
  clients.delete(key);
  await client?.dispose();
}
