// Admin mail screen: selecting messages and guarding against a double send. Works without it too.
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
