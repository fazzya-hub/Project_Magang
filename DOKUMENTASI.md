# Dokumentasi Arsitektur, Source Code, Stack & Syntax — SIT Automator (`T.4.1 → T.4.2`)

Dokumen ini disusun sebagai bahan belajar dan referensi teknis lengkap untuk proyek **SIT Automator (`sit-web-php`)**: sistem hybrid otomasi konversi ruang lingkup pengujian dari **Rencana SIT (T.4.1)** ke **Laporan SIT (T.4.2)** berbasis **PHP Native 8.2+**, **Modular Vanilla JS**, **Engine Rule-Based PUEBI**, dan **AI Lokal Ollama (`qwen2.5:3b`)**.

---

## 1. Gambaran Umum & Prinsip Kerja Sistem

Sistem ini memisahkan secara tegas **sumber isi teks** dan **patokan format dokumen**:
- **Isi teks** diambil dari dokumen **T.4.1** (`.pdf` atau `.docx`), dirapikan dulu oleh coding aturan Non-AI (Stage 1), lalu dinilai & dibetulkan kesalahannya oleh AI (Stage 2) tanpa meringkas/menghilangkan fungsi asli.
- **Patokan format (font, ukuran huruf, alignment, jarak paragraf, serta penomoran Auto-List)** diwarisi langsung dari file template **T.4.2** (`.docx`) yang diunggah pada saat ekspor (Stage 3).

```mermaid
flowchart LR
    T41["Upload T.4.1 (PDF / DOCX)"] --> S1["Stage 1: Ekstraksi & Coding Non-AI"]
    S1 -->|"PDF.js / DocxT41Parser + PuebiFormatter"| DRAFT["Draf Awal + Diagnostik Parser"]
    PROMPT["Prompt Eksternal (.txt)"] --> S2["Stage 2: AI Gatekeeper & Fixer (Ollama qwen2.5:3b)"]
    HIST["Histori Feedback (.json)"] --> S2
    DRAFT --> S2
    S2 --> GUARD["BlockNormalizer (Guardrail Auto-List)"]
    GUARD --> UI["Live Preview + Status Non-Format Penulisan"]
    UI -->|"Revisi Feedback"| S2
    UI -->|"Simpan Koreksi"| HIST
    T42["Upload Template T.4.2 (.docx)"] --> S3["Stage 3: InjectorT42 (Auto-List / Tanpa Auto-List)"]
    UI --> S3
    S3 --> OUT["Download T.4.2 Terisi (.docx) / Copy Word HTML"]
```

---

## 2. Tech Stack yang Digunakan

| Lapisan | Teknologi / Library | Peran & Alasan Dipakai |
| :--- | :--- | :--- |
| **Backend** | **PHP Native `8.2+`** | Tanpa framework/Composer agar ringan dan mudah ditempel (*embed*) ke aplikasi web PHP eksisting (XAMPP/Apache/Nginx). Memakai strict types (`declare(strict_types=1)`) & autoloader PSR-4 mandiri. |
| **Ekstensi PHP** | `cURL`, `DOMDocument`, `zlib` (`ZipArchive` opsional) | `cURL` untuk memanggil Ollama dari sisi server (bebas CORS); `DOMDocument` untuk manipulasi OOXML `.docx`; `DocxPackage` otomatis memakai `zlib` murni jika `;extension=zip` di XAMPP belum aktif. |
| **Frontend** | **HTML5 + Modular Vanilla JS (ES Modules)** | Tidak butuh build tool (`npm`, `webpack`, `vite`). Memakai `import/export` langsung di browser, `contenteditable` untuk Live Preview WYSIWYG, dan `ClipboardItem` untuk Copy ke Word. |
| **PDF Parser** | **PDF.js (`assets/vendor/pdf.min.mjs`)** | Berjalan 100% offline di sisi browser untuk membaca teks PDF beserta koordinat `X/Y`, lebar glyph, dan metadata font (*bold/italic*). |
| **Styling** | **CSS Scoped (`.sit-app`)** | Seluruh CSS dibungkus prefix `.sit-app` di `assets/css/sit-styles.css` agar tidak bentrok dengan CSS aplikasi induk ketika disisipkan. |
| **AI Lokal** | **Ollama (`http://localhost:11434`) — `qwen2.5:3b`** | Berjalan lokal di server/laptop tanpa mengirim dokumen rahasia ke internet. Mengunci output JSON menggunakan fitur *Structured Outputs* (`format` JSON Schema). |
| **Penyimpanan & Aturan** | **`.txt` Eksternal + JSON Lokal** | `prompts/*.txt` menyimpan aturan instruksi AI; `config/puebi_dictionary.json` menyimpan kamus istilah asing & stopwords; `storage/feedback_history.json` menyimpan histori dengan file locking (`LOCK_EX`). |

