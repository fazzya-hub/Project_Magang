import { blocksToHtml, htmlToBlocks } from './richTextCodec.js?v=20261226a';

/**
 * Komponen editor WYSIWYG modular untuk bagian 1.1 & 1.2 pada halaman Web.
 */
export function mountRichEditor(container, config) {
  const { badgeText, title, subtitle, onChange, onReset } = config;
  let currentBlocks = [];

  container.innerHTML = `
    <div class="sit-editor-card">
      <div class="sit-editor-head">
        <div>
          <div style="display:flex;align-items:center;gap:8px;">
            <span class="sit-ext-pill" style="background:#eef2ff;color:#3730a3;">${badgeText}</span>
            <strong style="font-size:13px;color:#1e293b;">${title}</strong>
          </div>
          <div style="font-size:11px;color:#64748b;margin-top:2px;">${subtitle}</div>
        </div>
        <div style="display:flex;gap:6px;">
          <button type="button" class="sit-btn sit-btn-sm" data-role="reset" style="display:none;">↺ Reset</button>
        </div>
      </div>

      <div class="sit-toolbar" data-role="toolbar">
        <button type="button" class="sit-tool-btn" data-cmd="bold" title="Bold (Ctrl+B)"><b>B</b></button>
        <button type="button" class="sit-tool-btn" data-cmd="italic" title="Italic untuk istilah asing (Ctrl+I)"><i>I</i></button>
        <span style="width:1px;height:16px;background:#e2e8f0;margin:0 4px;"></span>
        <button type="button" class="sit-tool-btn" data-cmd="formatBlock" data-val="P">¶ Paragraf</button>
        <button type="button" class="sit-tool-btn" data-cmd="insertOrderedList">a.b.c List</button>
        <button type="button" class="sit-tool-btn" data-cmd="indent">↳ Sub-list</button>
        <button type="button" class="sit-tool-btn" data-cmd="outdent">↰ Naik Level</button>
      </div>

      <div class="sit-rich-editor" contenteditable="true" data-role="visual"></div>

      <div class="sit-editor-foot">
        <span data-role="stats">0 paragraf · 0 butir utama · 0 sub-butir</span>
        <span>Tab / Shift+Tab untuk ubah level list</span>
      </div>
    </div>
  `;

  const visualEl = container.querySelector('[data-role="visual"]');
  const toolbarEl = container.querySelector('[data-role="toolbar"]');
  const resetBtn = container.querySelector('[data-role="reset"]');
  const statsEl = container.querySelector('[data-role="stats"]');

  function updateStats() {
    const p = currentBlocks.filter((b) => b.type === 'paragraph').length;
    const l1 = currentBlocks.filter((b) => b.type === 'list_level_1').length;
    const l2 = currentBlocks.filter((b) => b.type === 'list_level_2').length;
    const l3 = currentBlocks.filter((b) => b.type === 'list_level_3' || b.type === 'list_level_4').length;
    statsEl.textContent =
      l3 > 0
        ? `${p} paragraf · ${l1} L1 · ${l2} L2 · ${l3} L3+`
        : `${p} paragraf · ${l1} butir utama · ${l2} sub-butir`;
  }

  function cleanClonedPrefixesInDom() {
    const seenFixed = new Set();
    for (const li of visualEl.querySelectorAll('li[data-prefix]')) {
      const pfx = (li.getAttribute('data-prefix') || '').trim();
      if (!pfx || /^[•▪▫◦○●∙·\-o*]$/.test(pfx)) continue;
      if (seenFixed.has(pfx)) {
        li.removeAttribute('data-prefix');
      } else {
        seenFixed.add(pfx);
      }
    }
  }

  function syncFromDom() {
    cleanClonedPrefixesInDom();
    currentBlocks = htmlToBlocks(visualEl.innerHTML);
    updateStats();
    onChange(currentBlocks);
  }

  toolbarEl.addEventListener('mousedown', (e) => {
    const btn = e.target.closest('button[data-cmd]');
    if (!btn) return;
    e.preventDefault();
    visualEl.focus();
    document.execCommand(btn.dataset.cmd, false, btn.dataset.val || undefined);
    syncFromDom();
  });

  visualEl.addEventListener('input', syncFromDom);
  visualEl.addEventListener('blur', syncFromDom);
  visualEl.addEventListener('keydown', (e) => {
    if (e.key === 'Tab') {
      e.preventDefault();
      document.execCommand(e.shiftKey ? 'outdent' : 'indent', false);
      syncFromDom();
    }
  });
  visualEl.addEventListener('paste', (e) => {
    e.preventDefault();
    const plain = e.clipboardData.getData('text/plain');
    document.execCommand('insertText', false, plain);
    syncFromDom();
  });

  resetBtn.addEventListener('click', () => {
    if (onReset) onReset();
  });

  return {
    setBlocks(blocks, showResetButton = false) {
      currentBlocks = structuredClone(blocks || []);
      visualEl.innerHTML = blocksToHtml(currentBlocks);
      updateStats();
      resetBtn.style.display = showResetButton ? 'inline-flex' : 'none';
    },
    getBlocks() {
      return currentBlocks;
    },
  };
}
