import {
  blocksToPlainSummary,
  blocksToWordClipboardHtml,
  escapeHtml,
} from './richTextCodec.js?v=20261226a';

/**
 * [FE Clipboard Module]
 * Menyalin hasil bagian 1.1 & 1.2 ke Clipboard sebagai Rich HTML Word + Plain Text fallback.
 *
 * @param {{ fungsi_diuji?: Array, fungsi_tidak_diuji?: Array }} editedResult
 * @returns {Promise<string>} Pesan sukses yang siap ditampilkan di UI.
 */
export async function copyResultToWord(editedResult) {
  const diuji = editedResult?.fungsi_diuji || [];
  const tidakDiuji = editedResult?.fungsi_tidak_diuji || [];

  const html = blocksToWordClipboardHtml(diuji, tidakDiuji);
  const plain =
    '=== 1.1 Fungsi-fungsi yang diuji ===\n' +
    blocksToPlainSummary(diuji) +
    '\n\n=== 1.2 Fungsi-fungsi yang tidak diuji ===\n' +
    blocksToPlainSummary(tidakDiuji);

  if (navigator.clipboard && navigator.clipboard.write && typeof ClipboardItem !== 'undefined') {
    await navigator.clipboard.write([
      new ClipboardItem({
        'text/html': new Blob([html], { type: 'text/html' }),
        'text/plain': new Blob([plain], { type: 'text/plain' }),
      }),
    ]);
    return 'Berhasil disalin ke Clipboard dengan format Bookman Old Style 10pt (siap paste ke Word).';
  }

  await navigator.clipboard.writeText(plain);
  return 'Tersalin ke Clipboard (Plain Text).';
}

/**
 * [FE View Helper]
 * Merender ringkasan metadata hasil export .docx T.4.2 dari Backend.
 *
 * @param {HTMLElement|null} exportSummaryEl
 * @param {object|null} meta
 */
export function renderExportSummary(exportSummaryEl, meta) {
  if (!exportSummaryEl || !meta) return;

  exportSummaryEl.innerHTML = `
    <div>
      <strong>Berhasil men-generate ${escapeHtml(meta.outputFileName)}</strong> (${
    meta.exportMode === 'plain' ? 'Tanpa Auto-List' : 'Auto-List'
  })<br>
      Style diwarisi: <b>${escapeHtml(meta.inheritedFont)}</b> (${escapeHtml(
    meta.inheritedFontSizePt
  )}) ·
      Word <code>w:numId</code>: ${escapeHtml(meta.testedNumId ?? 'plain')} / ${escapeHtml(
    meta.untestedNumId ?? 'plain'
  )}<br>
      Disuntikkan ${meta.testedBlocksWritten} blok (Diuji) &amp; ${
    meta.untestedBlocksWritten
  } blok (Tidak Diuji) tanpa merusak kop surat maupun margin.
      ${(meta.warnings || [])
        .map((w) => `<div style="margin-top:4px;color:#92400e;">Catatan: ${escapeHtml(w)}</div>`)
        .join('')}
    </div>
  `;
  exportSummaryEl.classList.remove('sit-hidden');
}

/**
 * [FE Export Helper]
 * Memanggil endpoint BE export `.docx` lalu memicu download file Blob di browser.
 *
 * @param {{
 *   api: { exportT42: Function },
 *   fileT42: File,
 *   editedResult: object,
 *   exportMode: 'autolist'|'plain',
 *   exportSummaryEl: HTMLElement|null
 * }} opts
 */
export async function exportT42Document({
  api,
  fileT42,
  editedResult,
  exportMode,
  exportSummaryEl,
}) {
  const { blob, meta } = await api.exportT42(fileT42, editedResult, exportMode);
  const fallbackSuffix = exportMode === 'plain' ? '_Terisi_TanpaAutoList.docx' : '_Terisi.docx';
  const outName =
    meta?.outputFileName || `${fileT42.name.replace(/\.docx$/i, '')}${fallbackSuffix}`;

  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = outName;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  setTimeout(() => URL.revokeObjectURL(url), 5000);

  renderExportSummary(exportSummaryEl, meta);
}