---

## 3. Penjelasan Lengkap Setiap File Source Code

### Ringkasan Pembagian Frontend (FE) vs Backend (BE)

| Lapisan | File / Folder | Eksekusi | Peran Utama |
| :--- | :--- | :--- | :--- |
| **Entry & View (`FE+SSR`)** | `index.php`, `history.php`, `views/*.php` | Server PHP merender HTML awal, lalu browser menjalankan ES Modules | Menyiapkan struktur DOM siap tempel (*embeddable* lewat `$sitBasePath`) dan memuat CSS/JS |
| **Frontend (`FE`)** | `assets/js/*.js`, `assets/css/sit-styles.css`, `assets/vendor/*` | **100% di Browser (Vanilla ES Modules)** | Membaca PDF T.4.1 (PDF.js), editor Live Preview, render kartu assessment AI, modal prompt, copy Word, & trigger download |
| **Backend API (`BE API`)** | `api/*.php` | **Server PHP (`HTTP JSON` / `.docx`)** | Menerima request `fetch()` dari FE, menjalankan pipeline Stage 1–3, dan mengembalikan JSON atau file `.docx` |
| **Backend Core (`BE Core`)** | `src/**/*.php`, `config/*`, `prompts/*`, `storage/*` | **Server PHP (CLI / Apache / Built-in)** | Parser DOCX & rule-based PUEBI, klien cURL ke Ollama `qwen2.5:3b`, Injector OOXML T.4.2, & database JSON |

---

### A. Entry Point & Komponen Halaman (`/` & `views/`) — `[FE + SSR PHP]`

1. **`index.php`**
   - Halaman standalone utama aplikasi konverter (`http://localhost:8000`).
   - Menentukan `$sitBasePath = '.'` dan memanggil `require __DIR__ . '/views/converter_page.php'`.
2. **`history.php`**
   - Halaman standalone untuk melihat, mencari, dan menghapus histori koreksi AI (`http://localhost:8000/history.php`).
   - Memanggil `require __DIR__ . '/views/history_page.php'`.
3. **`views/converter_page.php`**
   - Fragmen HTML+PHP siap tempel (*embeddable*). Berisi header status Ollama, modal editor `prompts/system_prompt.txt`, dropzone upload T.4.1 & T.4.2, tombol Stage 1 & Stage 2, kartu penilaian **Non-Format Penulisan**, 2 editor Live Preview (`1.1` & `1.2` dengan default penutup T.4.2 otomatis), form feedback revisi, tombol Copy Word, dan 2 tombol Download `.docx` (**Auto-List** & **Tanpa Auto-List**).
4. **`views/history_page.php`**
   - Fragmen HTML+PHP halaman histori. Membaca konfigurasi `AppContainer` untuk menampilkan nama model terkunci (`qwen2.5:3b`) dan batas active few-shot (`/ 1 terbaru`), lalu memuat `assets/js/historyApp.js`.

---

### B. Konfigurasi, Kamus, Prompt Eksternal, & Storage — `[BE Server Resources]`

1. **`config/app.php`**
   - Pusat pengaturan aplikasi:
     - `ollama`: `base_url` (`http://localhost:11434`), `model` (`qwen2.5:3b`), `temperature` (`0.1`), `timeout_seconds` (`420`), `num_ctx` (`6144`).
     - `paths`: path absolut ke `system_prompt.txt`, `feedback_revise_prompt.txt`, `puebi_dictionary.json`, dan `feedback_history.json`.
     - `few_shot`: `active_limit` (`1` contoh dokumen lengkap), `max_stored` (`30` arsip maksimum), `max_learned_rules` (`6` catatan feedback unik terbaru di prompt).
