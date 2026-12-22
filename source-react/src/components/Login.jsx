import { useState } from 'react';
import { api } from '../api.js';
import ThemeToggle from './ThemeToggle.jsx';
import Notice from './Notice.jsx';
import Icon from './Icon.jsx';

const logoUrl = `${import.meta.env.BASE_URL}adssu-rotc-logo.webp`;
const armySealUrl = `${import.meta.env.BASE_URL}ph-army-seal.webp`;
const REMEMBER_KEY = 'adssu-rotc-remembered-username';

function readRememberedUsername() {
  try {
    return window.localStorage.getItem(REMEMBER_KEY) || '';
  } catch {
    return '';
  }
}

export default function Login({ onLogin, theme, onToggleTheme, dbError }) {
  const [portal, setPortal] = useState('cadet');
  const [form, setForm] = useState({ username: readRememberedUsername(), password: '' });
  const [rememberUsername, setRememberUsername] = useState(Boolean(readRememberedUsername()));
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  function changePortal(nextPortal) {
    setPortal(nextPortal);
    setError('');
  }

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      const res = await api('auth.php?action=login', 'POST', {
        ...form,
        expected_role: portal,
      });
      try {
        if (rememberUsername && form.username.trim()) {
          window.localStorage.setItem(REMEMBER_KEY, form.username.trim());
        } else {
          window.localStorage.removeItem(REMEMBER_KEY);
        }
      } catch {
        // Remembering the username is optional and never blocks sign in.
      }
      onLogin(res.user);
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  const isAdmin = portal === 'admin';

  return (
    <div className="auth auth-command">
      <section className="auth-brand" aria-label="ADSSU ROTC Unit">
        <div className="auth-brand-top">
          <div className="auth-brand-line">
            <span className="auth-brand-dot" aria-hidden="true" />
            <span>UNIT RECORDS AND ATTENDANCE PORTAL</span>
          </div>
          <div className="auth-seals">
            <img className="auth-seal" src={logoUrl} alt="Agusan del Sur State University ROTC Unit seal" />
            <span className="auth-seal-divider" aria-hidden="true" />
            <img className="auth-seal auth-seal-army" src={armySealUrl} alt="Philippine Army seal" />
          </div>
          <p className="auth-institution">Agusan del Sur State University</p>
          <h1>ROTC Unit</h1>
          <p className="auth-location">Bunawan, Agusan del Sur</p>
          <p className="auth-description">
            A centralized workspace for cadet information, training schedules, and verified attendance records.
          </p>
          <div className="auth-unit-tags" aria-label="Unit identification">
            <span>1502ND (ADS) CDC</span>
            <span>15TH (CARAGA) RCDG</span>
            <span>RESCOM, PA</span>
          </div>
        </div>

        <div className="auth-brand-bottom">
          <p className="auth-motto">Honor. Patriotism. Duty.</p>
          <p className="auth-footnote">Reserve Officers’ Training Corps</p>
          <p className="auth-copyright">ADSSU ROTC Unit · Attendance and Cadet Management</p>
        </div>
        <div className="auth-grid-mark" aria-hidden="true" />
      </section>

      <main className="auth-main auth-command-main" id="main-content">
        <ThemeToggle className="auth-theme" theme={theme} onToggle={onToggleTheme} />
        <div className="auth-card-wrap">
          <div className="auth-card-kicker">
            <span className="auth-card-kicker-mark" aria-hidden="true"><Icon name="shield" size={15} /></span>
            <span>SECURE PERSONNEL ACCESS</span>
          </div>
          <form className="auth-form auth-command-form" onSubmit={submit}>
            <div className="auth-heading-block">
              <h2>{isAdmin ? 'Personnel sign in' : 'Cadet sign in'}</h2>
              <p>{isAdmin ? 'Authorized Admin / S1 Personnel only.' : 'Access your ROTC profile and attendance records.'}</p>
            </div>

            <div className="portal-switch" role="tablist" aria-label="Choose sign in portal">
              <button
                type="button"
                role="tab"
                aria-selected={isAdmin}
                className={`portal-option ${isAdmin ? 'is-active' : ''}`}
                onClick={() => changePortal('admin')}
              >
                <Icon name="shield" size={18} />
                <span><strong>Admin / S1</strong><small>Personnel portal</small></span>
              </button>
              <button
                type="button"
                role="tab"
                aria-selected={!isAdmin}
                className={`portal-option ${!isAdmin ? 'is-active' : ''}`}
                onClick={() => changePortal('cadet')}
              >
                <Icon name="user" size={18} />
                <span><strong>Cadet / User</strong><small>Cadet portal</small></span>
              </button>
            </div>

            {dbError && <Notice type="error" title="Database connection unavailable">{dbError}</Notice>}
            {error && <Notice type="error" title="Sign in was not completed">{error}</Notice>}

            <div className="field auth-field">
              <label htmlFor="username">{isAdmin ? 'Admin username' : 'Cadet ID number'}</label>
              <input
                id="username"
                name="username"
                autoFocus
                autoComplete="username"
                autoCapitalize="none"
                spellCheck="false"
                value={form.username}
                onChange={(event) => setForm({ ...form, username: event.target.value })}
                required
                placeholder={isAdmin ? 'Enter your assigned username' : 'Enter your Student ID'}
              />
              <p className="field-help">{isAdmin ? 'Use the account issued to Admin / S1 Personnel.' : 'Use the Student ID registered by Admin / S1 Personnel.'}</p>
            </div>

            <div className="field auth-field auth-password-field">
              <label htmlFor="password">Password</label>
              <div className="auth-password-wrap">
                <input
                  id="password"
                  name="password"
                  type={showPassword ? 'text' : 'password'}
                  autoComplete="current-password"
                  value={form.password}
                  onChange={(event) => setForm({ ...form, password: event.target.value })}
                  required
                  placeholder="Enter your password"
                />
                <button
                  type="button"
                  className="auth-show-password"
                  onClick={() => setShowPassword((visible) => !visible)}
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                  aria-pressed={showPassword}
                >
                  {showPassword ? 'Hide' : 'Show'}
                </button>
              </div>
            </div>

            <div className="auth-options">
              <label className="auth-remember">
                <input type="checkbox" checked={rememberUsername} onChange={(event) => setRememberUsername(event.target.checked)} />
                <span>Remember my username on this device</span>
              </label>
              <span className="auth-lock-note"><Icon name="shield" size={14} /> Secure session</span>
            </div>

            <button className="btn btn-primary btn-lg btn-block auth-submit" disabled={busy}>
              {busy ? <><span className="auth-spinner" aria-hidden="true" />Signing in…</> : <><Icon name="login" size={18} />Sign in to {isAdmin ? 'Admin / S1' : 'Cadet Portal'}</>}
            </button>

            <p className="auth-help">
              {isAdmin
                ? 'Having trouble accessing the personnel account? Contact the system administrator.'
                : 'Forgot your password? Contact Admin / S1 Personnel to request an account reset.'}
            </p>
          </form>
          <p className="auth-security-caption"><Icon name="shield" size={14} /> Authorized use only. Sign in activity may be recorded for account security.</p>
        </div>
      </main>
    </div>
  );
}
