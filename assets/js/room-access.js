(() => {
  'use strict';
  const selector = 'input[name="room_password"], #room-import-password, #room-live-website-password, #access-password';
  function enhance(root) {
    root.querySelectorAll(selector).forEach(input => {
      if (input.closest('.room-secret')) return;
      const field = document.createElement('span');
      field.className = 'room-secret';
      const toggle = document.createElement('button');
      toggle.type = 'button';
      toggle.className = 'room-secret-toggle';
      toggle.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M2 12Q12 -3 22 12Q12 27 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="room-secret-slash" d="M4 4L20 20"/></svg>';
      const label = input.closest('label');
      if (label) {
        if (!input.id) input.id = 'room-password-field';
        label.htmlFor = input.id;
      }
      input.before(field);
      field.append(input,toggle);
      const show = visible => {
        input.type = visible ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(visible));
        toggle.title = visible ? 'Hide room password' : 'Show room password';
        toggle.setAttribute('aria-label',toggle.title);
      };
      show(false);
      toggle.addEventListener('click', () => show(input.type === 'password'));
      input.form?.addEventListener('reset', () => show(false));
      input.addEventListener('room-mask', () => show(false));
    });
  }
  enhance(document);
  const preview = document.getElementById('room-import-preview-card');
  if (preview) new MutationObserver(() => enhance(preview)).observe(preview,{childList:true});
  window.addEventListener('pagehide', () => document.querySelectorAll(selector).forEach(input => {
    input.value = '';
    input.dispatchEvent(new Event('room-mask'));
  }));
})();