2. **`config/puebi_dictionary.json`**
   - Kamus rule-based dari project `t41` berisi `FOREIGN_PHRASES` (137 frasa), `FOREIGN_WORDS` (5.119 kata), dan `ID_STOPWORDS` (698 kata Indonesia yang tidak boleh dimiringkan).
3. **`prompts/system_prompt.txt`**
   - Instruksi eksternal utama untuk AI Gatekeeper & Fixer: kriteria vonis `non_format_penulisan` vs `sesuai_format`, aturan `paragraph` vs `list_level_1/2/3`, penggabungan kalimat terpotong, tanda baca `;` / `; dan` / `.`, dan aturan *italic*/*bold*/*acronym*.
4. **`prompts/feedback_revise_prompt.txt`**
   - Template pesan instruksi saat user mengirim feedback revisi. Memiliki placeholder `{{FEEDBACK_NOTE}}` dan mengarahkan AI memperbarui isi blok maupun objek `format_assessment`.
5. **`storage/feedback_history.json`**
   - Database lokal berbentuk array JSON berisi histori koreksi (`id`, `createdAt`, `sourceFileName`, `feedbackNote`, `rawInput`, `correctedOutput`, `formatAssessment`). Dilindungi `.htaccess` agar tidak bisa diakses langsung dari browser.

---

### C. API Endpoints (`api/*.php`) — `[BE HTTP Controllers]`

Semua endpoint memakai helper bersama dan mengembalikan respons JSON (kecuali `export_t42.php` yang mengembalikan file biner `.docx`).

1. **`api/_bootstrap.php`**
   - Memuat `src/bootstrap.php`, menyediakan fungsi `apiContainer()`, `sendJson()`, `readJsonInput()`, dan `requireMethod()` (validasi HTTP method `GET`/`POST`/`DELETE`).
2. **`api/status.php`** (`GET`)
   - Mengecek koneksi ke server Ollama & ketersediaan model `qwen2.5:3b`, serta menghitung jumlah entri di `feedback_history.json`.
3. **`api/extract_draft.php`** (`POST`)
   - **Jalur A (multipart file `.docx`):** memanggil `FriendParserAdapter::parseDocxFile()` di server PHP.
   - **Jalur B (JSON dari browser `.pdf`):** menerima teks mentah & diagnostik hasil `pdfExtractor.js`, lalu memanggil `FriendParserAdapter::buildDraftWithDiagnostics()`.
4. **`api/validate_ai.php`** (`POST`)
   - Menerima `rawFungsiDiuji`, `rawFungsiTidakDiuji`, `draftBlocks`, dan `parserDiagnostics`, lalu memanggil `AiValidatorService::validateAndPolish()`.
5. **`api/revise_feedback.php`** (`POST`)
   - Menerima teks sumber, `currentResult`, `currentAssessment`, `parserDiagnostics`, dan `feedbackNote`, memanggil `AiValidatorService::reviseWithFeedback()`, lalu otomatis menyimpan hasilnya ke `FeedbackRepository`.
6. **`api/history.php`** (`GET`, `POST`, `DELETE`)
   - CRUD data histori koreksi (`all()`, `save()`, `delete()`, `clearAll()`).
7. **`api/prompt_preview.php`** (`GET`, `POST`)
   - `GET`: membaca isi `prompts/system_prompt.txt` & `prompts/feedback_revise_prompt.txt` untuk ditampilkan di modal UI.
   - `POST`: menyimpan perubahan baru ke `prompts/system_prompt.txt`.
8. **`api/export_t42.php`** (`POST`)
   - Menerima upload file template T.4.2 (`.docx`), JSON `mapping`, dan `exportMode` (`autolist` atau `plain`), lalu menjalankan `InjectorT42::injectFromFile()` dan mengirim file hasil sebagai attachment download beserta metadata ringkasan pada header `X-SIT-Meta` (Base64 JSON).

---

