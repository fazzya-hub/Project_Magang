<?php
/**
 * Komponen Halaman Utama Konversi T.4.1 -> T.4.2 (Embeddable PHP Fragment).
 *
 * Cara menempelkan ke halaman web PHP yang sudah ada:
 *   $sitBasePath = '/path/ke/sit-web-php'; // opsional, default '.'
 *   require '/path/fisik/sit-web-php/views/converter_page.php';
 */
$sitBasePath = isset($sitBasePath) ? rtrim((string) $sitBasePath, '/') : '.';
$sitAppId = 'sit-converter-root';
require_once dirname(__DIR__) . '/src/bootstrap.php';
$convCfg = (new \App\AppContainer())->config();
$convModelName = (string) ($convCfg['ollama']['model'] ?? 'qwen2.5:3b');
?>
<link rel="stylesheet" href="<?= htmlspecialchars($sitBasePath, ENT_QUOTES) ?>/assets/css/sit-styles.css">

<div id="<?= $sitAppId ?>" class="sit-app" data-base-path="<?= htmlspecialchars($sitBasePath, ENT_QUOTES) ?>">
  <!-- Header Status & Navigasi -->
  <div class="sit-card sit-header">
    <div class="sit-brand">
      <div class="sit-logo">SIT</div>
      <div>
        <h1 class="sit-title">SIT Automator <span style="color:#4f46e5;">T.4.1 → T.4.2</span></h1>
        <p class="sit-subtitle">Hybrid Pipeline: Draf Non-AI + AI Validator (Ollama <?= htmlspecialchars($convModelName, ENT_QUOTES) ?>) · Prompt Eksternal (.txt)</p>
      </div>
    </div>

    <div class="sit-header-actions">
      <span id="sit-ollama-badge" class="sit-badge checking">
        <span class="sit-badge-dot"></span>
        <span id="sit-ollama-text">Mengecek Ollama...</span>
      </span>

      <button type="button" id="sit-btn-refresh" class="sit-btn sit-btn-sm" title="Segarkan status Ollama">↻ Cek AI</button>
      <button type="button" id="sit-btn-open-prompt" class="sit-btn sit-btn-sm" title="Lihat / edit prompts/system_prompt.txt">📝 Prompt (.txt)</button>
      <a href="<?= htmlspecialchars($sitBasePath, ENT_QUOTES) ?>/history.php" class="sit-btn sit-btn-sm sit-btn-indigo-soft">
        <span id="sit-history-count">0 Histori Koreksi</span>
      </a>
    </div>
  </div>

  <div id="sit-ollama-alert" class="sit-alert warn sit-hidden"></div>

  <div id="sit-global-error" class="sit-alert error sit-hidden">
    <span data-text></span>
    <button type="button" id="sit-btn-close-error" class="sit-btn sit-btn-sm">✕</button>
  </div>

  <div id="sit-global-success" class="sit-alert success sit-hidden">
    <span data-text></span>
    <button type="button" id="sit-btn-close-success" class="sit-btn sit-btn-sm">✕</button>
  </div>

  <!-- Langkah 1: Upload T.4.1 & T.4.2 -->
  <section style="margin-bottom:20px;">
    <h2 class="sit-section-label">1. Dokumen Sumber (T.4.1) &amp; Template Laporan (T.4.2)</h2>

    <div class="sit-grid-2" style="margin-bottom:14px;">
      <!-- File 1: T.4.1 -->
      <div id="sit-drop-t41" class="sit-dropzone">
        <input id="sit-input-t41" type="file" accept=".pdf,.docx" class="sit-hidden">
        <div class="sit-dropzone-row">
          <div class="sit-file-info">
            <div class="sit-file-title">
              <span>File 1: Rencana SIT (T.4.1)</span>
              <span class="sit-ext-pill">.pdf / .docx</span>
            </div>
            <p id="sit-name-t41" class="sit-file-name">Klik atau seret file T.4.1 ke sini</p>
          </div>
          <button type="button" id="sit-btn-pick-t41" class="sit-btn sit-btn-sm">Pilih</button>
        </div>

        <div id="sit-raw-warnings"></div>
      </div>

      <!-- File 2: T.4.2 -->
      <div id="sit-drop-t42" class="sit-dropzone">
        <input id="sit-input-t42" type="file" accept=".docx" class="sit-hidden">
        <div class="sit-dropzone-row">
          <div class="sit-file-info">
            <div class="sit-file-title">
              <span>File 2: Template Laporan SIT (T.4.2)</span>
              <span class="sit-ext-pill">.docx</span>
            </div>
            <p id="sit-name-t42" class="sit-file-name">Klik atau seret template T.4.2 (.docx) ke sini</p>
          </div>
          <button type="button" id="sit-btn-pick-t42" class="sit-btn sit-btn-sm">Pilih</button>
        </div>
      </div>
    </div>

    <!-- Tombol Aksi Stage 1 & Stage 2 -->
    <div style="display:flex;flex-wrap:wrap;gap:10px;">
      <button type="button" id="sit-btn-validate-ai" class="sit-btn sit-btn-primary" style="flex:2;min-width:240px;" disabled>
        ✨ Validasi, Cek Non-Format &amp; Rapikan dengan AI (Ollama)
      </button>
      <button type="button" id="sit-btn-use-draft" class="sit-btn sit-btn-indigo-soft" style="flex:1;min-width:190px;" disabled>
        Pakai Draf Coding Non-AI Langsung
      </button>
    </div>

    <div id="sit-busy-box" class="sit-alert info sit-hidden" style="margin-top:10px;align-items:center;">
      <span id="sit-busy-label" style="font-weight:600;">Memproses...</span>
      <button type="button" id="sit-btn-cancel-ai" class="sit-btn sit-btn-sm">Batal</button>
    </div>
  </section>

  <!-- Langkah 2: Live Preview, Penilaian Non-Format, Feedback & Export -->
  <section id="sit-preview-section" class="sit-hidden">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;">
      <h2 class="sit-section-label" style="margin:0;">2. Penilaian Non-Format, Live Preview &amp; Feedback</h2>
      <span id="sit-preview-meta" style="font-size:12px;color:#64748b;"></span>
    </div>

    <div id="sit-assessment-card" class="sit-assessment-card sit-hidden"></div>

    <div class="sit-grid-2" style="margin-bottom:14px;">
      <div id="sit-editor-diuji"></div>
      <div id="sit-editor-tidak-diuji"></div>
    </div>

    <!-- Form Feedback Revisi AI -->
    <form id="sit-feedback-form" class="sit-card" style="padding:14px;background:#eef2ff55;border-color:#c7d2fe;margin-bottom:14px;">
      <label for="sit-feedback-input" style="display:block;font-size:12.5px;font-weight:700;color:#1e1b4b;margin-bottom:8px;">
        Ada format, auto-list, atau status non-format penulisan yang kurang pas? Beri Feedback Revisi ke AI:
      </label>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <input id="sit-feedback-input" type="text" class="sit-input" style="flex:1;min-width:220px;"
          placeholder="Contoh: Kalimat pertama jadikan paragraf pengantar, atau tandai ini masuk non-format penulisan...">
        <button type="submit" id="sit-btn-revise" class="sit-btn sit-btn-primary">Revisi &amp; Pelajari</button>
      </div>
      <p style="margin:6px 0 0;font-size:11.5px;color:#475569;">
        AI langsung merevisi preview maupun status penilaian format, lalu menyimpan catatan feedback ke <code>storage/feedback_history.json</code>.
      </p>
    </form>

    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
      <button type="button" id="sit-btn-copy-word" class="sit-btn sit-btn-indigo-soft">
        📋 Copy with Formatting (Word)
      </button>
    </div>

    <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
      <button type="button" id="sit-btn-download-t42" class="sit-btn sit-btn-success" style="flex:2;min-width:240px;" disabled>
        ⬇ Download T.4.2 (.docx) — Auto-List
      </button>
      <button type="button" id="sit-btn-download-t42-plain" class="sit-btn sit-btn-indigo-soft" style="flex:1;min-width:210px;" disabled>
        ⬇ Download T.4.2 — Tanpa Auto-List
      </button>
    </div>

    <div id="sit-export-summary" class="sit-alert success sit-hidden"></div>
  </section>

  <!-- Modal Editor Prompt Eksternal (.txt) -->
  <div id="sit-prompt-modal" class="sit-modal-backdrop" role="dialog" aria-modal="true">
    <div class="sit-modal">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
        <div>
          <h3 style="margin:0;font-size:15px;font-weight:700;">Prompt Eksternal AI Validator (<code>prompts/system_prompt.txt</code>)</h3>
          <p style="margin:2px 0 0;font-size:12px;color:#64748b;">Ubah aturan bahasa &amp; auto-list di sini atau edit langsung file <code>.txt</code> tanpa menyentuh kode PHP.</p>
        </div>
        <button type="button" id="sit-btn-close-prompt" class="sit-btn sit-btn-sm">✕</button>
      </div>
      <textarea id="sit-prompt-textarea" class="sit-textarea" rows="15" style="font-family:ui-monospace,Consolas,monospace;font-size:12px;"></textarea>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" id="sit-btn-save-prompt" class="sit-btn sit-btn-primary">Simpan ke system_prompt.txt</button>
      </div>
    </div>
  </div>
</div>

<script type="module">
  import { initSitConverterApp } from <?= json_encode($sitBasePath . '/assets/js/sitApp.js?v=20261226a') ?>;
  initSitConverterApp(document.getElementById(<?= json_encode($sitAppId) ?>));
</script>
