/**
 * Demo Chunk Uploader (vanilla JS)
 * Features:
 *  - Resume: upload only missing chunks (asks server status)
 *  - Parallel upload with concurrency limit
 *
 * Endpoints:
 *  GET  /chunk-uploader/status/{upload_id}?total_chunks=N
 *  POST /chunk-uploader/chunk
 *  POST /chunk-uploader/complete
 *
 * If using web middleware, include <meta name="csrf-token" content="...">
 */
(function () {
  const DEFAULT_CHUNK_SIZE = 2 * 1024 * 1024; // 2MB
  const DEFAULT_CONCURRENCY = 4;
  const MAX_RETRY = 3;

  function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  function headers(extra = {}) {
    const h = Object.assign({}, extra);
    if (csrfToken()) h['X-CSRF-TOKEN'] = csrfToken();
    return h;
  }

  function makeUploadId() {
    return 'up_' + Date.now() + '_' + Math.random().toString(16).slice(2);
  }

  async function postChunk(url, formData) {
    const res = await fetch(url, {
      method: 'POST',
      headers: headers(), // CSRF if available
      body: formData
    });

    if (!res.ok) {
      const txt = await res.text().catch(() => '');
      throw new Error('Chunk upload failed: ' + res.status + ' ' + txt);
    }
    return res.json();
  }

  async function getStatus(prefix, uploadId, totalChunks) {
    const url = `${prefix}/status/${encodeURIComponent(uploadId)}?total_chunks=${encodeURIComponent(totalChunks)}`;
    const res = await fetch(url, {
      method: 'GET',
      headers: headers()
    });

    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) throw new Error(data.message || 'Status failed');
    return data;
  }

  async function completeUpload(prefix, uploadId, totalChunks, file) {
    const res = await fetch(prefix + '/complete', {
      method: 'POST',
      headers: headers({ 'Content-Type': 'application/json' }),
      body: JSON.stringify({
        upload_id: uploadId,
        total_chunks: totalChunks,
        file_name: file.name
      })
    });

    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) {
      throw new Error(data.message || 'Complete failed');
    }
    return data;
  }

  function sleep(ms) { return new Promise(r => setTimeout(r, ms)); }

  // Promise pool for concurrency
  async function runPool(items, worker, concurrency) {
    const queue = items.slice();
    const workers = new Array(Math.max(1, concurrency)).fill(0).map(async () => {
      while (queue.length) {
        const item = queue.shift();
        if (item === undefined) return;
        await worker(item);
      }
    });
    await Promise.all(workers);
  }

  /**
   * Upload a file using chunks, with resume + parallel upload.
   *
   * @param {Object} opts
   * @param {File} opts.file
   * @param {string} [opts.prefix='/chunk-uploader']
   * @param {number} [opts.chunkSize=2MB]
   * @param {number} [opts.concurrency=4]
   * @param {string} [opts.uploadId] If provided, will resume same upload id
   * @param {(percent:number, info:Object)=>void} [opts.onProgress]
   */
  window.chunkUploaderUpload = async function ({
    file,
    prefix = '/chunk-uploader',
    chunkSize = DEFAULT_CHUNK_SIZE,
    concurrency = DEFAULT_CONCURRENCY,
    uploadId = null,
    onProgress = (p) => console.log('progress', p),
  }) {
    if (!file) throw new Error('file is required');

    const id = uploadId || makeUploadId();
    const totalChunks = Math.ceil(file.size / chunkSize);

    // Resume: ask server what it already has
    const status = await getStatus(prefix, id, totalChunks);
    const already = new Set((status.received || []).map(n => Number(n)));

    // Build missing indexes
    const missing = [];
    for (let i = 0; i < totalChunks; i++) {
      if (!already.has(i)) missing.push(i);
    }

    // Progress baseline
    let done = already.size;
    const report = () => {
      const percent = Math.floor((done / totalChunks) * 100);
      onProgress(percent, { done, totalChunks, uploadId: id, missing: missing.length });
    };
    report();

    // Upload only missing chunks (parallel)
    await runPool(missing, async (index) => {
      const start = index * chunkSize;
      const end = Math.min(file.size, start + chunkSize);
      const chunkBlob = file.slice(start, end);

      let attempt = 0;
      while (true) {
        try {
          const fd = new FormData();
          fd.append('upload_id', id);
          fd.append('chunk_index', index);
          fd.append('total_chunks', totalChunks);
          fd.append('file_name', file.name);
          fd.append('file_size', file.size);
          fd.append('file_type', file.type || '');
          fd.append('chunk', chunkBlob, `chunk_${index}`);

          await postChunk(prefix + '/chunk', fd);

          done++;
          report();
          break;
        } catch (e) {
          attempt++;
          if (attempt >= MAX_RETRY) throw e;
          await sleep(500 * attempt);
        }
      }
    }, concurrency);

    // Merge
    const result = await completeUpload(prefix, id, totalChunks, file);
    onProgress(100, { done: totalChunks, totalChunks, uploadId: id, missing: 0, completed: true });
    return result;
  };
})();