### D. Core Backend PHP (`src/`) — `[BE Business Logic]`

#### 1. Bootstrap & Wiring
- **`src/bootstrap.php`**: mendaftarkan `spl_autoload_register` untuk memetakan namespace `App\...` ke folder `src/...`.
- **`src/AppContainer.php`**: *Dependency Injection container* ringan yang merakit `FeedbackRepository`, `PromptLoader`, `OllamaClient`, `PuebiFormatter`, `FriendParserAdapter`, `AiValidatorService`, dan `InjectorT42` dari `config/app.php`.
- **`src/Contracts/DraftParserInterface.php`**: kontrak interface untuk Stage 1 (`parseDocxFile()` dan `buildDraftFromRaw()`), sehingga engine non-AI mudah ditukar/diperbarui.

#### 2. Stage 1 — Parser & Formatter Non-AI (`src/Parser/`)
- **`src/Parser/PuebiFormatter.php`**:
  - Memuat kamus `config/puebi_dictionary.json`.
  - `formatTextWithItalicTags()` & `formatRuns()`: mengubah kata serapan tidak baku (mis. `diupload` → `di-<i>upload</i>`, `penginputan` → `peng-<i>input</i>-an`), membiarkan kata baku Indonesia (`diunggah`, `diunduh`, stopwords, dan akronim kapital seperti `SIT`, `UAT`, `OJK`) tetap tegak, serta memiringkan istilah & frasa asing.
  - `applyStandardizedPunctuation()`: memakai algoritma stack per level untuk memberi tanda baca akhir daftar secara otomatis (induk yang punya anak `:`, poin 1..n-2 `;`, poin n-1 `; dan`, poin akhir `.`).
- **`src/Parser/DocxT41Parser.php`**:
  - Membaca `word/document.xml` dari file T.4.1 `.docx` melalui `DocxPackage`.
  - Mencari tabel cakupan (`<w:tbl>`/`<w:tc>`) dan memisahkan baris **1.1 Fungsi yang diuji** & **1.2 Fungsi yang tidak diuji** termasuk baris merged vertikal (`vMerge`).
  - Jika dokumen `.docx` tidak memiliki tabel atau bahkan tidak memiliki label 1.1/1.2 standar, ia masuk ke `extractFallbackParagraphs()`, tetap mengambil isi paragraf dokumen dan menandai `diagnostics['isNonStandardStructure'] = true` agar AI Gatekeeper menilainya.
- **`src/Parser/RuleBasedDraftBuilder.php`**:
  - Memecah baris kategori dan bullet inline (mis. `"Input: • Item 1 • Item 2"`), mendeteksi level (`paragraph`, `list_level_1`, `list_level_2`, `list_level_3`), menggabungkan sambungan baris PDF yang terpotong, lalu menjalankan `BlockNormalizer` dan `PuebiFormatter`.
  - `buildWithDiagnostics()` menghasilkan `draftBlocks` beserta metrik `diagnostics` untuk Stage 2.
- **`src/Parser/FriendParserAdapter.php`**:
  - Menghubungkan `DocxT41Parser` dan `RuleBasedDraftBuilder` sebagai implementasi `DraftParserInterface`.

#### 3. Stage 2 — AI Gatekeeper, Prompt & Storage (`src/AI/` & `src/Storage/`)
- **`src/AI/PromptLoader.php`**:
  - `readSystemPrompt()` & `saveSystemPrompt()` (dengan `flock(..., LOCK_EX)` agar aman saat diedit bersama).
  - `buildSystemPromptWithHistory()`: menggabungkan `system_prompt.txt` dengan maksimal 6 `feedbackNote` unik terbaru dari histori.
  - `buildFeedbackInstructionMessage()`: merakit pesan revisi dari `feedback_revise_prompt.txt`.
- **`src/AI/OllamaClient.php`**:
  - `getStrictJsonSchema()`: mendefinisikan JSON Schema ringkas (`fungsi_diuji`, `fungsi_tidak_diuji` bertipe `{type, text}`, diikuti `format_assessment`).
  - `checkStatus()`: memanggil `GET /api/tags` untuk memastikan Ollama hidup dan model `qwen2.5:3b` sudah ada.
  - `chatStructured()`: mengirim `POST /api/chat` dengan `stream: false`, `format: <schema>`, `temperature: 0.1`, `repeat_penalty: 1.15`, `num_ctx: 6144`, `num_predict: 2048`.
