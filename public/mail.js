// Admin mail screen: selecting messages, the formatting editor and guarding against a double send. Works without it too.
(() => {
  const form = document.querySelector('.mail-bulk');
  if (form) {
    const all = form.querySelector('[data-mail-all]');
    const boxes = [...form.querySelectorAll('input[name="uids[]"]')];
    const buttons = form.querySelectorAll('[data-mail-bulk]');
    const refresh = () => {
      const chosen = boxes.filter((box) => box.checked).length;
      buttons.forEach((button) => { button.disabled = chosen === 0; });
      if (all) {
        all.checked = chosen > 0 && chosen === boxes.length;
        all.indeterminate = chosen > 0 && chosen < boxes.length;
      }
    };
    all?.addEventListener('change', () => {
      boxes.forEach((box) => { box.checked = all.checked; });
      refresh();
    });
    boxes.forEach((box) => box.addEventListener('change', refresh));
    refresh();
  }

  const compose = document.querySelector('[data-mail-compose]');
  // Leaving a half-written mail by accident asks first.
  let dirty = false;
  compose?.addEventListener('input', () => { dirty = true; });
  document.querySelector('.mail-compose__buttons a')?.addEventListener('click', () => { dirty = false; });
  window.addEventListener('beforeunload', (event) => {
    if (dirty && !compose.dataset.sending) {
      event.preventDefault();
    }
  });

  // The formatting editor, a step up from the plain text box: without its script the box is used.
  const area = compose?.querySelector('[data-mail-editor-area]');
  if (area && window.Squire && window.DOMPurify) {
    const text = compose.querySelector('[data-mail-text]');
    const html = compose.querySelector('[data-mail-html]');
    const tools = compose.querySelector('.mail-editor__tools');
    const linkBox = compose.querySelector('[data-mail-link]');
    const linkUrl = compose.querySelector('[data-mail-link-url]');
    const editor = new window.Squire(area, { blockTag: 'DIV' });
    editor.setHTML(html.value);

    text.disabled = true;
    text.hidden = true;
    compose.querySelector('[data-mail-editor]').hidden = false;
    compose.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'editor', value: '1' }));
    compose.querySelector('#mail-text-label').addEventListener('click', () => editor.focus());

    const sync = () => { html.value = editor.getHTML(); };
    editor.addEventListener('input', () => { sync(); dirty = true; });
    compose.addEventListener('submit', sync);

    const toggles = {
      bold: ['B', () => editor.bold(), () => editor.removeBold()],
      italic: ['I', () => editor.italic(), () => editor.removeItalic()],
      underline: ['U', () => editor.underline(), () => editor.removeUnderline()],
      strike: ['S', () => editor.strikethrough(), () => editor.removeStrikethrough()],
      ol: ['OL', () => editor.makeOrderedList(), () => editor.removeList()],
      ul: ['UL', () => editor.makeUnorderedList(), () => editor.removeList()],
      quote: ['BLOCKQUOTE', () => editor.increaseQuoteLevel(), () => editor.decreaseQuoteLevel()],
    };
    const press = () => {
      Object.entries(toggles).forEach(([command, [tag]]) => {
        tools.querySelector(`[data-command="${command}"]`).setAttribute('aria-pressed', String(editor.hasFormat(tag)));
      });
      tools.querySelector('[data-command="link"]').setAttribute('aria-pressed', String(editor.hasFormat('A')));
    };
    editor.addEventListener('pathChange', press);
    editor.addEventListener('undoStateChange', ({ detail }) => {
      tools.querySelector('[data-command="undo"]').disabled = !detail.canUndo;
      tools.querySelector('[data-command="redo"]').disabled = !detail.canRedo;
    });

    // The selection is kept while the address is typed, so the link lands where it was asked for.
    let selection = null;
    const openLink = () => {
      selection = editor.getSelection();
      const current = editor.hasFormat('A') ? area.ownerDocument.getSelection()?.anchorNode?.parentElement?.closest('a') : null;
      linkUrl.value = current?.getAttribute('href') ?? '';
      linkBox.hidden = false;
      linkUrl.focus();
    };
    const closeLink = () => {
      linkBox.hidden = true;
      if (selection) {
        editor.setSelection(selection);
      }
      editor.focus();
    };
    const applyLink = () => {
      // Read before the editor reuses the range for the inserted text.
      const typed = selection?.collapsed ?? false;
      let url = linkUrl.value.trim();
      if (url !== '' && !/^(https?:|mailto:)/i.test(url)) {
        url = url.includes('@') && !url.includes('/') ? `mailto:${url}` : `https://${url}`;
      }
      closeLink();
      if (url === '') {
        editor.removeLink();
      } else if (/^(https?:\/\/[^\s]+|mailto:[^\s]+)$/i.test(url)) {
        editor.makeLink(url);
        // An address inserted at the cursor stays selected; writing on must not replace it.
        if (typed) {
          const range = editor.getSelection();
          range.collapse(false);
          editor.setSelection(range);
        }
      }
    };
    linkUrl.addEventListener('keydown', (event) => {
      // Enter here must insert the link, not send the mail.
      if (event.key === 'Enter') {
        event.preventDefault();
        applyLink();
      } else if (event.key === 'Escape') {
        event.preventDefault();
        closeLink();
      }
    });
    ['Ctrl-k', 'Meta-k'].forEach((key) => editor.setKeyHandler(key, (self, event) => {
      event.preventDefault();
      openLink();
    }));

    tools.addEventListener('click', (event) => {
      const command = event.target.closest('[data-command]')?.dataset.command;
      if (!command) {
        return;
      }
      if (toggles[command]) {
        const [tag, on, off] = toggles[command];
        (editor.hasFormat(tag) ? off : on)();
      } else if (command === 'link') {
        openLink();
        return;
      } else if (command === 'link-apply') {
        applyLink();
        return;
      } else if (command === 'link-cancel') {
        closeLink();
        return;
      } else if (command === 'clear') {
        editor.removeAllFormatting();
      } else if (command === 'undo' || command === 'redo') {
        editor[command]();
      }
      editor.focus();
    });

    // A reply or forward is written above the quoted message, as in webmail.
    if (compose.dataset.mailMode !== 'new' && compose.dataset.mailMode !== 'draft') {
      editor.moveCursorToStart();
      editor.focus();
    }
  }

  compose?.addEventListener('submit', (event) => {
    if (compose.dataset.sending) {
      event.preventDefault();
      return;
    }
    // A flag, not disabled buttons: a disabled button would not send its value.
    compose.dataset.sending = '1';
    compose.classList.add('is-sending');
  });
  window.addEventListener('pageshow', () => {
    delete compose?.dataset.sending;
    compose?.classList.remove('is-sending');
  });
})();
