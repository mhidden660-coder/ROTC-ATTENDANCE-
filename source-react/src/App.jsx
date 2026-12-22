import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from './api.js';
import Login from './components/Login.jsx';
import ThemeToggle from './components/ThemeToggle.jsx';
import Dashboard from './components/Dashboard.jsx';
import Cadets from './components/Cadets.jsx';
import Platoons from './components/Platoons.jsx';
import Schedules from './components/Schedules.jsx';
import Scanner from './components/Scanner.jsx';
import Records from './components/Records.jsx';
import CadetPortal from './components/CadetPortal.jsx';
import AccountSecurity from './components/AccountSecurity.jsx';
import Announcements from './components/Announcements.jsx';
import CorrectionRequests from './components/CorrectionRequests.jsx';
import Reports from './components/Reports.jsx';
import SystemTools from './components/SystemTools.jsx';
import Notice from './components/Notice.jsx';
import Icon from './components/Icon.jsx';

const logoUrl = `${import.meta.env.BASE_URL}adssu-rotc-logo.webp`;

const adminNav = [
  { label: 'Operations', items: [
    { id: 'dashboard', label: 'Dashboard', icon: 'dashboard' },
    { id: 'scan', label: 'QR attendance', icon: 'scan' },
    { id: 'records', label: 'Attendance records', icon: 'clipboard' },
  ] },
  { label: 'Unit', items: [
    { id: 'cadets', label: 'Cadets', icon: 'users' },
    { id: 'platoons', label: 'Platoons', icon: 'layers' },
    { id: 'schedules', label: 'Training sessions', icon: 'calendar' },
  ] },
  { label: 'Communication', items: [
    { id: 'announcements', label: 'Announcements', icon: 'mail' },
    { id: 'corrections', label: 'Correction requests', icon: 'flag' },
  ] },
  { label: 'Insights & system', items: [
    { id: 'reports', label: 'Reports', icon: 'chart' },
    { id: 'system', label: 'System administration', icon: 'database' },
  ] },
  { label: 'Account', items: [
    { id: 'account', label: 'Account security', icon: 'shield' },
  ] },
];
const cadetNav = [
  { label: 'My records', items: [
    { id: 'profile', label: 'My profile and QR', icon: 'user' },
    { id: 'schedule', label: 'Training schedule', icon: 'calendar' },
    { id: 'attendance', label: 'My attendance', icon: 'activity' },
    { id: 'announcements', label: 'Announcements', icon: 'mail' },
    { id: 'corrections', label: 'Correction requests', icon: 'flag' },
  ] },
  { label: 'Account', items: [
    { id: 'account', label: 'Account security', icon: 'shield' },
  ] },
];

function readSavedTheme() {
  try {
    return window.localStorage.getItem('adssu-rotc-theme') === 'dark' ? 'dark' : 'light';
  } catch {
    return 'light';
  }
}