- **`src/AI/AiValidatorService.php`**:
  - `validateAndPolish()`: menyusun pesan (`system` prompt + maksimal 1 contoh *few-shot* + teks asli T.4.1 + `diagnostics` parser + ringkasan draf coding Stage 1), memanggil `OllamaClient`, mengonversi markdown `*italic*`/`**bold**` ke `runs[]` lewat `BlockNormalizer`, dan merapikan tanda baca & istilah PUEBI lewat `PuebiFormatter`.
  - `reviseWithFeedback()`: mengirim ulang konteks + JSON saat ini (`assistant`) + instruksi feedback (`user`) agar AI merevisi blok maupun status `non_format_penulisan`.
- **`src/Storage/FeedbackRepository.php`**:
  - Mengelola baca/tulis `storage/feedback_history.json` dengan `flock($fp, LOCK_EX)` (mencegah file rusak jika diakses bersamaan). Entri terbaru selalu ditaruh di indeks paling atas dan dipotong hingga `maxStored` (`30`) dengan mekanisme geser (*FIFO* untuk entri tertua).

#### 4. Utilitas & Guardrail (`src/Support/`)
- **`src/Support/SitLabels.php`**: normalisasi karakter tak terlihat/dash dan pencocokan label fleksibel (`1.1 Fungsi-fungsi yang diuji`, `1.2 Fungsi-fungsi yang tidak diuji`, batas bab akhir ruang lingkup).
- **`src/Support/BlockNormalizer.php`**:
  - `normalizeRuns()`: memecah tanda markdown `*`/`**`/`***` menjadi `bold`/`italic`, menjaga spasi di batas run berbeda gaya, dan menghapus prefix nomor manual (`1.`, `a.`, `- `, `• `) pada item list.
  - `normalizeBlocks()`: guardrail deterministik — memaksa `"-"` / `"Tidak ada"` / `"Nihil"` menjadi `paragraph`, menurunkan kalimat pengantar umum (`Fungsi... meliputi:`) ke `paragraph` sambil menaikkan anak di bawahnya, tetap mempertahankan induk fitur bertingkat (`Penyempurnaan... antara lain:` + `list_level_2`), dan mempromosikan sub-list yatim.
- **`src/Support/DocxPackage.php`**: pembaca/penulis arsip `.docx` (ZIP) yang mendukung `ZipArchive` sekaligus fallback PKZIP + `zlib` murni.
- **`src/Support/XmlHelpers.php`**: helper traversal DOM OOXML (`getDirectChildren`, `getWAttr`, `setWAttr`, `isRunFlagEnabled`, `collectBodyTablesWithHeadingFlag`).

#### 5. Stage 3 — Injector Template T.4.2 (`src/Injector/`)
- **`src/Injector/StyleProfile.php`**:
  - `harvest()`: memanen profil font (`w:rFonts`), ukuran (`w:sz`), `w:pPr`, dan `w:numId` asli dari sel target template T.4.2.
  - `buildParagraphElement()`: membangun `<w:p>` untuk mode **Auto-List** (memakai `<w:numPr>` + `<w:ilvl>`).
  - `buildPlainListParagraphElement()`: membangun `<w:p>` untuk mode **Tanpa Auto-List** (prefix teks + `<w:tab/>` + hanging indent `w:ind`, tanpa `<w:numPr>`).
- **`src/Injector/NumberingManager.php`**:
  - Mengelola `word/numbering.xml`: membuat definisi fallback multi-level (`a.` → `1)` → `•`) bila template T.4.2 belum punya, dan selalu mengkloning `numId` baru dengan `<w:startOverride w:val="1"/>` untuk bagian `1.2` agar penomoran tidak melanjutkan nomor bagian `1.1`.
