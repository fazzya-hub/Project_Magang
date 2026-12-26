import { renderAssessmentCard } from './assessmentView.js';
import { extractPdfT41Coordinates } from './pdfExtractor.js?v=20261226a';
import { initPromptModal } from './promptModal.js';
import { mountRichEditor } from './richEditor.js?v=20261226a';
import { escapeHtml } from './richTextCodec.js?v=20261226a';
import { createSitApiClient } from './sitApiClient.js?v=20261226a';
import {
  copyResultToWord,
  exportT42Document,
} from './sitClipboardExport.js?v=20261226a';

/**
 * [FE Controller]
 * Controller halaman utama Konversi T.4.1 -> T.4.2 (Pure Web PHP).
 * Mengelola koordinasi Pipeline:
 * - Stage 1: Coding Non-AI (`t41` PUEBI + Punctuation + Coordinate/DOCX Parser)
 * - Stage 2: AI Format Gatekeeper (`non_format_penulisan` vs `sesuai_format`) + Fixer + Feedback Loop
 * - Stage 3: Delegasi ke modul clipboard/export (`sitClipboardExport.js`), modal (`promptModal.js`), dan view (`assessmentView.js`)
 */
export function initSitConverterApp(rootEl) {
  const basePath = rootEl.dataset.basePath || '.';
  const api = createSitApiClient(basePath);

  const state = {
    extractedT41: null,
    fileT42: null,
    initialAiResult: null,
    editedResult: null,
    formatAssessment: null,
    lastAppliedFeedback: '',
    abortController: null,
    elapsedTimer: null,
  };

  // Elemen DOM
  const statusBadge = rootEl.querySelector('#sit-ollama-badge');
  const statusText = rootEl.querySelector('#sit-ollama-text');
  const historyBadgeCount = rootEl.querySelector('#sit-history-count');
  const ollamaAlert = rootEl.querySelector('#sit-ollama-alert');
  const globalError = rootEl.querySelector('#sit-global-error');
  const globalSuccess = rootEl.querySelector('#sit-global-success');

  const inputT41 = rootEl.querySelector('#sit-input-t41');
  const dropT41 = rootEl.querySelector('#sit-drop-t41');
  const nameT41 = rootEl.querySelector('#sit-name-t41');
  const btnPickT41 = rootEl.querySelector('#sit-btn-pick-t41');
  const rawWarnBox = rootEl.querySelector('#sit-raw-warnings');

  const inputT42 = rootEl.querySelector('#sit-input-t42');
  const dropT42 = rootEl.querySelector('#sit-drop-t42');
  const nameT42 = rootEl.querySelector('#sit-name-t42');
  const btnPickT42 = rootEl.querySelector('#sit-btn-pick-t42');

  const btnValidateAi = rootEl.querySelector('#sit-btn-validate-ai');
  const btnUseDraftDirect = rootEl.querySelector('#sit-btn-use-draft');
  const busyBox = rootEl.querySelector('#sit-busy-box');
  const busyLabel = rootEl.querySelector('#sit-busy-label');
  const btnCancelAi = rootEl.querySelector('#sit-btn-cancel-ai');

  const previewSection = rootEl.querySelector('#sit-preview-section');
  const previewMeta = rootEl.querySelector('#sit-preview-meta');
  const assessmentCard = rootEl.querySelector('#sit-assessment-card');
  const feedbackForm = rootEl.querySelector('#sit-feedback-form');
  const feedbackInput = rootEl.querySelector('#sit-feedback-input');
  const btnReviseFeedback = rootEl.querySelector('#sit-btn-revise');
  const btnCopyWord = rootEl.querySelector('#sit-btn-copy-word');
  const btnDownloadT42 = rootEl.querySelector('#sit-btn-download-t42');
  const btnDownloadT42Plain = rootEl.querySelector('#sit-btn-download-t42-plain');
  const exportSummary = rootEl.querySelector('#sit-export-summary');

  const promptModal = rootEl.querySelector('#sit-prompt-modal');
  const promptTextarea = rootEl.querySelector('#sit-prompt-textarea');
  const btnOpenPrompt = rootEl.querySelector('#sit-btn-open-prompt');
  const btnClosePrompt = rootEl.querySelector('#sit-btn-close-prompt');
  const btnSavePrompt = rootEl.querySelector('#sit-btn-save-prompt');

  const editorDiuji = mountRichEditor(rootEl.querySelector('#sit-editor-diuji'), {
    badgeText: '1.1',
    title: 'Fungsi-fungsi yang diuji',
    subtitle: "Kolom kanan baris 'Fungsi-fungsi yang diuji' pada T.4.2",
    onChange: (blocks) => {
      if (state.editedResult) state.editedResult.fungsi_diuji = blocks;
    },
    onReset: () => {
      if (!state.initialAiResult || !state.editedResult) return;
      state.editedResult.fungsi_diuji = structuredClone(state.initialAiResult.fungsi_diuji);
      editorDiuji.setBlocks(state.editedResult.fungsi_diuji, true);
    },
  });

  const editorTidakDiuji = mountRichEditor(rootEl.querySelector('#sit-editor-tidak-diuji'), {
    badgeText: '1.2',
    title: 'Fungsi-fungsi yang tidak diuji',
    subtitle: "Kolom kanan baris 'Fungsi-fungsi yang tidak diuji' pada T.4.2",
    onChange: (blocks) => {
      if (state.editedResult) state.editedResult.fungsi_tidak_diuji = blocks;
    },
    onReset: () => {
      if (!state.initialAiResult || !state.editedResult) return;
      state.editedResult.fungsi_tidak_diuji = structuredClone(state.initialAiResult.fungsi_tidak_diuji);
      editorTidakDiuji.setBlocks(state.editedResult.fungsi_tidak_diuji, true);
    },
  });

  function showError(msg) {
    globalError.querySelector('[data-text]').textContent = msg;
    globalError.classList.remove('sit-hidden');
  }

  function clearAlerts() {
    globalError.classList.add('sit-hidden');
    globalSuccess.classList.add('sit-hidden');
  }

  function showSuccess(msg) {
    globalSuccess.querySelector('[data-text]').textContent = msg;
    globalSuccess.classList.remove('sit-hidden');
  }

  function syncDownloadButtons() {
    const ready = Boolean(state.fileT42 && state.editedResult);
    btnDownloadT42.disabled = !ready;
    btnDownloadT42Plain.disabled = !ready;
    btnDownloadT42.textContent = state.fileT42
      ? '⬇ Download T.4.2 (.docx) — Auto-List'
      : 'Unggah File 2 (T.4.2 .docx) untuk Download';
  }

  function setBusy(isBusy, labelPrefix = 'AI sedang menilai & memvalidasi draf') {
    if (isBusy) {
      let sec = 0;
      busyLabel.textContent = `${labelPrefix} (0 dtk)...`;
      busyBox.classList.remove('sit-hidden');
      btnValidateAi.classList.add('sit-hidden');
      btnUseDraftDirect.classList.add('sit-hidden');
      btnReviseFeedback.disabled = true;
      btnDownloadT42.disabled = true;
      btnDownloadT42Plain.disabled = true;
      state.elapsedTimer = setInterval(() => {
        sec++;
        busyLabel.textContent = `${labelPrefix} (${sec} dtk)...`;
      }, 1000);
    } else {
      clearInterval(state.elapsedTimer);
      busyBox.classList.add('sit-hidden');
      btnValidateAi.classList.remove('sit-hidden');
      btnUseDraftDirect.classList.remove('sit-hidden');
      btnReviseFeedback.disabled = false;
      syncDownloadButtons();
    }
  }

  function renderAssessment(assessment, isDraftOnly = false) {
    renderAssessmentCard(assessmentCard, assessment, isDraftOnly);
  }

  function renderPreview(result, metaLabel, assessment = null, isDraftOnly = false) {
    state.editedResult = structuredClone(result);
    state.formatAssessment = assessment ? structuredClone(assessment) : null;
    previewSection.classList.remove('sit-hidden');
    previewMeta.textContent = metaLabel;
    renderAssessment(state.formatAssessment, isDraftOnly);
    editorDiuji.setBlocks(state.editedResult.fungsi_diuji, Boolean(state.initialAiResult));
    editorTidakDiuji.setBlocks(state.editedResult.fungsi_tidak_diuji, Boolean(state.initialAiResult));
    syncDownloadButtons();
  }

  async function refreshStatus() {
    statusBadge.className = 'sit-badge checking';
    statusText.textContent = 'Mengecek Ollama...';
    try {
      const data = await api.getStatus();
      historyBadgeCount.textContent = `${data.historyCount} Histori Koreksi`;
      const o = data.ollama;
      statusBadge.className = `sit-badge ${o.state}`;
      if (o.state === 'connected') {
        statusText.textContent = `AI Siap · ${o.activeModel}`;
        ollamaAlert.classList.add('sit-hidden');
      } else {
        statusText.textContent = o.state === 'model_missing' ? `Model ${o.activeModel} Belum Ada` : 'Ollama Belum Aktif';
        ollamaAlert.textContent = o.message;
        ollamaAlert.classList.remove('sit-hidden');
      }
    } catch (err) {
      statusBadge.className = 'sit-badge offline';
      statusText.textContent = 'Gagal Cek Server PHP';
      ollamaAlert.textContent = err.message;
      ollamaAlert.classList.remove('sit-hidden');
    }
  }

  async function handleSelectT41(file) {
    if (!file) return;
    clearAlerts();
    exportSummary.classList.add('sit-hidden');
    state.lastAppliedFeedback = '';
    nameT41.textContent = `Mengekstrak ${file.name}...`;
    dropT41.classList.remove('ready');

    try {
      let extracted;
      const lower = file.name.toLowerCase();
      if (lower.endsWith('.docx')) {
        extracted = await api.extractDocxDraft(file);
      } else if (lower.endsWith('.pdf')) {
        const pdfData = await extractPdfT41Coordinates(file, basePath);
        extracted = await api.buildPdfDraftOnServer(pdfData);
      } else {
        throw new Error('Format file T.4.1 harus .pdf atau .docx.');
      }

      state.extractedT41 = extracted;
      nameT41.textContent = file.name;
      btnPickT41.textContent = 'Ganti';
      dropT41.classList.add('ready');

      rawWarnBox.innerHTML = (extracted.warnings || [])
        .map((w) => `<div class="sit-alert warn" style="margin:8px 0 0;padding:6px 10px;">${escapeHtml(w)}</div>`)
        .join('');

      btnValidateAi.disabled = false;
      btnUseDraftDirect.disabled = false;
    } catch (err) {
      state.extractedT41 = null;
      nameT41.textContent = 'Klik atau seret file T.4.1 ke sini';
      rawWarnBox.innerHTML = '';
      btnValidateAi.disabled = true;
      btnUseDraftDirect.disabled = true;
      showError(err.message);
    }
  }

  function handleSelectT42(file) {
    if (!file) return;
    clearAlerts();
    exportSummary.classList.add('sit-hidden');
    if (!file.name.toLowerCase().endsWith('.docx')) {
      showError('Template laporan T.4.2 harus berformat .docx.');
      return;
    }
    state.fileT42 = file;
    nameT42.textContent = `${file.name} (${(file.size / 1024).toFixed(1)} KB)`;
    btnPickT42.textContent = 'Ganti';
    dropT42.classList.add('ready');
    syncDownloadButtons();
  }

  // Event wiring Upload T.4.1 & T.4.2
  btnPickT41.addEventListener('click', () => inputT41.click());
  inputT41.addEventListener('change', (e) => handleSelectT41(e.target.files?.[0]));
  dropT41.addEventListener('dragover', (e) => e.preventDefault());
  dropT41.addEventListener('drop', (e) => {
    e.preventDefault();
    handleSelectT41(e.dataTransfer.files?.[0]);
  });

  btnPickT42.addEventListener('click', () => inputT42.click());
  inputT42.addEventListener('change', (e) => handleSelectT42(e.target.files?.[0]));
  dropT42.addEventListener('dragover', (e) => e.preventDefault());
  dropT42.addEventListener('drop', (e) => {
    e.preventDefault();
    handleSelectT42(e.dataTransfer.files?.[0]);
  });

  // Jalur 1: Langsung pakai Draf Coding Non-AI (Stage 1) tanpa AI
  btnUseDraftDirect.addEventListener('click', () => {
    if (!state.extractedT41?.draftBlocks) return;
    clearAlerts();
    state.initialAiResult = structuredClone(state.extractedT41.draftBlocks);
    renderPreview(
      state.extractedT41.draftBlocks,
      'Draf Coding Non-AI (Stage 1) — Tanpa Penilaian AI',
      null,
      true
    );
  });

  // Jalur 2: AI Format Gatekeeper (Non-Format Penulisan vs Sesuai Format) + Fixer (Stage 2)
  btnValidateAi.addEventListener('click', async () => {
    if (!state.extractedT41) return;
    clearAlerts();
    exportSummary.classList.add('sit-hidden');
    state.lastAppliedFeedback = '';
    state.abortController = new AbortController();
    setBusy(true, 'AI sedang menilai non-format & memperbaiki draf');

    try {
      const res = await api.validateWithAi(
        {
          rawFungsiDiuji: state.extractedT41.rawFungsiDiuji,
          rawFungsiTidakDiuji: state.extractedT41.rawFungsiTidakDiuji,
          draftBlocks: state.extractedT41.draftBlocks,
          parserDiagnostics: state.extractedT41.diagnostics || null,
        },
        state.abortController.signal
      );

      state.initialAiResult = structuredClone(res.result);
      renderPreview(
        res.result,
        `Divalidasi ${res.modelUsed} (${(res.durationMs / 1000).toFixed(1)}s · ${res.usedFewShotCount} referensi aktif)`,
        res.formatAssessment || null,
        false
      );
      btnValidateAi.textContent = 'Validasi & Cek Ulang dengan AI';
    } catch (err) {
      if (err.name === 'AbortError') {
        showError('Pemrosesan AI dibatalkan oleh pengguna.');
      } else {
        showError(err.message);
      }
    } finally {
      state.abortController = null;
      setBusy(false);
    }
  });

  btnCancelAi.addEventListener('click', () => {
    state.abortController?.abort();
  });

  // Feedback Tertulis -> Revisi AI (Isi + Status Non-Format) & Simpan Otomatis ke Histori
  feedbackForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const note = feedbackInput.value.trim();
    if (!note || !state.extractedT41 || !state.editedResult) return;

    clearAlerts();
    state.abortController = new AbortController();
    setBusy(true, 'Merevisi preview & penilaian format sesuai feedback');

    try {
      const res = await api.reviseWithFeedback(
        {
          fileName: state.extractedT41.fileName,
          rawFungsiDiuji: state.extractedT41.rawFungsiDiuji,
          rawFungsiTidakDiuji: state.extractedT41.rawFungsiTidakDiuji,
          currentResult: state.editedResult,
          currentAssessment: state.formatAssessment,
          parserDiagnostics: state.extractedT41.diagnostics || null,
          feedbackNote: note,
        },
        state.abortController.signal
      );

      const payload = res.data;
      state.lastAppliedFeedback = note;
      feedbackInput.value = '';
      historyBadgeCount.textContent = `${res.historyCount} Histori Koreksi`;
      renderPreview(
        payload.result,
        `Direvisi ${payload.modelUsed} (${(payload.durationMs / 1000).toFixed(1)}s · ${payload.usedFewShotCount} referensi aktif)`,
        payload.formatAssessment || null,
        false
      );
      showSuccess('Hasil & status penilaian berhasil direvisi sesuai feedback dan tersimpan ke Histori Koreksi.');
    } catch (err) {
      showError(err.name === 'AbortError' ? 'Revisi feedback dibatalkan.' : err.message);
    } finally {
      state.abortController = null;
      setBusy(false);
    }
  });

  // Copy with Formatting (Native Word HTML + Plain Text)
  btnCopyWord.addEventListener('click', async () => {
    if (!state.editedResult) return;
    clearAlerts();
    try {
      const msg = await copyResultToWord(state.editedResult);
      showSuccess(msg);
    } catch (err) {
      showError(`Gagal menyalin ke clipboard: ${err.message}`);
    }
  });

  async function runExport(exportMode) {
    if (!state.fileT42 || !state.editedResult) return;
    clearAlerts();
    btnDownloadT42.disabled = true;
    btnDownloadT42Plain.disabled = true;

    try {
      await exportT42Document({
        api,
        fileT42: state.fileT42,
        editedResult: state.editedResult,
        exportMode,
        exportSummaryEl: exportSummary,
      });
    } catch (err) {
      showError(err.message);
    } finally {
      syncDownloadButtons();
    }
  }

  btnDownloadT42.addEventListener('click', () => runExport('autolist'));
  btnDownloadT42Plain.addEventListener('click', () => runExport('plain'));

  // Modal Inspect/Edit External Prompt (.txt)
  initPromptModal({
    modal: promptModal,
    textarea: promptTextarea,
    btnOpen: btnOpenPrompt,
    btnClose: btnClosePrompt,
    btnSave: btnSavePrompt,
    api,
    onSuccess: showSuccess,
    onError: showError,
  });

  rootEl.querySelector('#sit-btn-refresh').addEventListener('click', refreshStatus);
  rootEl.querySelector('#sit-btn-close-error').addEventListener('click', () => globalError.classList.add('sit-hidden'));
  rootEl.querySelector('#sit-btn-close-success').addEventListener('click', () => globalSuccess.classList.add('sit-hidden'));

  refreshStatus();
}
