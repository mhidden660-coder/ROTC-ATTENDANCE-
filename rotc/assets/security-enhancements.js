(() => {
  'use strict';

  const appBase = new URL(window.ROTC_APP_BASE || './', window.location.href);
  const apiBase = new URL('api/', appBase);
  let csrfToken = '';
  let currentUser = null;

  async function readAuth() {
    const response = await fetch(new URL('auth.php?action=me', apiBase), { credentials: 'same-origin' });
    const result = await response.json();
    if (!response.ok || result.success === false) throw new Error(result.message || 'Could not read the current account.');
    csrfToken = result.csrf_token || '';
    window.ROTC_CSRF_TOKEN = csrfToken;
    currentUser = result.user || null;
    return currentUser;
  }

  function accountOverlay(force = false) {
    const old = document.getElementById('rotc-account-security-overlay');
    if (old) old.remove();
    const overlay = document.createElement('div');
    overlay.id = 'rotc-account-security-overlay';
    overlay.className = 'rotc-security-overlay';
    overlay.innerHTML = `
      <section class="rotc-security-card" role="dialog" aria-modal="true" aria-labelledby="rotc-security-title">
        <img class="rotc-security-logo" src="${new URL('adssu-rotc-logo.webp', appBase).href}" alt="ADSSU ROTC Unit seal">
        ${force ? '<p class="rotc-security-eyebrow">FIRST SIGN-IN SECURITY</p>' : '<p class="rotc-security-eyebrow">ACCOUNT SETTINGS</p>'}
        <h1 id="rotc-security-title">${force ? 'Set a new password' : 'Change password'}</h1>
        <p class="rotc-security-copy">${force ? 'Your temporary password must be replaced before you can continue to the ROTC system.' : 'Change the password for your own account. Your current password is required.'}</p>
        <form id="rotc-security-form" novalidate>
          <label for="rotc-current-password">Current password</label>
          <input id="rotc-current-password" name="current_password" type="password" autocomplete="current-password" required>
          <label for="rotc-new-password">New password</label>
          <input id="rotc-new-password" name="new_password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required>
          <small>Use 8 to 72 characters. Do not use your username or the default password.</small>
          <label for="rotc-confirm-password">Confirm new password</label>
          <input id="rotc-confirm-password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required>
          <label class="rotc-show-password"><input id="rotc-show-password" type="checkbox"> Show passwords</label>
          <p id="rotc-security-message" class="rotc-security-message" role="status"></p>
          <div class="rotc-security-actions">
            ${force ? '' : '<button type="button" class="rotc-security-cancel" id="rotc-security-cancel">Cancel</button>'}
            <button type="submit" class="rotc-security-submit">Save new password</button>
          </div>
        </form>
      </section>`;
    document.body.appendChild(overlay);
    overlay.querySelector('#rotc-show-password').addEventListener('change', (event) => {
      const type = event.target.checked ? 'text' : 'password';
      ['rotc-current-password', 'rotc-new-password', 'rotc-confirm-password'].forEach((id) => {
        overlay.querySelector(`#${id}`).type = type;
      });
    });
    overlay.querySelector('#rotc-security-cancel')?.addEventListener('click', () => overlay.remove());
    overlay.querySelector('#rotc-security-form').addEventListener('submit', async (event) => {
      event.preventDefault();
      const form = new FormData(event.currentTarget);
      const values = {
        current_password: String(form.get('current_password') || ''),
        new_password: String(form.get('new_password') || ''),
        confirm_password: String(form.get('confirm_password') || ''),
      };
      const message = overlay.querySelector('#rotc-security-message');
      const submit = overlay.querySelector('.rotc-security-submit');
      if (values.new_password.length < 8 || values.new_password.length > 72) {
        message.textContent = 'The new password must be 8 to 72 characters.';
        message.className = 'rotc-security-message is-error';
        return;
      }
      if (values.new_password !== values.confirm_password) {
        message.textContent = 'The new password and confirmation do not match.';
        message.className = 'rotc-security-message is-error';
        return;
      }
      submit.disabled = true;
      submit.textContent = 'Updating password…';
      try {
        const response = await fetch(new URL('auth.php?action=change-password', apiBase), {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
          body: JSON.stringify(values),
        });
        const result = await response.json();
        if (!response.ok || result.success === false) throw new Error(result.message || 'Could not change the password.');
        message.textContent = 'Password updated. Reloading your account…';
        message.className = 'rotc-security-message is-success';
        submit.textContent = 'Password updated';
        window.setTimeout(() => window.location.reload(), 650);
      } catch (error) {
        message.textContent = error.message || 'Could not change the password.';
        message.className = 'rotc-security-message is-error';
        submit.disabled = false;
        submit.textContent = 'Save new password';
      }
    });
    overlay.querySelector('#rotc-current-password').focus();
  }

  function ensureAccountTab() {
    if (!currentUser || currentUser.must_change_password) return;
    const nav = document.querySelector('.tabbar-inner');
    if (!nav || [...nav.querySelectorAll('.tab')].some((tab) => tab.textContent.trim() === 'Account Security')) return;
    const tab = document.createElement('button');
    tab.type = 'button';
    tab.className = 'tab';
    tab.id = 'rotc-account-security-tab';
    tab.textContent = 'Account Security';
    tab.addEventListener('click', () => {
      nav.querySelectorAll('.tab').forEach((item) => item.classList.remove('is-active'));
      tab.classList.add('is-active');
      accountOverlay(false);
    });
    nav.appendChild(tab);
  }


  function ensureAttendanceExport() {
    if (currentUser?.role !== 'admin') return;
    const panels = document.querySelectorAll('.list-panel');
    for (const panel of panels) {
      const heading = panel.querySelector('.list-heading h2');
      if (heading?.textContent.trim() !== 'Attendance Records') continue;
      const filters = panel.querySelector('.filters-grid');
      const scheduleSelect = filters?.querySelectorAll('select')?.[0];
      if (!filters || !scheduleSelect) continue;
      scheduleSelect.setAttribute('aria-label', 'Training formation / activity');
      if (panel.querySelector('.rotc-attendance-export-actions')) return;

      const actions = document.createElement('div');
      actions.className = 'rotc-attendance-export-actions';
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'rotc-attendance-export-button';
      button.textContent = 'Export formation attendance';
      const help = document.createElement('span');
      help.className = 'rotc-attendance-export-help';
      help.textContent = 'Choose a formation above. The Word document contains a print-ready attendance sheet for every platoon, with totals and signature lines.';
      const status = document.createElement('span');
      status.className = 'rotc-attendance-export-status';
      status.setAttribute('role', 'status');
      status.setAttribute('aria-live', 'polite');
      actions.append(button, help, status);
      filters.insertAdjacentElement('afterend', actions);

      const updateState = () => {
        const selected = Boolean(scheduleSelect.value);
        button.disabled = !selected;
        button.title = selected ? 'Export attendance for every platoon' : 'Select a training formation first';
      };
      scheduleSelect.addEventListener('change', updateState);
      updateState();

      button.addEventListener('click', async () => {
        const scheduleId = scheduleSelect.value;
        if (!scheduleId || button.disabled) return;
        button.disabled = true;
        button.textContent = 'Preparing Word document…';
        status.textContent = '';
        try {
          const url = new URL('attendance-export.php', apiBase);
          url.searchParams.set('schedule_id', scheduleId);
          const response = await fetch(url.href, { credentials: 'same-origin' });
          if (!response.ok) {
            let message = 'Could not export formation attendance.';
            try { message = (await response.json()).message || message; } catch { /* keep fallback */ }
            throw new Error(message);
          }
          const blob = await response.blob();
          const disposition = response.headers.get('Content-Disposition') || '';
          const fileMatch = disposition.match(/filename\*=UTF-8''([^;]+)|filename="?([^";]+)"?/i);
          const filename = fileMatch ? decodeURIComponent(fileMatch[1] || fileMatch[2]) : 'ROTC-Formation-Attendance.docx';
          const downloadUrl = URL.createObjectURL(blob);
          const link = document.createElement('a');
          link.href = downloadUrl;
          link.download = filename;
          document.body.appendChild(link);
          link.click();
          link.remove();
          window.setTimeout(() => URL.revokeObjectURL(downloadUrl), 1500);
          status.textContent = 'Word attendance document downloaded with a print-ready sheet for every platoon.';
        } catch (error) {
          status.textContent = error.message || 'Could not export formation attendance.';
          status.classList.add('is-error');
        } finally {
          button.textContent = 'Export formation attendance';
          updateState();
        }
      });
      return;
    }
  }

  function applyUserState() {
    if (currentUser?.must_change_password) {
      document.documentElement.classList.add('rotc-force-password-change');
      accountOverlay(true);
      return;
    }
    document.documentElement.classList.remove('rotc-force-password-change');
    document.getElementById('rotc-account-security-overlay')?.remove();
    ensureAccountTab();
    ensureAttendanceExport();
  }

  function watchLoginAndLogout() {
    const nativeFetch = window.fetch.bind(window);
    window.fetch = async (input, init) => {
      const response = await nativeFetch(input, init);
      const requestUrl = typeof input === 'string' ? input : (input?.url || '');
      if (response.ok && requestUrl.includes('auth.php?action=login')) {
        response.clone().json().then((result) => {
          currentUser = result?.user || null;
          applyUserState();
        }).catch(() => {});
      } else if (response.ok && requestUrl.includes('auth.php?action=logout')) {
        currentUser = null;
        document.getElementById('rotc-account-security-tab')?.remove();
        document.getElementById('rotc-account-security-overlay')?.remove();
        document.documentElement.classList.remove('rotc-force-password-change');
      }
      return response;
    };
  }

  async function init() {
    watchLoginAndLogout();
    const observer = new MutationObserver(() => {
      ensureAccountTab();
      ensureAttendanceExport();
    });
    observer.observe(document.getElementById('root') || document.body, { childList: true, subtree: true });
    try {
      await readAuth();
    } catch {
      return;
    }
    applyUserState();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
})();
