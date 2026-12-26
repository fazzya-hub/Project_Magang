/**
 * Ekstraktor T.4.1 format .pdf berbasis koordinat X/Y (100% offline via assets/vendor/pdf.min.mjs).
 * Menggabungkan deteksi tabel 2 kolom & fallback non-standar dengan logika clustering X (`xClusters`),
 * penggabungan token terpecah, dan pemisahan butir bagian 1.1 & 1.2 dari `t41-extractor`.
 */

const PUA_BULLET_RE = /[\u0095\uF0B7\uF0A7\uF076\uF0D8\u25CF\u25CB\u25A0\u25AA\u25E6\u2023\u2219]/g;

function normalizeLabelText(input) {
  return String(input || '')
    .replace(PUA_BULLET_RE, '•')
    .replace(/[\u00A0\u200B-\u200D\uFEFF]/g, ' ')
    .replace(/[–—−]/g, '-')
    .replace(/\s+/g, ' ')
    .trim();
}

function isUntestedFunctionsLabel(raw) {
  const norm = normalizeLabelText(raw).toLowerCase();
  if (!norm) return false;
  return (
    /(?:fungsi(?:\s*-\s*fungsi|\s+fungsi)?|fitur(?:\s*-\s*fitur|\s+fitur)?)\s+(?:yang|yg)\s+(?:akan\s+)?tidak\s+di\s*uji/i.test(
      norm
    ) || /(?:^|\b)1\.2\.?\b.*tidak\s+di\s*uji/i.test(norm)
  );
}

function isTestedFunctionsLabel(raw) {
  if (isUntestedFunctionsLabel(raw)) return false;
  const norm = normalizeLabelText(raw).toLowerCase();
  if (!norm) return false;
  return (
    /(?:fungsi(?:\s*-\s*fungsi|\s+fungsi)?|fitur(?:\s*-\s*fitur|\s+fitur)?)\s+(?:yang|yg)\s+(?:akan\s+)?di\s*uji/i.test(
      norm
    ) || /(?:^|\b)1\.1\.?\b.*\bdi\s*uji/i.test(norm)
  );
}

function isEndOfScopeSectionLabel(raw) {
  const norm = normalizeLabelText(raw);
  if (!norm || isTestedFunctionsLabel(norm) || isUntestedFunctionsLabel(norm)) return false;
  return (
    /^(?:bab\s+[ii2-9v]|1\.[3-9]\b|[2-9]\.\d+\s+[A-Za-z])/i.test(norm) ||
    /^(?:\d+(?:\.\d+)?\.?\s+)?(?:pendekatan|strategi|metodologi|kriteria\s+(?:lulus|keberhasilan|pengujian)|lingkungan\s+(?:dan\s+data\s+)?pengujian|lokasi\s+pengujian|jadwal(?:\s+(?:pelaksanaan|pengujian))?|risiko|organisasi\s+pengujian|perangkat\s+pengujian|kebutuhan\s+data|aspek\s+pendukung(?:\s+pengujian)?|tugas\s+(?:dan|&)\s+tanggung\s+jawab|tanggung\s+jawab|penanggung\s+jawab|pelaksanaan\s+pengujian|tahapan\s+pengujian|skenario\s+pengujian|hasil\s+temuan|daftar\s+penguji|tim\s+penguji|persetujuan)\b/i.test(
      norm
    )
  );
}

function isIsolatedPageNumAtom(atoms, idx) {
  const cur = atoms[idx];
  const s = cur.str.trim();
  if (!/^\d{1,3}$/.test(s)) return false;
  const prevSame =
    idx > 0 &&
    atoms[idx - 1].pageIndex === cur.pageIndex &&
    Math.abs(atoms[idx - 1].y - cur.y) <= 4;
  const nextSame =
    idx + 1 < atoms.length &&
    atoms[idx + 1].pageIndex === cur.pageIndex &&
    Math.abs(atoms[idx + 1].y - cur.y) <= 4;
  return !prevSame && !nextSame;
}

