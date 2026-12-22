/* Lightweight bridge for the already bundled XAMPP interface.
   Running npm run build in source-react replaces this bridge with the updated
   React components and styles. */
(() => {
  const root = document.documentElement;
  const logoPath = 'adssu-rotc-logo.webp';

  function savedTheme() {
    try {
      return localStorage.getItem('adssu-rotc-theme') === 'dark' ? 'dark' : 'light';
    } catch {
      return 'light';
    }
  }

  function setTheme(theme) {
    root.dataset.theme = theme;
    try {
      localStorage.setItem('adssu-rotc-theme', theme);
    } catch {
      // Keep the selected theme for the current page even if storage is blocked.
    }
    updateThemeButtons();
  }

  function updateThemeButtons() {
    const theme = root.dataset.theme === 'dark' ? 'dark' : 'light';
    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
      const icon = button.querySelector('.theme-icon');
      const label = button.querySelector('.theme-label');
      const iconText = theme === 'light' ? '☾' : '☼';
      const labelText = theme === 'light' ? 'Dark mode' : 'Light mode';
      if (icon && icon.textContent !== iconText) icon.textContent = iconText;
      if (label && label.textContent !== labelText) label.textContent = labelText;
      button.setAttribute('aria-label', `Switch to ${theme === 'light' ? 'dark' : 'light'} mode`);
      button.title = `Switch to ${theme === 'light' ? 'dark' : 'light'} mode`;
    });
  }

  function createThemeButton() {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'theme-toggle';
    button.setAttribute('data-theme-toggle', 'true');
    button.innerHTML = '<span class="theme-icon" aria-hidden="true"></span><span class="theme-label"></span>';
    return button;
  }

  function updateInterface() {
    const main = document.querySelector('.page-content');
    if (main && !main.id) main.id = 'main-content';

    document.querySelectorAll('.brand-mark').forEach((mark) => {
      if (!mark.classList.contains('brand-image')) {
        const image = document.createElement('img');
        image.src = logoPath;
        image.alt = 'ADSSU ROTC Unit seal';
        mark.replaceChildren(image);
        mark.classList.add('brand-image');
      }
    });

    const topbar = document.querySelector('.topbar');
    if (topbar && !topbar.querySelector('[data-theme-toggle]')) {
      const userBox = topbar.querySelector('.user-box');
      const button = createThemeButton();
      if (userBox) topbar.insertBefore(button, userBox);
      else topbar.append(button);
    }

    const loginPage = document.querySelector('.login-page');
    if (loginPage && !loginPage.querySelector('[data-theme-toggle]')) {
      loginPage.append(createThemeButton());
    }

    updateThemeButtons();
  }

  root.dataset.theme = savedTheme();
  document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-theme-toggle]');
    if (!toggle) return;
    setTheme(root.dataset.theme === 'dark' ? 'light' : 'dark');
  });

  const observer = new MutationObserver(updateInterface);
  observer.observe(document.getElementById('root') || document.body, { childList: true, subtree: true });
  updateInterface();
})();
