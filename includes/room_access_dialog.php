<div class="modal" id="room-access-modal" aria-labelledby="access-title">
  <form class="modal-box" id="room-access-form" autocomplete="off">
    <div class="modal-head">
      <strong id="access-title">Room access</strong>
      <button class="window-close" id="room-access-close" type="button" aria-label="Close">×</button>
    </div>
    <p id="access-room"></p>
    <p id="access-state" class="minor"></p>
    <label id="access-mode-row">Password
      <select id="access-mode">
        <option value="keep">Keep current password</option>
        <option value="set">Change password</option>
        <option value="remove">Remove password</option>
      </select>
    </label>
    <label id="access-password-row">New room password
      <input id="access-password" type="password" maxlength="72" autocomplete="new-password" required>
    </label>
    <label id="access-host-row" class="access-option"><input type="checkbox" id="access-hide-domain"> Hide the domain until visitors enter the password</label>
    <p id="access-hint" class="minor"></p>
    <label id="access-remove-row" class="access-option"><input type="checkbox" id="access-remove-guests"> Require current guests to re-enter the password now</label>
    <p id="access-message" role="alert" class="room-password-error"></p>
    <div class="room-password-actions">
      <button class="btn btn-primary" id="access-save" type="submit">Save changes</button>
      <button class="btn" id="room-access-cancel" type="button">Cancel</button>
    </div>
  </form>
</div>
