/**
 * [FE Modal Module]
 * Mengelola modal Inspect / Edit System Prompt eksternal (`prompts/system_prompt.txt`).
 *
 * @param {{
 *   modal: HTMLElement|null,
 *   textarea: HTMLTextAreaElement|null,
 *   btnOpen: HTMLButtonElement|null,
 *   btnClose: HTMLButtonElement|null,
 *   btnSave: HTMLButtonElement|null,
 *   api: { getPrompt: Function, savePrompt: Function },
 *   onSuccess?: (msg: string) => void,
 *   onError?: (msg: string) => void
 * }} opts
 */
export function initPromptModal({
  modal,
  textarea,
  btnOpen,
  btnClose,
  btnSave,
  api,
  onSuccess,
  onError,
}) {
  if (!modal || !textarea || !btnOpen || !btnClose || !btnSave || !api) {
    return;
  }

  btnOpen.addEventListener('click', async () => {
    try {
      const data = await api.getPrompt();
      textarea.value = data.systemPrompt;
      modal.classList.add('open');
    } catch (err) {
      onError?.(err.message);
    }
  });

  btnClose.addEventListener('click', () => modal.classList.remove('open'));

  btnSave.addEventListener('click', async () => {
    try {
      btnSave.disabled = true;
      await api.savePrompt(textarea.value);
      modal.classList.remove('open');
      onSuccess?.('File eksternal prompts/system_prompt.txt berhasil diperbarui!');
    } catch (err) {
      onError?.(err.message);
    } finally {
      btnSave.disabled = false;
    }
  });
}
