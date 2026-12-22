import { makeQR } from './qr.js';

(() => {
  const root = document.getElementById('root');
  if (!root) return;

  let role = '';
  let cadets = [];
  let selectedCadet = null;
  let photoData = '';
  let cropImage = null;
  let cropZoom = 1;
  let cropOffsetX = 0;
  let cropOffsetY = 0;
  let cropDrag = null;
  let modal = null;

  const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  }[char]));

  function getApiBase() {
    if (window.ROTC_API_BASE) return new URL(window.ROTC_API_BASE, window.location.href);

    // Resolve from this module's deployed asset URL (normally /rotc/assets/...).
    // This also works when the browser address is /rotc without a trailing slash.
    const addonScript = Array.from(document.scripts).map((script) => {
      try { return new URL(script.src, document.baseURI); } catch { return null; }
    }).find((url) => url && /\/assets\/(?:id-card-addon|app|index)(?:-[^/]*)?\.js$/i.test(url.pathname));
    if (addonScript) return new URL('../api/', addonScript);

    const appPath = window.location.pathname.match(/^(.*\/rotc)(?:\/|$)/i);
    if (appPath) return new URL(`${appPath[1]}/api/`, window.location.origin);

    const directory = window.location.pathname.endsWith('/')
      ? window.location.pathname
      : window.location.pathname.slice(0, window.location.pathname.lastIndexOf('/') + 1);
    return new URL(`${directory}api/`, window.location.origin);
  }

  async function request(path, method = 'GET', payload) {
    const endpointUrl = new URL(path, getApiBase());
    const response = await fetch(endpointUrl.href, {
      method,
      credentials: 'same-origin',
      headers: {
        ...(payload ? { 'Content-Type': 'application/json' } : {}),
        ...(window.ROTC_CSRF_TOKEN ? { 'X-CSRF-Token': window.ROTC_CSRF_TOKEN } : {}),
      },
      body: payload ? JSON.stringify(payload) : undefined,
    });
    const responseText = await response.text();
    let result = null;
    try { result = JSON.parse(responseText); } catch { /* show endpoint diagnostics below */ }
    if (!result) {
      const detail = responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
      throw new Error(`Invalid server response (HTTP ${response.status}) from ${endpointUrl.pathname}. ${detail || 'The response was empty.'} Confirm that rotc/api/photo.php exists under the deployed app folder.`);
    }
    if (result.csrf_token) window.ROTC_CSRF_TOKEN = result.csrf_token;
    if (!response.ok || result.success === false) throw new Error(result.message || `Request failed (${response.status}).`);
    return result;
  }

  function qrSvg(value) {
    const modules = makeQR(value || 'ADSSU-ROTC');
    const quiet = 4;
    const total = modules.length + quiet * 2;
    const path = [];
    modules.forEach((row, y) => row.forEach((dark, x) => {
      if (dark) path.push(`M${x + quiet} ${y + quiet}h1v1h-1z`);
    }));
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${total} ${total}" shape-rendering="crispEdges"><rect width="${total}" height="${total}" fill="#fff"/><path d="${path.join('')}" fill="#111"/></svg>`;
  }

  function normalizeFacebookUrl(value) {
    const raw = String(value || '').trim();
    if (!raw) return '';
    if (/\s/.test(raw)) return '';
    let candidate = raw;
    if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(candidate)) {
      candidate = /^(?:www\.|m\.)?(?:facebook\.com|fb\.com|fb\.me)\//i.test(candidate)
        ? `https://${candidate}`
        : /^[A-Za-z0-9.]{3,100}$/.test(candidate) ? `https://www.facebook.com/${encodeURIComponent(candidate)}` : '';
    }
    if (!candidate) return '';
    try {
      const url = new URL(candidate);
      const host = url.hostname.toLowerCase();
      if (!['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com', 'www.fb.com', 'fb.me'].includes(host) || !url.pathname || url.username || url.password) return '';
      const finalUrl = new URL(`https://www.facebook.com${url.pathname}`);
      if (url.pathname.toLowerCase() === '/profile.php' && /^\d{5,30}$/.test(url.searchParams.get('id') || '')) {
        finalUrl.searchParams.set('id', url.searchParams.get('id'));
      }
      return finalUrl.href;
    } catch {
      return '';
    }
  }

  function blobToDataUri(blob) {
    return new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result || ''));
      reader.onerror = () => reject(new Error('Could not prepare an image for the Word file.'));
      reader.readAsDataURL(blob);
    });
  }

  async function fetchImageDataUri(url) {
    const response = await fetch(url, { credentials: 'same-origin' });
    if (!response.ok) throw new Error('Could not load an image needed for the Word ID card.');
    return blobToDataUri(await response.blob());
  }

  function svgToPngDataUri(svgMarkup) {
    return new Promise((resolve, reject) => {
      const image = new Image();
      image.onerror = () => reject(new Error('Could not create a printable QR image.'));
      image.onload = () => {
        const canvas = document.createElement('canvas');
        canvas.width = 640;
        canvas.height = 640;
        const context = canvas.getContext('2d');
        if (!context) return reject(new Error('This browser cannot prepare the QR image.'));
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.imageSmoothingEnabled = false;
        context.drawImage(image, 0, 0, canvas.width, canvas.height);
        resolve(canvas.toDataURL('image/png'));
      };
      image.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svgMarkup)}`;
    });
  }

  async function downloadWordIdCard(cadet) {
    if (!cadet?.photo_path) {
      window.alert('Save and verify the cadet photo before exporting the Word ID card.');
      return;
    }
    try {
      await confirmPhotoLoads(cadet.photo_path);
      const appBase = new URL(window.ROTC_APP_BASE || './', window.location.href);
      const photoUrl = new URL(cadet.photo_path, appBase).href;
      const logoUrl = new URL('adssu-rotc-logo.webp', appBase).href;
      const [photoData, logoData, attendanceQrData] = await Promise.all([
        fetchImageDataUri(photoUrl),
        fetchImageDataUri(logoUrl),
        svgToPngDataUri(qrSvg(cadet.qr_code || `ADSSU-ROTC-${cadet.student_id || ''}`)),
      ]);
      const facebookUrl = normalizeFacebookUrl(cadet.facebook);
      const facebookQrData = facebookUrl ? await svgToPngDataUri(qrSvg(facebookUrl)) : '';
      const safeId = String(cadet.student_id || 'CADET').replace(/[^A-Za-z0-9_-]+/g, '_');
      const fullName = escapeHtml(`${cadet.first_name || ''} ${cadet.last_name || ''}`.trim());
      const style = `
        @page Section1 { size:6.18cm 12.01cm; margin:0cm; }
        div.Section1 { page:Section1; }
        body { margin:0; padding:0; font-family:Arial,Helvetica,sans-serif; color:#17251c; }
        .card { width:6.18cm; height:12.01cm; border:0.8mm solid #b18a3c; border-collapse:collapse; table-layout:fixed; mso-table-lspace:0pt; mso-table-rspace:0pt; }
        .card td { padding:1.2mm 2mm; text-align:center; vertical-align:middle; }
        .green { background:#203d2b; color:#fff; font-weight:bold; }
        .gold { color:#e6d6a9; font-size:7pt; }
        .photo { width:4.4cm; height:4.4cm; object-fit:cover; border:0.7mm solid #d5c18f; }
        .seal { width:1.4cm; height:1.4cm; object-fit:contain; }
        .name { font-weight:bold; font-size:11pt; text-transform:uppercase; }
        .student { color:#314d37; font-weight:bold; font-size:9pt; }
        .small { font-size:7pt; color:#586659; }
        .attendance-qr { width:2.6cm; height:2.6cm; }
        .lost { background:#203d2b; color:#fff; font-weight:bold; font-size:9pt; padding:2mm; }
        .info { text-align:left!important; border:0.3mm solid #cbd3ca; background:#fbfcfa; font-size:8pt; padding:2mm!important; }
        .info strong { display:block; font-size:6pt; color:#607061; text-transform:uppercase; }
        .facebook-qr { width:1.9cm; height:1.9cm; }
        .scan { font-size:6pt; font-weight:bold; color:#314d37; }
        .url { font-size:5.5pt; color:#53645a; overflow-wrap:anywhere; }
        .footer { font-size:6pt; color:#667266; }
      `;
      const cell = (content, extra='') => `<td style="${extra}">${content}</td>`;
      const front = `<div class="Section1"><table class="card"><tr>${cell('<strong>ROTC CADET IDENTIFICATION CARD</strong><br><span class="gold">ADSSU ROTC - MAIN</span>','height:10mm;background:#203d2b;color:#fff;font-size:8pt;')}</tr><tr>${cell(`<img class="photo" src="${photoData}" alt="Cadet photo">`,'height:47mm;')}</tr><tr>${cell(`<div class="name">${fullName}</div><div class="student">${escapeHtml(cadet.student_id)}</div><div class="small">${escapeHtml(cadet.course || '')} · Year ${escapeHtml(cadet.year_level || '')}</div>`,'height:16mm;')}</tr><tr>${cell(`<img class="attendance-qr" src="${attendanceQrData}" alt="Attendance QR code">`,'height:28mm;')}</tr><tr>${cell('<span class="footer">ADSSU ROTC UNIT · OFFICIAL CADET ID</span>','height:6mm;')}</tr></table></div>`;
      const facebookBlock = facebookUrl
        ? `<img class="facebook-qr" src="${facebookQrData}" alt="Facebook profile QR"><div class="scan">SCAN TO OPEN MY FACEBOOK PROFILE</div><div class="url">${escapeHtml(facebookUrl)}</div>`
        : '<div class="small">Facebook profile not provided</div>';
      const back = `<div class="Section1"><table class="card"><tr>${cell(`<img class="seal" src="${logoData}" alt="ADSSU ROTC seal"><br><strong>ADSSU ROTC</strong><br><span class="small">AGUSAN DEL SUR STATE UNIVERSITY</span>`,'height:16mm;')}</tr><tr>${cell('IN CASE ID IS LOST','height:7mm;background:#203d2b;color:#fff;font-weight:bold;font-size:9pt;')}</tr><tr>${cell('Please contact the cadet using the information below.','height:6mm;font-size:7pt;color:#667266;')}</tr><tr>${cell(`<strong class="small">CONTACT NUMBER</strong><br>${escapeHtml(cadet.contact_no || 'Not provided')}`,'height:9mm;text-align:left;')}</tr><tr>${cell(`<strong class="small">ADDRESS</strong><br>${escapeHtml(cadet.address || 'Not provided')}`,'height:14mm;text-align:left;')}</tr><tr>${cell(`<strong class="small">EMAIL</strong><br>${escapeHtml(cadet.email || 'Not provided')}`,'height:9mm;text-align:left;')}</tr><tr>${cell(facebookBlock,'height:28mm;')}</tr><tr>${cell('<span class="footer">This card is for ROTC identification and attendance purposes.</span>','height:4mm;')}</tr></table></div>`;
      const wordHtml = `<!DOCTYPE html><html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"><meta name="ProgId" content="Word.Document"><meta name="Generator" content="ADSSU ROTC Attendance System"><title>ROTC ID - ${escapeHtml(cadet.student_id)}</title><style>${style}</style></head><body>${front}${back}</body></html>`;
      const blob = new Blob(['\ufeff', wordHtml], { type: 'application/msword;charset=utf-8' });
      const url = URL.createObjectURL(blob);
      const anchor = document.createElement('a');
      anchor.href = url;
      anchor.download = `ADSSU-ROTC-ID-${safeId}.doc`;
      document.body.appendChild(anchor);
      anchor.click();
      anchor.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1500);
    } catch (error) {
      window.alert(error.message || 'Could not export the editable Word ID card.');
    }
  }

  function confirmPhotoLoads(photoPath) {
    return new Promise((resolve, reject) => {
      const image = new Image();
      image.onload = () => resolve(true);
      image.onerror = () => reject(new Error('The server reports a saved photo, but the image file cannot be loaded. Check the cadet-photos folder and try again.'));
      const photoUrl = new URL(photoPath, window.ROTC_APP_BASE || new URL('./', window.location.href));
      photoUrl.searchParams.set('verify', String(Date.now()));
      image.src = photoUrl.href;
    });
  }

  async function printIdCard(cadet) {
    if (!cadet?.photo_path) {
      window.alert('No saved ID photo found. Upload any JPG, PNG, or WEBP photo, adjust the square crop, then click Save ID details before printing.');
      return;
    }
    const printWindow = window.open('', '_blank');
    if (!printWindow) {
      window.alert('Allow pop-ups for this site to print or save the ID card as a PDF.');
      return;
    }
    try {
      await confirmPhotoLoads(cadet.photo_path);
    } catch (error) {
      printWindow.close();
      window.alert(error.message);
      return;
    }
    const appBase = new URL(window.ROTC_APP_BASE || './', window.location.href);
    const photoUrl = new URL(cadet.photo_path, appBase).href;
    const logoUrl = new URL('adssu-rotc-logo.webp', appBase).href;
    const fullName = `${cadet.first_name || ''} ${cadet.last_name || ''}`.trim();
    const facebookUrl = normalizeFacebookUrl(cadet.facebook);
    const details = [
      ['Contact Number', cadet.contact_no],
      ['Address', cadet.address],
      ['Email', cadet.email],
    ].map(([label, value], index) => `<div class="detail-row ${index === 1 ? 'address-row' : ''}"><span>${label}</span><strong>${escapeHtml(value || 'Not provided')}</strong></div>`).join('');
    const facebookBlock = facebookUrl
      ? `<div class="facebook-profile"><span>FACEBOOK PROFILE</span>${qrSvg(facebookUrl)}<strong>SCAN TO OPEN MY PROFILE</strong><small>${escapeHtml(facebookUrl)}</small></div>`
      : '<div class="detail-row"><span>Facebook</span><strong>Not provided</strong></div>';
    const html = `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>ROTC ID - ${escapeHtml(cadet.student_id)}</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Black+Ops+One&display=swap" rel="stylesheet">
<style>
@page{size:61.8mm 120.1mm;margin:0}
*{box-sizing:border-box}
html,body{width:61.8mm;margin:0;padding:0;color:#17251c;background:#fff;font-family:Arial,Helvetica,sans-serif;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.card-page{width:61.8mm;height:120.1mm;overflow:hidden;padding:3mm;background:#fff;border:.8mm solid #b18a3c;page-break-after:always;break-after:page}
.card-page:last-child{page-break-after:auto;break-after:auto}
.front{display:grid;grid-template-rows:10.5mm 44mm 1fr 26mm 4mm;gap:1.1mm;justify-items:center;align-items:center}
.front-head{width:100%;padding:1.4mm 1mm;color:#fff;background:#203d2b;text-align:center}
.front-head strong{display:block;font-family:'Black Ops One','Stencil','Stencil Std',Impact,sans-serif;font-size:7.7pt;line-height:1.2;letter-spacing:.25px;font-weight:400}
.front-head span{display:block;margin-top:.8mm;color:#e6d6a9;font-size:6.7pt;font-weight:700;letter-spacing:.6px}
.photo-frame{width:44mm;height:44mm;overflow:hidden;border:.7mm solid #d5c18f;background:#edf0e9}
.photo-frame img{display:block;width:100%;height:100%;object-fit:cover}
.identity{width:100%;align-self:center;text-align:center;overflow-wrap:anywhere}
.name{font-family:'Black Ops One','Stencil','Stencil Std',Impact,sans-serif;font-size:9.2pt;line-height:1.18;letter-spacing:.15px;font-weight:400;text-transform:uppercase}
.student-id{margin-top:1.2mm;color:#314d37;font-family:'Black Ops One','Stencil','Stencil Std',Impact,sans-serif;font-size:7.8pt;font-weight:400;letter-spacing:.45px}
.course{margin-top:.8mm;color:#586659;font-size:7pt}
.qr-wrap{width:26mm;height:26mm;padding:.8mm;display:grid;place-items:center;justify-self:center;align-self:center;background:#fff;border:.4mm solid #d8ded6}
.qr-wrap svg{display:block;width:100%;height:100%}
.front-foot{color:#59665a;font-family:'Black Ops One','Stencil','Stencil Std',Impact,sans-serif;font-size:5.5pt;font-weight:400;letter-spacing:.45px;text-align:center}
.back{padding:4mm 3.2mm;display:flex;flex-direction:column}
.back-head{display:flex;min-height:18mm;align-items:center;gap:3mm;border-bottom:.5mm solid #b18a3c;padding-bottom:2mm}
.back-head img{width:14mm;height:14mm;object-fit:contain}
.back-head strong{display:block;color:#203d2b;font-family:'Black Ops One','Stencil','Stencil Std',Impact,sans-serif;font-size:9.5pt;line-height:1.2;font-weight:400}
.back-head span{display:block;margin-top:1mm;color:#667266;font-size:7pt}
.lost-title{margin:3mm 0 2mm;padding:2.2mm 1.5mm;color:#fff;background:#203d2b;font-family:'Black Ops One','Stencil','Stencil Std',Impact,sans-serif;font-size:8pt;font-weight:400;letter-spacing:.5px;text-align:center}
.lost-note{margin:0 0 2.4mm;color:#667266;font-size:6.5pt;line-height:1.3}
.details{display:grid;gap:2mm}
.detail-row{min-height:12mm;padding:1.6mm 2mm;border:.35mm solid #cbd3ca;background:#fbfcfa;overflow:hidden}
.detail-row span{display:block;color:#607061;font-size:6pt;font-weight:800;text-transform:uppercase;letter-spacing:.3px}
.detail-row strong{display:block;margin-top:1mm;color:#17251c;font-size:7pt;line-height:1.25;font-weight:650;overflow-wrap:anywhere}
.address-row{min-height:17mm}
.facebook-profile{display:flex;flex-direction:column;align-items:center;gap:1mm;padding:1mm 1.5mm;border:.35mm solid #cbd3ca;background:#fbfcfa;text-align:center}
.facebook-profile span{font-size:6pt;font-weight:800;color:#607061}
.facebook-profile svg{width:17mm;height:17mm;display:block;background:#fff}
.facebook-profile strong{font-size:5.8pt;color:#203d2b}
.facebook-profile small{font-size:5pt;color:#53645a;overflow-wrap:anywhere}
.back-foot{margin-top:auto;padding-top:2mm;color:#788277;border-top:.3mm solid #dce1d8;font-size:5.7pt;text-align:center}
@media screen{body{margin:12px auto}.card-page{margin:0 auto 12px;box-shadow:0 2px 12px #0002}}
</style></head><body>
<section class="card-page front"><header class="front-head"><strong>ROTC CADET IDENTIFICATION CARD</strong><span>ADSSU ROTC - MAIN</span></header><div class="photo-frame"><img src="${escapeHtml(photoUrl)}" alt="square-cropped cadet ID photo"></div><div class="identity"><div class="name">${escapeHtml(fullName)}</div><div class="student-id">${escapeHtml(cadet.student_id)}</div><div class="course">${escapeHtml(cadet.course || '')} · Year ${escapeHtml(cadet.year_level || '')}</div></div><div class="qr-wrap">${qrSvg(cadet.qr_code || `ADSSU-ROTC-${cadet.student_id || ''}`)}</div><div class="front-foot">ADSSU ROTC UNIT · OFFICIAL CADET ID</div></section>
<section class="card-page back"><header class="back-head"><img src="${escapeHtml(logoUrl)}" alt="ADSSU ROTC seal"><div><strong>ADSSU ROTC</strong><span>MAIN · AGUSAN DEL SUR STATE UNIVERSITY</span></div></header><div class="lost-title">IN CASE ID IS LOST</div><p class="lost-note">Please contact the cadet using the information below.</p><div class="details">${details}${facebookBlock}</div><div class="back-foot">This card is for ROTC identification and attendance purposes.</div></section>
<script>window.addEventListener('load',function(){Promise.resolve(document.fonts&&document.fonts.ready).catch(function(){}).finally(function(){setTimeout(function(){window.focus();window.print()},350)})})</script></body></html>`;
    printWindow.document.open();
    printWindow.document.write(html);
    printWindow.document.close();
  }

  function ensureModal() {
    if (modal) return modal;
    modal = document.createElement('div');
    modal.className = 'rotc-id-overlay';
    modal.addEventListener('click', (event) => {
      if (event.target === modal || event.target.closest('[data-id-close]')) closeModal();
      const editButton = event.target.closest('[data-id-edit]');
      if (editButton) {
        const id = Number(editButton.dataset.idEdit);
        selectedCadet = cadets.find((cadet) => Number(cadet.cadet_id) === id) || null;
        renderEditor(selectedCadet);
      }
      const printButton = event.target.closest('[data-id-print]');
      if (printButton) {
        const id = Number(printButton.dataset.idPrint);
        const cadet = cadets.find((entry) => Number(entry.cadet_id) === id) || selectedCadet;
        printIdCard(cadet);
      }
      const wordButton = event.target.closest('[data-id-word]');
      if (wordButton) {
        const id = Number(wordButton.dataset.idWord);
        const cadet = cadets.find((entry) => Number(entry.cadet_id) === id) || selectedCadet;
        downloadWordIdCard(cadet);
      }
      const resetCropButton = event.target.closest('[data-crop-reset]');
      if (resetCropButton) {
        cropZoom = 1;
        drawPhotoCrop(true);
        const zoom = modal.querySelector('#rotc-id-photo-zoom');
        if (zoom) zoom.value = '1';
      }
      const backButton = event.target.closest('[data-id-back]');
      if (backButton) renderAdmin();
    });
    modal.addEventListener('submit', async (event) => {
      if (event.target.id !== 'rotc-id-details-form') return;
      event.preventDefault();
      const form = new FormData(event.target);
      const button = event.target.querySelector('button[type="submit"]');
      button.disabled = true;
      button.textContent = 'Saving...';
      try {
        if (role === 'cadet') {
          const photoWasSelected = Boolean(photoData);
          const payload = {
            contact_no: String(form.get('contact_no') || '').trim(),
            address: String(form.get('address') || '').trim(),
            email: String(form.get('email') || '').trim(),
            facebook: String(form.get('facebook') || '').trim(),
            photo_data: '',
          };
          await request('my.php', 'PUT', payload);
          if (photoWasSelected) {
            const uploadResult = await request('photo.php', 'POST', { photo_data: photoData });
            if (!uploadResult.file_verified || !uploadResult.cadet?.photo_path) {
              throw new Error(uploadResult.message || 'The server could not verify the saved ID photo. Please try again.');
            }
          }
          // Read the final saved row after both details and photo are committed.
          const refreshed = await request('my.php');
          selectedCadet = refreshed.cadet;
          if (photoWasSelected && !selectedCadet?.photo_path) {
            throw new Error('The server saved your details but did not return a saved ID photo path. Check the cadet photo folder and try again.');
          }
          let photoVerified = false;
          if (selectedCadet?.photo_path) {
            try {
              await confirmPhotoLoads(selectedCadet.photo_path);
              photoVerified = true;
            } catch (error) {
              if (photoWasSelected) throw error;
            }
          }
          photoData = '';
          const savedMessage = photoWasSelected
            ? 'Your ID photo was saved and verified. Printing is now available.'
            : (refreshed.message || 'Your details were saved. Add and save an ID photo before printing.');
          renderCadetEditor(selectedCadet, savedMessage, photoVerified);
          if (selectedCadet?.photo_path && !photoVerified) {
            showError('The saved photo record exists, but the image file cannot be opened. Upload and save the photo again before printing.');
          }
        } else {
          const payload = {
            student_id: selectedCadet.student_id,
            first_name: selectedCadet.first_name,
            last_name: selectedCadet.last_name,
            course: selectedCadet.course,
            year_level: selectedCadet.year_level,
            platoon_id: selectedCadet.platoon_id || '',
            contact_no: String(form.get('contact_no') || '').trim(),
            address: String(form.get('address') || '').trim(),
            email: String(form.get('email') || '').trim(),
            facebook: String(form.get('facebook') || '').trim(),
            photo_data: photoData,
          };
          const cadetId = Number(selectedCadet.cadet_id);
          await request(`cadets.php?id=${cadetId}`, 'PUT', payload);
          await loadCadets();
          selectedCadet = cadets.find((entry) => Number(entry.cadet_id) === cadetId) || selectedCadet;
          photoData = '';
          renderEditor(selectedCadet, 'Cadet ID details saved.');
        }
      } catch (error) {
        showError(error.message);
        button.disabled = false;
        button.textContent = role === 'cadet' ? 'Save my details' : 'Save ID details';
      }
    });
    modal.addEventListener('change', async (event) => {
      if (event.target.id !== 'rotc-id-photo') return;
      const file = event.target.files?.[0];
      if (!file) return;
      try {
        cropImage = await readPhotoImage(file);
        cropZoom = 1;
        drawPhotoCrop(true);
        const zoom = modal.querySelector('#rotc-id-photo-zoom');
        if (zoom) zoom.value = '1';
        const note = modal.querySelector('#rotc-id-photo-note');
        if (note) note.textContent = 'Photo cropped to a square. Drag to align the face or adjust zoom, then click Save ID details. Printing will be enabled after the cropped photo is saved.';
      } catch (error) {
        cropImage = null;
        photoData = '';
        showError(error.message);
        event.target.value = '';
      }
    });
    modal.addEventListener('input', (event) => {
      if (event.target.id !== 'rotc-id-photo-zoom' || !cropImage) return;
      cropZoom = Number(event.target.value) || 1;
      drawPhotoCrop(true);
    });
    modal.addEventListener('pointerdown', (event) => {
      const canvas = event.target.closest('#rotc-id-crop-canvas');
      if (!canvas || !cropImage) return;
      const rect = canvas.getBoundingClientRect();
      cropDrag = { pointerId: event.pointerId, startX: event.clientX, startY: event.clientY, offsetX: cropOffsetX, offsetY: cropOffsetY, rectWidth: rect.width };
      canvas.setPointerCapture(event.pointerId);
      event.preventDefault();
    });
    modal.addEventListener('pointermove', (event) => {
      if (!cropDrag || cropDrag.pointerId !== event.pointerId || !cropImage) return;
      const multiplier = 600 / Math.max(1, cropDrag.rectWidth);
      cropOffsetX = cropDrag.offsetX + (event.clientX - cropDrag.startX) * multiplier;
      cropOffsetY = cropDrag.offsetY + (event.clientY - cropDrag.startY) * multiplier;
      drawPhotoCrop(false);
    });
    const stopCropDrag = (event) => {
      if (cropDrag && cropDrag.pointerId === event.pointerId) cropDrag = null;
    };
    modal.addEventListener('pointerup', stopCropDrag);
    modal.addEventListener('pointercancel', stopCropDrag);
    document.body.appendChild(modal);
    return modal;
  }

  function showError(message) {
    const slot = modal?.querySelector('.rotc-id-message');
    if (slot) {
      slot.textContent = message;
      slot.className = 'rotc-id-message is-error';
    } else {
      window.alert(message);
    }
  }

  function showMessage(message) {
    const slot = modal?.querySelector('.rotc-id-message');
    if (slot) {
      slot.textContent = message;
      slot.className = 'rotc-id-message is-success';
    }
  }

  function closeModal() {
    if (modal) modal.remove();
    modal = null;
    selectedCadet = null;
    photoData = '';
    cropImage = null;
    cropZoom = 1;
    cropDrag = null;
  }

  async function loadCadets() {
    const result = await request('cadets.php');
    cadets = result.data || [];
  }

  async function openAdmin() {
    ensureModal();
    modal.innerHTML = '<section class="rotc-id-dialog"><header class="rotc-id-header"><div><h2>Cadet ID Card Management</h2><p>Upload photos in any size. The system crops each image into a square for the ID card.</p></div><button type="button" class="rotc-id-close" data-id-close aria-label="Close">×</button></header><div class="rotc-id-message"></div><div class="rotc-id-loading">Loading cadets…</div></section>';
    try {
      await loadCadets();
      renderAdmin();
    } catch (error) { showError(error.message); }
  }

  function renderAdmin() {
    if (!modal) return;
    const rows = cadets.map((cadet) => `<tr><td>${escapeHtml(cadet.student_id)}</td><td><strong>${escapeHtml(cadet.last_name)}, ${escapeHtml(cadet.first_name)}</strong><small>${escapeHtml(cadet.course)} · Year ${escapeHtml(cadet.year_level)}</small></td><td>${cadet.photo_path ? '<span class="rotc-id-status is-ready">Photo added</span>' : '<span class="rotc-id-status">No photo saved</span>'}</td><td><div class="rotc-id-row-actions"><button type="button" class="rotc-id-button is-secondary" data-id-edit="${Number(cadet.cadet_id)}">Edit details</button><button type="button" class="rotc-id-button" data-id-print="${Number(cadet.cadet_id)}" ${cadet.photo_path ? '' : 'disabled title="Edit details, upload any photo, crop, and save first"'}>${cadet.photo_path ? 'Print card' : 'Save photo first'}</button><button type="button" class="rotc-id-button is-secondary" data-id-word="${Number(cadet.cadet_id)}" ${cadet.photo_path ? '' : 'disabled'}>Export Word</button></div></td></tr>`).join('');
    modal.innerHTML = `<section class="rotc-id-dialog"><header class="rotc-id-header"><div><h2>Cadet ID Card Management</h2><p>Manage photos of any size and contact details for the “In Case ID Is Lost” section.</p></div><button type="button" class="rotc-id-close" data-id-close aria-label="Close">×</button></header><div class="rotc-id-message"></div><div class="rotc-id-list-tools"><strong>${cadets.length} registered cadet(s)</strong><input id="rotc-id-search" type="search" placeholder="Search cadet name or Student ID" aria-label="Search cadets"></div><div class="rotc-id-table-wrap"><table class="rotc-id-table"><thead><tr><th>Student ID</th><th>Cadet</th><th>ID photo</th><th>Actions</th></tr></thead><tbody>${rows || '<tr><td colspan="4">No cadets found.</td></tr>'}</tbody></table></div><p class="rotc-id-footnote">You can still add new cadets in the existing Cadets tab. Return here to complete their ID card details.</p></section>`;
    modal.querySelector('#rotc-id-search')?.addEventListener('input', (event) => {
      const query = event.target.value.toLowerCase().trim();
      modal.querySelectorAll('tbody tr').forEach((row) => { row.hidden = query && !row.textContent.toLowerCase().includes(query); });
    });
  }

  function renderEditor(cadet, message = '') {
    if (!modal || !cadet) return;
    photoData = '';
    cropImage = null;
    cropZoom = 1;
    cropDrag = null;
    const previewPath = cadet.photo_path ? escapeHtml(cadet.photo_path) : '';
    modal.innerHTML = `<section class="rotc-id-dialog"><header class="rotc-id-header"><div><h2>Edit Cadet ID Details</h2><p>${escapeHtml(cadet.first_name)} ${escapeHtml(cadet.last_name)} · ${escapeHtml(cadet.student_id)}</p></div><button type="button" class="rotc-id-close" data-id-close aria-label="Close">×</button></header><div class="rotc-id-message">${escapeHtml(message)}</div><form id="rotc-id-details-form" class="rotc-id-form"><div class="rotc-id-photo-row"><div class="rotc-id-photo-box">${previewPath ? `<img id="rotc-id-photo-preview" src="${previewPath}" alt="Cadet photo">` : '<div class="rotc-id-no-photo" id="rotc-id-photo-empty">PHOTO</div>'}<canvas id="rotc-id-crop-canvas" width="600" height="600" aria-label="Square ID photo crop preview" hidden></canvas></div><div class="rotc-id-photo-controls"><label for="rotc-id-photo">Upload photo (any size)</label><input id="rotc-id-photo" type="file" accept="image/jpeg,image/png,image/webp"><small id="rotc-id-photo-note">${previewPath ? 'Current photo saved. Select any JPG, PNG, or WEBP photo to replace it.' : 'Any photo size is accepted. The system crops it into a square ID photo.'}</small><div class="rotc-id-crop-tools" id="rotc-id-crop-tools" hidden><label for="rotc-id-photo-zoom">Zoom</label><input id="rotc-id-photo-zoom" type="range" min="1" max="3" step="0.05" value="1"><button type="button" class="rotc-id-button is-secondary" data-crop-reset>Center photo</button><small>Drag the photo inside the square to align the face.</small></div></div></div><div class="rotc-id-form-grid"><label>Contact Number<input name="contact_no" value="${escapeHtml(cadet.contact_no || '')}" placeholder="For lost ID contact" required></label><label>Address<input name="address" value="${escapeHtml(cadet.address || '')}" placeholder="Complete current address" required></label><label>Email<input name="email" type="email" value="${escapeHtml(cadet.email || '')}" placeholder="name@example.com" required></label><label>Facebook <small>(optional)</small><input name="facebook" value="${escapeHtml(cadet.facebook || '')}" placeholder="Profile URL or username"></label></div><small class="rotc-id-footnote">Facebook accepts a profile URL or username without spaces. The ID back converts it to a QR code.</small><div class="rotc-id-form-actions"><button class="rotc-id-button" type="submit">Save ID details</button><button class="rotc-id-button is-secondary" type="button" data-id-back>Back to cadet list</button><button class="rotc-id-button is-secondary" type="button" data-id-print="${Number(cadet.cadet_id)}" ${cadet.photo_path ? '' : 'disabled title="Upload any photo, crop it, and save it first"'}>${cadet.photo_path ? 'Print / Save as PDF' : 'Save photo first'}</button><button class="rotc-id-button is-secondary" type="button" data-id-word="${Number(cadet.cadet_id)}" ${cadet.photo_path ? '' : 'disabled'}>Download Word ID</button></div><p class="rotc-id-footnote">The finished front and back are printed on separate pages at 6.18 cm × 12.01 cm each. A saved photo is required before printing. Upload any JPG, PNG, or WEBP image, adjust the square crop, then save the form.</p></form></section>`;
    if (message) showMessage(message);
  }

  async function openCadet() {
    ensureModal();
    modal.innerHTML = '<section class="rotc-id-dialog"><header class="rotc-id-header"><div><h2>My ROTC ID Card</h2><p>Complete your contact details and upload any photo. The system will crop it into a square for your ID card.</p></div><button type="button" class="rotc-id-close" data-id-close aria-label="Close">×</button></header><div class="rotc-id-loading">Loading your profile…</div></section>';
    try {
      const result = await request('my.php');
      selectedCadet = result.cadet;
      let photoVerified = Boolean(selectedCadet?.photo_path);
      let photoVerificationError = '';
      if (photoVerified) {
        try { await confirmPhotoLoads(selectedCadet.photo_path); }
        catch (error) {
          photoVerified = false;
          photoVerificationError = 'A saved photo record exists, but its image file could not be loaded. Please upload and save the photo again.';
        }
      }
      renderCadetEditor(selectedCadet, '', photoVerified);
      if (photoVerificationError) showError(photoVerificationError);
    } catch (error) { showError(error.message); }
  }

  function renderCadetEditor(cadet, message = '', photoVerified = Boolean(cadet?.photo_path)) {
    if (!modal || !cadet) return;
    photoData = '';
    cropImage = null;
    cropZoom = 1;
    cropDrag = null;
    const previewPath = cadet.photo_path && photoVerified ? escapeHtml(cadet.photo_path) : '';
    modal.innerHTML = `<section class="rotc-id-dialog"><header class="rotc-id-header"><div><h2>My ROTC ID Card</h2><p>${escapeHtml(cadet.first_name)} ${escapeHtml(cadet.last_name)} · ${escapeHtml(cadet.student_id)}</p></div><button type="button" class="rotc-id-close" data-id-close aria-label="Close">×</button></header><div class="rotc-id-message">${escapeHtml(message)}</div><form id="rotc-id-details-form" class="rotc-id-form"><div class="rotc-id-photo-row"><div class="rotc-id-photo-box">${previewPath ? `<img id="rotc-id-photo-preview" src="${previewPath}" alt="Cadet photo">` : '<div class="rotc-id-no-photo" id="rotc-id-photo-empty">PHOTO</div>'}<canvas id="rotc-id-crop-canvas" width="600" height="600" aria-label="Square ID photo crop preview" hidden></canvas></div><div class="rotc-id-photo-controls"><label for="rotc-id-photo">Upload photo (any size)</label><input id="rotc-id-photo" type="file" accept="image/jpeg,image/png,image/webp"><small id="rotc-id-photo-note">${previewPath ? 'Current photo saved. Select any JPG, PNG, or WEBP photo to replace it.' : 'Any photo size is accepted. The system crops it into a square ID photo.'}</small><div class="rotc-id-crop-tools" id="rotc-id-crop-tools" hidden><label for="rotc-id-photo-zoom">Zoom</label><input id="rotc-id-photo-zoom" type="range" min="1" max="3" step="0.05" value="1"><button type="button" class="rotc-id-button is-secondary" data-crop-reset>Center photo</button><small>Drag the photo inside the square to align the face.</small></div></div></div><div class="rotc-id-form-grid"><label>Contact Number<input name="contact_no" value="${escapeHtml(cadet.contact_no || '')}" required></label><label>Address<input name="address" value="${escapeHtml(cadet.address || '')}" required></label><label>Email<input name="email" type="email" value="${escapeHtml(cadet.email || '')}" required></label><label>Facebook <small>(optional)</small><input name="facebook" value="${escapeHtml(cadet.facebook || '')}"></label></div><small class="rotc-id-footnote">Facebook accepts a profile URL or username without spaces. The ID back converts it to a QR code.</small><div class="rotc-id-form-actions"><button class="rotc-id-button" type="submit">Save my details</button><button class="rotc-id-button is-secondary" type="button" data-id-print="${Number(cadet.cadet_id)}" ${cadet.photo_path && photoVerified ? '' : 'disabled title="Upload any photo, crop it, and save it first"'}>${cadet.photo_path && photoVerified ? 'Print / Save as PDF' : 'Save photo first'}</button><button class="rotc-id-button is-secondary" type="button" data-id-word="${Number(cadet.cadet_id)}" ${cadet.photo_path && photoVerified ? '' : 'disabled'}>Download Word ID</button></div><p class="rotc-id-footnote">The finished front and back are printed on separate pages at 6.18 cm × 12.01 cm each. A saved photo is required before printing. Upload any JPG, PNG, or WEBP image, adjust the square crop, then save the form.</p></form></section>`;
    if (message) showMessage(message);
  }

  function readPhotoImage(file) {
    return new Promise((resolve, reject) => {
      if (!file || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return reject(new Error('Choose a JPG, PNG, or WEBP photo.'));
      if (file.size > 12 * 1024 * 1024) return reject(new Error('Choose a photo smaller than 12 MB.'));
      const reader = new FileReader();
      reader.onerror = () => reject(new Error('Could not read the photo.'));
      reader.onload = () => {
        const image = new Image();
        image.onerror = () => reject(new Error('The selected photo is not readable.'));
        image.onload = () => {
          if (!image.naturalWidth || !image.naturalHeight || image.naturalWidth > 8000 || image.naturalHeight > 8000) {
            reject(new Error('The photo dimensions are not supported.'));
            return;
          }
          resolve(image);
        };
        image.src = String(reader.result || '');
      };
      reader.readAsDataURL(file);
    });
  }

  function drawPhotoCrop(center = false) {
    const canvas = modal?.querySelector('#rotc-id-crop-canvas');
    if (!canvas || !cropImage) return;
    const side = canvas.width;
    const coverScale = Math.max(side / cropImage.naturalWidth, side / cropImage.naturalHeight) * cropZoom;
    const drawWidth = cropImage.naturalWidth * coverScale;
    const drawHeight = cropImage.naturalHeight * coverScale;
    if (center) {
      cropOffsetX = (side - drawWidth) / 2;
      cropOffsetY = (side - drawHeight) / 2;
    }
    cropOffsetX = Math.min(0, Math.max(side - drawWidth, cropOffsetX));
    cropOffsetY = Math.min(0, Math.max(side - drawHeight, cropOffsetY));
    const context = canvas.getContext('2d');
    if (!context) return;
    context.fillStyle = '#fff';
    context.fillRect(0, 0, side, side);
    context.drawImage(cropImage, cropOffsetX, cropOffsetY, drawWidth, drawHeight);
    canvas.hidden = false;
    const oldPreview = modal.querySelector('#rotc-id-photo-preview');
    if (oldPreview) oldPreview.hidden = true;
    const emptyPreview = modal.querySelector('#rotc-id-photo-empty');
    if (emptyPreview) emptyPreview.hidden = true;
    const tools = modal.querySelector('#rotc-id-crop-tools');
    if (tools) tools.hidden = false;
    try {
      photoData = canvas.toDataURL('image/jpeg', 0.9);
    } catch {
      showError('Could not prepare the cropped photo. Please choose another image.');
    }
  }

  function addHeaderButton() {
    // Match the header actually rendered by assets/app.js: the role label is
    // inside .user-box and the whole group is a child of .topbar.
    const userBox = root.querySelector('.topbar .user-box');
    const identity = userBox?.querySelector('small');
    const actions = root.querySelector('.topbar');
    if (!identity || !actions) return;
    const label = identity.textContent.toLowerCase();
    const nextRole = label.includes('administrator') ? 'admin' : label.includes('cadet') ? 'cadet' : '';
    if (!nextRole) return;
    role = nextRole;
    let button = actions.querySelector('.rotc-id-open-button');
    if (!button) {
      button = document.createElement('button');
      button.type = 'button';
      button.className = 'rotc-id-open-button';
      actions.insertBefore(button, userBox);
    }
    const buttonLabel = role === 'admin' ? 'ID Cards' : 'My ID Card';
    if (button.textContent !== buttonLabel) button.textContent = buttonLabel;
    button.onclick = role === 'admin' ? openAdmin : openCadet;
  }

  const observer = new MutationObserver(addHeaderButton);
  observer.observe(root, { childList: true, subtree: true });
  addHeaderButton();
})();
