/**
 * Klien Fetch API menuju endpoint PHP di `api/*.php`.
 * Seluruh endpoint menggunakan base path relatif agar halaman mudah disisipkan ke web PHP apa saja.
 */
export function createSitApiClient(basePath = '.') {
  const cleanBase = basePath.replace(/\/+$/, '');
  const endpoint = (path) => `${cleanBase}/api/${path}`;

  async function requestJson(path, options = {}) {
    const res = await fetch(endpoint(path), options);
    const data = await res.json().catch(() => null);
    if (!res.ok || !data?.ok) {
      throw new Error(data?.error || `Permintaan API ${path} gagal (HTTP ${res.status}).`);
    }
    return data;
  }

  return {
    getStatus: () => requestJson('status.php'),

    extractDocxDraft: async (file) => {
      const form = new FormData();
      form.append('file', file);
      const res = await requestJson('extract_draft.php', { method: 'POST', body: form });
      return res.data;
    },

    buildPdfDraftOnServer: async (pdfExtracted) => {
      const res = await requestJson('extract_draft.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(pdfExtracted),
      });
      return res.data;
    },

    validateWithAi: async (payload, signal) => {
      const res = await requestJson('validate_ai.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
        signal,
      });
      return res.data;
    },

    reviseWithFeedback: async (payload, signal) => {
      return requestJson('revise_feedback.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
        signal,
      });
    },

    listHistory: () => requestJson('history.php'),

    deleteHistory: (id) =>
      requestJson('history.php', {
        method: 'DELETE',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id }),
      }),

    clearHistory: () =>
      requestJson('history.php', {
        method: 'DELETE',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ clearAll: true }),
      }),

    getPrompt: () => requestJson('prompt_preview.php'),

    savePrompt: (systemPrompt) =>
      requestJson('prompt_preview.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ systemPrompt }),
      }),

    exportT42: async (t42File, mapping, exportMode = 'autolist') => {
      const form = new FormData();
      form.append('t42', t42File);
      form.append('mapping', JSON.stringify(mapping));
      form.append('exportMode', exportMode);

      const res = await fetch(endpoint('export_t42.php'), {
        method: 'POST',
        body: form,
      });

      const contentType = res.headers.get('Content-Type') || '';
      if (!res.ok || contentType.includes('application/json')) {
        const errData = await res.json().catch(() => null);
        throw new Error(errData?.error || `Gagal export T.4.2 (HTTP ${res.status}).`);
      }

      const blob = await res.blob();
      const metaRaw = res.headers.get('X-SIT-Meta');
      let meta = null;
      if (metaRaw) {
        try {
          const jsonStr = decodeURIComponent(escape(atob(metaRaw)));
          meta = JSON.parse(jsonStr);
        } catch {
          meta = null;
        }
      }

      return { blob, meta };
    },
  };
}