function shouldOmitSpaceBetweenTokens(prevTok, currTok) {
  const prevStr = prevTok.str.trim();
  const currStr = currTok.str.trim();
  if (!prevStr || !currStr) return false;

  if (currStr.startsWith('-') || prevStr.endsWith('-') || prevStr.endsWith('(') || currStr.startsWith(')')) {
    return true;
  }
  if (/^[.,;:)\]]$/.test(currStr)) {
    return true;
  }
  if (
    ['Penyemp', 'Ko', 'Li', 'M'].includes(prevStr) ||
    (/[“"][A-Z]$/.test(prevStr) && /^[a-z]/.test(currStr))
  ) {
    return true;
  }
  if (/\d$/.test(prevStr) && /^\d+$/.test(currStr)) {
    const hasExplicitRawSpace =
      (prevTok.rawStr && /\s$/.test(prevTok.rawStr)) || (currTok.rawStr && /^\s/.test(currTok.rawStr));
    if (!hasExplicitRawSpace) {
      if (prevTok.w > 0) {
        const gap = currTok.x - (prevTok.x + prevTok.w);
        return gap < Math.max(4.5, (prevTok.height || currTok.height || 10) * 0.5);
      }
      return true;
    }
  }
  return false;
}

function joinTokensToLines(atoms, yTolerance = 4) {
  if (atoms.length === 0) return [];
  const sorted = [...atoms].sort((a, b) => {
    if (a.pageIndex !== b.pageIndex) return a.pageIndex - b.pageIndex;
    if (Math.abs(b.y - a.y) > yTolerance) return b.y - a.y;
    return a.x - b.x;
  });

  const groups = [];
  for (const atom of sorted) {
    const last = groups[groups.length - 1];
    if (last && last[0].pageIndex === atom.pageIndex && Math.abs(last[0].y - atom.y) <= yTolerance) {
      last.push(atom);
    } else {
      groups.push([atom]);
    }
  }

  return groups
    .map((group) => {
      group.sort((a, b) => a.x - b.x);
      // Merge standalone ':' token onto previous token
      const fixed = [];
      for (const tok of group) {
        const trimmed = tok.str.trim();
        if (!trimmed) continue;
        if (trimmed === ':' && fixed.length > 0) {
          const prev = fixed[fixed.length - 1];
          prev.str = prev.str.trim() + ':';
          prev.rightX = Math.max(prev.rightX, tok.rightX);
        } else {
          fixed.push({ ...tok, str: trimmed });
        }
      }
      if (fixed.length === 0) return null;

      let plain = '';
      let rich = '';
      const richRuns = [];

      for (let i = 0; i < fixed.length; i++) {
        const curr = fixed[i];
        const prev = i > 0 ? fixed[i - 1] : null;
        let needSpace = false;

        if (prev) {
          if (shouldOmitSpaceBetweenTokens(prev, curr)) {
            needSpace = false;
          } else {
            const hasExplicitRawSpace =
              (prev.rawStr && /\s$/.test(prev.rawStr)) || (curr.rawStr && /^\s/.test(curr.rawStr));
            if (hasExplicitRawSpace) {
              needSpace = true;
            } else {
              const prevEnd = prev.w > 0 ? prev.x + prev.w : prev.rightX;
              const gap = curr.x - prevEnd;
              const threshold = Math.max(1.2, (prev.height || curr.height || 10) * 0.14);
              needSpace = gap >= threshold;
              if (
                !needSpace &&
                prev.w === 0 &&
                /^(?:\d{1,3}|i{1,3}|iv|vi{1,3}|ix|x|[a-zA-Z])[\.\)]$/.test(prev.str.trim()) &&
                /^[A-Za-z(]/.test(curr.str.trim()) &&
                curr.x > prev.x
              ) {
                needSpace = true;
              }
            }
          }
        }

        let piece = (needSpace ? ' ' : '') + curr.str;
        piece = piece
          .replace(/\\\(|\(/g, '(')
          .replace(/\\\)|\)/g, ')')
          .replace(/\(CIU\\/g, '(CIU)')
          .replace(/\(TKT\\/g, '(TKT)');

        plain += piece;
        if (curr.isBold || curr.isItalic) {
          const lead = piece.match(/^\s*/)?.[0] ?? '';
          const core = piece.trim();
          const marker = curr.isBold && curr.isItalic ? '***' : curr.isBold ? '**' : '*';
          rich += `${lead}${marker}${core}${marker}`;
        } else {
          rich += piece;
        }
        richRuns.push({ text: piece, bold: Boolean(curr.isBold), italic: Boolean(curr.isItalic) });
      }

      const avgY = fixed.reduce((acc, it) => acc + it.y, 0) / fixed.length;
      const minX = Math.min(...fixed.map((it) => it.x));
      const maxRightX = Math.max(...fixed.map((it) => it.rightX));
      const pageHeight = fixed[0].pageHeight;

      return {
        pageIndex: fixed[0].pageIndex,
        y: avgY,
        globalY: fixed[0].pageIndex * 10000 + (pageHeight - avgY),
        minX,
        maxRightX,
        tokens: fixed,
        richRuns,
        text: plain.replace(/\s+/g, ' ').trim(),
        richText: rich.replace(/[ \t]+/g, ' ').trim(),
      };
    })
    .filter((ln) => ln && ln.text.length > 0);
}

function buildLeftAnchorLines(atoms) {
  // Gunakan toleransi Y ketat (2.5pt) dan pisahkan jika ada lompatan kolom horizontal (>= 42pt dari awal baris)
  const rawLines = joinTokensToLines(atoms, 2.5);
  const leftOnlyAtoms = [];
  for (const ln of rawLines) {
    const startX = ln.minX;
    for (let ti = 0; ti < ln.tokens.length; ti++) {
      const tok = ln.tokens[ti];
      if (ti > 0 && tok.x - startX >= 42) {
        const prev = ln.tokens[ti - 1];
        const prevRight = prev.w > 0 ? prev.x + prev.w : prev.rightX;
        const gap = tok.x - prevRight;
        if (gap >= 18 || /^(?:\d+[\.\)]|[•▪◦●∙·\-\*])$/.test(tok.str.trim())) {
          break; // Berhenti sebelum memasuki kolom kanan tabel
        }
      }
      leftOnlyAtoms.push(tok);
    }
  }
  return joinTokensToLines(leftOnlyAtoms, 2.5);
}

function findLabelAnchorsInLeftLines(leftLines) {
  let testedAnchor = null;
  let untestedAnchor = null;
  let endBoundaryGlobalY = null;

  const joinWrappedLines = (slice) => {
    let out = '';
    for (let k = 0; k < slice.length; k++) {
      const part = slice[k].text.trim();
      if (k === 0) out = part;
      else if (out.endsWith('-')) out += part;
      else out += ' ' + part;
    }
    return out;
  };

  for (let i = 0; i < leftLines.length; i++) {
    const line0 = leftLines[i];
    const line0Text = line0.text.trim();
    const line0IsContentList =
      /^(?:\d+(?:\.\d+)*|[a-zA-Z])[\.\)]\s+/.test(line0Text) &&
      !/^1\.[12]\b/.test(line0Text) &&
      !isTestedFunctionsLabel(line0Text) &&
      !isUntestedFunctionsLabel(line0Text);

    for (let win = 1; win <= 4 && i + win - 1 < leftLines.length; win++) {
      const slice = leftLines.slice(i, i + win);
      if (win > 1) {
        if (line0IsContentList) break;
        const lastText = slice[win - 1].text.trim();
        if (isUntestedFunctionsLabel(lastText) || isTestedFunctionsLabel(lastText) || /^1\.[12]\.?$/.test(lastText)) {
          break;
        }
      }
      const close = slice.every(
        (ln, idx) =>
          idx === 0 ||
          (ln.pageIndex === slice[idx - 1].pageIndex &&
            Math.abs(slice[idx - 1].y - ln.y) <= 26 &&
            Math.abs(ln.minX - slice[0].minX) <= 14)
      );
      if (!close) break;

      const joined = joinWrappedLines(slice);
      const maxRightX = Math.max(...slice.map((s) => s.maxRightX));
      const minX = Math.min(...slice.map((s) => s.minX));

      if (!untestedAnchor && isUntestedFunctionsLabel(joined)) {
        untestedAnchor = {
          startGlobalY: slice[0].globalY,
          endGlobalY: slice[slice.length - 1].globalY,
          minX,
          maxRightX,
        };
        break;
      }
      if (
        !untestedAnchor &&
        testedAnchor &&
        /^1\.2\.?$/.test(line0Text) &&
        Math.abs(line0.minX - testedAnchor.minX) <= 22 &&
        line0.globalY > testedAnchor.endGlobalY + 4
      ) {
        // Coba perluas ke baris "Fungsi-fungsi yang tidak diuji" tepat di bawah "1.2." jika ada
        let endGlobalY12 = line0.globalY;
        let maxR12 = line0.maxRightX;
        for (let w12 = 2; w12 <= 4 && i + w12 - 1 < leftLines.length; w12++) {
          const sl12 = leftLines.slice(i, i + w12);
          const sameCol12 = sl12.every(
            (ln, idx) =>
              idx === 0 ||
              (ln.pageIndex === sl12[idx - 1].pageIndex &&
                Math.abs(sl12[idx - 1].y - ln.y) <= 26 &&
                Math.abs(ln.minX - line0.minX) <= 14)
          );
          if (!sameCol12) break;
          if (isUntestedFunctionsLabel(joinWrappedLines(sl12))) {
            endGlobalY12 = sl12[sl12.length - 1].globalY;
            maxR12 = Math.max(...sl12.map((s) => s.maxRightX));
          }
        }
        untestedAnchor = {
          startGlobalY: line0.globalY,
          endGlobalY: endGlobalY12,
          minX: line0.minX,
          maxRightX: maxR12,
        };
        break;
      }
      if (
        !testedAnchor &&
        (isTestedFunctionsLabel(joined) ||
          (/^(?:1\.1\.?|1\.\s*Cakupan\b)/i.test(line0Text) && win === 1))
      ) {
        let endGlobalY11 = slice[slice.length - 1].globalY;
        let maxR11 = maxRightX;
        if (win === 1 && !isTestedFunctionsLabel(joined)) {
          for (let w11 = 2; w11 <= 4 && i + w11 - 1 < leftLines.length; w11++) {
            const sl11 = leftLines.slice(i, i + w11);
            const sameCol11 = sl11.every(
              (ln, idx) =>
                idx === 0 ||
                (ln.pageIndex === sl11[idx - 1].pageIndex &&
                  Math.abs(sl11[idx - 1].y - ln.y) <= 26 &&
                  Math.abs(ln.minX - line0.minX) <= 14)
            );
            if (!sameCol11) break;
            if (isTestedFunctionsLabel(joinWrappedLines(sl11))) {
              endGlobalY11 = sl11[sl11.length - 1].globalY;
              maxR11 = Math.max(...sl11.map((s) => s.maxRightX));
            }
          }
        }
        testedAnchor = {
          startGlobalY: slice[0].globalY,
          endGlobalY: endGlobalY11,
          minX,
          maxRightX: maxR11,
        };
        if (isTestedFunctionsLabel(joined)) break;
      }
    }

    if (untestedAnchor && leftLines[i].globalY > untestedAnchor.endGlobalY + 8) {
      for (let win = 1; win <= 3 && i + win - 1 < leftLines.length; win++) {
        const slice = leftLines.slice(i, i + win);
        const close = slice.every(
          (ln, idx) =>
            idx === 0 ||
            (ln.pageIndex === slice[idx - 1].pageIndex &&
              Math.abs(slice[idx - 1].y - ln.y) <= 26 &&
              Math.abs(ln.minX - slice[0].minX) <= 14)
        );
        if (!close) break;
        const joinedEnd = joinWrappedLines(slice);
        if (isEndOfScopeSectionLabel(joinedEnd)) {
          endBoundaryGlobalY = slice[0].globalY;
          break;
        }
      }
      if (endBoundaryGlobalY !== null) break;
    }
  }

  return { testedAnchor, untestedAnchor, endBoundaryGlobalY };
}

function inferTableColumnSplitX(atoms, defaultPageWidth, testedAnchor, untestedAnchor) {
  const bandStart = testedAnchor.startGlobalY - 15;
  const bandEnd = (untestedAnchor ? untestedAnchor.startGlobalY : testedAnchor.startGlobalY) + 600;
  const bandAtoms = atoms.filter((a) => a.globalY >= bandStart && a.globalY <= bandEnd);
  if (bandAtoms.length === 0) return null;

  const anchorLeftX = testedAnchor.minX ?? defaultPageWidth * 0.08;
  const anchorRightEdge = Math.max(testedAnchor.maxRightX ?? 0, anchorLeftX + 12);

  // Cek apakah baris PERTAMA anchor (1.1 atau 1.2) memiliki teks di sebelah kanannya pada Y yang sama -> ciri pasti tabel 2 kolom
  const hasSameLineRight = (anc) => {
    if (!anc) return false;
    const sameRowLeft = bandAtoms.filter(
      (a) => Math.abs(a.globalY - anc.startGlobalY) <= 4 && Math.abs(a.x - (anc.minX ?? anchorLeftX)) <= 16
    );
    const rowLeftRightEdge =
      sameRowLeft.length > 0
        ? Math.max(...sameRowLeft.map((a) => a.rightX))
        : (anc.minX ?? anchorLeftX) + 12;
    return bandAtoms.some(
      (a) => Math.abs(a.globalY - anc.startGlobalY) <= 4 && a.x > rowLeftRightEdge + 6
    );
  };

  const sameLineTable = hasSameLineRight(testedAnchor) || hasSameLineRight(untestedAnchor);

  // Hitung lebar maksimum label kolom kiri yang berada dekat anchorLeftX
  const leftLabelAtoms = bandAtoms.filter((a) => {
    if (Math.abs(a.x - anchorLeftX) > 16) return false;
    const t = a.str.trim();
    return (
      /^1\.[12]\.?$/.test(t) ||
      /^(?:Fungsi|yang|tidak|diuji|atau|fitur|ruang|lingkup|cakupan)\b/i.test(t) ||
      t === '-'
    );
  });
  const col1RightEdge =
    leftLabelAtoms.length > 0
      ? Math.max(...leftLabelAtoms.map((a) => a.rightX), anchorRightEdge)
      : anchorRightEdge;

  if (!sameLineTable) {
    // Untuk tata letak tanpa item di kanan baris anchor: periksa apakah ada konten di bawah anchor yang sejajar/tumpang-tindih
    const contentAtomsBelow = bandAtoms.filter(
      (a) =>
        a.globalY > testedAnchor.endGlobalY + 6 &&
        !leftLabelAtoms.includes(a) &&
        !isEndOfScopeSectionLabel(a.str)
    );
    const hasAlignedLeftContent = contentAtomsBelow.some((a) => Math.abs(a.x - anchorLeftX) <= 10);
    const minBelowContentX =
      contentAtomsBelow.length > 0
        ? Math.min(...contentAtomsBelow.map((a) => a.x))
        : col1RightEdge + 20;

    if (hasAlignedLeftContent || minBelowContentX < col1RightEdge - 2) {
      return null; // Tata letak naratif 1 kolom penuh
    }
  }

  // Untuk tabel 2 kolom: cari posisi X paling kiri milik konten kolom kanan (di kanan kolom 1)
  const rightContentAtoms = bandAtoms.filter(
    (a) => a.x > col1RightEdge + 4 || (!leftLabelAtoms.includes(a) && a.x > anchorLeftX + 20)
  );
  if (rightContentAtoms.length === 0) return null;

  const minContentX = Math.min(...rightContentAtoms.map((a) => a.x));
  if (!sameLineTable && minContentX <= col1RightEdge + 2) {
    return null;
  }

  const col1StrictRight = Math.min(col1RightEdge, minContentX - 2);
  const splitX = (col1StrictRight + minContentX) / 2;
  return Math.max(anchorLeftX + 10, Math.min(defaultPageWidth * 0.55, splitX));
}

function isCategoryHeaderText(text) {
  const full = String(text || '').trim();
  const nonCategoryColons =
    /^(?:yaitu|yakni|antara\s+lain|sebagai\s+berikut|meliputi|terdiri\s+dari|berupa|adalah|seperti|misalnya|contoh|contohnya|berikut):?$/i;
  if (/^[A-Z]\.\s*/.test(full)) return true;
  if (/^(?:Fungsi\s+)?(?:Input|Proses|Output|General|Fitur):?$/i.test(full)) return true;
  if (
    full.endsWith(':') &&
    full.split(/\s+/).length <= 3 &&
    !/^\d+(?:\.\d+)*\./.test(full) &&
    !/^[a-z]\./.test(full) &&
    !nonCategoryColons.test(full)
  ) {
    return true;
  }
  return false;
}

function isStartOfScopeItem(lineText, prevItemText = '') {
  const t = lineText.trim();
  if (!t) return false;

  if (isCategoryHeaderText(t)) return true;
  if (/^(?:\d+(?:\.\d+)*[\.\)](?=\s|[A-Z])|·(?=\s|\S))/u.test(t)) return true;
  if (/^(?:i{1,3}|iv|vi{1,3}|ix|x|[a-zA-Z])[\.\)](?=\s|$|[A-Z])/i.test(t)) return true;
  if (/^\([a-zA-Z0-9]+\)(?=\s|$)/.test(t)) return true;
  if (/^(?:[•▪▫◦○●➢‣∙·\-\*]|\bo)(?=\s|$)/i.test(t)) {
    if (/^o\s+(?=[a-zA-Z0-9(])/i.test(t) || t === 'o' || /^[•▪▫◦○●➢‣∙·\-\*]/.test(t)) {
      return true;
    }
  }
  if (/^[A-Z]\.\s*(?:Fungsi\s+)?(?:Input|Proses|Output|General|Fitur):?$/i.test(prevItemText)) {
    return true;
  }
  return false;
}

