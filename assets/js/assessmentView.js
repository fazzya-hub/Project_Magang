import { escapeHtml } from './richTextCodec.js';

/**
 * [FE View Module]
 * Merender satu kotak daftar temuan/perbaikan pada kartu Assessment.
 *
 * @param {string} title
 * @param {string[]} items
 * @param {string} emptyMessage
 * @returns {string}
 */
function renderAssessmentBox(title, items, emptyMessage) {
  const bodyHtml =
    items.length > 0
      ? `<ul>${items.map((item) => `<li>${escapeHtml(item)}</li>`).join('')}</ul>`
      : `<div style="margin-top:4px;color:#64748b;">${escapeHtml(emptyMessage)}</div>`;

  return `
    <div class="sit-assessment-box">
      <strong>${escapeHtml(title)}</strong>
      ${bodyHtml}
    </div>
  `;
}

/**
 * [FE View Module]
 * Merender kartu status AI Format Gatekeeper (Stage 1 draft notice vs Stage 2 AI assessment).
 *
 * @param {HTMLElement|null} assessmentCard
 * @param {object|null} assessment
 * @param {boolean} isDraftOnly
 */
export function renderAssessmentCard(assessmentCard, assessment, isDraftOnly = false) {
  if (!assessmentCard) return;

  if (isDraftOnly) {
    assessmentCard.className = 'sit-assessment-card';
    assessmentCard.innerHTML = `
      <div class="sit-assessment-top">
        <div class="sit-assessment-pills">
          <span class="sit-status-pill neutral">⚙️ Mode Draf Coding Non-AI (Stage 1)</span>
        </div>
      </div>
      <div style="font-size:12.5px;color:#334155;">
        Penilaian <strong>Non-Format Penulisan</strong> belum dijalankan karena memakai draf coding non-AI langsung.
        Klik <strong>Validasi, Cek Non-Format &amp; Rapikan dengan AI</strong> untuk memeriksa apakah dokumen masuk kategori non-format penulisan dan memperbaiki kekeliruan coding Stage 1.
      </div>
    `;
    assessmentCard.classList.remove('sit-hidden');
    return;
  }

  if (!assessment) {
    assessmentCard.classList.add('sit-hidden');
    return;
  }

  const isNonFormat = Boolean(
    assessment.is_non_format || assessment.classification === 'non_format_penulisan'
  );
  const structOk = Boolean(assessment.structure_valid);
  const rulesOk = Boolean(assessment.writing_rules_valid);
  const reasons = Array.isArray(assessment.non_format_reasons) ? assessment.non_format_reasons : [];
  const fixes = Array.isArray(assessment.coded_draft_fixes) ? assessment.coded_draft_fixes : [];

  const colsHtml =
    reasons.length > 0 || fixes.length > 0
      ? `<div class="sit-assessment-cols">
          ${renderAssessmentBox(
            'Temuan / Alasan Non-Format:',
            reasons,
            'Tidak ada pelanggaran format penulisan.'
          )}
          ${renderAssessmentBox(
            'Perbaikan AI atas Draf Coding Stage 1:',
            fixes,
            'Draf coding Stage 1 sudah sesuai, tidak perlu koreksi struktural.'
          )}
        </div>`
      : '';

  assessmentCard.className = `sit-assessment-card ${
    isNonFormat ? 'is-non-format' : 'is-valid-format'
  }`;
  assessmentCard.innerHTML = `
    <div class="sit-assessment-top">
      <div class="sit-assessment-pills">
        <span class="sit-status-pill ${isNonFormat ? 'warn' : 'ok'}">
          ${isNonFormat ? '⚠️ Masuk: NON-FORMAT PENULISAN' : '✅ Status: SESUAI FORMAT PENULISAN'}
        </span>
        <span class="sit-status-pill ${structOk ? 'ok' : 'danger'}">
          Struktur T.4.1: ${structOk ? 'Sesuai Template' : 'Non-Standar'}
        </span>
        <span class="sit-status-pill ${rulesOk ? 'ok' : 'warn'}">
          Kaidah &amp; Draf Coding: ${rulesOk ? 'Sudah Rapi' : 'Diperbaiki AI'}
        </span>
      </div>
    </div>
    <div style="font-size:12.5px;color:#1e293b;line-height:1.5;">
      ${escapeHtml(assessment.summary)}
    </div>
    ${colsHtml}
  `;
  assessmentCard.classList.remove('sit-hidden');
}
