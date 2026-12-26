import { blocksToPlainSummary, escapeHtml } from './richTextCodec.js';
import { createSitApiClient } from './sitApiClient.js';

/**
 * [FE Controller]
 * Controller halaman Histori Koreksi & Referensi AI.
 */
export function initHistoryApp(rootEl) {
  const basePath = rootEl.dataset.basePath || '.';
  const api = createSitApiClient(basePath);

  let allItems = [];
  const totalEl = rootEl.querySelector('#hist-stat-total');
  const activeEl = rootEl.querySelector('#hist-stat-active');
  const rulesEl = rootEl.querySelector('#hist-stat-rules');
  const searchInput = rootEl.querySelector('#hist-search');
  const btnClearAll = rootEl.querySelector('#hist-btn-clear-all');
  const listEl = rootEl.querySelector('#hist-list');
  const errBox = rootEl.querySelector('#hist-error');

  function showError(msg) {
    errBox.textContent = msg;
    errBox.classList.remove('sit-hidden');
  }

  function render() {
    const q = (searchInput.value || '').trim().toLowerCase();
    const activeIds = new Set(allItems.slice(0, 2).map((i) => i.id));
    const notesCount = allItems.filter((i) => Boolean(i.feedbackNote && i.feedbackNote.trim())).length;

    totalEl.textContent = String(allItems.length);
    activeEl.textContent = String(Math.min(allItems.length, 2));
    rulesEl.textContent = String(notesCount);
    btnClearAll.style.display = allItems.length > 0 ? 'inline-flex' : 'none';

    const filtered = allItems.filter((item) => {
      if (!q) return true;
      const d1 = blocksToPlainSummary(item.correctedOutput?.fungsi_diuji || []).toLowerCase();
      const d2 = blocksToPlainSummary(item.correctedOutput?.fungsi_tidak_diuji || []).toLowerCase();
      return (
        (item.sourceFileName || '').toLowerCase().includes(q) ||
        (item.feedbackNote || '').toLowerCase().includes(q) ||
        d1.includes(q) ||
        d2.includes(q)
      );
    });

    if (allItems.length === 0) {
      listEl.innerHTML = `
        <div style="border:1px dashed #cbd5e1;border-radius:14px;padding:38px 20px;text-align:center;color:#64748b;">
          <strong style="color:#334155;">Belum ada histori koreksi yang tersimpan</strong>
          <p style="margin:6px auto 0;max-width:440px;font-size:12.5px;">
            Koreksi atau feedback dari halaman Konversi T.4.1 → T.4.2 akan otomatis muncul di sini dan dijadikan acuan AI berikutnya.
          </p>
        </div>`;
      return;
    }

    if (filtered.length === 0) {
      listEl.innerHTML = `<div style="padding:28px;text-align:center;color:#64748b;font-size:13px;">Tidak ada histori yang cocok dengan "${escapeHtml(searchInput.value)}".</div>`;
      return;
    }

    listEl.innerHTML = filtered
      .map((item) => {
        const isActive = activeIds.has(item.id);
        const dateStr = item.createdAt ? new Date(item.createdAt).toLocaleString('id-ID') : '-';
        const sum1 = blocksToPlainSummary(item.correctedOutput?.fungsi_diuji || []);
        const sum2 = blocksToPlainSummary(item.correctedOutput?.fungsi_tidak_diuji || []);
        const cnt1 = (item.correctedOutput?.fungsi_diuji || []).length;
        const cnt2 = (item.correctedOutput?.fungsi_tidak_diuji || []).length;
        const assessment = item.formatAssessment || null;
        const isNonFormat = Boolean(
          assessment && (assessment.is_non_format || assessment.classification === 'non_format_penulisan')
        );

        return `
          <article class="sit-card" style="padding:16px;margin-bottom:14px;${isActive ? 'border-color:#c7d2fe;background:#eef2ff40;' : ''}">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;">
              <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
                <strong style="font-size:14px;">${escapeHtml(item.sourceFileName)}</strong>
                ${isActive ? '<span class="sit-ext-pill" style="background:#e0e7ff;color:#3730a3;">Aktif jadi Contoh AI</span>' : ''}
                ${
                  assessment
                    ? `<span class="sit-status-pill ${isNonFormat ? 'warn' : 'ok'}">${
                        isNonFormat ? '⚠️ Non-Format Penulisan' : '✅ Sesuai Format'
                      }</span>`
                    : ''
                }
                <span style="font-size:12px;color:#64748b;">${escapeHtml(dateStr)}</span>
              </div>
              <div style="display:flex;gap:8px;">
                <button type="button" class="sit-btn sit-btn-sm" data-toggle-raw="${escapeHtml(item.id)}">Lihat Teks Asli T.4.1</button>
                <button type="button" class="sit-btn sit-btn-sm sit-btn-danger-soft" data-delete-id="${escapeHtml(item.id)}">Hapus</button>
              </div>
            </div>

            ${
              assessment && assessment.summary
                ? `<div style="font-size:12px;color:#334155;margin-bottom:8px;"><b>Penilaian AI:</b> ${escapeHtml(assessment.summary)}</div>`
                : ''
            }

            ${
              item.feedbackNote
                ? `<div class="sit-alert warn" style="margin-bottom:10px;padding:8px 12px;"><div><b>Feedback Pengguna:</b> &ldquo;${escapeHtml(item.feedbackNote)}&rdquo;</div></div>`
                : ''
            }

            <div class="sit-grid-2 sit-hidden" data-raw-box="${escapeHtml(item.id)}" style="margin-bottom:10px;background:#0f172a;padding:12px;border-radius:10px;color:#e2e8f0;">
              <div>
                <div style="font-size:11px;color:#94a3b8;margin-bottom:4px;">Input Mentah T.4.1 — 1.1 Fungsi Diuji:</div>
                <pre class="sit-pre-dark" style="padding:6px;max-height:140px;">${escapeHtml(item.rawInput?.fungsi_diuji || '-')}</pre>
              </div>
              <div>
                <div style="font-size:11px;color:#94a3b8;margin-bottom:4px;">Input Mentah T.4.1 — 1.2 Fungsi Tidak Diuji:</div>
                <pre class="sit-pre-dark" style="padding:6px;max-height:140px;">${escapeHtml(item.rawInput?.fungsi_tidak_diuji || '-')}</pre>
              </div>
            </div>

            <div class="sit-grid-2">
              <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px;">
                <div style="font-size:12px;font-weight:700;margin-bottom:6px;">Hasil Koreksi 1.1 — Fungsi Diuji (${cnt1} blok)</div>
                <pre class="sit-pre" style="font-family:inherit;background:#fff;border:0;padding:0;">${escapeHtml(sum1)}</pre>
              </div>
              <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px;">
                <div style="font-size:12px;font-weight:700;margin-bottom:6px;">Hasil Koreksi 1.2 — Fungsi Tidak Diuji (${cnt2} blok)</div>
                <pre class="sit-pre" style="font-family:inherit;background:#fff;border:0;padding:0;">${escapeHtml(sum2)}</pre>
              </div>
            </div>
          </article>
        `;
      })
      .join('');
  }

  async function loadAll() {
    errBox.classList.add('sit-hidden');
    try {
      const res = await api.listHistory();
      allItems = res.items || [];
      render();
    } catch (err) {
      showError(err.message);
    }
  }

  searchInput.addEventListener('input', render);

  listEl.addEventListener('click', async (e) => {
    const rawBtn = e.target.closest('button[data-toggle-raw]');
    if (rawBtn) {
      const id = rawBtn.dataset.toggleRaw;
      const box = listEl.querySelector(`[data-raw-box="${CSS.escape(id)}"]`);
      if (box) {
        const hidden = box.classList.toggle('sit-hidden');
        rawBtn.textContent = hidden ? 'Lihat Teks Asli T.4.1' : 'Sembunyikan Teks Asli';
      }
      return;
    }

    const delBtn = e.target.closest('button[data-delete-id]');
    if (delBtn) {
      try {
        const res = await api.deleteHistory(delBtn.dataset.deleteId);
        allItems = res.items || [];
        render();
      } catch (err) {
        showError(err.message);
      }
    }
  });

  btnClearAll.addEventListener('click', async () => {
    if (!confirm('Hapus seluruh histori koreksi & aturan feedback?')) return;
    try {
      await api.clearHistory();
      allItems = [];
      render();
    } catch (err) {
      showError(err.message);
    }
  });

  loadAll();
}
