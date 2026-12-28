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

  const accessModal = document.getElementById('room-access-modal');
  const accessForm = document.getElementById('room-access-form');
  const accessField = name => document.getElementById('access-' + name);
  let activeAccess = null;
  if (!accessModal || !accessForm) return;

  function updateAccessOptions() {
    if (!activeAccess) return;
    const { settings } = activeAccess;
    const mode = accessField('mode').value;
    const setting = mode === 'set';
    const hostOption = settings.live && mode !== 'remove';
    accessField('mode-row').hidden = !settings.protected;
    accessField('password-row').hidden = accessField('password').disabled = !setting;
    accessField('remove-row').hidden = accessField('remove-guests').disabled = !setting;
    accessField('host-row').hidden = accessField('hide-domain').disabled = !hostOption;
    if (!setting) {
      accessField('remove-guests').checked = false;
      accessField('password').value = '';
      accessField('password').dispatchEvent(new Event('room-mask'));
    }
    accessField('save').disabled = mode === 'keep' && settings.hide_domain === accessField('hide-domain').checked;
    accessField('hint').textContent = mode === 'remove'
      ? 'Anyone with room access can enter without a password. The lobby will show the name and preview again.' + (settings.live ? ' The domain will also be visible.' : '')
      : setting ? 'Guests already here can stay until they leave unless you require them to re-enter now.' : '';
    accessField('message').textContent = '';
  }
  function closeRoomAccess() {
    if (accessModal.dataset.popupBusy === 'true') return;
    activeAccess = null;
    accessModal.classList.remove('open');
    accessForm.reset();
  }

  let opening = false;
  async function open({roomId, roomName, post, onSaved, trigger}) {
    if (opening || activeAccess) return;
    opening = true;
    try {
      const settings = await post('/api/room_admin.php', {action:'access_read', room_public_id:roomId});
      if (!trigger.isConnected) return;
      activeAccess = {room_public_id:roomId, settings, post, onSaved};
      accessForm.reset();
      accessField('room').textContent = roomName;
      accessField('state').textContent = settings.protected ? 'Password protected' : 'No password required';
      accessField('mode').value = settings.protected ? 'keep' : 'set';
      accessField('hide-domain').checked = settings.hide_domain;
      updateAccessOptions();
      accessModal.classList.add('open');
      window.CoreChatPopups.markSaved(accessModal);
      accessField(settings.protected ? 'mode' : 'password').focus();
    } finally {
      opening = false;
    }
  }
  accessField('mode')?.addEventListener('change', updateAccessOptions);
  accessField('hide-domain')?.addEventListener('change', updateAccessOptions);
  document.getElementById('room-access-close')?.addEventListener('click', closeRoomAccess);
  document.getElementById('room-access-cancel')?.addEventListener('click', closeRoomAccess);
  accessForm?.addEventListener('submit', async event => {
    event.preventDefault();
    if (!activeAccess || accessModal.dataset.popupBusy === 'true') return;
    const session = activeAccess;
    const {room_public_id, settings, post, onSaved} = session;
    const mode = accessField('mode').value;
    const remove_guests = mode === 'set' && accessField('remove-guests').checked;
    const hide_domain = mode !== 'remove' && settings.live && accessField('hide-domain').checked;
    accessModal.dataset.popupBusy = 'true';
    accessField('save').disabled = true;
    try {
      if (mode === 'remove' && !await window.CoreChatPopups.confirm(accessField('hint').textContent, {title:'Remove room password?', accept:'Remove password'})) return;
      if (remove_guests && !await window.CoreChatPopups.confirm('Current guests will leave the room and must enter the new password to return. This can interrupt games.', {title:'End guest visits?', accept:'End visits and save'})) return;
      await post('/api/room_admin.php', {action:'access_save', room_public_id, revision:settings.revision, mode, hide_domain, remove_guests,
        password:mode === 'set' ? accessField('password').value : ''});
      window.CoreChatPopups.markSaved(accessModal);
      delete accessModal.dataset.popupBusy;
      closeRoomAccess();
      onSaved(mode === 'remove' ? 'Room password removed.' : 'Room access updated.');
    } catch (error) {
      accessField('message').textContent = error.message;
    } finally {
      delete accessModal.dataset.popupBusy;
      if (activeAccess === session) accessField('save').disabled = false;
    }
  });
  window.CoreChatRoomAccess = {open};
})();
