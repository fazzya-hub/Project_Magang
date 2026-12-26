/**
 * Konverter dua arah ContentBlock[] <-> HTML untuk Live Rich-Text Editor, Clipboard Word,
 * beserta normalizer run & Guardrail Auto-List 4-level di sisi browser.
 */

const LEADING_LIST_MARKER_RE =
  /^\s*(?:(?:[•▪▫◦○●∙·\*]\s*)?(?:\([a-zA-Z0-9ivxlcdmIVXLCDM]+\)\s*|(?:i{1,3}|iv|vi{1,3}|ix|x|[a-zA-Z])[\.\)]\s+|\d{1,3}(?:\.\d+)*[\.\)](?=\s|[A-Z]))|[•▪▫◦○●∙·]\s*|[\-\*]\s+|o\s+(?=[a-zA-Z0-9(]))/;

const VALID_LIST_TYPES = new Set(['list_level_1', 'list_level_2', 'list_level_3', 'list_level_4']);

export function expandMarkdownInRun(run) {
  const src = run?.text ?? '';
  if (!src || !src.includes('*')) {
    return src ? [{ text: src, bold: Boolean(run?.bold), italic: Boolean(run?.italic) }] : [];
  }

  const pattern = /(\*\*\*[^*]+\*\*\*|\*\*[^*]+\*\*|\*[^*\s][^*]*?\*)/g;
  const result = [];
  let lastIndex = 0;
  let match;

  while ((match = pattern.exec(src)) !== null) {
    if (match.index > lastIndex) {
      result.push({
        text: src.slice(lastIndex, match.index),
        bold: Boolean(run.bold),
        italic: Boolean(run.italic),
      });
    }
    const token = match[0];
    if (token.startsWith('***') && token.endsWith('***') && token.length > 6) {
      result.push({ text: token.slice(3, -3), bold: true, italic: true });
    } else if (token.startsWith('**') && token.endsWith('**') && token.length > 4) {
      result.push({ text: token.slice(2, -2), bold: true, italic: Boolean(run.italic) });
    } else if (token.startsWith('*') && token.endsWith('*') && token.length > 2) {
      result.push({ text: token.slice(1, -1), bold: Boolean(run.bold), italic: true });
    } else {
      result.push({ text: token, bold: Boolean(run.bold), italic: Boolean(run.italic) });
    }
    lastIndex = pattern.lastIndex;
  }

  if (lastIndex < src.length) {
    result.push({
      text: src.slice(lastIndex),
      bold: Boolean(run.bold),
      italic: Boolean(run.italic),
    });
  }

  return result;
}

export function normalizeRunsExtractingPrefix(rawRuns, stripLeadingListMarker = false) {
  const expanded = [];
  for (const r of rawRuns || []) {
    if (!r || typeof r.text !== 'string') continue;
    expanded.push(...expandMarkdownInRun(r));
  }

  const spaced = [];
  for (const item of expanded) {
    const curr = {
      text: item.text.replace(/\r?\n+/g, ' '),
      bold: Boolean(item.bold),
      italic: Boolean(item.italic),
    };
    if (!curr.text) continue;

    if (spaced.length > 0) {
      const prev = spaced[spaced.length - 1];
      const changed = prev.bold !== curr.bold || prev.italic !== curr.italic;
      if (changed && /[A-Za-z0-9]$/.test(prev.text) && /^[A-Za-z0-9]/.test(curr.text)) {
        prev.text += ' ';
      }
    }
    spaced.push(curr);
  }

  const merged = [];
  for (const run of spaced) {
    const prev = merged[merged.length - 1];
    if (prev && prev.bold === run.bold && prev.italic === run.italic) {
      prev.text += run.text;
    } else {
      merged.push({ ...run });
    }
  }

  let extractedPrefix = '';
  if (merged.length > 0) {
    merged[0].text = merged[0].text.replace(/^\s+/, '');
    if (stripLeadingListMarker) {
      const fullPlain = merged.map((r) => r.text).join('');
      const pm = fullPlain.match(LEADING_LIST_MARKER_RE);
      if (pm) {
        extractedPrefix = pm[0].trim();
        let rem = pm[0].length;
        for (let i = 0; i < merged.length && rem > 0; i++) {
          if (merged[i].text.length <= rem) {
            rem -= merged[i].text.length;
            merged[i].text = '';
          } else {
            merged[i].text = merged[i].text.slice(rem);
            rem = 0;
          }
        }
        for (let i = merged.length - 1; i >= 0; i--) {
          if (!merged[i].text) merged.splice(i, 1);
        }
        if (merged.length > 0) {
          merged[0].text = merged[0].text.replace(/^\s+/, '');
        }
      }
    }
    if (merged.length > 0) {
      merged[merged.length - 1].text = merged[merged.length - 1].text.replace(/\s+$/, '');
    }
  }

  return {
    runs: merged.filter((r) => r.text.length > 0),
    prefix: extractedPrefix,
  };
}