export default function App() {
  const [theme, setTheme] = useState(readSavedTheme);
  const [user, setUser] = useState(undefined); // undefined = still checking
  const [view, setView] = useState('dashboard');
  const [notice, setNotice] = useState(null);
  const [menuOpen, setMenuOpen] = useState(false);
  const menuToggleRef = useRef(null);
  const sidebarRef = useRef(null);
  const [db, setDb] = useState({ checking: true, ok: false, message: '' });

  useEffect(() => {
    document.documentElement.dataset.theme = theme;
    try {
      window.localStorage.setItem('adssu-rotc-theme', theme);
    } catch {
      // Theme remains active for this session when browser storage is unavailable.
    }
  }, [theme]);

  const toggleTheme = useCallback(() => {
    setTheme((current) => current === 'light' ? 'dark' : 'light');
  }, []);

  const notify = useCallback((type, text) => setNotice({ type, text }), []);

  const checkDb = useCallback(async () => {
    setDb({ checking: true, ok: false, message: '' });
    try {
      await api('auth.php?action=health');
      setDb({ checking: false, ok: true, message: 'Database connected' });
    } catch (e) {
      setDb({ checking: false, ok: false, message: e.message });
    }
  }, []);

  useEffect(() => {
    checkDb();
    api('auth.php?action=me').then((r) => {
      setUser(r.user);
      if (r.user) setView(r.user.must_change_password ? 'account' : (r.user.role === 'admin' ? 'dashboard' : 'profile'));
    }).catch(() => setUser(null));
  }, [checkDb]);

  useEffect(() => {
    if (notice?.type === 'success') {
      const timer = setTimeout(() => setNotice(null), 4000);
      return () => clearTimeout(timer);
    }
  }, [notice]);

  useEffect(() => {
    if (!menuOpen) return undefined;

    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const focusable = () => Array.from(sidebarRef.current?.querySelectorAll(
      'button:not(:disabled), a[href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])'
    ) || []).filter((element) => element.getClientRects().length > 0);

    const first = sidebarRef.current?.querySelector('.nav-item') || focusable()[0];
    first?.focus();

    const onKey = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        setMenuOpen(false);
        return;
      }
      if (event.key !== 'Tab') return;
      const items = focusable();
      if (!items.length) return;
      const firstItem = items[0];
      const lastItem = items[items.length - 1];
      if (event.shiftKey && (document.activeElement === firstItem || !sidebarRef.current?.contains(document.activeElement))) {
        event.preventDefault();
        lastItem.focus();
      } else if (!event.shiftKey && (document.activeElement === lastItem || !sidebarRef.current?.contains(document.activeElement))) {
        event.preventDefault();
        firstItem.focus();
      }
    };

    const closeOnDesktop = () => {
      if (window.matchMedia('(min-width: 1024px)').matches) setMenuOpen(false);
    };
    window.addEventListener('keydown', onKey);
    window.addEventListener('resize', closeOnDesktop);
    return () => {
      window.removeEventListener('keydown', onKey);
      window.removeEventListener('resize', closeOnDesktop);
      document.body.style.overflow = previousOverflow;
      const toggle = menuToggleRef.current;
      if (toggle?.getClientRects().length) toggle.focus();
      else document.querySelector('#main-content h1')?.focus?.();
    };
  }, [menuOpen]);

  const handleError = useCallback((error) => {
    if (error.status === 401) {
      setUser(null);
      return;
    }
    notify('error', error.message);
  }, [notify]);

  function onLogin(nextUser) {
    setUser(nextUser);
    setView(nextUser.must_change_password ? 'account' : (nextUser.role === 'admin' ? 'dashboard' : 'profile'));
    setNotice(null);
  }

  async function logout() {
    await api('auth.php?action=logout', 'POST').catch(() => {});
    setMenuOpen(false);
    setUser(null);
    setNotice(null);
  }

  if (user === undefined) {
    return (
      <div className="loading-page" role="status">
        <img src={logoUrl} alt="" />
        <p>Loading the attendance system</p>
      </div>
    );
  }

  if (!user) {
    const dbHelp = /Database error|SQLSTATE|Unknown database|Access denied/i.test(db.message)
      ? 'Start MySQL and check that the rotc_attendance database exists. Import database.sql only for a new installation, and back up existing attendance data first.'
      : '';
    return (
      <Login
        onLogin={onLogin}
        theme={theme}
        onToggleTheme={toggleTheme}
        dbError={!db.ok && !db.checking ? `${db.message} ${dbHelp}`.trim() : ''}
      />
    );
  }

  const groups = user.role === 'admin' ? adminNav : cadetNav;
  const visibleGroups = user.must_change_password
    ? groups.map((group) => ({ ...group, items: group.items.filter((item) => item.id === 'account') })).filter((group) => group.items.length)
    : groups;
  const props = { notify, handleError, goto: setView };
  const passwordChanged = () => {
    setUser((current) => current ? { ...current, must_change_password: false } : current);
    setView(user.role === 'admin' ? 'dashboard' : 'profile');
  };

  let order = 0;
  const go = (id) => { setView(id); setNotice(null); setMenuOpen(false); };

  return (
    <div className="shell">
      <header className="mobilebar">
        <div className="brand">
          <img src={logoUrl} alt="" />
          <div>
            <p className="brand-name">ADSSU ROTC</p>
            <p className="brand-sub">Attendance system</p>
          </div>
        </div>
        <button
          type="button"
          className="btn btn-secondary"
          data-menu-toggle
          ref={menuToggleRef}
          aria-label={menuOpen ? 'Close navigation menu' : 'Open navigation menu'}
          aria-expanded={menuOpen}
          aria-controls="app-sidebar"
          onClick={() => setMenuOpen((open) => !open)}
        >
          <Icon name={menuOpen ? 'close' : 'menu'} size={18} />
          <span>{menuOpen ? 'Close' : 'Menu'}</span>
        </button>
      </header>
      <div className={`scrim ${menuOpen ? 'is-open' : ''}`} onClick={() => setMenuOpen(false)} aria-hidden="true" />

      <aside id="app-sidebar" ref={sidebarRef} className={`sidebar ${menuOpen ? 'is-open' : ''}`}>
        <div className="brand">
          <img src={logoUrl} alt="ADSSU ROTC Unit seal" />
          <div>
            <p className="brand-name">ADSSU ROTC</p>
            <p className="brand-sub">Attendance system</p>
          </div>
          <button type="button" className="btn btn-quiet icon-btn sidebar-close" onClick={() => setMenuOpen(false)} aria-label="Close menu">
            <Icon name="close" size={18} />
          </button>
        </div>

        <nav className="nav" aria-label="Main navigation">
          {visibleGroups.map((group) => (
            <div className="nav-group" key={group.label}>
              <p className="nav-label" style={{ '--i': order++ }}>{group.label}</p>
              {group.items.map((item) => (
                <button
                  key={item.id}
                  type="button"
                  className="nav-item"
                  style={{ '--i': order++ }}
                  aria-current={view === item.id ? 'page' : undefined}
                  onClick={() => go(item.id)}
                >
                  <Icon name={item.icon} size={18} weight={view === item.id ? 'fill' : 'regular'} />
                  <span>{item.label}</span>
                </button>
              ))}
            </div>
          ))}
        </nav>

        <div className="sidebar-foot">
          <div className="who">
            <p className="who-name">{user.name}</p>
            <p className="who-role">{user.role === 'admin' ? 'Admin / S1 Personnel' : 'Cadet account'}</p>
          </div>
          <p className={`db-state ${db.ok ? 'is-online' : 'is-offline'}`} title={db.message}>
            <span className="db-dot" aria-hidden="true" />
            {db.checking ? 'Checking database' : db.ok ? 'Database connected' : 'Database offline'}
          </p>
          <ThemeToggle theme={theme} onToggle={toggleTheme} />
          <button type="button" className="btn btn-quiet" onClick={logout}>
            <Icon name="logout" size={18} />
            <span>Log out</span>
          </button>
        </div>
      </aside>

      <main className="main" id="main-content">
        <div className="page" key={view}>
          {notice && (
            <Notice type={notice.type} onDismiss={() => setNotice(null)}>{notice.text}</Notice>
          )}
          {view === 'account' || user.must_change_password ? (
            <AccountSecurity user={user} notify={notify} handleError={handleError} onPasswordChanged={passwordChanged} />
          ) : user.role === 'admin' ? (
            <>
              {view === 'dashboard' && <Dashboard {...props} />}
              {view === 'scan' && <Scanner {...props} />}
              {view === 'records' && <Records {...props} />}
              {view === 'cadets' && <Cadets {...props} />}
              {view === 'platoons' && <Platoons {...props} />}
              {view === 'schedules' && <Schedules {...props} />}
              {view === 'announcements' && <Announcements {...props} />}
              {view === 'corrections' && <CorrectionRequests {...props} role="admin" />}
              {view === 'reports' && <Reports {...props} />}
              {view === 'system' && <SystemTools {...props} />}
            </>
          ) : (
            <CadetPortal view={view} {...props} />
          )}
        </div>
      </main>
    </div>
  );
}
