import { useCallback, useEffect, useState } from 'react';
import { api } from '../api.js';
import { photoFileToDataUrl } from '../photoUtils.js';
import QRCode from './QRCode.jsx';
import IDCardModal from './IDCardModal.jsx';
import Icon from './Icon.jsx';
import PageHead from './PageHead.jsx';
import Empty from './Empty.jsx';
import Pager from './Pager.jsx';
import SearchBox from './SearchBox.jsx';

const empty = {
  student_id: '', first_name: '', last_name: '', course: '', year_level: '1',
  contact_no: '', address: '', email: '', facebook: '', photo_data: '', platoon_id: '',
};

export default function Cadets({ notify, handleError }) {
  const [rows, setRows] = useState([]);
  const [loaded, setLoaded] = useState(false);
  const [platoons, setPlatoons] = useState([]);
  const [form, setForm] = useState(empty);
  const [panelOpen, setPanelOpen] = useState(false);
  const [photoPreview, setPhotoPreview] = useState('');
  const [editingId, setEditingId] = useState(null);
  const [saving, setSaving] = useState(false);
  const [q, setQ] = useState('');
  const [platoonFilter, setPlatoonFilter] = useState('');
  const [includeArchived, setIncludeArchived] = useState(false);
  const [originalPlatoonId, setOriginalPlatoonId] = useState('');
  const [importPreview, setImportPreview] = useState([]);
  const [importBusy, setImportBusy] = useState(false);
  const [qrCadet, setQrCadet] = useState(null);
  const [cardCadet, setCardCadet] = useState(null);
  const [page, setPage] = useState(1);
  const perPage = 10;

  const load = useCallback(() => {
    const params = new URLSearchParams();
    if (q.trim()) params.set('q', q.trim());
    if (platoonFilter) params.set('platoon_id', platoonFilter);
    if (includeArchived) params.set('include_archived', '1');
    return api(`cadets.php?${params}`).then((r) => { setRows(r.data); setPage(1); setLoaded(true); }).catch(handleError);
  }, [q, platoonFilter, includeArchived, handleError]);

  useEffect(() => { api('platoons.php').then((r) => setPlatoons(r.data)).catch(handleError); }, [handleError]);
  useEffect(() => { const timer = setTimeout(load, 250); return () => clearTimeout(timer); }, [load]);

  const change = (event) => setForm((current) => ({ ...current, [event.target.name]: event.target.value }));
  const reset = () => {
    setEditingId(null);
    setForm(empty);
    setPhotoPreview('');
    setPanelOpen(false);
  };
  const openAdd = () => { setEditingId(null); setForm(empty); setPhotoPreview(''); setPanelOpen(true); };

  async function choosePhoto(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    try {
      const photoData = await photoFileToDataUrl(file);
      setForm((current) => ({ ...current, photo_data: photoData }));
      setPhotoPreview(photoData);
    } catch (error) {
      event.target.value = '';
      handleError(error);
    }
  }

  function startEdit(cadet) {
    setEditingId(cadet.cadet_id);
    setOriginalPlatoonId(cadet.platoon_id ? String(cadet.platoon_id) : '');
    setForm({
      student_id: cadet.student_id,
      first_name: cadet.first_name,
      last_name: cadet.last_name,
      course: cadet.course,
      year_level: String(cadet.year_level),
      contact_no: cadet.contact_no || '',
      address: cadet.address || '',
      email: cadet.email || '',
      facebook: cadet.facebook || '',
      photo_data: '',
      platoon_id: cadet.platoon_id ? String(cadet.platoon_id) : '',
    });
    setPhotoPreview(cadet.photo_path || '');
    setPanelOpen(true);
  }

  async function submit(event) {
    event.preventDefault();
    setSaving(true);
    try {
      const savedStudentId = form.student_id;
      const payload = { ...form };
      if (editingId && String(form.platoon_id || '') !== originalPlatoonId) {
        const reason = window.prompt('Enter the reason for this platoon transfer (at least 5 characters):');
        if (reason === null) return;
        if (reason.trim().length < 5) { notify('error', 'A transfer reason of at least 5 characters is required.'); return; }
        payload.transfer_reason = reason.trim();
      }
      const result = await api(editingId ? `cadets.php?id=${editingId}` : 'cadets.php', editingId ? 'PUT' : 'POST', payload);
      notify('success', result.temporary_password ? `${result.message} Temporary login: ${savedStudentId} / ${result.temporary_password}` : result.message);
      reset();
      load();
      if (result.temporary_password) window.alert(`New cadet account created.\n\nUsername: ${savedStudentId}\nTemporary password: ${result.temporary_password}\n\nGive this password privately. The cadet must change it at first sign-in.`);
      const refreshed = await api(`cadets.php?q=${encodeURIComponent(savedStudentId)}`);
      const savedCadet = (refreshed.data || []).find((cadet) => cadet.student_id === savedStudentId);
      if (savedCadet) setCardCadet(savedCadet);
    } catch (error) {
      handleError(error);
    } finally {
      setSaving(false);
    }
  }

  async function resetLogin(cadet) {
    const fullName = `${cadet.first_name} ${cadet.last_name}`;
    if (!window.confirm(`Issue a new temporary password for ${fullName}? The current password will stop working.`)) return;
    try {
      const result = await api(`cadets.php?action=reset-login&id=${cadet.cadet_id}`, 'POST', {});
      window.alert(`${fullName}\n\nUsername: ${cadet.student_id}\nTemporary password: ${result.temporary_password}\n\nGive this password privately. It must be changed at next sign-in.`);
      notify('success', result.message);
    } catch (error) { handleError(error); }
  }

  async function remove(cadet) {
    const reason = window.prompt(`Archive ${cadet.first_name} ${cadet.last_name}? Their login will be disabled, but historical attendance will be kept.\n\nEnter the archive reason:`);
    if (reason === null) return;
    if (reason.trim().length < 5) { notify('error', 'An archive reason of at least 5 characters is required.'); return; }
    try {
      const result = await api(`cadets.php?id=${cadet.cadet_id}`, 'DELETE', { reason: reason.trim() });
      notify('success', result.message);
      if (editingId === cadet.cadet_id) reset();
      load();
    } catch (error) { handleError(error); }
  }

  async function restore(cadet) {
    if (!window.confirm(`Restore ${cadet.first_name} ${cadet.last_name} and reactivate the linked cadet login?`)) return;
    try { const result = await api(`cadets.php?action=restore&id=${cadet.cadet_id}`, 'POST', {}); notify('success', result.message); load(); }
    catch (error) { handleError(error); }
  }

  async function toggleAccount(cadet) {
    const next = !Number(cadet.is_active);
    if (!window.confirm(`${next ? 'Activate' : 'Deactivate'} the login for ${cadet.first_name} ${cadet.last_name}?`)) return;
    try { const result = await api(`cadets.php?action=account-status&id=${cadet.cadet_id}`, 'POST', { is_active: next }); notify('success', result.message); load(); }
    catch (error) { handleError(error); }
  }

  function parseCsv(text) {
    const rows = []; let row = []; let value = ''; let quoted = false;
    for (let i = 0; i < text.length; i += 1) {
      const char = text[i];
      if (char === '"' && quoted && text[i + 1] === '"') { value += '"'; i += 1; }
      else if (char === '"') quoted = !quoted;
      else if (char === ',' && !quoted) { row.push(value); value = ''; }
      else if ((char === '\n' || char === '\r') && !quoted) {
        if (char === '\r' && text[i + 1] === '\n') i += 1;
        row.push(value); if (row.some((v) => v.trim() !== '')) rows.push(row); row = []; value = '';
      } else value += char;
    }
    row.push(value); if (row.some((v) => v.trim() !== '')) rows.push(row);
    if (rows.length < 2) throw new Error('The CSV must include a header row and at least one cadet.');
    const headers = rows[0].map((v) => v.replace(/^\uFEFF/, '').trim().toLowerCase().replace(/[\s-]+/g, '_'));
    return rows.slice(1).map((cells) => Object.fromEntries(headers.map((header, index) => [header, (cells[index] || '').trim()])));
  }

  async function chooseImport(event) {
    const file = event.target.files?.[0]; event.target.value = '';
    if (!file) return;
    if (!file.name.toLowerCase().endsWith('.csv')) { notify('error', 'Please choose a CSV file exported from Excel.'); return; }
    try { const rows = parseCsv(await file.text()); if (rows.length > 500) throw new Error('Import is limited to 500 cadets per batch.'); setImportPreview(rows); }
    catch (error) { handleError(error); }
  }

  function downloadCredentials(credentials) {
    const csv = ['Student ID,Username,Temporary Password', ...credentials.map((c) => [c.student_id,c.username,c.temporary_password].map((v) => `"${String(v).replace(/"/g, '""')}"`).join(','))].join('\r\n');
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a'); a.href = url; a.download = 'ADSSU-ROTC-temporary-cadet-logins.csv'; document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(url);
  }

  async function importCadets() {
    setImportBusy(true);
    try { const result = await api('cadets.php?action=bulk-import', 'POST', { rows: importPreview }); downloadCredentials(result.credentials || []); notify('success', `${result.created} cadet(s) imported. Securely distribute the temporary login CSV and delete your local copy when done.`); setImportPreview([]); await load(); }
    catch (error) { handleError(error); }
    finally { setImportBusy(false); }
  }

  const visible = rows.slice((page - 1) * perPage, page * perPage);
  const filtered = Boolean(q.trim() || platoonFilter);

  return (
    <div className="stack">
      <PageHead
        title="Cadets"
        actions={!panelOpen && <div className="page-actions"><label className="btn btn-secondary"><Icon name="upload" size={17}/>Import CSV<input type="file" accept=".csv,text/csv" onChange={chooseImport} hidden/></label><button type="button" className="btn btn-primary" onClick={openAdd}><Icon name="plus" size={18} />Add cadet</button></div>}
      >
        Register cadets, issue ID cards, and open each cadet’s QR code.
      </PageHead>

      {importPreview.length > 0 && <section className="panel"><div className="panel-head"><div><h2 className="title-3">Review CSV import</h2><p className="caption-5">{importPreview.length} row(s) ready. Required headers: student_id, first_name, last_name, course, year_level. Optional: contact_no, address, email, facebook, platoon_id.</p></div><button className="btn btn-quiet" onClick={() => setImportPreview([])}>Cancel</button></div><div className="table-wrap"><table><thead><tr><th>Student ID</th><th>Name</th><th>Course</th><th>Year</th><th>Platoon ID</th></tr></thead><tbody>{importPreview.slice(0,8).map((r,i)=><tr key={`${r.student_id}-${i}`}><td data-label="Student ID">{r.student_id}</td><td data-label="Name">{r.last_name}, {r.first_name}</td><td data-label="Course">{r.course}</td><td data-label="Year">{r.year_level}</td><td data-label="Platoon ID">{r.platoon_id || '—'}</td></tr>)}</tbody></table></div>{importPreview.length > 8 && <p className="caption-5 muted">Showing first 8 rows of {importPreview.length}.</p>}<div className="panel-body"><button className="btn btn-primary" onClick={importCadets} disabled={importBusy}>{importBusy ? 'Importing…' : `Validate and import ${importPreview.length} cadets`}</button></div></section>}

      <div className={`split ${panelOpen ? '' : 'is-single'}`}>
        <section className="panel">
          <div className="toolbar">
            <SearchBox value={q} onChange={(event) => setQ(event.target.value)} placeholder="Search by name or student ID" />
            <select aria-label="Filter by platoon" value={platoonFilter} onChange={(event) => setPlatoonFilter(event.target.value)}>
              <option value="">All platoons</option>
              {platoons.map((platoon) => <option key={platoon.platoon_id} value={platoon.platoon_id}>{platoon.platoon_name}</option>)}
            </select>
            <label className="check-inline"><input type="checkbox" checked={includeArchived} onChange={(e) => setIncludeArchived(e.target.checked)}/>Include archived</label>
          </div>
          <div className="table-wrap">
            <table>
              <thead><tr><th>Student ID</th><th>Name</th><th>Course and year</th><th>Platoon</th><th>Actions</th></tr></thead>
              <tbody>
                {loaded && visible.length === 0 && (
                  <tr><td colSpan="5">
                    {filtered
                      ? <Empty title="No cadets match this search">Check the spelling or clear the platoon filter.</Empty>
                      : <Empty title="No cadets registered yet" action={<button type="button" className="btn btn-primary btn-sm" onClick={openAdd}><Icon name="plus" size={16} />Add the first cadet</button>}>Each cadet gets a QR code and an ID card as soon as they are saved.</Empty>}
                  </td></tr>
                )}
                {visible.map((cadet) => (
                  <tr key={cadet.cadet_id} className={editingId === cadet.cadet_id ? 'is-editing' : ''}>
                    <td data-label="Student ID" data-card-wide className="mono-cell">{cadet.student_id}</td>
                    <td data-label="Name"><span className="primary">{cadet.last_name}, {cadet.first_name}</span>{cadet.contact_no && <span className="secondary mono">{cadet.contact_no}</span>}</td>
                    <td data-label="Course and year">{cadet.course}, year {cadet.year_level}</td>
                    <td data-label="Platoon" data-card-wide>{cadet.platoon_name ? <span className="tag">{cadet.platoon_name}</span> : <span className="muted">None</span>}</td>
                    <td data-label="Actions" data-card-wide><div className="row-actions">
                      <button type="button" className="btn btn-quiet btn-sm" onClick={() => setQrCadet(cadet)}>QR code</button>
                      <button type="button" className="btn btn-quiet btn-sm" onClick={() => setCardCadet(cadet)}>ID card</button>
                      {!Number(cadet.is_archived) && <button type="button" className="btn btn-quiet btn-sm" onClick={() => startEdit(cadet)}>Edit</button>}
                      {!Number(cadet.is_archived) && <button type="button" className="btn btn-quiet btn-sm" onClick={() => resetLogin(cadet)}>Reset login</button>}
                      {!Number(cadet.is_archived) && <button type="button" className="btn btn-quiet btn-sm" onClick={() => toggleAccount(cadet)}>{Number(cadet.is_active) ? 'Disable login' : 'Enable login'}</button>}
                      {Number(cadet.is_archived) ? <button type="button" className="btn btn-secondary btn-sm" onClick={() => restore(cadet)}>Restore</button> : <button type="button" className="btn btn-danger btn-sm" onClick={() => remove(cadet)}>Archive</button>}
                    </div></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pager page={page} perPage={perPage} total={rows.length} onPage={setPage} />
        </section>

        {panelOpen && (
          <aside className={`panel side-panel ${editingId ? 'is-editing' : ''}`} aria-label={editingId ? 'Edit cadet' : 'Add cadet'}>
            <div className="panel-head">
              <div>
                <h2 className="title-3">{editingId ? 'Edit cadet' : 'Add cadet'}</h2>
                <p className="caption-5">These details appear on the cadet’s ROTC ID card.</p>
              </div>
              <button type="button" className="btn btn-quiet icon-btn" onClick={reset} aria-label="Close form"><Icon name="close" size={18} /></button>
            </div>
            <form className="panel-body" onSubmit={submit}>
              <div className="field">
                <label htmlFor="sid">Student ID</label>
                <input id="sid" name="student_id" value={form.student_id} onChange={change} readOnly={!!editingId} required autoFocus={!editingId} placeholder="2024-0013" />
                {!editingId && <p className="field-help">This becomes the cadet’s username. A secure temporary password is generated after saving and shown once.</p>}
              </div>
              <div className="field-row">
                <div className="field"><label htmlFor="fn">First name</label><input id="fn" name="first_name" value={form.first_name} onChange={change} required autoFocus={!!editingId} /></div>
                <div className="field"><label htmlFor="ln">Last name</label><input id="ln" name="last_name" value={form.last_name} onChange={change} required /></div>
              </div>
              <div className="field-row">
                <div className="field"><label htmlFor="co">Course</label><input id="co" name="course" value={form.course} onChange={change} required placeholder="BSIT" /></div>
                <div className="field"><label htmlFor="yl">Year level</label>
                  <select id="yl" name="year_level" value={form.year_level} onChange={change}>{[1, 2, 3, 4, 5, 6].map((year) => <option key={year} value={year}>{year}</option>)}</select>
                </div>
              </div>
              <div className="field"><label htmlFor="ct">Contact number</label><input id="ct" name="contact_no" type="tel" value={form.contact_no} onChange={change} required placeholder="09XX XXX XXXX" /><p className="field-help">Printed on the back of the ID in case it is lost.</p></div>
              <div className="field"><label htmlFor="address">Address</label><input id="address" name="address" value={form.address} onChange={change} required autoComplete="off" /></div>
              <div className="field"><label htmlFor="email">Email</label><input id="email" type="email" name="email" value={form.email} onChange={change} required placeholder="name@example.com" /></div>
              <div className="field"><label htmlFor="facebook">Facebook <span className="opt">(optional)</span></label><input id="facebook" name="facebook" value={form.facebook} onChange={change} placeholder="Profile name or link" /></div>
              <div className="field">
                <label htmlFor="cadet-photo">ID photo</label>
                <input id="cadet-photo" type="file" accept="image/jpeg,image/png,image/webp" onChange={choosePhoto} />
                <p className="field-help">Any size works. The photo is cropped to a square around its center, so use a clear photo of the face looking straight ahead.</p>
                {photoPreview && <div className="photo-preview"><img src={photoPreview} alt="Cadet photo preview" /><span className="caption-5">{form.photo_data ? 'New photo selected' : 'Current saved photo'}</span></div>}
              </div>
              <div className="field"><label htmlFor="pl">Platoon</label>
                <select id="pl" name="platoon_id" value={form.platoon_id} onChange={change}>
                  <option value="">No platoon yet</option>
                  {platoons.map((platoon) => <option key={platoon.platoon_id} value={platoon.platoon_id}>{platoon.platoon_name}</option>)}
                </select>
              </div>
              <div className="page-actions">
                <button className="btn btn-primary" disabled={saving}>{saving ? 'Saving' : editingId ? 'Save changes' : 'Save cadet'}</button>
                <button type="button" className="btn btn-secondary" onClick={reset}>Cancel</button>
              </div>
            </form>
          </aside>
        )}
      </div>

      {qrCadet && (
        <div className="modal-backdrop" onClick={() => setQrCadet(null)}>
          <div className="panel modal" role="dialog" aria-modal="true" aria-label={`QR code for ${qrCadet.first_name} ${qrCadet.last_name}`} onClick={(event) => event.stopPropagation()}>
            <h2 className="title-2">{qrCadet.first_name} {qrCadet.last_name}</h2>
            <p className="muted"><span className="mono">{qrCadet.student_id}</span>, {qrCadet.platoon_name || 'no platoon'}</p>
            <QRCode value={qrCadet.qr_code} label={qrCadet.student_id} />
            <button type="button" className="btn btn-primary btn-block" autoFocus onClick={() => setQrCadet(null)}>Close</button>
          </div>
        </div>
      )}
      {cardCadet && <IDCardModal adminMode cadet={cardCadet} onClose={() => setCardCadet(null)} onCadetUpdated={() => { load(); }} />}
    </div>
  );
}