export function normalizeRuns(rawRuns, stripLeadingListMarker = false) {
  return normalizeRunsExtractingPrefix(rawRuns, stripLeadingListMarker).runs;
}

function isCategoryHeaderText(plain) {
  return /^(?:Fungsi\s+)?(?:Input|Proses|Output|General|Fitur)\s*:?$/i.test(String(plain || '').trim());
}

function isScopeIntroSentence(plain) {
  return /^(?:adapun\s+)?(?:fungsi(?:\s*-\s*fungsi)?|fitur(?:\s*-\s*fitur)?|cakupan|ruang\s+lingkup|pengujian|berikut)\b.*(?:meliputi|sebagai\s+berikut|terdiri\s+dari|adalah(?:\s+sebagai\s+berikut)?)\s*:$/i.test(
    String(plain || '').trim()
  );
}

export function normalizeBlocks(blocks) {
  if (!Array.isArray(blocks)) return [];
  const normalized = [];
  let hasOpenLevel1 = false;
  let hasOpenLevel2 = false;
  let hasOpenLevel3 = false;
  let promoteChildrenDepth = false;

  for (let i = 0; i < blocks.length; i++) {
    const b = blocks[i];
    if (!b || !Array.isArray(b.runs)) continue;

    let validType = VALID_LIST_TYPES.has(b.type) ? b.type : 'paragraph';
    const isList = validType !== 'paragraph';
    const normRes = normalizeRunsExtractingPrefix(b.runs, isList);
    const runs = normRes.runs;
    if (runs.length === 0) continue;

    const explicitPrefix = typeof b.prefix === 'string' ? b.prefix.trim() : '';
    let resolvedPrefix = explicitPrefix || normRes.prefix;
    let isCategory = Boolean(b.isCategory);
    const flushLeft = Boolean(b.flushLeft);
    const indentLevel = Number.isFinite(Number(b.indentLevel)) ? Math.max(0, Number(b.indentLevel)) : 0;

    const plainRaw = runs.map((r) => r.text).join('').trim();
    const plain = plainRaw.toLowerCase();

    if (promoteChildrenDepth) {
      if (validType === 'list_level_2') validType = 'list_level_1';
      else if (validType === 'list_level_3') validType = 'list_level_2';
      else if (validType === 'list_level_4') validType = 'list_level_3';
      else promoteChildrenDepth = false;
    }

    if (
      isList &&
      (plain === '-' ||
        plain === '–' ||
        plain === '—' ||
        plain === '−' ||
        plain === 'n/a' ||
        /^(?:tidak\s+(?:ada|terdapat)|nihil)\b/.test(plain))
    ) {
      validType = 'paragraph';
      resolvedPrefix = '';
      promoteChildrenDepth = false;
    }

    if (validType === 'list_level_1' && !isCategory && plainRaw.endsWith(':') && i + 1 < blocks.length) {
      if (isScopeIntroSentence(plainRaw)) {
        validType = 'paragraph';
        resolvedPrefix = '';
        promoteChildrenDepth = true;
      } else {
        const nextBlock = blocks[i + 1];
        const nextPlain = (nextBlock?.runs || []).map((r) => r?.text || '').join('').trim();
        const nextIsChild =
          ['list_level_2', 'list_level_3', 'list_level_4'].includes(nextBlock?.type) ||
          isCategoryHeaderText(nextPlain);
        if (!nextIsChild) {
          validType = 'paragraph';
          resolvedPrefix = '';
        }
      }
    }

    if (validType === 'list_level_4' && !hasOpenLevel3) {
      validType = hasOpenLevel2 ? 'list_level_3' : hasOpenLevel1 ? 'list_level_2' : 'list_level_1';
    }
    if (validType === 'list_level_3' && !hasOpenLevel2) {
      validType = hasOpenLevel1 ? 'list_level_2' : 'list_level_1';
    }
    if (validType === 'list_level_2' && !hasOpenLevel1) {
      validType = 'list_level_1';
    }

    if (validType === 'paragraph') {
      if (isCategoryHeaderText(plainRaw) && hasOpenLevel1 && !flushLeft) {
        hasOpenLevel2 = false;
        hasOpenLevel3 = false;
      } else {
        hasOpenLevel1 = false;
        hasOpenLevel2 = false;
        hasOpenLevel3 = false;
      }
      if (isCategoryHeaderText(plainRaw)) isCategory = true;
    } else if (validType === 'list_level_1') {
      hasOpenLevel1 = true;
      hasOpenLevel2 = false;
      hasOpenLevel3 = false;
    } else if (validType === 'list_level_2') {
      hasOpenLevel2 = true;
      hasOpenLevel3 = false;
    } else if (validType === 'list_level_3') {
      hasOpenLevel3 = true;
    }

    const entry = { type: validType, runs };
    if (validType !== 'paragraph' && resolvedPrefix) entry.prefix = resolvedPrefix;
    if (isCategory) entry.isCategory = true;
    if (flushLeft) entry.flushLeft = true;
    if (validType === 'paragraph' && indentLevel > 0) entry.indentLevel = indentLevel;
    normalized.push(entry);
  }

  return normalized;
}

