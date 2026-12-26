# SIT Automator (T.4.1 → T.4.2) — Pure Web PHP Native

Versi Pure Web berbasis **PHP Native (8.2+) + Modular Vanilla JS**, dirancang agar mudah disisipkan sebagai halaman ke dalam aplikasi web PHP yang sudah ada (XAMPP / Laragon / Apache / Nginx).

## Fitur Utama

1. **Arsitektur Hybrid 2 Tahap (Non-AI Draft + AI Validator)**
   - **Stage 1 (Non-AI):** Mengekstrak dokumen T.4.1 dan membentuk draf awal (`DraftParserInterface` di `src/Parser/FriendParserAdapter.php` siap disambungkan ke fungsi parser non-AI milik anggota tim).
   - **Stage 2 (AI Validator — Ollama `qwen2.5:3b`):** Memvalidasi dan memperbaiki kesalahan format, *auto-list vs paragraf*, kalimat PDF terpotong, serta *bold/italic* menggunakan prompt eksternal.
2. **Prompt Eksternal di Luar Kodingan (`prompts/*.txt`)**
   - `prompts/system_prompt.txt` & `prompts/feedback_revise_prompt.txt` dapat diedit langsung melalui Notepad maupun modal **📝 Prompt (.txt)** di halaman web tanpa mengubah file PHP.
   - Struktur JSON Output tetap dikunci ketat melalui JSON Schema pada `OllamaClient.php`.
3. **Feedback Loop & Histori Koreksi Lokal (`storage/feedback_history.json`)**
   - Tersedia kolom feedback tertulis untuk revisi instan sekaligus penyimpanan aturan koreksi secara lokal (siap di-upgrade ke MySQL kapan saja melalui `FeedbackRepository`).
4. **DOCX XML Injector Non-Destruktif (`DocxPackage` + `DOMDocument`)**
   - Mendukung `ZipArchive` sekaligus memiliki fallback PKZIP berbasis `zlib` murni sehingga langsung jalan di XAMPP default meskipun `;extension=zip` belum diaktifkan.

---

## Pemetaan Frontend (FE) vs Backend (BE)

| Lapisan | Lokasi File / Folder | Eksekusi & Tanggung Jawab |
| :--- | :--- | :--- |
| **Entry & View (`[FE+SSR]`)** | `index.php`, `history.php`, `views/*.php` | Dirender PHP untuk merakit HTML awal siap tempel (embeddable via `$sitBasePath`) lalu memuat ES Modules FE. |
| **Frontend (`[FE]`)** | `assets/js/*.js`, `assets/css/sit-styles.css`, `assets/vendor/*` | Berjalan 100% di browser user: ekstraksi PDF koordinat (PDF.js), Live Editor WYSIWYG, kartu status AI, modal prompt, Clipboard Word, & trigger download `.docx`. |
| **Backend API (`[BE API]`)** | `api/*.php` | Endpoint JSON & biner `.docx` di server PHP (`_bootstrap.php`, `status.php`, `extract_draft.php`, `validate_ai.php`, `revise_feedback.php`, `history.php`, `prompt_preview.php`, `export_t42.php`). |
| **Backend Core (`[BE Core]`)** | `src/**/*.php`, `config/*`, `prompts/*`, `storage/*` | Parser DOCX & rule-based PUEBI (Stage 1), integrasi cURL Ollama `qwen2.5:3b` + prompt eksternal (Stage 2), Injector OOXML T.4.2 (Stage 3), & database histori JSON (`flock`). |

## Struktur Direktori