- **`src/Injector/InjectorT42.php`**:
  - Mencari tabel **Rangkuman Hasil Pengujian** pada template T.4.2, menormalkan blok, mewarisi style lewat `StyleProfile`, mengatur numbering lewat `NumberingManager` (pada mode `autolist`), mengganti isi sel kolom kanan tanpa merusak `tcPr`/kop/margin, dan mengembalikan biner `.docx` baru.

---

### E. Frontend JavaScript & CSS (`assets/`) — `[FE Modular Browser]`

Seluruh file di folder `assets/js/` sudah dipisah menjadi modul-modul kecil ES Modules dengan satu tanggung jawab (*Single Responsibility Principle*):

1. **`assets/js/pdfExtractor.js`**:
   - Memuat `PDF.js` (`assets/vendor/pdf.min.mjs`), membaca posisi `(x, y, width, height)` dan gaya font (`bold`/`italic`) tiap atom teks, menormalkan karakter bullet PUA Word (`\uF0B7` → `•`), membuang header/footer berulang, memisahkan kolom kiri vs kolom kanan tabel lewat `inferTableColumnSplitX()`, atau jatuh ke fallback full-text bila file PDF T.4.1 tidak memiliki tabel standar.
2. **`assets/js/richTextCodec.js`**:
   - Konversi dua arah `ContentBlock[] ↔ HTML` untuk editor `contenteditable`, menjalankan guardrail yang selaras dengan `BlockNormalizer.php`, menyediakan helper bersama `escapeHtml()`, serta menghasilkan HTML kompatibel Microsoft Word via `blocksToWordClipboardHtml()` (`Bookman Old Style` 10pt).
3. **`assets/js/richEditor.js`**:
   - Komponen editor WYSIWYG modular (`Bold`, `Italic`, `Paragraf`, `List`, `Tab`/`Shift+Tab` indentasi 3 level, dan tombol `Reset`).
4. **`assets/js/assessmentView.js`**:
   - Modul view khusus untuk merender kartu status **AI Format Gatekeeper** (`renderAssessmentCard()`), baik saat mode draf coding Stage 1 maupun hasil penilaian `non_format_penulisan` vs `sesuai_format` dari Stage 2.
5. **`assets/js/promptModal.js`**:
   - Modul UI khusus yang mengelola buka-tutup, baca, dan simpan modal editor `prompts/system_prompt.txt` (`initPromptModal()`).
6. **`assets/js/sitClipboardExport.js`**:
   - Modul aksi keluaran FE: menyalin HTML+Plain ke Clipboard Word (`copyResultToWord()`), merender ringkasan ekspor (`renderExportSummary()`), serta memicu download file `.docx` hasil Stage 3 (`exportT42Document()`). Default 2 poin penutup bagian `1.2` sudah otomatis ditambahkan di Backend (`BlockNormalizer::ensureDefaultUntestedBlocks()`).
7. **`assets/js/sitApiClient.js`**:
   - Pembungkus `fetch()` ke semua endpoint `api/*.php` menggunakan `basePath` relatif serta mendekode header Base64 `X-SIT-Meta` saat download `.docx`.
8. **`assets/js/sitApp.js`**:
   - Koordinator utama halaman konverter: menghubungkan upload T.4.1 & T.4.2, memanggil Stage 1/Stage 2, menangani `AbortController` tombol Batal, form feedback revisi, serta mendelegasikan tampilan kartu status, modal prompt, copy Word, dan ekspor `.docx` ke modul-modul di atas.
9. **`assets/js/historyApp.js`**:
   - Koordinator halaman Histori: filter pencarian, statistik histori/few-shot/aturan feedback, badge status non-format, toggle teks asli T.4.1, serta hapus entri.
10. **`assets/css/sit-styles.css`**:
    - Seluruh styling layout, editor list 3 level (`ol`, `ol ol`, `ul`), kartu status assessment, alert, dan modal (dibungkus prefix `.sit-app` agar aman ditempel di web lain).

---

## 4. Mekanisme Prompt Eksternal & Pembelajaran Feedback