export function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function runsToHtml(runs) {
  if (!runs || runs.length === 0) return '<br>';
  return runs
    .map((r) => {
      let html = escapeHtml(r.text);
      if (r.italic) html = `<em>${html}</em>`;
      if (r.bold) html = `<strong>${html}</strong>`;
      return html;
    })
    .join('');
}

function blockAttrsHtml(block) {
  let attrs = '';
  if (block?.prefix) attrs += ` data-prefix="${escapeHtml(block.prefix)}"`;
  if (block?.isCategory) attrs += ` data-category="1"`;
  if (block?.flushLeft) attrs += ` data-flush-left="1"`;
  if (block?.indentLevel) attrs += ` data-indent-level="${Number(block.indentLevel)}"`;
  return attrs;
}

export function blocksToHtml(blocks) {
  if (!blocks || blocks.length === 0) return '<p><br></p>';

  const htmlParts = [];
  let i = 0;

  while (i < blocks.length) {
    const block = blocks[i];
    if (block.type === 'paragraph') {
      htmlParts.push(`<p${blockAttrsHtml(block)}>${runsToHtml(block.runs)}</p>`);
      i++;
      continue;
    }

    const l1Items = [];
    while (i < blocks.length && blocks[i].type !== 'paragraph') {
      const b1 = blocks[i];
      if (b1.type === 'list_level_1') {
        const l1Html = runsToHtml(b1.runs);
        const l1Attrs = blockAttrsHtml(b1);
        i++;
        const l2Items = [];
        while (i < blocks.length && ['list_level_2', 'list_level_3', 'list_level_4'].includes(blocks[i].type)) {
          const b2 = blocks[i];
          if (b2.type === 'list_level_2') {
            const l2Html = runsToHtml(b2.runs);
            const l2Attrs = blockAttrsHtml(b2);
            i++;
            const l3Items = [];
            while (i < blocks.length && ['list_level_3', 'list_level_4'].includes(blocks[i].type)) {
              const b3 = blocks[i];
              if (b3.type === 'list_level_3') {
                const l3Html = runsToHtml(b3.runs);
                const l3Attrs = blockAttrsHtml(b3);
                i++;
                const l4Items = [];
                while (i < blocks.length && blocks[i].type === 'list_level_4') {
                  l4Items.push(`<li${blockAttrsHtml(blocks[i])}>${runsToHtml(blocks[i].runs)}</li>`);
                  i++;
                }
                if (l4Items.length > 0) {
                  l3Items.push(`<li${l3Attrs}>${l3Html}<ol data-level="4">${l4Items.join('')}</ol></li>`);
                } else {
                  l3Items.push(`<li${l3Attrs}>${l3Html}</li>`);
                }
              } else {
                l3Items.push(`<li${blockAttrsHtml(b3)}>${runsToHtml(b3.runs)}</li>`);
                i++;
              }
            }
            if (l3Items.length > 0) {
              l2Items.push(`<li${l2Attrs}>${l2Html}<ul data-level="3">${l3Items.join('')}</ul></li>`);
            } else {
              l2Items.push(`<li${l2Attrs}>${l2Html}</li>`);
            }
          } else {
            l2Items.push(`<li${blockAttrsHtml(b2)}>${runsToHtml(b2.runs)}</li>`);
            i++;
          }
        }
        if (l2Items.length > 0) {
          l1Items.push(`<li${l1Attrs}>${l1Html}<ol data-level="2">${l2Items.join('')}</ol></li>`);
        } else {
          l1Items.push(`<li${l1Attrs}>${l1Html}</li>`);
        }
      } else {
        l1Items.push(`<li${blockAttrsHtml(b1)}>${runsToHtml(b1.runs)}</li>`);
        i++;
      }
    }

    htmlParts.push(`<ol data-level="1">${l1Items.join('')}</ol>`);
  }

  return htmlParts.join('');
}