function isRealScopeStarter(lineText) {
  const t = lineText.trim();
  return (
    /^(?:\d+[\.\)](?=\s|[A-Z])|(?:[a-zA-Z]|i{1,3}|iv|vi{1,3}|ix|x)[\.\)]\s+|[•▪▫◦○●➢‣∙·\-\*](?=\s|\S)|o\s+(?=[a-zA-Z0-9(]))/i.test(
      t
    ) ||
    /^(?:Fungsi\s+)?(?:Input|Proses|Output|General|Fitur):?$/i.test(t) ||
    /^[A-Z]\.\s+\S+/.test(t) ||
    (/^Modul\s+[A-Z0-9]/i.test(t) && t.includes(':'))
  );
}

function isIntroOrHeaderLine(lineText) {
  const t = lineText.trim();
  if (/Fungsi\s*-?\s*fungsi\s+yang\s+(?:akan\s+)?di\s*uji/i.test(t)) return true;
  if (/^(?:\d+\.\d+\.?\s*)?(?:Ruang\s+Lingkup|Cakupan(?:\s+Pengujian)?)$/i.test(t)) return true;
  if (/sebagai\s+berikut\s*:?$/i.test(t)) return true;
  if (/meliputi\s*:?$/i.test(t)) return true;
  if (/adalah\s*:?$/i.test(t)) return true;
  if (/diuji\s+untuk/i.test(t) || /telah\s+diuji/i.test(t) || /akan\s+dibangun/i.test(t)) return true;
  if (/(?:adapun|berikut)\s+ini/i.test(t)) return true;
  if (/^(?:daftar\s+secara\s+umum|pada\s+pengembangan)\b/i.test(t) && !/^\d+[\.\)]/.test(t)) return true;
  return false;
}

