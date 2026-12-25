// Admin mail screen. Everything works without this script too; with it the mail behaves like webmail:
// moving around keeps the window for writing open, drafts save themselves, sending can be taken back.
(() => {
  const html = document.documentElement;
  html.classList.add('mail-js');
  const i18n = JSON.parse(document.getElementById('mail-i18n')?.textContent || '{}');
  const UNDO_SECONDS = 5;
  const AUTOSAVE_MS = 2500;

  const frame = () => document.querySelector('[data-mail-frame]');
  const slot = document.querySelector('[data-mail-composer-slot]');
  const toastBox = document.querySelector('[data-mail-toast]');

  // ---------- small helpers ----------

  let toastTimer = null;
  const toast = (text, action = null, seconds = 6) => {
    if (!toastBox) {
      return;
    }
    clearTimeout(toastTimer);
    toastBox.replaceChildren(Object.assign(document.createElement('span'), { textContent: text }));
    if (action) {
      const button = Object.assign(document.createElement('button'), { type: 'button', textContent: action.label });
      button.addEventListener('click', () => { hideToast(); action.run(); });
      toastBox.append(button);
    }
    toastBox.hidden = false;
    if (seconds > 0) {
      toastTimer = setTimeout(hideToast, seconds * 1000);
    }
  };
  const hideToast = () => { if (toastBox) { toastBox.hidden = true; } };
  const time = () => new Date().toLocaleTimeString(html.lang || undefined, { hour: '2-digit', minute: '2-digit', hour12: false });
  const typing = (element) => element instanceof HTMLElement && (element.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(element.tagName));
  const fold = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ł/g, 'l').toLowerCase();
  const visible = (element) => element && element.offsetParent !== null;

  // ---------- moving around without reloading the page ----------

  const base = () => frame()?.dataset.mailBase ?? '';
  // A field named "action" or "method" shadows the form's own properties, so read the attributes.
  const target = (form) => new URL(form.getAttribute('action') || location.href, location.href).href;
  const verb = (form) => (form.getAttribute('method') || 'get').toLowerCase();
  const ours = (url) => {
    const address = new URL(url, location.href);
    return address.origin === location.origin && base() !== '' && address.pathname.startsWith(base());
  };

  let loading = null;
  const navigate = async (url, init = {}, push = true) => {
    loading?.abort();
    loading = new AbortController();
    const current = frame();
    const listKey = current?.dataset.mailList;
    const scroll = current?.querySelector('[data-mail-scroll]')?.scrollTop ?? 0;
    current?.classList.add('is-loading');
    try {
      const response = await fetch(url, { ...init, signal: loading.signal, headers: { 'X-Requested-With': 'fetch', ...(init.headers || {}) } });
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = doc.querySelector('[data-mail-frame]');
      if (!next || !response.url.startsWith(location.origin)) {
        location.href = response.url;
        return null;
      }
      current.replaceWith(next);
      document.title = doc.title;
      if (push && response.url !== location.href) {
        history.pushState({ mail: true }, '', response.url);
      }
      // Opening a conversation keeps the list where it was.
      if (next.dataset.mailList === listKey) {
        const list = next.querySelector('[data-mail-scroll]');
        if (list) {
          list.scrollTop = scroll;
        }
      }
      const anchor = new URL(response.url).hash.slice(1);
      if (anchor) {
        document.getElementById(anchor)?.scrollIntoView({ block: 'start' });
      }
      setupFrame(next);
      return doc;
    } catch (error) {
      if (error.name !== 'AbortError') {
        location.href = url;
      }
      return null;
    } finally {
      frame()?.classList.remove('is-loading');
    }
  };

  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
      || link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('data-mail-plain') || !ours(link.href)) {
      return;
    }
    if (link.hasAttribute('data-mail-compose')) {
      event.preventDefault();
      openComposer(link.href);
    } else if (link.hasAttribute('data-mail-expand')) {
      event.preventDefault();
      expand(link);
    } else if (link.closest('[data-mail-frame]')) {
      event.preventDefault();
      navigate(link.href);
    }
  });

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (event.defaultPrevented || !form.closest('[data-mail-frame]') || !ours(target(form))) {
      return;
    }
    event.preventDefault();
    const data = new FormData(form, event.submitter);
    if (verb(form) === 'get') {
      const url = new URL(target(form));
      data.forEach((value, key) => url.searchParams.set(key, value));
      navigate(url.href);
    } else {
      navigate(target(form), { method: 'POST', body: data });
    }
  });

  window.addEventListener('popstate', () => navigate(location.href, {}, false));

  // A collapsed message of the conversation opens in place.
  const expand = async (link) => {
    link.classList.add('is-loading');
    try {
      const response = await fetch(link.href, { headers: { 'X-Requested-With': 'fetch' } });
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      const article = doc.getElementById(link.id);
      if (!article || article.tagName !== 'ARTICLE') {
        throw new Error('missing');
      }
      link.replaceWith(article);
      fitFrames(article);
    } catch {
      location.href = link.href;
    }
  };

  // ---------- the list and the open conversation ----------

  // The text of a received mail sits in a frame; it grows to the height of the text instead of scrolling inside.
  const fitFrames = (root) => {
    root.querySelectorAll('iframe[data-mail-body]').forEach((iframe) => {
      const fit = () => {
        try {
          const doc = iframe.contentDocument;
          if (!doc?.documentElement) {
            return;
          }
          // Measured from the content, which can be shorter than the frame after it gets wider.
          const body = doc.body ?? doc.documentElement;
          const bottom = body.getBoundingClientRect().bottom + parseFloat(doc.defaultView.getComputedStyle(body).marginBottom || '0');
          iframe.style.height = `${Math.max(80, Math.ceil(bottom) + 4)}px`;
          if (iframe.dataset.mailFitted !== doc.URL) {
            iframe.dataset.mailFitted = doc.URL;
            doc.addEventListener('toggle', fit, true);
            doc.addEventListener('load', fit, true);
          }
        } catch {
          // Not readable: the frame keeps its own height and scrolls.
        }
      };
      iframe.addEventListener('load', fit);
      let width = 0;
      new ResizeObserver(([entry]) => {
        if (Math.abs(entry.contentRect.width - width) > 1) {
          width = entry.contentRect.width;
          fit();
        }
      }).observe(iframe);
      fit();
    });
  };

  const setupFrame = (root) => {
    if (!root) {
      return;
    }
    const form = root.querySelector('[data-mail-bulk-form]');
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
        boxes.forEach((box) => box.closest('[data-mail-row]')?.classList.toggle('is-checked', box.checked));
      };
      all?.addEventListener('change', () => {
        boxes.forEach((box) => { box.checked = all.checked; });
        refresh();
      });
      boxes.forEach((box) => box.addEventListener('change', refresh));
      refresh();

      // The buttons shown over a row act on that row alone.
      form.addEventListener('click', (event) => {
        const button = event.target.closest('[data-mail-quick]');
        if (!button) {
          return;
        }
        const box = button.closest('[data-mail-row]').querySelector('input[name="uids[]"]');
        const data = new FormData();
        data.set('_csrf_token', form.querySelector('[name="_csrf_token"]').value);
        data.set('action', button.dataset.mailQuick);
        data.append('uids[]', box.value);
        navigate(target(form), { method: 'POST', body: data });
      });
    }
    fitFrames(root);
    root.querySelector('[data-mail-help-open]')?.addEventListener('click', () => document.getElementById('mail-help')?.showModal());
  };

  // ---------- keyboard shortcuts, as in webmail ----------

  let cursor = -1;
  const rows = () => [...(frame()?.querySelectorAll('[data-mail-row]') ?? [])];
  const moveCursor = (step) => {
    const list = rows();
    if (list.length === 0) {
      return;
    }
    const active = list.findIndex((row) => row.classList.contains('is-active'));
    // While a conversation is open, j and k open the next and the previous one.
    if (active >= 0 && cursor < 0) {
      const next = list[active + step];
      next?.querySelector('.mail-row__link')?.click();
      return;
    }
    cursor = Math.min(list.length - 1, Math.max(0, cursor + step));
    list.forEach((row, index) => row.classList.toggle('is-cursor', index === cursor));
    list[cursor].scrollIntoView({ block: 'nearest' });
  };
  const press = (key) => {
    const scope = frame()?.querySelector('.mail-reader .mail-head') ?? null;
    const button = [...document.querySelectorAll(`[data-mail-key="${CSS.escape(key)}"]`)]
      .find((element) => visible(element) && (!scope || scope.contains(element) || !element.closest('.mail-pane')));
    button?.click();
    return Boolean(button);
  };

  document.addEventListener('keydown', (event) => {
    if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || typing(event.target) || document.querySelector('dialog[open]')
      || (event.key === 'Enter' && event.target.closest('a, button, summary'))) {
      return;
    }
    const list = rows();
    const handled = (() => {
      switch (event.key) {
        case 'j': moveCursor(1); return true;
        case 'k': moveCursor(-1); return true;
        case 'o':
        case 'Enter':
          if (cursor >= 0 && list[cursor]) {
            list[cursor].querySelector('.mail-row__link')?.click();
            cursor = -1;
            return true;
          }
          return false;
        case 'x':
          if (cursor >= 0 && list[cursor]) {
            list[cursor].querySelector('input[name="uids[]"]')?.click();
            return true;
          }
          return false;
        case '/': frame()?.querySelector('[data-mail-search]')?.focus(); return true;
        case 'u': {
          const back = frame()?.querySelector('.mail-reader .mail-back');
          back?.click();
          return Boolean(back);
        }
        case '?': document.getElementById('mail-help')?.showModal(); return true;
        case 'I':
        case 'U':
        case 'e':
        case '#':
        case 's': {
          if (press(event.key)) {
            return true;
          }
          // In the list the key acts on the chosen rows, or on the row under the cursor.
          const value = { I: 'seen', U: 'unseen', e: 'archive', '#': 'delete', s: 'flag' }[event.key];
          const form = frame()?.querySelector('[data-mail-bulk-form]');
          if (!form) {
            return false;
          }
          if (!form.querySelector('input[name="uids[]"]:checked') && cursor >= 0) {
            list[cursor]?.querySelector('input[name="uids[]"]')?.click();
          }
          const button = form.querySelector(`[data-mail-bulk][value="${value}"]`);
          if (button && !button.disabled) {
            form.requestSubmit(button);
            return true;
          }
          return false;
        }
        default: return press(event.key);
      }
    })();
    if (handled) {
      event.preventDefault();
    }
  });

  // ---------- the formatting editor ----------

  const startEditor = (form) => {
    const area = form.querySelector('[data-mail-editor-area]');
    if (!area || !window.Squire || !window.DOMPurify) {
      return null;
    }
    const text = form.querySelector('[data-mail-text]');
    const htmlField = form.querySelector('[data-mail-html]');
    const tools = form.querySelector('.mail-editor__tools');
    const linkBox = form.querySelector('[data-mail-link]');
    const linkUrl = form.querySelector('[data-mail-link-url]');
    const editor = new window.Squire(area, { blockTag: 'DIV' });
    editor.setHTML(htmlField.value);

    text.disabled = true;
    text.hidden = true;
    form.querySelector('[data-mail-editor]').hidden = false;
    form.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'editor', value: '1' }));

    const sync = () => { htmlField.value = editor.getHTML(); };
    editor.addEventListener('input', () => { sync(); form.dispatchEvent(new Event('mail:changed')); });
    form.addEventListener('submit', sync, true);

    const toggles = {
      bold: ['B', () => editor.bold(), () => editor.removeBold()],
      italic: ['I', () => editor.italic(), () => editor.removeItalic()],
      underline: ['U', () => editor.underline(), () => editor.removeUnderline()],
      strike: ['S', () => editor.strikethrough(), () => editor.removeStrikethrough()],
      ol: ['OL', () => editor.makeOrderedList(), () => editor.removeList()],
      ul: ['UL', () => editor.makeUnorderedList(), () => editor.removeList()],
      quote: ['BLOCKQUOTE', () => editor.increaseQuoteLevel(), () => editor.decreaseQuoteLevel()],
    };
    editor.addEventListener('pathChange', () => {
      Object.entries(toggles).forEach(([command, [tag]]) => {
        tools.querySelector(`[data-command="${command}"]`).setAttribute('aria-pressed', String(editor.hasFormat(tag)));
      });
      tools.querySelector('[data-command="link"]').setAttribute('aria-pressed', String(editor.hasFormat('A')));
    });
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
        event.stopPropagation();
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

    return { editor, sync, insert: (markup) => { editor.insertHTML(window.DOMPurify.sanitize(markup)); sync(); } };
  };

  // Forms with an editor outside the window for writing (ready answers, signature).
  document.querySelectorAll('[data-mail-editor-form]').forEach((form) => startEditor(form));

  // ---------- the window for writing ----------

  let composer = null;

  const openComposer = async (url) => {
    // A reply in a conversation that already has our draft goes on in that draft, as webmail does.
    const mode = new URL(url, location.href).searchParams.get('mode');
    if (mode === 'reply' || mode === 'replyall') {
      url = [...document.querySelectorAll('.mail-thread [data-mail-draft]')].pop()?.href ?? url;
    }
    const wanted = new URL(url, location.href).searchParams;
    if (composer && wanted.get('mode') === 'draft' && composer.draft?.uid === wanted.get('uid')) {
      composer.restore();
      composer.focus();
      return;
    }
    if (composer) {
      await composer.close({ quiet: false });
    }
    try {
      const response = await fetch(url, { headers: { 'X-Mail-Part': 'composer' } });
      if (!response.headers.get('X-Mail-Composer')) {
        // The message is gone or the mailbox failed: the page says why.
        navigate(response.url === url ? new URL(base(), location.href).href : response.url);
        return;
      }
      slot.innerHTML = await response.text();
      composer = setupComposer(slot.querySelector('[data-mail-composer]'));
      composer?.focus();
    } catch {
      toast(i18n.failed);
    }
  };

  const setupComposer = (win) => {
    if (!win) {
      return null;
    }
    const form = win.querySelector('[data-mail-compose-form]');
    const status = win.querySelector('[data-mail-status]');
    const title = win.querySelector('[data-mail-title]');
    const subject = win.querySelector('[data-mail-subject]');
    const files = win.querySelector('[data-mail-files]');
    const chosen = win.querySelector('[data-mail-chosen]');
    const kept = win.querySelector('[data-mail-kept]');
    const rich = startEditor(form);
    const state = {
      dirty: false, saving: null, timer: null, sending: false, closed: false,
      draft: win.dataset.draftUid ? { uid: win.dataset.draftUid, folder: win.dataset.draftFolder } : null,
    };

    win.classList.add('is-live');
    win.querySelector('[data-mail-save-draft]').hidden = true;
    win.querySelector('[data-mail-cancel]').hidden = true;
    win.querySelector('[data-mail-attach]').hidden = false;
    win.querySelector('[data-mail-discard]').hidden = false;
    files.classList.add('visually-hidden');
    win.querySelector('.mail-files-label').hidden = true;

    // Size and place are remembered, as webmail does.
    const saved = JSON.parse(localStorage.getItem('mailbox.composer') || '{}');
    if (saved.width) {
      win.style.width = `${saved.width}px`;
      win.style.height = `${saved.height}px`;
    }

    const setStatus = (text) => { status.textContent = text; };
    // What would be saved: opening, focusing or clicking around the window is no change.
    const snapshot = () => {
      rich?.sync();
      const data = new FormData(form);
      ['_csrf_token', 'intent', 'editor'].forEach((name) => data.delete(name));
      return JSON.stringify([...data.entries()].map(([name, value]) => [name, typeof value === 'string' ? value : `${value.name}:${value.size}`]));
    };
    state.clean = snapshot();
    const changed = () => {
      if (snapshot() === state.clean) {
        return;
      }
      state.dirty = true;
      clearTimeout(state.timer);
      state.timer = setTimeout(() => save(), AUTOSAVE_MS);
    };
    form.addEventListener('input', changed);
    form.addEventListener('mail:changed', changed);
    subject?.addEventListener('input', () => { title.textContent = subject.value.trim() || title.dataset.empty; });

    // Saving as a draft: the window then goes on as that draft, so the next save replaces it.
    const save = () => {
      clearTimeout(state.timer);
      if (!state.dirty || state.sending || state.closed && !state.closing) {
        return state.saving ?? Promise.resolve(true);
      }
      const run = async () => {
        state.dirty = false;
        setStatus(i18n.saving);
        const taken = snapshot();
        const data = new FormData(form);
        data.set('intent', 'draft');
        try {
          const response = await fetch(target(form), { method: 'POST', body: data, headers: { 'X-Mail-Autosave': '1' } });
          const result = await response.json();
          if (!result.ok) {
            state.dirty = true;
            setStatus(result.errors?.[0] ?? i18n.save_failed);
            return false;
          }
          form.setAttribute('action', result.action);
          win.dataset.mode = 'draft';
          state.draft = { uid: String(result.uid), folder: result.folder };
          // Attachments now travel with the draft; the file box starts empty again.
          if (files.files.length > 0 || result.files.length > 0) {
            kept.querySelectorAll('label').forEach((label) => label.remove());
            result.files.forEach((file) => {
              const label = document.createElement('label');
              const box = Object.assign(document.createElement('input'), { type: 'checkbox', name: 'keep[]', value: file.index, checked: true });
              label.append(box, ' ', Object.assign(document.createElement('i'), { className: 'fa fa-paperclip' }), ` ${file.name}`);
              kept.append(label);
            });
            kept.hidden = result.files.length === 0;
            files.value = '';
            showChosen();
          }
          state.clean = state.dirty ? taken : snapshot();
          setStatus(`${i18n.saved} ${time()}`);
          return true;
        } catch {
          state.dirty = true;
          setStatus(i18n.save_failed);
          return false;
        }
      };
      state.saving = (state.saving ?? Promise.resolve()).then(run).finally(() => { state.saving = null; });
      return state.saving;
    };

    // Files: chosen or dropped, listed with a way to take one back.
    const showChosen = () => {
      chosen.replaceChildren(...[...files.files].map((file, index) => {
        const item = document.createElement('li');
        item.append(Object.assign(document.createElement('span'), { textContent: `${file.name} (${Math.max(1, Math.round(file.size / 1024))} kB)` }));
        const remove = Object.assign(document.createElement('button'), { type: 'button', textContent: '×', title: i18n.remove_file });
        remove.setAttribute('aria-label', `${i18n.remove_file}: ${file.name}`);
        remove.addEventListener('click', () => {
          const rest = new DataTransfer();
          [...files.files].forEach((other, at) => { if (at !== index) { rest.items.add(other); } });
          files.files = rest.files;
          showChosen();
          changed();
        });
        item.append(remove);
        return item;
      }));
      chosen.hidden = files.files.length === 0;
    };
    files.addEventListener('change', showChosen);
    const drop = win.querySelector('[data-mail-drop]');
    win.addEventListener('dragover', (event) => {
      if ([...event.dataTransfer.types].includes('Files')) {
        event.preventDefault();
        drop.hidden = false;
      }
    });
    win.addEventListener('dragleave', (event) => { if (!win.contains(event.relatedTarget)) { drop.hidden = true; } });
    win.addEventListener('drop', (event) => {
      if (event.dataTransfer.files.length === 0) {
        return;
      }
      event.preventDefault();
      drop.hidden = true;
      const all = new DataTransfer();
      [...files.files, ...event.dataTransfer.files].forEach((file) => all.items.add(file));
      files.files = all.files;
      showChosen();
      changed();
    });

    // Cc and Bcc open on request.
    win.querySelector('[data-mail-ccbcc]')?.addEventListener('click', (event) => {
      win.querySelectorAll('[data-mail-cc]').forEach((field) => field.removeAttribute('data-mail-hidden'));
      event.currentTarget.hidden = true;
      win.querySelector('#mail-cc')?.focus();
    });

    // Ready answers: inserted at the cursor; the current text can be kept as a new one.
    const menu = win.querySelector('[data-mail-templates-menu]');
    if (menu && rich) {
      menu.hidden = false;
      const toggle = menu.querySelector('[data-mail-templates-toggle]');
      const panel = menu.querySelector('[data-mail-templates-panel]');
      const listEl = menu.querySelector('[data-mail-templates-list]');
      const empty = menu.querySelector('[data-mail-templates-empty]');
      const templates = JSON.parse(menu.querySelector('[data-mail-templates]').textContent || '[]');
      const render = () => {
        listEl.replaceChildren(...templates.map((template) => {
          const item = document.createElement('li');
          const button = Object.assign(document.createElement('button'), { type: 'button', textContent: template.name });
          button.addEventListener('click', () => {
            rich.editor.focus();
            rich.insert(template.html);
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            changed();
          });
          item.append(button);
          return item;
        }));
        empty.hidden = templates.length > 0;
      };
      render();
      toggle.addEventListener('click', () => {
        panel.hidden = !panel.hidden;
        toggle.setAttribute('aria-expanded', String(!panel.hidden));
      });
      const name = menu.querySelector('[data-mail-template-name]');
      const keep = async () => {
        if (name.value.trim() === '') {
          name.focus();
          return;
        }
        rich.sync();
        const data = new FormData();
        data.set('_csrf_token', win.dataset.templatesToken);
        data.set('name', name.value);
        data.set('html', form.querySelector('[data-mail-html]').value);
        data.set('editor', '1');
        try {
          const result = await (await fetch(win.dataset.templatesUrl, { method: 'POST', body: data, headers: { 'X-Mail-Template': '1' } })).json();
          if (!result.ok) {
            toast(result.error);
            return;
          }
          templates.push(result);
          templates.sort((a, b) => a.name.localeCompare(b.name));
          render();
          name.value = '';
          toast(i18n.template_saved);
        } catch {
          toast(i18n.failed);
        }
      };
      menu.querySelector('[data-mail-template-save]').addEventListener('click', keep);
      name.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
          event.preventDefault();
          keep();
        }
      });
    }

    // Addresses from recent correspondence are offered while typing, after the last comma.
    const suggest = win.querySelector('[data-mail-suggest]');
    let contacts = null;
    let field = null;
    let options = [];
    let chosenIndex = -1;
    const hideSuggest = () => {
      suggest.hidden = true;
      field?.setAttribute('aria-expanded', 'false');
      options = [];
    };
    const pick = (contact) => {
      const parts = field.value.split(/[,;]/);
      parts[parts.length - 1] = ` ${contact.name ? `${contact.name.replace(/["\\]/g, '')} <${contact.email}>` : contact.email}`;
      field.value = `${parts.join(',').replace(/^\s+/, '')}, `;
      hideSuggest();
      field.focus();
      changed();
    };
    const showSuggest = async (input) => {
      field = input;
      contacts ??= await fetch(win.dataset.contactsUrl).then((r) => r.json()).catch(() => []);
      const token = fold(input.value.split(/[,;]/).pop().trim());
      if (token.length < 1 || field !== input) {
        hideSuggest();
        return;
      }
      options = contacts.filter((c) => fold(`${c.name} ${c.email}`).includes(token)).slice(0, 8);
      chosenIndex = options.length ? 0 : -1;
      suggest.replaceChildren(...options.map((contact, index) => {
        const item = Object.assign(document.createElement('li'), { role: 'option', id: `mail-suggest-${index}` });
        item.setAttribute('aria-selected', String(index === chosenIndex));
        item.append(Object.assign(document.createElement('strong'), { textContent: contact.name || contact.email }));
        if (contact.name) {
          item.append(Object.assign(document.createElement('span'), { textContent: contact.email }));
        }
        item.addEventListener('mousedown', (event) => { event.preventDefault(); pick(contact); });
        return item;
      }));
      suggest.hidden = options.length === 0;
      input.setAttribute('aria-expanded', String(options.length > 0));
      const box = input.getBoundingClientRect();
      const host = win.querySelector('.mail-composer__body').getBoundingClientRect();
      suggest.style.top = `${box.bottom - host.top + win.querySelector('.mail-composer__body').scrollTop}px`;
      suggest.style.left = `${box.left - host.left}px`;
    };
    win.querySelectorAll('[data-mail-address]').forEach((input) => {
      input.addEventListener('input', () => showSuggest(input));
      input.addEventListener('blur', () => setTimeout(hideSuggest, 100));
      input.addEventListener('keydown', (event) => {
        if (suggest.hidden || options.length === 0) {
          return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
          event.preventDefault();
          chosenIndex = (chosenIndex + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length;
          suggest.querySelectorAll('li').forEach((li, index) => li.setAttribute('aria-selected', String(index === chosenIndex)));
          input.setAttribute('aria-activedescendant', `mail-suggest-${chosenIndex}`);
        } else if ((event.key === 'Enter' || event.key === 'Tab') && chosenIndex >= 0) {
          event.preventDefault();
          pick(options[chosenIndex]);
        } else if (event.key === 'Escape') {
          event.stopPropagation();
          hideSuggest();
        }
      });
    });

    // Small, normal, large; the size is set from the upper left corner.
    const minimize = win.querySelector('[data-mail-win="min"]');
    const maximize = win.querySelector('[data-mail-win="max"]');
    const setMin = (on) => {
      win.classList.toggle('is-min', on);
      minimize.setAttribute('aria-expanded', String(!on));
    };
    minimize.addEventListener('click', (event) => { event.stopPropagation(); setMin(!win.classList.contains('is-min')); });
    maximize.addEventListener('click', (event) => {
      event.stopPropagation();
      setMin(false);
      const on = !win.classList.contains('is-max');
      win.classList.toggle('is-max', on);
      maximize.setAttribute('aria-pressed', String(on));
    });
    win.querySelector('[data-mail-bar]').addEventListener('click', (event) => {
      if (win.classList.contains('is-min') && !event.target.closest('button, a')) {
        setMin(false);
      }
    });
    const handle = win.querySelector('[data-mail-resize]');
    handle.addEventListener('pointerdown', (event) => {
      if (win.classList.contains('is-max') || win.classList.contains('is-min')) {
        return;
      }
      event.preventDefault();
      handle.setPointerCapture(event.pointerId);
      const start = { x: event.clientX, y: event.clientY, width: win.offsetWidth, height: win.offsetHeight };
      const move = (e) => {
        win.style.width = `${Math.min(innerWidth - 32, Math.max(360, start.width + start.x - e.clientX))}px`;
        win.style.height = `${Math.min(innerHeight - 32, Math.max(320, start.height + start.y - e.clientY))}px`;
      };
      const stop = () => {
        handle.removeEventListener('pointermove', move);
        localStorage.setItem('mailbox.composer', JSON.stringify({ width: win.offsetWidth, height: win.offsetHeight }));
      };
      handle.addEventListener('pointermove', move);
      handle.addEventListener('pointerup', stop, { once: true });
    });

    // Closing keeps what was written as a draft; the bin throws the draft away.
    const remove = () => {
      state.closed = true;
      clearTimeout(state.timer);
      win.remove();
      if (composer?.win === win) {
        composer = null;
      }
    };
    const close = async ({ quiet = false } = {}) => {
      state.closing = true;
      const hadText = state.dirty || state.draft;
      const ok = await save();
      remove();
      if (hadText && ok !== false) {
        refresh();
        if (!quiet) {
          toast(i18n.kept);
        }
      }
    };
    const discard = async () => {
      state.dirty = false;
      await state.saving;
      remove();
      if (state.draft) {
        const data = new FormData();
        data.set('_csrf_token', win.dataset.actionToken);
        data.set('action', 'discard');
        data.append('uids[]', state.draft.uid);
        const url = new URL(win.dataset.actionUrl, location.href);
        url.searchParams.set('folder', state.draft.folder);
        await fetch(url, { method: 'POST', body: data }).catch(() => null);
        refresh();
      }
      toast(i18n.discarded);
    };
    win.querySelector('[data-mail-win="close"]').addEventListener('click', (event) => { event.preventDefault(); close(); });
    win.querySelector('[data-mail-discard]').addEventListener('click', discard);
    win.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && !event.defaultPrevented) {
        event.preventDefault();
        close();
      } else if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        form.requestSubmit(win.querySelector('[data-mail-send]'));
      }
    });

    // Sending waits a few seconds and can be taken back, as "Undo" in webmail.
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (state.sending) {
        return;
      }
      const submitter = event.submitter ?? win.querySelector('[data-mail-send]');
      state.sending = true;
      clearTimeout(state.timer);
      await state.saving;
      rich?.sync();
      win.hidden = true;
      let undone = false;
      let left = UNDO_SECONDS;
      let wake = null;
      const countdown = () => toast(`${i18n.sending} (${left})`, { label: i18n.undo, run: () => { undone = true; wake?.(); } }, 0);
      countdown();
      while (left > 0 && !undone) {
        await new Promise((resolve) => { wake = resolve; setTimeout(resolve, 1000); });
        left -= 1;
        if (!undone && left > 0) {
          countdown();
        }
      }
      if (undone) {
        state.sending = false;
        win.hidden = false;
        rich?.editor.focus();
        return;
      }
      hideToast();
      const data = new FormData(form, submitter);
      try {
        const response = await fetch(target(form), { method: 'POST', body: data, headers: { 'X-Mail-Part': 'composer' } });
        if (response.headers.get('X-Mail-Composer')) {
          // Not sent: the window comes back with the reason.
          const holder = document.createElement('div');
          holder.innerHTML = await response.text();
          const fresh = holder.querySelector('[data-mail-composer]');
          remove();
          slot.replaceChildren(fresh);
          composer = setupComposer(fresh);
          if (state.draft && composer) {
            composer.adopt(state.draft);
          }
          return;
        }
        remove();
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const next = doc.querySelector('[data-mail-frame]');
        if (next && frame()) {
          frame().replaceWith(next);
          if (response.url !== location.href) {
            history.pushState({ mail: true }, '', response.url);
          }
          setupFrame(next);
        } else {
          location.href = response.url;
        }
      } catch {
        state.sending = false;
        win.hidden = false;
        toast(i18n.failed);
      }
    });

    // A failed send comes back as a fresh window: it continues the same draft.
    const adopt = (draft) => { state.draft = draft; };

    const focus = () => {
      const to = win.querySelector('#mail-to');
      if (to && to.value.trim() === '') {
        to.focus();
      } else if (rich) {
        // A reply is written above the quoted message, as in webmail.
        if (win.dataset.mode !== 'draft') {
          rich.editor.moveCursorToStart();
        }
        rich.editor.focus();
      }
    };

    const api = { win, close, focus, adopt, restore: () => setMin(false), get draft() { return state.draft; }, get busy() { return state.dirty || state.sending || Boolean(state.saving); } };
    return api;
  };

  // A saved or dropped draft changes the drafts count and may sit in the open conversation.
  const refresh = () => {
    if (frame() && !loading) {
      navigate(location.href, {}, false);
    }
  };

  // A page that opened with the window (without script before, or after a failed send) gets the same behaviour.
  composer = setupComposer(slot?.querySelector('[data-mail-composer]'));
  composer?.focus();
  setupFrame(frame());

  window.addEventListener('beforeunload', (event) => {
    if (composer?.busy) {
      event.preventDefault();
    }
  });
})();