function extractInlineRunsFromNode(
  node,
  inheritedBold = false,
  inheritedItalic = false,
  stopAtNestedLists = false
) {
  if (node.nodeType === Node.TEXT_NODE) {
    const text = (node.nodeValue ?? '').replace(/\u00A0/g, ' ');
    return text ? [{ text, bold: inheritedBold, italic: inheritedItalic }] : [];
  }

  if (node.nodeType !== Node.ELEMENT_NODE) return [];

  const tag = node.tagName.toLowerCase();
  if ((stopAtNestedLists && (tag === 'ol' || tag === 'ul')) || tag === 'br') {
    return [];
  }

  const styleAttr = node.getAttribute('style') ?? '';
  const isBold =
    inheritedBold ||
    tag === 'strong' ||
    tag === 'b' ||
    /font-weight\s*:\s*(bold|[6-9]00)/i.test(styleAttr);
  const isItalic =
    inheritedItalic ||
    tag === 'em' ||
    tag === 'i' ||
    /font-style\s*:\s*italic/i.test(styleAttr);

  const runs = [];
  for (const child of Array.from(node.childNodes)) {
    runs.push(...extractInlineRunsFromNode(child, isBold, isItalic, stopAtNestedLists));
  }
  return runs;
}

function readMetaFromElement(el) {
  const prefix = el.getAttribute('data-prefix') || '';
  const isCategory = el.getAttribute('data-category') === '1';
  const flushLeft = el.getAttribute('data-flush-left') === '1';
  const indentLevel = Number(el.getAttribute('data-indent-level') || 0) || 0;
  return { prefix, isCategory, flushLeft, indentLevel };
}