/**
 * Mengelompokkan baris kolom kanan bagian 1.1 menjadi butir logis, menghitung cluster posisi horizontal `xClusters`,
 * serta membentuk teks rapi + `structuredItems` untuk Stage 1 & Stage 3.
 */
function parseTestedColumnLines(lines) {
  if (lines.length === 0) {
    return { text: '', items: [], hadIntroOnly: false };
  }

  // Buang header pengulangan tabel / subbab "1.1." / baris pembuka naratif sebelum butir list pertama
  const firstRealIdx = lines.findIndex((ln) => isRealScopeStarter(ln.text));
  let working = lines;
  let hadIntroOnly = false;

  if (firstRealIdx !== -1) {
    const filtered = [];
    let started = false;
    for (let i = 0; i < lines.length; i++) {
      const ln = lines[i];
      if (/^Fungsi\s*-?\s*fungsi\s+yang\s+(?:akan\s+)?di\s*uji$/i.test(ln.text)) continue;
      if (/^\d+\.1\.?\s*(?:Fungsi[\s\-]*fungsi\s+yang\s+di\s*uji)?$/i.test(ln.text)) continue;

      if (!started) {
        if (isIntroOrHeaderLine(ln.text) || !isRealScopeStarter(ln.text)) {
          continue;
        }
        started = true;
      }
      filtered.push(ln);
    }
    working = filtered;
  } else {
    // Dokumen non-standar tanpa struktur daftar baku -> pertahankan agar AI Gatekeeper menilai
    hadIntroOnly = true;
  }

  const logicalItems = [];
  for (const ln of working) {
    const prev = logicalItems.length > 0 ? logicalItems[logicalItems.length - 1] : null;
    const prevText = prev ? prev.text : '';
    const startNew = logicalItems.length === 0 || isStartOfScopeItem(ln.text, prevText);

    if (startNew || !prev) {
      logicalItems.push({
        text: ln.text,
        richText: ln.richText,
        runs: [...ln.richRuns],
        minX: ln.minX,
        isCategory: isCategoryHeaderText(ln.text),
      });
    } else {
      const prevTrim = prev.text.trimEnd();
      const joinNoSpace =
        /[a-zA-Z0-9]-$/.test(prevTrim) ||
        ['Penyemp', 'Ko', 'Li', 'M'].includes(prevTrim) ||
        (/[“"][A-Z]$/.test(prevTrim) && /^[a-z]/.test(ln.text));
      const sep = joinNoSpace ? '' : ' ';
      prev.text = prev.text + sep + ln.text;
      prev.richText = prev.richText + sep + ln.richText;
      prev.runs.push(...(sep ? [{ text: sep, bold: false, italic: false }] : []), ...ln.richRuns);
      prev.isCategory = isCategoryHeaderText(prev.text);
    }
  }

  // Clustering X (> 7pt) untuk menentukan kedalaman hierarki (termasuk 4+ level WBS & SIGAP flush-left)
  const markerXs = logicalItems
    .filter((it) => {
      const ft = it.text.trim();
      return (
        /^(?:[•▪▫◦○●➢‣∙·\*]\s*)?(?:\d+(?:\.\d+)*|[a-zA-Z]|i{1,3}|iv|vi{1,3}|ix|x|\([a-zA-Z0-9]+\))[\.\)](?=\s|[A-Z])/i.test(
          ft
        ) ||
        /^[•▪▫◦○●➢‣∙·\*]/u.test(ft) ||
        /^o(?:\s+[a-zA-Z0-9(])/i.test(ft)
      );
    })
    .map((it) => it.minX)
    .sort((a, b) => a - b);

  const xClusters = [];
  for (const xv of markerXs) {
    if (xClusters.length === 0 || xv - xClusters[xClusters.length - 1] > 7) {
      xClusters.push(xv);
    }
  }

  for (const it of logicalItems) {
    const ft = it.text.trim();
    const hasMarker =
      /^(?:[•▪▫◦\*]\s*)?(?:\d+(?:\.\d+)*|[a-zA-Z]|\([a-zA-Z0-9]+\))[\.\)](?=\s|[A-Z])/.test(ft) ||
      /^[•▪▫◦○●➢‣∙·\*](?=\s|\S)/.test(ft) ||
      /^o\s+[a-zA-Z0-9(]/.test(ft);

    if (!hasMarker && it.isCategory && xClusters.length >= 1 && it.minX < xClusters[0] - 5) {
      it.level = -1; // Flush-left category header di kiri luar daftar (gaya SIGAP)
    } else if (xClusters.length >= 2 || (xClusters.length === 1 && logicalItems.every((x) => !x.isCategory))) {
      let bestIdx = 0;
      let bestDist = Infinity;
      for (let ci = 0; ci < xClusters.length; ci++) {
        const d = Math.abs(it.minX - xClusters[ci]);
        if (d < bestDist) {
          bestDist = d;
          bestIdx = ci;
        }
      }
      it.level = bestIdx;
    } else {
      const isSub =
        /^(?:[a-z]|i{1,3}|iv|vi{1,3}|ix|x)[\.\)]\s+/i.test(ft) ||
        /^\([a-zA-Z0-9]+\)\s+/.test(ft) ||
        /^[•▪▫◦○●➢‣∙·\-\*](?=\s|\S)/.test(ft) ||
        /^o\s+[a-zA-Z0-9(]/.test(ft);
      it.level = !it.isCategory && isSub ? 1 : 0;
    }
  }

  const textLines = logicalItems.map((it) => {
    const spaces = it.level <= 0 ? '' : '  '.repeat(it.level);
    return `${spaces}${it.richText}`;
  });

  return {
    text: textLines.join('\n').trim(),
    items: logicalItems.map((it) => ({
      text: it.text,
      richText: it.richText,
      level: it.level,
      isCategory: it.isCategory,
    })),
    hadIntroOnly,
  };
}

function parseUntestedColumnLines(lines) {
  if (lines.length === 0) return { text: '', items: [] };

  let fullStr = '';
  for (let idx = 0; idx < lines.length; idx++) {
    const curr = lines[idx];
    const lineStr = curr.richText.trim();
    if (!lineStr) continue;
    if (idx === 0 || !fullStr) {
      fullStr += lineStr;
    } else {
      const trimmedPrev = fullStr.trimEnd();
      if (/[a-zA-Z0-9]-$/.test(trimmedPrev)) {
        fullStr = trimmedPrev + lineStr;
      } else {
        fullStr += '\n' + lineStr;
      }
    }
  }

  fullStr = fullStr
    .trim()
    .replace(/\bT\.?\s*4\.\s*\d+\b/gi, '')
    .replace(
      /^(?:\d+(?:\.\d+)?\.?\s*)?(?:Fungsi\s*-\s*)?fungsi(?:\s+yang)?(?:\s+tidak)?\s+di\s*uji\s*[:\-–—\s]*/i,
      ''
    )
    .replace(
      /(?:^|\r?\n)\s*(?:\d+(?:\.\d+)?\.?\s*)?(?:Fungsi\s*-\s*)?fungsi\s+yang\s+(?:tidak\s+)?di\s*uji\s*(?=\r?\n|$)/gi,
      ''
    )
    .trim();

  if (!fullStr || /^[\-\–\—\s.;:]+$/.test(fullStr)) {
    return { text: '', items: [] };
  }
  const lowCheck = fullStr.toLowerCase();
  if (['tidak ada', 'nihil', 'n/a', 'none', 'kosong'].includes(lowCheck)) {
    return { text: '', items: [] };
  }

  const hasNumberedParents = /(?:^|\r?\n|\s+)(?:\d+[\.\)]|[a-zA-Z][\.\)])\s+/.test(fullStr);
  const marked = fullStr.replace(
    /(?:^|\r?\n)\s*(?:([•▪▫◦○●➢‣∙·\-\*])|(o)(?=\s+[a-zA-Z0-9(]))\s*|(?:\s+([•▪▫◦○●➢‣∙·\*])\s+)|(?:\r?\n|\s+)(?![0-9]+\.[0-9]+)(\(?\d+[\.\)]|\(?[a-zA-Z][\.\)])\s+/g,
    (m, b1, b2, b3, num) => {
      if (b1 || b2 || b3) return '<<<BRK>>><<<SUB>>>';
      if (num) return '<<<BRK>>><<<NUM>>>';
      return ' ';
    }
  );

  const items = [];
  const subParts = marked.split('<<<BRK>>>').filter(Boolean);
  for (const sp of subParts) {
    const isBulletChunk = sp.startsWith('<<<SUB>>>');
    let cleanL = sp
      .replace(/^<<<(?:SUB|NUM)>>>/, '')
      .replace(/\s*\r?\n\s*/g, ' ')
      .trim()
      .replace(
        /^(?:[•▪▫◦○●➢‣∙·\-\*]\s*|o\s+(?=[a-zA-Z0-9(])|\(?\d+[\.\)]\s*|\(?[a-zA-Z][\.\)]\s*)+/,
        ''
      )
      .trim();
    cleanL = cleanL.replace(/\s*\bT\.?\s*4\.\s*\d+\b\s*/gi, ' ').trim();
    cleanL = cleanL
      .replace(
        /^(?:\d+(?:\.\d+)?\.?\s*)?(?:(?:Fungsi\s*-\s*)?fungsi(?:\s+yang)?(?:\s+tidak)?|(?:yang\s+)?tidak)?\s*di\s*uji\s*[:\-–—\u2212\s]*/i,
        ''
      )
      .trim();
    cleanL = cleanL.replace(/[;\.]\s*$/, '').trim();
    if (
      cleanL &&
      !/^[\-\–\—\u2212\s.;:]+$/.test(cleanL) &&
      !/^\d{1,3}$/.test(cleanL) &&
      !['tidak ada', 'nihil', 'n/a', 'none', 'kosong'].includes(cleanL.toLowerCase())
    ) {
      const level = hasNumberedParents && isBulletChunk ? 1 : 0;
      items.push({
        text: (level === 1 ? '▪ ' : '- ') + cleanL,
        richText: (level === 1 ? '▪ ' : '- ') + cleanL,
        level,
        isCategory: false,
      });
    }
  }

  const formattedLines = items.map((it) => (it.level === 1 ? `  ${it.text}` : it.text));
  return {
    text: formattedLines.join('\n').trim(),
    items,
  };
}

export async function extractPdfT41Coordinates(file, _basePath = '.') {
  const pdfjsUrl = new URL('../vendor/pdf.min.mjs', import.meta.url).href;
  const workerUrl = new URL('../vendor/pdf.worker.min.mjs', import.meta.url).href;
  const pdfjs = await import(pdfjsUrl);
  pdfjs.GlobalWorkerOptions.workerSrc = workerUrl;

  const buffer = await file.arrayBuffer();
  const pdfDoc = await pdfjs.getDocument({ data: new Uint8Array(buffer), useSystemFonts: true }).promise;

  const allAtoms = [];
  let referencePageWidth = 595;
  const headerFooterFreq = new Map();
  const edgeLines = [];

  for (let pageNum = 1; pageNum <= pdfDoc.numPages; pageNum++) {
    const page = await pdfDoc.getPage(pageNum);
    const viewport = page.getViewport({ scale: 1.0 });
    const { width: pageWidth, height: pageHeight } = viewport;
    if (pageNum === 1) referencePageWidth = pageWidth;

    const textContent = await page.getTextContent();
    try {
      await page.getOperatorList();
    } catch (_) {}

    const styles = textContent.styles ?? {};
    const fontInfoMap = {};
    for (const [fontId, style] of Object.entries(styles)) {
      let realName = '';
      try {
        if (page.commonObjs && page.commonObjs.has(fontId)) {
          const fontObj = page.commonObjs.get(fontId);
          realName = fontObj ? fontObj.name || fontObj.loadedName || '' : '';
        }
      } catch (_) {}
      fontInfoMap[fontId] = `${fontId} ${realName} ${style?.fontFamily ?? ''}`.toLowerCase();
    }

    const pageAtoms = [];
    for (const rawItem of textContent.items) {
      if (!('str' in rawItem) || !('transform' in rawItem)) continue;
      const rawStr = rawItem.str.replace(PUA_BULLET_RE, '•');
      if (!rawStr || !rawStr.trim()) continue;

      const x = Number(rawItem.transform[4] ?? 0);
      const y = Number(rawItem.transform[5] ?? 0);
      const width = Number(rawItem.width ?? 0);
      const height =
        Math.hypot(Number(rawItem.transform[0] ?? 0), Number(rawItem.transform[1] ?? 0)) ||
        Math.abs(Number(rawItem.transform[3] ?? 0)) ||
        Number(rawItem.height ?? 10);
      const fontDesc = fontInfoMap[rawItem.fontName] || String(rawItem.fontName ?? '').toLowerCase();

      pageAtoms.push({
        pageIndex: pageNum - 1,
        pageWidth,
        pageHeight,
        x,
        y,
        rightX: x + Math.max(width, rawStr.length * (height * 0.35)),
        w: width,
        height,
        globalY: (pageNum - 1) * 10000 + (pageHeight - y),
        str: rawStr,
        rawStr,
        isBold: /bold|black|heavy|demi|semibold|-bd|_bd/.test(fontDesc),
        isItalic: /italic|oblique|-it|_it/.test(fontDesc),
      });
    }

    for (const ln of joinTokensToLines(pageAtoms, 3.5)) {
      if (ln.y > pageHeight - 62 || ln.y < 58) {
        const key = ln.text.replace(/\b\d+\b/g, '#');
        headerFooterFreq.set(key, (headerFooterFreq.get(key) ?? 0) + 1);
        edgeLines.push({ pageIndex: pageNum - 1, y: ln.y, text: key });
      }
    }
    allAtoms.push(...pageAtoms);
  }

  return extractScopeFromPdfAtoms(allAtoms, {
    fileName: file.name,
    pageCount: pdfDoc.numPages,
    referencePageWidth,
    repeatedEdgeKeys,
    edgeLines,
  });
}

/**
 * Fungsi inti ekstraksi scope dari daftar token/atom PDF berkoordinat (murni deterministik & dapat diuji offline).
 */
export function extractScopeFromPdfAtoms(allAtoms, opts = {}) {
  const fileName = opts.fileName || 'T41.pdf';
  const pageCount = opts.pageCount || 1;
  const referencePageWidth = opts.referencePageWidth || 595;
  const repeatedEdgeKeys = opts.repeatedEdgeKeys || new Set();
  const edgeLines = opts.edgeLines || [];

  const normalizedAtoms = allAtoms.map((a) => {
    const rawStr = String(a.rawStr ?? a.str ?? '').replace(PUA_BULLET_RE, '•');
    const pageHeight = Number(a.pageHeight ?? 842);
    const pageWidth = Number(a.pageWidth ?? referencePageWidth);
    const x = Number(a.x ?? 0);
    const y = Number(a.y ?? 0);
    const height = Number(a.height ?? a.fontSize ?? 10) || 10;
    const w = Number(a.w ?? 0);
    return {
      pageIndex: Number(a.pageIndex ?? 0),
      pageWidth,
      pageHeight,
      x,
      y,
      rightX: Number(a.rightX ?? x + Math.max(w, rawStr.length * (height * 0.35))),
      w,
      height,
      globalY: Number(a.globalY ?? Number(a.pageIndex ?? 0) * 10000 + (pageHeight - y)),
      str: rawStr,
      rawStr,
      isBold: Boolean(a.isBold ?? a.bold),
      isItalic: Boolean(a.isItalic ?? a.italic),
    };
  });

  // Filter header/footer berulang, T.4.x (termasuk yang terpecah), dan nomor halaman terisolasi
  const filteredAtoms = [];
  for (let i = 0; i < normalizedAtoms.length; i++) {
    const atom = normalizedAtoms[i];
    const s = atom.str.trim();
    if (!s) continue;

    if (/^T\.?\s*4\.\s*\d+$/i.test(s)) continue;
    if (/^T\.?\s*4\.?$/i.test(s)) {
      const next = normalizedAtoms[i + 1];
      if (
        next &&
        next.pageIndex === atom.pageIndex &&
        /^\d+$/.test(next.str.trim()) &&
        Math.abs(next.y - atom.y) <= 4
      ) {
        i++;
      }
      continue;
    }
    if (isIsolatedPageNumAtom(normalizedAtoms, i)) continue;
    if (atom.y < 42 && /^(?:hal(?:aman)?\.?\s*)?\d+(?:\s*(?:dari|of|\/)\s*\d+)?$/i.test(s)) {
      continue;
    }
    if (repeatedEdgeKeys.size > 0 && (atom.y > atom.pageHeight - 62 || atom.y < 58)) {
      const matched = edgeLines.find(
        (e) =>
          e.pageIndex === atom.pageIndex &&
          Math.abs(e.y - atom.y) <= 4 &&
          repeatedEdgeKeys.has(e.text)
      );
      if (matched) continue;
    }
    filteredAtoms.push(atom);
  }

  const coarseLeft = buildLeftAnchorLines(filteredAtoms.filter((a) => a.x < referencePageWidth * 0.48));
  const coarseAnchors = findLabelAnchorsInLeftLines(coarseLeft);
  const warnings = [];

  if (!coarseAnchors.testedAnchor && !coarseAnchors.untestedAnchor) {
    const fallbackLines = joinTokensToLines(filteredAtoms);
    if (fallbackLines.length === 0) {
      throw new Error('Dokumen PDF tidak memiliki teks yang dapat diekstrak (kemungkinan hasil scan gambar).');
    }

    const parsedFallback = parseTestedColumnLines(fallbackLines);
    const fallbackText =
      parsedFallback.text || fallbackLines.map((ln) => ln.richText).join('\n').trim();
    warnings.push(
      'Struktur tabel/label standar "Fungsi-fungsi yang diuji" & "tidak diuji" tidak ditemukan; menggunakan ekstraksi fallback agar AI menilai status non-format penulisan.'
    );

    return {
      fileName,
      rawFungsiDiuji: fallbackText,
      rawFungsiTidakDiuji: '',
      warnings,
      diagnostics: {
        sourceType: 'pdf',
        extractionMode: 'fallback_freeform',
        usedFallback: true,
        foundTestedAnchor: false,
        foundUntestedAnchor: false,
        isNonStandardStructure: true,
        pageCount,
        warningsCount: warnings.length,
      },
      meta: {
        extractionMethod: 'PDF Fallback Full-Text + PHP Stage 1 Non-AI Draft',
        details: `Memindai ${pageCount} halaman PDF (struktur non-standar tanpa tabel 1.1/1.2).`,
      },
    };
  }

  const anchorRef = coarseAnchors.testedAnchor ?? coarseAnchors.untestedAnchor;
  const splitX = inferTableColumnSplitX(
    filteredAtoms,
    referencePageWidth,
    anchorRef,
    coarseAnchors.untestedAnchor
  );

  const isTableLayout = splitX !== null;
  const leftLines = isTableLayout
    ? joinTokensToLines(filteredAtoms.filter((a) => a.x < splitX))
    : coarseLeft;
  const rightLines = isTableLayout
    ? joinTokensToLines(filteredAtoms.filter((a) => a.x >= splitX))
    : joinTokensToLines(filteredAtoms);

  const { testedAnchor, untestedAnchor, endBoundaryGlobalY } = findLabelAnchorsInLeftLines(leftLines);

  let resolvedEndGlobalY = endBoundaryGlobalY;
  if (untestedAnchor) {
    const trailing = joinTokensToLines(
      filteredAtoms.filter((a) => a.globalY > untestedAnchor.endGlobalY + 8)
    );
    for (let ti = 0; ti < trailing.length; ti++) {
      const ln = trailing[ti];
      const nextLn = ti + 1 < trailing.length ? trailing[ti + 1] : null;
      const twoLine =
        nextLn && ln.pageIndex === nextLn.pageIndex && Math.abs(ln.y - nextLn.y) <= 26
          ? `${ln.text} ${nextLn.text}`
          : '';
      const isLeftBoundary =
        (!isTableLayout || ln.minX < splitX) &&
        (isEndOfScopeSectionLabel(ln.text) || (twoLine && isEndOfScopeSectionLabel(twoLine)));
      const isStandaloneSubrowHeading =
        /^(?:aspek\s+pendukung(?:\s+pengujian)?|tugas\s+(?:dan|&)\s+tanggung\s+jawab|tanggung\s+jawab|lingkungan\s+pengujian|hasil\s+temuan|jadwal\s+pengujian)$/i.test(
          ln.text
        );
      if (isLeftBoundary || isStandaloneSubrowHeading) {
        if (resolvedEndGlobalY === null || ln.globalY < resolvedEndGlobalY) {
          resolvedEndGlobalY = ln.globalY;
        }
        break;
      }
    }
  }

  const stripAnchorLabelTokens = (atoms, anchor) => {
    if (!anchor) return atoms;
    return atoms.filter((a) => {
      if (a.globalY < anchor.startGlobalY - 4 || a.globalY > anchor.endGlobalY + 4) return true;
      const t = a.str.trim();
      const nearAnchorX = Math.abs(a.x - anchor.minX) <= 18;
      if (
        nearAnchorX &&
        (/^1\.[12]\.?$/.test(t) || isTestedFunctionsLabel(t) || isUntestedFunctionsLabel(t))
      ) {
        return false;
      }
      return true;
    });
  };

  let rawFungsiDiuji = '';
  let testedParsed = { text: '', items: [], hadIntroOnly: false };
  if (testedAnchor) {
    const upper = testedAnchor.startGlobalY - 6;
    const lower = untestedAnchor
      ? untestedAnchor.startGlobalY - 4
      : resolvedEndGlobalY !== null
        ? resolvedEndGlobalY - 4
        : Number.POSITIVE_INFINITY;
    const slice31 = isTableLayout
      ? rightLines.filter((ln) => ln.globalY >= upper && ln.globalY < lower)
      : joinTokensToLines(
          stripAnchorLabelTokens(
            filteredAtoms.filter((a) => a.globalY >= upper && a.globalY < lower),
            testedAnchor
          )
        );
    testedParsed = parseTestedColumnLines(slice31);
    rawFungsiDiuji = testedParsed.text;
  } else {
    warnings.push('Baris "Fungsi-fungsi yang diuji" tidak terdeteksi di kolom kiri PDF.');
  }

  let rawFungsiTidakDiuji = '';
  let untestedParsed = { text: '', items: [] };
  if (untestedAnchor) {
    const upper = untestedAnchor.startGlobalY - 6;
    const lower =
      resolvedEndGlobalY !== null ? resolvedEndGlobalY - 4 : untestedAnchor.endGlobalY + 1200;
    const slice32 = isTableLayout
      ? rightLines.filter((ln) => ln.globalY >= upper && ln.globalY < lower)
      : joinTokensToLines(
          stripAnchorLabelTokens(
            filteredAtoms.filter((a) => a.globalY >= upper && a.globalY < lower),
            untestedAnchor
          )
        );
    untestedParsed = parseUntestedColumnLines(slice32);
    rawFungsiTidakDiuji = untestedParsed.text;
  } else {
    warnings.push('Baris "Fungsi-fungsi yang tidak diuji" tidak terdeteksi di kolom kiri PDF.');
  }

  const isNonStandard = !testedAnchor || !untestedAnchor || testedParsed.hadIntroOnly;

  return {
    fileName,
    rawFungsiDiuji,
    rawFungsiTidakDiuji,
    structuredHints: {
      scope31: testedParsed.items,
      scope32: untestedParsed.items,
    },
    warnings,
    diagnostics: {
      sourceType: 'pdf',
      extractionMode: isTableLayout ? 'table_coordinates' : 'narrative_coordinates',
      usedFallback: testedParsed.hadIntroOnly,
      foundTestedAnchor: Boolean(testedAnchor),
      foundUntestedAnchor: Boolean(untestedAnchor),
      isNonStandardStructure: isNonStandard,
      pageCount,
      warningsCount: warnings.length,
    },
    meta: {
      extractionMethod: isTableLayout
        ? `PDF Coordinate X/Y + xClusters Stage 1 (splitX=${splitX.toFixed(1)}pt)`
        : 'PDF Narrative Coordinate X/Y + xClusters Stage 1',
      details: `Memindai ${pageCount} halaman PDF (clustering multi-level t41-extractor).`,
    },
  };
}