1. **Prompt Eksternal (`.txt`):** `PromptLoader::readSystemPrompt()` membaca disk di setiap request, sehingga editan dari UI (`📝 Prompt (.txt)`) atau Notepad langsung aktif tanpa restart PHP/Ollama.
2. **In-Context Learning (bukan *fine-tuning*):**
   - `PromptLoader::buildSystemPromptWithHistory()` mengambil maksimal **6 `feedbackNote` unik terbaru** → ditempel sebagai `ATURAN TAMBAHAN DARI HISTORI FEEDBACK PENGGUNA`.
   - `AiValidatorService::buildValidationMessages()` mengambil maksimal **1 histori koreksi terbaru** → dikirim sebagai contoh `user` (input T.4.1) → `assistant` (output JSON ringkas + `format_assessment`).
   - `FeedbackRepository::save()` menaruh entri terbaru di posisi paling atas dan memotong di batas **30 entri** (entri paling lama ke-31 tergeser keluar; entri ke-1 s/d ke-29 tetap tersimpan).

---

## 5. Kamus Syntax Penting di Proyek Ini (Untuk Bahan Belajar)

### A. Syntax PHP 8.2+ Modern (`src/` & `api/`)

1. **`declare(strict_types=1);`**
   - Memaksa pengecekan tipe data ketat (`string`, `int`, `bool`, `array`) agar PHP tidak diam-diam mengubah tipe secara otomatis.
2. **Constructor Property Promotion & `readonly`** (contoh di `AiValidatorService.php`, `PromptLoader.php`):
   ```php
   public function __construct(
       private readonly PromptLoader $promptLoader,
       private readonly int $activeFewShotLimit = 3
   ) {}
   ```
   - Cara singkat mendeklarasikan properti class sekaligus mengisinya dari parameter konstruktor. `readonly` artinya nilai tidak bisa diubah lagi setelah objek dibuat.
3. **Union / Nullable Types & `never`** (`api/_bootstrap.php`, `InjectorT42.php`):
   - `?array` berarti boleh `array` atau `null`.
   - `function sendJson(...): never` menandakan fungsi pasti menghentikan eksekusi (`exit;`).
4. **Match Expression (`match`)** (`PuebiFormatter.php`):
   ```php
   $lvl = match ($type) {
       'list_level_1' => 1,
       'list_level_2' => 2,
       'list_level_3' => 3,
       default => 0,
   };
   ```
   - Lebih ketat dan ringkas dibanding `switch` karena langsung mengembalikan nilai dan memakai perbandingan identik (`===`).
5. **Spread Operator Array (`...$extracted`)** (`FriendParserAdapter.php`):
   - Menggabungkan semua key-value array `$extracted` ke dalam array return baru tanpa menulis ulang satu per satu.
6. **File Locking Aman (`flock` + `try...finally`)** (`FeedbackRepository.php`, `PromptLoader.php`):
   ```php
   $fp = fopen($path, 'c+');
   try {
       flock($fp, LOCK_EX); // Mengunci file agar proses lain antre menunggu
       ftruncate($fp, 0);
       rewind($fp);
       fwrite($fp, $json . "\n");
       fflush($fp);
       flock($fp, LOCK_UN);
   } finally {
       fclose($fp); // Selalu menutup handle file walaupun terjadi error
   }
   ```
7. **Manipulasi XML Namespace (`DOMDocument`)** (`StyleProfile.php`, `XmlHelpers.php`):
   - File `.docx` memakai XML dengan namespace `w:` (`http://schemas.openxmlformats.org/wordprocessingml/2006/main`).
   - Karena itu node baru dibuat dengan `createElementNS(XmlHelpers::W_NS, 'w:p')`, dan node dari DOM template lain disalin dengan `$xmlDoc->importNode($node, true)`.

---

### B. Syntax JavaScript ES Modules & Browser API (`assets/js/`)

1. **ES Modules (`export` / `import`)**:
   - `<script type="module">` di `views/converter_page.php` memuat `initSitConverterApp` dari `sitApp.js`, sehingga variabel tidak bocor ke scope global `window`.
2. **`async / await` + `AbortController`** (`sitApp.js`, `sitApiClient.js`):
   - `state.abortController = new AbortController();` dikirim ke `fetch(..., { signal })`. Saat user klik **Batal**, `state.abortController.abort()` langsung membatalkan request HTTP ke PHP.