export function htmlToBlocks(html) {
  const doc = new DOMParser().parseFromString(`<div>${html}</div>`, 'text/html');
  const root = doc.body.firstElementChild ?? doc.body;
  const blocks = [];

  function walkBlockContainer(container, listDepth) {
    let inlineBuffer = [];

    const flushInlineBuffer = () => {
      const cleaned = normalizeRuns(inlineBuffer, false);
      if (cleaned.length > 0) {
        const type =
          listDepth === 0
            ? 'paragraph'
            : listDepth === 1
              ? 'list_level_1'
              : listDepth === 2
                ? 'list_level_2'
                : listDepth === 3
                  ? 'list_level_3'
                  : 'list_level_4';
        blocks.push({ type, runs: cleaned });
      }
      inlineBuffer = [];
    };

    for (const child of Array.from(container.childNodes)) {
      if (child.nodeType === Node.TEXT_NODE) {
        const text = (child.nodeValue ?? '').replace(/\u00A0/g, ' ');
        if (text.trim()) inlineBuffer.push({ text, bold: false, italic: false });
        continue;
      }

      if (child.nodeType !== Node.ELEMENT_NODE) continue;
      const tag = child.tagName.toLowerCase();

      if (tag === 'ol' || tag === 'ul') {
        flushInlineBuffer();
        const nextDepth = Math.min(4, listDepth + 1);
        for (const li of Array.from(child.children)) {
          if (li.tagName.toLowerCase() !== 'li') continue;
          const meta = readMetaFromElement(li);
          const norm = normalizeRunsExtractingPrefix(extractInlineRunsFromNode(li, false, false, true), true);
          if (norm.runs.length > 0) {
            const type =
              nextDepth === 1
                ? 'list_level_1'
                : nextDepth === 2
                  ? 'list_level_2'
                  : nextDepth === 3
                    ? 'list_level_3'
                    : 'list_level_4';
            const entry = { type, runs: norm.runs };
            const resolvedPrefix = norm.prefix || meta.prefix;
            if (resolvedPrefix) entry.prefix = resolvedPrefix;
            if (meta.isCategory) entry.isCategory = true;
            blocks.push(entry);
          }
          for (const nested of Array.from(li.children)) {
            const nestedTag = nested.tagName.toLowerCase();
            if (nestedTag === 'ol' || nestedTag === 'ul') {
              walkBlockContainer(nested, nextDepth);
            }
          }
        }
      } else if (tag === 'p' || tag === 'div' || /^h[1-6]$/.test(tag) || tag === 'blockquote') {
        flushInlineBuffer();
        const hasChildList = Array.from(child.children).some((c) =>
          ['ol', 'ul', 'p', 'div'].includes(c.tagName.toLowerCase())
        );
        if (hasChildList) {
          walkBlockContainer(child, listDepth);
        } else {
          const meta = readMetaFromElement(child);
          const pRuns = normalizeRuns(extractInlineRunsFromNode(child, false, false, false), false);
          if (pRuns.length > 0) {
            const entry = { type: 'paragraph', runs: pRuns };
            if (meta.isCategory) entry.isCategory = true;
            if (meta.flushLeft) entry.flushLeft = true;
            if (meta.indentLevel > 0) entry.indentLevel = meta.indentLevel;
            blocks.push(entry);
          }
        }
      } else {
        inlineBuffer.push(...extractInlineRunsFromNode(child, false, false, false));
      }
    }

    flushInlineBuffer();
  }

  walkBlockContainer(root, 0);
  return normalizeBlocks(blocks);
}

export function blocksToPlainSummary(blocks) {
  let alphaIdx = 0;
  let subIdx = 0;
  return (blocks || [])
    .map((b) => {
      const text = (b.runs || []).map((r) => r.text).join('');
      const prefix = typeof b.prefix === 'string' ? b.prefix.trim() : '';
      if (b.type === 'paragraph') {
        if (!isCategoryHeaderText(text)) alphaIdx = 0;
        subIdx = 0;
        return text;
      }
      if (b.type === 'list_level_1') {
        const marker = prefix || `${String.fromCharCode(97 + (alphaIdx % 26))}.`;
        alphaIdx++;
        subIdx = 0;
        return `${marker} ${text}`;
      }
      if (b.type === 'list_level_2') {
        subIdx++;
        const marker = prefix || `${subIdx})`;
        return `   ${marker} ${text}`;
      }
      if (b.type === 'list_level_3') {
        const marker = prefix || '•';
        return `      ${marker} ${text}`;
      }
      const marker = prefix || 'a.';
      return `         ${marker} ${text}`;
    })
    .join('\n');
}

