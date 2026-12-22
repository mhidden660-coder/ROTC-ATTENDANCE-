import { useCallback, useEffect, useRef, useState } from 'react';
import { BrowserQRCodeReader } from '@zxing/browser';
import { api, formatDate, formatTime, formatDateTime, todayISO } from '../api.js';
import Icon from './Icon.jsx';
import PageHead from './PageHead.jsx';
import Status from './Status.jsx';
import Empty from './Empty.jsx';
import Notice from './Notice.jsx';

export default function Scanner({ notify, handleError }) {
  const [schedules, setSchedules] = useState([]);
  const [scheduleId, setScheduleId] = useState('');
  const [mode, setMode] = useState('AUTO');
  const [roster, setRoster] = useState([]);
  const [code, setCode] = useState('');
  const [result, setResult] = useState(null);
  const [cameraOn, setCameraOn] = useState(false);
  const [cameraStarting, setCameraStarting] = useState(false);
  const [cameraError, setCameraError] = useState('');

  const videoRef = useRef(null);
  const readerRef = useRef(null);
  const controlsRef = useRef(null);
  const cameraSessionRef = useRef(0);
  const scanInFlightRef = useRef(false);
  const lastScan = useRef({ code: '', time: 0 });
  const live = useRef({ scheduleId: '', mode: 'auto' });
  live.current = { scheduleId, mode };

  useEffect(() => {
    api('schedules.php').then((r) => {
      setSchedules(r.data);
      const today = todayISO();
      const openSessions = r.data.filter((s) => s.session_status === 'Open');
      const pick = openSessions.find((s) => String(s.training_date).slice(0, 10) === today) || openSessions[0];
      if (pick) setScheduleId(String(pick.schedule_id));
    }).catch(handleError);
  }, [handleError]);

  const loadRoster = useCallback(() => {
    if (!scheduleId) { setRoster([]); return Promise.resolve(); }
    return api(`attendance.php?action=roster&schedule_id=${encodeURIComponent(scheduleId)}`)
      .then((r) => setRoster(r.data))
      .catch(handleError);
  }, [scheduleId, handleError]);

  useEffect(() => {
    loadRoster();
    setResult(null);
  }, [loadRoster]);

  const submitCode = useCallback(async (value) => {
    const { scheduleId: sid, mode: selectedMode } = live.current;
    if (!sid) {
      setResult({ type: 'error', message: 'Select a training schedule first.' });
      return;
    }

    try {
      const res = await api('attendance.php?action=scan', 'POST', {
        schedule_id: Number(sid),
        qr_code: value,
        direction: selectedMode,
      });
      setResult({
        type: res.duplicate ? 'info' : 'success',
        message: res.message,
        cadet: res.cadet,
        status: res.status,
        eventType: res.event_type,
        recordedAt: res.recorded_at,
      });
      loadRoster();
    } catch (err) {
      if (err.status === 401) { handleError(err); return; }
      setResult({ type: 'error', message: err.message });
    }
  }, [handleError, loadRoster]);

  function onSubmit(event) {
    event.preventDefault();
    const scannedCode = code.trim();
    if (!scannedCode) return;
    submitCode(scannedCode);
    setCode('');
  }

  const stopCamera = useCallback(() => {
    // Invalidate a camera startup that may still be awaiting browser permission.
    cameraSessionRef.current += 1;
    scanInFlightRef.current = false;

    try { controlsRef.current?.stop(); } catch { /* camera may already be stopped */ }
    controlsRef.current = null;

    try { readerRef.current?.reset(); } catch { /* reader may already be reset */ }
    readerRef.current = null;

    const video = videoRef.current;
    if (video) {
      try { video.pause(); } catch { /* ignore */ }
      const stream = video.srcObject;
      if (stream && typeof stream.getTracks === 'function') {
        stream.getTracks().forEach((track) => track.stop());
      }
      video.srcObject = null;
    }

    setCameraOn(false);
    setCameraStarting(false);
  }, []);

  useEffect(() => () => {
    cameraSessionRef.current += 1;
    try { controlsRef.current?.stop(); } catch { /* component is unmounting */ }
    try { readerRef.current?.reset(); } catch { /* component is unmounting */ }
    const stream = videoRef.current?.srcObject;
    if (stream && typeof stream.getTracks === 'function') {
      stream.getTracks().forEach((track) => track.stop());
    }
  }, []);

  function explainCameraError(error) {
    const name = error?.name || '';
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
      return 'Camera permission was denied. Allow camera access for this site in your browser settings, then try again.';
    }
    if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
      return 'No camera was found. Connect a webcam, or use a USB QR scanner and the code box below.';
    }
    if (name === 'NotReadableError' || name === 'TrackStartError') {
      return 'The camera is already being used by another app. Close other camera apps and try again.';
    }
    if (name === 'OverconstrainedError') {
      return 'The selected camera cannot use the requested settings. Try another camera or browser.';
    }
    return `Camera could not start: ${error?.message || 'Unknown camera error'}. Use localhost or HTTPS and allow camera permission.`;
  }

  async function startCamera() {
    setCameraError('');

    if (!window.isSecureContext) {
      setCameraError('Camera access is blocked because this page is not in a secure context. Open the system through http://localhost/rotc/ or use an HTTPS address.');
      return;
    }

    if (!navigator.mediaDevices?.getUserMedia) {
      setCameraError('This browser does not provide camera access. Update your browser or use a USB QR scanner and the code box below.');
      return;
    }

    if (!scheduleId) {
      setCameraError('Select a training schedule before starting the camera scanner.');
      return;
    }

    stopCamera();
    const sessionId = cameraSessionRef.current;
    setCameraStarting(true);
    setCameraOn(true);

    try {
      // Let React render the video element before ZXing requests the camera.
      await new Promise((resolve) => requestAnimationFrame(() => resolve()));
      const video = videoRef.current;
      if (!video) throw new Error('The camera preview could not be created. Close the scanner and try again.');
      if (sessionId !== cameraSessionRef.current) return;

      const reader = new BrowserQRCodeReader();
      readerRef.current = reader;

      const controls = await reader.decodeFromVideoDevice(
        undefined, // Prefer the environment/back camera when available.
        video,
        (scanResult, scanError) => {
          if (sessionId !== cameraSessionRef.current || !scanResult) return;

          const scannedValue = scanResult.getText()?.trim();
          if (!scannedValue || scanInFlightRef.current) return;

          const now = Date.now();
          if (scannedValue === lastScan.current.code && now - lastScan.current.time < 3500) return;

          lastScan.current = { code: scannedValue, time: now };
          scanInFlightRef.current = true;
          Promise.resolve(submitCode(scannedValue)).finally(() => {
            scanInFlightRef.current = false;
          });
        }
      );

      if (sessionId !== cameraSessionRef.current) {
        controls.stop();
        return;
      }

      controlsRef.current = controls;
      setCameraStarting(false);
      setCameraOn(true);
    } catch (error) {
      if (sessionId !== cameraSessionRef.current) return;
      stopCamera();
      setCameraError(explainCameraError(error));
    }
  }

  async function mark(cadet, status) {
    const reason = window.prompt(`Why are you setting ${cadet.first_name} ${cadet.last_name} to ${status}? This note is kept in the attendance audit history.`);
    if (reason === null) return;
    if (reason.trim().length < 5) { notify('error', 'Enter a correction reason of at least 5 characters.'); return; }
    try {
      const result = await api('attendance.php?action=mark', 'POST', { schedule_id: Number(scheduleId), cadet_id: cadet.cadet_id, status, reason: reason.trim() });
      notify('success', result.message || `Attendance set to ${status}.`);
      loadRoster();
    } catch (err) { handleError(err); }
  }

  async function markEvent(cadet, direction) {
    try {
      const res = await api('attendance.php?action=event', 'POST', {
        schedule_id: Number(scheduleId),
        cadet_id: cadet.cadet_id,
        direction,
      });
      setResult({ type: 'success', message: res.message, cadet: { name: `${cadet.first_name} ${cadet.last_name}`, student_id: cadet.student_id, platoon_name: cadet.platoon_name }, eventType: res.event_type, recordedAt: res.recorded_at });
      loadRoster();
    } catch (err) { handleError(err); }
  }


  const count = (status) => roster.filter((r) => r.status === status).length;
  const notYet = roster.filter((r) => !r.status).length;
  const current = schedules.find((s) => String(s.schedule_id) === scheduleId);

  return (
    <div className="stack">
      <PageHead title="QR attendance">Scan cadet QR codes for an open training session. Open or close sessions from Training sessions.</PageHead>

      <div className="split station">
        <section className="panel side-panel">
          <div className="panel-head"><h2 className="title-3">Scan station</h2></div>
          <div className="panel-body">
            <div className="field">
              <label htmlFor="sch">Training activity</label>
              <select id="sch" value={scheduleId} onChange={(event) => setScheduleId(event.target.value)}>
                {schedules.filter((s) => s.session_status === 'Open').length === 0 && <option value="">No open sessions — open one in Training sessions</option>}
                {schedules.filter((s) => s.session_status === 'Open').map((s) => (
                  <option key={s.schedule_id} value={s.schedule_id}>
                    {formatDate(s.training_date)}, {s.activity_name} ({s.platoon_label || 'All active cadets'})
                  </option>
                ))}
              </select>
              {current && <p className="field-help">{formatTime(current.start_time)}–{formatTime(current.end_time)} · {current.platoon_label || 'All active cadets'} · {current.grace_minutes} minute grace period.</p>}
            </div>

            <div className="field">
              <label htmlFor="md">Attendance action</label>
              <select id="md" value={mode} onChange={(event) => setMode(event.target.value)}>
                <option value="AUTO">Automatic: IN, then OUT, then IN</option>
                <option value="IN">Always IN</option>
                <option value="OUT">Always OUT</option>
              </select>
              <p className="field-help">Automatic mode alternates each cadet’s scans and blocks an OUT that has no IN before it.</p>
            </div>

            {cameraOn ? (
              <div className="camera">
                <video ref={videoRef} muted playsInline autoPlay />
                <p className="field-help" style={{ margin: '8px 0' }}>Hold the cadet’s QR code steady in the frame.</p>
                <button type="button" className="btn btn-secondary btn-block" onClick={stopCamera}>Stop camera</button>
              </div>
            ) : (
              <button type="button" className="btn btn-secondary btn-block" onClick={startCamera} disabled={cameraStarting}>
                <Icon name="camera" size={18} />{cameraStarting ? 'Starting camera' : 'Start camera scanner'}
              </button>
            )}

            {cameraError && <Notice type="error" className="in-panel">{cameraError}</Notice>}

            <form onSubmit={onSubmit} className="scan-form">
              <div className="field">
                <label htmlFor="code">QR code value</label>
                <input id="code" value={code} onChange={(event) => setCode(event.target.value)} placeholder="Scan or type, then press Enter" autoComplete="off" className="mono" />
                <p className="field-help">For a USB scanner or manual entry.</p>
              </div>
              <button className="btn btn-primary btn-block" disabled={!scheduleId}>Record IN or OUT</button>
            </form>

            {result && (
              <Notice type={result.type === 'error' ? 'error' : result.type === 'info' ? 'warn' : 'success'} title={result.message} className="scan-result">
                {result.cadet && `${result.cadet.student_id}, ${result.cadet.platoon_name || 'no platoon'}${result.eventType ? `, ${result.eventType}${result.recordedAt ? ` at ${formatDateTime(result.recordedAt)}` : ''}` : ''}`}
              </Notice>
            )}
          </div>
        </section>

        <section className="panel">
          <div className="panel-head">
            <div>
              <h2 className="title-3">Attendance sheet</h2>
              <p className="caption-5">Cadets expected for the selected activity</p>
            </div>
            {current && <span className="tag tag-open">Session open</span>}
          </div>

          <div className="tally">
            <span className="status-present status"><Icon name="checkCircle" size={16} weight="fill" />Present <span className="mono">{count('Present')}</span></span>
            <span className="status-late status"><Icon name="clock" size={16} weight="fill" />Late <span className="mono">{count('Late')}</span></span>
            <span className="status-absent status"><Icon name="close" size={16} weight="fill" />Absent <span className="mono">{count('Absent')}</span></span>
            <span className="status-none status"><Icon name="flag" size={16}/>Excused <span className="mono">{count('Excused')}</span></span>
            <span className="status-none status"><Icon name="minus" size={16} />Not yet <span className="mono">{notYet}</span></span>
          </div>

          <div className="table-wrap">
            <table>
              <thead>
                <tr><th>Cadet</th><th>Status</th><th>Last IN or OUT</th><th className="num">Events</th><th>Log by hand</th><th>Set status</th></tr>
              </thead>
              <tbody>
                {roster.length === 0 && <tr><td colSpan="6"><Empty title="No cadets expected for this activity">Pick another activity, or assign cadets to this platoon.</Empty></td></tr>}
                {roster.map((r) => (
                  <tr key={r.cadet_id}>
                    <td data-label="Cadet" data-card-wide><span className="primary">{r.last_name}, {r.first_name}</span><span className="secondary"><span className="mono">{r.student_id}</span>{r.platoon_name ? `, ${r.platoon_name}` : ''}</span></td>
                    <td data-label="Status"><Status value={r.status} /></td>
                    <td data-label="Last IN or OUT">{r.last_event ? <><Status value={r.last_event} /><span className="secondary mono">{formatDateTime(r.last_event_at)}</span></> : <span className="muted">No scan yet</span>}</td>
                    <td data-label="Events" data-card-wide className="num mono-cell">{Number(r.event_count || 0)}</td>
                    <td data-label="Log IN or OUT" data-card-wide>
                      <div className="segmented marks" role="group" aria-label={`Log IN or OUT for ${r.first_name} ${r.last_name}`}>
                        <button type="button" aria-pressed="false" disabled={r.last_event === 'IN'} onClick={() => markEvent(r, 'IN')} title="Log IN by hand">IN</button>
                        <button type="button" aria-pressed="false" disabled={!r.last_event || r.last_event !== 'IN'} onClick={() => markEvent(r, 'OUT')} title="Log OUT by hand">OUT</button>
                      </div>
                    </td>
                    <td data-label="Set status" data-card-wide>
                      <div className="segmented marks" role="group" aria-label={`Set status for ${r.first_name} ${r.last_name}`}>
                        {['Present', 'Late', 'Absent', 'Excused'].map((status) => (
                          <button
                            key={status}
                            type="button"
                            title={status}
                            aria-label={status}
                            aria-pressed={r.status === status}
                            className={`m-${status.toLowerCase()}`}
                            onClick={() => mark(r, status)}
                          >
                            {status[0]}
                          </button>
                        ))}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </div>
  );
}
