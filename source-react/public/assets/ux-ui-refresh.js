/* ADSSU ROTC UX/UI refresh bridge.
 * This file only reshapes login labels and visual branding for the existing
 * compiled XAMPP app. Authentication still posts the original username and
 * password payload to auth.php; server-side roles remain authoritative.
 */
(() => {
  'use strict';

  const make = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };

  function buildBrand(brand) {
    if (!brand || brand.querySelector('.auth-brand-content')) return;
    const oldBlock = brand.querySelector('.brand-block');
    const logo = oldBlock?.querySelector('.auth-seal') || brand.querySelector('.auth-seal');
    const content = make('div', 'auth-brand-content');
    const emblems = make('div', 'auth-emblems');
    if (logo) {
      logo.alt = 'Agusan del Sur State University ROTC Unit seal';
      emblems.append(logo);
    }
    emblems.append(make('span', 'auth-emblem-divider'));
    const army = make('img', 'auth-army-seal');
    army.src = './philippine-army-seal.webp';
    army.alt = 'Philippine Army seal';
    emblems.append(army);
    content.append(emblems);
    content.append(make('p', 'auth-overline mono', 'HUKBONG KATIHAN NG PILIPINAS • ROTC UNIT'));
    content.append(make('h2', 'auth-university', 'Agusan del Sur State University'));
    content.append(make('p', 'auth-unit-title', 'ROTC Attendance & Cadet Records'));
    content.append(make('p', 'auth-motto', 'HONOR · PATRIOTISM · DUTY'));
    brand.replaceChildren(content);
    const foot = make('div', 'auth-brand-foot');
    foot.append(make('span', 'auth-status-dot'));
    foot.append(make('span', 'mono', 'UNIT ACCESS PORTAL'));
    foot.append(make('span', 'auth-brand-foot-separator', '/'));
    foot.append(make('span', '', 'San Francisco, Agusan del Sur'));
    brand.append(foot);
  }

  function updateAccessFields(form, mode) {
    const cadet = mode === 'cadet';
    const label = form.querySelector('label[for="username"]');
    const input = form.querySelector('#username');
    const submit = form.querySelector('button[type="submit"], button.btn-primary:not([type="button"])');
    if (label) label.textContent = cadet ? 'Student ID' : 'Staff username';
    if (input) input.placeholder = cadet ? 'Enter your student ID' : 'Enter your staff username';
    if (submit && !submit.disabled) submit.textContent = cadet ? 'Sign in as Cadet' : 'Sign in as S1 / Admin Staff';
    form.dataset.accessMode = mode;
  }

  function addAccessSelector(form) {
    if (!form || form.querySelector('.access-selector')) return;
    form.classList.add('tac-corners');
    const heading = form.querySelector('h1');
    const intro = heading?.nextElementSibling;
    if (heading) heading.textContent = 'Sign in to the unit';
    if (intro && intro.tagName === 'P') intro.textContent = 'Select your account type, then enter your registered credentials.';
    if (heading && !form.querySelector('.auth-form-overline')) {
      heading.before(make('p', 'auth-form-overline mono', 'SECURE PERSONNEL ACCESS'));
    }

    const selector = make('div', 'access-selector');
    selector.setAttribute('role', 'group');
    selector.setAttribute('aria-label', 'Account type');
    const choices = [
      { mode: 'cadet', number: '01', title: 'Cadet', sub: 'Student ID access' },
      { mode: 'staff', number: '02', title: 'S1 / Admin Staff', sub: 'Shared personnel access' },
    ];
    choices.forEach((choice) => {
      const button = make('button', `access-option${choice.mode === 'cadet' ? ' is-selected' : ''}`);
      button.type = 'button';
      button.setAttribute('aria-pressed', choice.mode === 'cadet' ? 'true' : 'false');
      const number = make('span', 'access-option-icon', choice.number);
      number.setAttribute('aria-hidden', 'true');
      const copy = make('span', 'access-option-copy');
      copy.append(make('strong', '', choice.title));
      copy.append(make('small', '', choice.sub));
      button.append(number, copy);
      button.addEventListener('click', () => {
        selector.querySelectorAll('.access-option').forEach((item) => {
          const active = item === button;
          item.classList.toggle('is-selected', active);
          item.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        updateAccessFields(form, choice.mode);
      });
      selector.append(button);
    });
    const firstField = form.querySelector('.field');
    if (firstField) form.insertBefore(selector, firstField);
    else form.append(selector);
    updateAccessFields(form, 'cadet');
    if (!form.querySelector('.auth-security-note')) {
      form.append(make('p', 'auth-security-note', 'Your access and permissions are verified using your registered ROTC account.'));
    }
  }

  function updateShellLabels() {
    document.querySelectorAll('.brand-name').forEach((node) => {
      if (node.textContent.trim() === 'ADSSU ROTC') node.textContent = 'ADSSU ROTC UNIT';
    });
    document.querySelectorAll('.brand-sub').forEach((node) => {
      if (node.textContent.trim().toLowerCase() === 'attendance system') node.textContent = 'Attendance & Cadet Records';
    });
    document.querySelectorAll('.who-role').forEach((node) => {
      if (/system administrator/i.test(node.textContent)) node.textContent = 'S1 / Admin personnel';
    });
  }

  function enhance() {
    const auth = document.querySelector('.auth');
    if (auth) {
      buildBrand(auth.querySelector('.auth-brand'));
      addAccessSelector(auth.querySelector('.auth-form'));
    }
    updateShellLabels();
  }

  const start = () => {
    enhance();
    const root = document.getElementById('root');
    if (!root) return;
    const observer = new MutationObserver(() => enhance());
    observer.observe(root, { childList: true, subtree: true, characterData: true });
    // Guard against leaving an observer attached to a document that navigates away.
    window.addEventListener('pagehide', () => observer.disconnect(), { once: true });
  };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
  else start();
})();