```text
sit-web-php/
├── index.php                           # [FE+SSR] Halaman utama standalone
├── history.php                         # [FE+SSR] Halaman Histori Koreksi standalone
├── DOKUMENTASI.md                      # Panduan arsitektur, stack, syntax, & source code
├── views/                              # [FE+SSR] Fragmen HTML siap tempel
│   ├── converter_page.php
│   └── history_page.php
├── assets/                             # [FE] Seluruh kode sisi browser (tanpa build step)
│   ├── css/sit-styles.css              # Styling scoped (.sit-app)
│   ├── vendor/                         # PDF.js offline (pdf.min.mjs & worker)
│   └── js/                             # ES Modules modular:
│       ├── pdfExtractor.js             # Ekstraksi PDF berbasis koordinat & deteksi tabel
│       ├── richTextCodec.js            # Konverter ContentBlock <-> HTML + escapeHtml bersama
│       ├── richEditor.js               # Komponen WYSIWYG 3 level + Reset
│       ├── assessmentView.js           # Renderer kartu status Non-Format Penulisan AI
│       ├── promptModal.js              # Pengelola modal Inspect/Edit System Prompt (.txt)
│       ├── sitClipboardExport.js       # Copy Word HTML & Export .docx (default 1.2 otomatis di BE)
│       ├── sitApiClient.js             # HTTP fetch wrapper ke api/*.php + baca X-SIT-Meta
│       ├── sitApp.js                   # Koordinator utama halaman konverter
│       └── historyApp.js               # Koordinator halaman histori koreksi
├── api/                                # [BE API] Controller HTTP JSON & download .docx
│   ├── _bootstrap.php
│   ├── status.php
│   ├── extract_draft.php
│   ├── validate_ai.php
│   ├── revise_feedback.php
│   ├── history.php
│   ├── prompt_preview.php
│   └── export_t42.php
├── src/                                # [BE Core] Logika bisnis PHP Native 8.2+
│   ├── bootstrap.php
│   ├── AppContainer.php
│   ├── Contracts/DraftParserInterface.php
│   ├── Parser/                         # Stage 1: Parser DOCX + PUEBI + Rule-Based Non-AI
│   │   ├── DocxT41Parser.php
│   │   ├── PuebiFormatter.php
│   │   ├── RuleBasedDraftBuilder.php
│   │   └── FriendParserAdapter.php
│   ├── AI/                             # Stage 2: Prompt Loader + Ollama Client + Validator
│   │   ├── PromptLoader.php
│   │   ├── OllamaClient.php
│   │   └── AiValidatorService.php
│   ├── Injector/                       # Stage 3: Injector Style & Numbering T.4.2 (.docx)
│   │   ├── StyleProfile.php
│   │   ├── NumberingManager.php
│   │   └── InjectorT42.php
│   ├── Storage/FeedbackRepository.php  # Penyimpanan feedback JSON dengan flock(LOCK_EX)
│   └── Support/                        # DocxPackage, XmlHelpers, SitLabels, BlockNormalizer
├── config/                             # [BE Config] Pengaturan Ollama & kamus PUEBI JSON
│   ├── app.php
│   └── puebi_dictionary.json
├── prompts/                            # [BE Prompts] Instruksi AI eksternal (.txt)
│   ├── system_prompt.txt
│   └── feedback_revise_prompt.txt
└── storage/                            # [BE Storage] Histori koreksi lokal (dilindungi .htaccess)
    ├── feedback_history.json
    └── .htaccess
```

---

## Cara Menjalankan di Lokal (XAMPP / PHP CLI)

1. Pastikan server lokal **Ollama** berjalan (`ollama serve` atau `start-ai.bat`) dan model `qwen2.5:3b` sudah tersedia.
   *(Catatan: Karena PHP memanggil Ollama dari sisi server via cURL, versi web ini bebas dari masalah CORS browser).*
2. Jalankan server PHP bawaan dari folder `c:\PKL\sit-web-php`:
   ```powershell
   C:\xampp1\php\php.exe -S localhost:8000
   ```
   Lalu buka di browser: `http://localhost:8000`
3. **Untuk menempelkan ke web PHP yang sudah ada:**
   Salin folder `sit-web-php` ke dalam direktori web Anda, lalu panggil fragmen halaman di dalam layout web Anda:
   ```php
   <?php
   $sitBasePath = '/sit-web-php'; // URL relatif menuju folder sit-web-php
   require __DIR__ . '/sit-web-php/views/converter_page.php';
   ?>
   ```

## Cara Menyambungkan Kode Non-AI Teman Anda

Buka file `src/Parser/FriendParserAdapter.php` dan hubungkan fungsi milik teman Anda pada method `parseDocxFile()` atau `buildDraftFromRaw()` agar keluarannya langsung masuk ke Stage 2 (`AiValidatorService`) untuk divalidasi oleh AI.