function runsToWordSpans(runs) {
  const baseSpanStyle =
    "font-family: 'Bookman Old Style', serif; font-size: 10.0pt; line-height: 1.15; mso-ascii-font-family: 'Bookman Old Style'; mso-hansi-font-family: 'Bookman Old Style'; mso-bidi-font-family: 'Bookman Old Style';";
  return (runs || [])
    .map((r) => {
      let s = baseSpanStyle;
      if (r.bold) s += ' font-weight: bold;';
      if (r.italic) s += ' font-style: italic;';
      return `<span style="${s}">${escapeHtml(r.text)}</span>`;
    })
    .join('');
}

function sectionBlocksToWordHtml(blocks, isUntested = false) {
  const baseFont =
    "font-family: 'Bookman Old Style', serif; font-size: 10.0pt; line-height: 1.15; text-align: justify; mso-ascii-font-family: 'Bookman Old Style'; mso-hansi-font-family: 'Bookman Old Style'; mso-bidi-font-family: 'Bookman Old Style';";
  let alphaIdx = 0;
  let subIdx = 0;

  return (blocks || [])
    .map((b) => {
      const plain = (b.runs || []).map((r) => r.text).join('').trim();
      const rawPrefix = typeof b.prefix === 'string' ? b.prefix.trim() : '';

      if (b.type === 'paragraph') {
        if (!isCategoryHeaderText(plain)) alphaIdx = 0;
        subIdx = 0;
        const leftPt = b.flushLeft ? 0 : Math.max(0, Number(b.indentLevel || 0)) * 18;
        return `<p style="${baseFont} margin: 0; margin-left: ${leftPt}pt;">${runsToWordSpans(b.runs)}</p>`;
      }

      if (isUntested) {
        const isSub = b.type !== 'list_level_1';
        const bullet32 = isSub ? '&#9642;' : '-';
        const marginPt32 = isSub ? 36 : 18;
        return `<p style="${baseFont} margin: 0; margin-left: ${marginPt32}pt; text-indent: -18pt;">${bullet32} &nbsp; ${runsToWordSpans(b.runs)}</p>`;
      }

      let lvl = 0;
      let prefix = rawPrefix;
      if (b.type === 'list_level_1') {
        lvl = 0;
        if (!prefix) prefix = `${String.fromCharCode(97 + (alphaIdx % 26))}.`;
        alphaIdx++;
        subIdx = 0;
      } else if (b.type === 'list_level_2') {
        lvl = 1;
        subIdx++;
        if (!prefix) prefix = `${subIdx})`;
      } else if (b.type === 'list_level_3') {
        lvl = 2;
        if (!prefix) prefix = '•';
      } else {
        lvl = 3;
        if (!prefix) prefix = 'a.';
      }

      const leftPt = (lvl + 1) * 18;
      const prefixBold = Boolean(b.runs?.[0]?.bold);
      const prefixHtml = runsToWordSpans([{ text: prefix, bold: prefixBold, italic: false }]);
      return `<p style="${baseFont} margin: 0; margin-left: ${leftPt}pt; text-indent: -18pt;">${prefixHtml}<span style="mso-tab-count:1;">&nbsp;&nbsp; </span>${runsToWordSpans(b.runs)}</p>`;
    })
    .join('\n');
}

export function blocksToWordClipboardHtml(testedBlocks, untestedBlocks) {
  const inner = `
    <p style="font-family:'Bookman Old Style',serif;font-size:10pt;font-weight:bold;margin:0 0 4pt 0;">3.1. Fungsi-fungsi yang diuji</p>
    ${sectionBlocksToWordHtml(testedBlocks, false)}
    <p style="font-family:'Bookman Old Style',serif;font-size:10pt;font-weight:bold;margin:10pt 0 4pt 0;">3.2. Fungsi-fungsi yang tidak diuji</p>
    ${sectionBlocksToWordHtml(untestedBlocks, true)}
  `;
  return `<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><!--StartFragment--><div>${inner}</div><!--EndFragment--></body></html>`;
}
