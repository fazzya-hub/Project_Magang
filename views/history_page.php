<?php
/**
 * Komponen Halaman Histori Koreksi AI (Embeddable PHP Fragment).
 *
 * Cara menempelkan ke halaman web PHP yang sudah ada:
 *   $sitBasePath = '/path/ke/sit-web-php';
 *   require '/path/fisik/sit-web-php/views/history_page.php';
 */
$sitBasePath = isset($sitBasePath) ? rtrim((string) $sitBasePath, '/') : '.';
$histAppId = 'sit-history-root';
require_once dirname(__DIR__) . '/src/bootstrap.php';
$histCfg = (new \App\AppContainer())->config();
$histModelName = (string) ($histCfg['ollama']['model'] ?? 'qwen2.5:3b');
$histActiveLimit = (int) ($histCfg['few_shot']['active_limit'] ?? 2);
?>
<link rel="stylesheet" href="<?= htmlspecialchars($sitBasePath, ENT_QUOTES) ?>/assets/css/sit-styles.css">

<div id="<?= $histAppId ?>" class="sit-app" data-base-path="<?= htmlspecialchars($sitBasePath, ENT_QUOTES) ?>">
  <div class="sit-card sit-header">
    <div class="sit-brand">
      <div class="sit-logo">HIS</div>
      <div>
        <h1 class="sit-title">Histori Koreksi &amp; Referensi AI</h1>
        <p class="sit-subtitle">Daftar koreksi dokumen T.4.1 → T.4.2 &amp; catatan feedback yang dipelajari otomatis oleh AI.</p>
      </div>
    </div>

    <div class="sit-header-actions">
      <span class="sit-badge checking">Model Terkunci: <?= htmlspecialchars($histModelName, ENT_QUOTES) ?></span>
      <a href="<?= htmlspecialchars($sitBasePath, ENT_QUOTES) ?>/index.php" class="sit-btn sit-btn-sm sit-btn-primary">← Kembali ke Konverter</a>
    </div>
  </div>

  <div id="hist-error" class="sit-alert error sit-hidden"></div>

  <div class="sit-grid-3" style="margin-bottom:18px;">
    <div class="sit-card" style="padding:16px;">
      <div style="font-size:12px;color:#64748b;">Total Histori Tersimpan</div>
      <div style="margin-top:4px;font-size:24px;font-weight:800;"><span id="hist-stat-total">0</span> <span style="font-size:13px;font-weight:400;color:#64748b;">dokumen</span></div>
    </div>
    <div class="sit-card" style="padding:16px;border-color:#c7d2fe;background:#eef2ff40;">
      <div style="font-size:12px;color:#4338ca;font-weight:600;">Referensi Few-Shot Aktif</div>
      <div style="margin-top:4px;font-size:24px;font-weight:800;color:#1e1b4b;"><span id="hist-stat-active">0</span> <span style="font-size:13px;font-weight:400;color:#4338ca;">/ <?= $histActiveLimit ?> terbaru</span></div>
    </div>
    <div class="sit-card" style="padding:16px;">
      <div style="font-size:12px;color:#64748b;">Aturan Feedback Tertulis</div>
      <div style="margin-top:4px;font-size:24px;font-weight:800;"><span id="hist-stat-rules">0</span> <span style="font-size:13px;font-weight:400;color:#64748b;">aturan aktif</span></div>
    </div>
  </div>

  <div class="sit-card" style="padding:18px;">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;padding-bottom:14px;margin-bottom:14px;border-bottom:1px solid #f1f5f9;">
      <input id="hist-search" type="text" class="sit-input" style="max-width:420px;"
        placeholder="Cari nama file T.4.1, catatan feedback, atau isi fungsi...">
      <button type="button" id="hist-btn-clear-all" class="sit-btn sit-btn-sm sit-btn-danger-soft" style="display:none;">
        🗑 Bersihkan Semua Histori
      </button>
    </div>

    <div id="hist-list"></div>
  </div>
</div>

<script type="module">
  import { initHistoryApp } from <?= json_encode($sitBasePath . '/assets/js/historyApp.js') ?>;
  initHistoryApp(document.getElementById(<?= json_encode($histAppId) ?>));
</script>