3. **`structuredClone(obj)`** (`sitApp.js`, `richEditor.js`):
   - Membuat salinan mendalam (*deep copy*) object JSON `editedResult` agar editan manual di editor tidak mengubah salinan awal `initialAiResult` (dipakai tombol Reset).
4. **Rich Clipboard (`ClipboardItem`)** (`sitClipboardExport.js`, `richTextCodec.js`):
   - Menulis 2 format sekaligus ke clipboard (`text/html` berisi styling Office `mso-ascii-font-family: 'Bookman Old Style'` dan `text/plain`), sehingga saat di-paste ke Word format miring, tebal, dan indentasi langsung ikut.
5. **Dekode Header Biner/UTF-8 (`X-SIT-Meta`)** (`sitApiClient.js` & `api/export_t42.php`):
   - Karena `export_t42.php` mengembalikan biner file `.docx` di body HTTP, metadata laporannya (nama font, `numId`, warning) disisipkan ke header HTTP `X-SIT-Meta` dalam bentuk JSON yang di-encode Base64.

---

### C. Struktur Data JSON & OOXML Word (`.docx`)

1. **Format JSON Output AI (`OllamaClient::getStrictJsonSchema()` lalu dipetakan ke `runs[]`):**
   ```json
   {
     "fungsi_diuji": [
       {
         "type": "paragraph | list_level_1 | list_level_2 | list_level_3",
         "text": "Melakukan *login*."
       }
     ],
     "fungsi_tidak_diuji": [ ... ],
     "format_assessment": {
       "classification": "non_format_penulisan | sesuai_format",
       "is_non_format": true,
       "structure_valid": false,
       "writing_rules_valid": false,
       "non_format_reasons": ["Alasan 1..."],
       "coded_draft_fixes": ["Perbaikan 1..."],
       "summary": "Ringkasan penilaian..."
     }
   }
   ```

2. **Tag XML Word di dalam `.docx` (`word/document.xml` & `word/numbering.xml`):**
   - `<w:tbl>` / `<w:tr>` / `<w:tc>`: tabel, baris (*table row*), dan sel (*table cell*).
   - `<w:p>` & `<w:pPr>`: paragraf dan propertinya (indentasi `w:ind`, tab `w:tabs`, penomoran `w:numPr`).
   - `<w:numPr><w:ilvl w:val="0"/><w:numId w:val="23"/></w:numPr>`: mengikat paragraf ke definisi auto-list di `word/numbering.xml` (`ilvl="0"` = level 1, `ilvl="1"` = level 2, `ilvl="2"` = level 3).
   - `<w:r>` & `<w:rPr>`: pecahan teks (*run*) beserta gaya `<w:b/>` (*bold*) dan `<w:i/>` (*italic*).
   - `<w:t xml:space="preserve">`: teks isi run dengan `xml:space="preserve"` agar spasi di awal/akhir potongan kata (seperti `"Melakukan "` sebelum `"login"`) tidak dihapus oleh Microsoft Word.

---

## 6. Cara Menjalankan & Mengubah Pengaturan

1. **Menjalankan Lokal:**
   - Jalankan Ollama: `ollama serve` (pastikan model `qwen2.5:3b` ada lewat `ollama list`).
   - Jalankan server PHP dari `c:\PKL\sit-web-php`:
     ```powershell
     C:\xampp1\php\php.exe -S localhost:8000
     ```
   - Buka `http://localhost:8000` (utama) atau `http://localhost:8000/history.php` (histori).
2. **Menyisipkan ke Web PHP Lain (mis. SIMATA):**
   ```php
   <?php
   $sitBasePath = '/sit-web-php';
   require __DIR__ . '/sit-web-php/views/converter_page.php';
   ```
3. **Menyesuaikan Prompt atau Kuota Histori:**
   - Ubah aturan AI langsung di `prompts/system_prompt.txt` atau tombol **📝 Prompt (.txt)** di halaman web.
   - Ubah batas `active_limit` (contoh dokumen), `max_learned_rules` (aturan feedback), `max_stored` (arsip JSON), atau timeout di `config/app.php`.
