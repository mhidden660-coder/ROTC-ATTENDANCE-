(() => {
  'use strict';

  const apiBase = new URL('api/', window.ROTC_APP_BASE || './');
  let activeSchedule = '';
  let panel = null;
  let lastScanText = '';

  function addAutomaticModeLabel() {
    const select = document.querySelector('#md');
    if (!select) return;
    const label = document.querySelector('label[for="md"]');
    if (label) label.textContent = 'Attendance action';

    // The installed XAMPP bundle may predate the React source change. Keep its
    // controlled value on "auto" and make the alternating IN/OUT behavior clear.
    const optionValues = [...select.options].map((option) => option.value.toUpperCase());
    const hasUpdatedModes = optionValues.includes('AUTO') && optionValues.includes('IN') && optionValues.includes('OUT');
    const alreadyUpdated = select.dataset.rotcInOutMode === 'true';
    if (alreadyUpdated) return;

    if (!hasUpdatedModes) {
      // Retain the old bundle's controlled value as "auto". The PHP API maps
      // the older Present/Late values to automatic alternation as a fallback.
      select.replaceChildren();
      const option = document.createElement('option');
      option.value = 'auto';
      option.textContent = 'Automatic: IN → OUT → IN → OUT';
      select.appendChild(option);
      select.value = 'auto';
    }
    select.dataset.rotcInOutMode = 'true';

    if (!select.parentElement.querySelector('.rotc-inout-help')) {
      const help = document.createElement('p');
      help.className = 'rotc-inout-help';
      help.textContent = 'Each successful scan alternates this cadet between IN and OUT. Every event is saved with its own timestamp.';
      select.insertAdjacentElement('afterend', help);
    }
  }

  function createPanel() {
    const sheet = [...document.querySelectorAll('.list-panel')].find((item) =>
      item.querySelector('h2')?.textContent.trim() === 'Attendance Sheet'
    );
    if (!sheet) return null;
    let box = sheet.querySelector('#rotc-inout-event-history');
    if (box) return box;

    box = document.createElement('section');
    box.id = 'rotc-inout-event-history';
    box.className = 'rotc-inout-event-history';
    box.innerHTML = `
      <div class="rotc-inout-log-heading">
        <div><h3>IN / OUT Event History</h3><p>Each scan appears here as a separate attendance event.</p></div>
        <button type="button" id="rotc-refresh-events">Refresh</button>
      </div>
      <div class="rotc-inout-log-table-wrap">
        <table>
          <thead><tr><th>Cadet</th><th>Event</th><th>Time</th><th>Source</th></tr></thead>
          <tbody id="rotc-inout-event-rows"><tr><td colspan="4">Select a training schedule to view events.</td></tr></tbody>
        </table>
      </div>
      <p class="rotc-inout-log-note">Older Present/Late/Absent summary records are kept as-is. Historical IN/OUT times are not guessed.</p>`;
    sheet.appendChild(box);

    box.querySelector('#rotc-refresh-events').addEventListener('click', loadEvents);
    return box;
  }

  function selectedSchedule() {
    const select = document.querySelector('#sch');
    return select ? String(select.value || '') : '';
  }

  function addCell(row, value, className) {
    const cell = document.createElement('td');
    if (className) cell.className = className;
    cell.textContent = value == null ? '' : String(value);
    row.appendChild(cell);
    return cell;
  }

  async function loadEvents() {
    const currentPanel = createPanel();
    if (!currentPanel) return;
    const rows = currentPanel.querySelector('#rotc-inout-event-rows');
    const scheduleId = selectedSchedule();
    activeSchedule = scheduleId;
    if (!scheduleId) {
      rows.innerHTML = '<tr><td colspan="4">Select a training schedule to view events.</td></tr>';
      return;
    }

    currentPanel.dataset.loadedSchedule = scheduleId;
    rows.innerHTML = '<tr><td colspan="4">Loading event history…</td></tr>';
    try {
      const query = new URLSearchParams({ action: 'events', schedule_id: scheduleId });
      const response = await fetch(new URL(`attendance.php?${query}`, apiBase), { credentials: 'same-origin' });
      const result = await response.json();
      if (!response.ok || result.success === false) throw new Error(result.message || 'Could not load IN/OUT history.');
      rows.replaceChildren();
      if (!result.data?.length) {
        rows.innerHTML = '<tr><td colspan="4">No IN / OUT events recorded for this training schedule yet.</td></tr>';
        return;
      }
      result.data.slice(0, 50).forEach((entry) => {
        const tr = document.createElement('tr');
        addCell(tr, `${entry.last_name}, ${entry.first_name} (${entry.student_id})`);
        const eventCell = addCell(tr, entry.event_type, `rotc-event-${String(entry.event_type).toLowerCase()}`);
        eventCell.setAttribute('aria-label', `Attendance ${entry.event_type}`);
        addCell(tr, entry.recorded_at);
        addCell(tr, entry.source);
        rows.appendChild(tr);
      });
    } catch (error) {
      rows.innerHTML = '';
      const tr = document.createElement('tr');
      const cell = addCell(tr, error.message || 'Could not load event history.');
      cell.colSpan = 4;
      rows.appendChild(tr);
    }
  }

  function observeScannerResults() {
    const resultBox = document.querySelector('.scan-result');
    if (resultBox) {
      const initialText = resultBox.textContent || '';
      if (initialText && initialText !== lastScanText) {
        lastScanText = initialText;
        window.setTimeout(loadEvents, 400);
      }
    }
    if (resultBox && !resultBox.dataset.rotcEventObserver) {
      resultBox.dataset.rotcEventObserver = 'true';
      const observer = new MutationObserver(() => {
        const currentText = resultBox.textContent || '';
        if (currentText && currentText !== lastScanText) {
          lastScanText = currentText;
          window.setTimeout(loadEvents, 400);
        }
      });
      observer.observe(resultBox, { childList: true, subtree: true, characterData: true });
    }
  }

  function syncUi() {
    addAutomaticModeLabel();
    const eventPanel = createPanel();
    observeScannerResults();
    const scheduleId = selectedSchedule();
    if (scheduleId && (scheduleId !== activeSchedule || eventPanel?.dataset.loadedSchedule !== scheduleId)) loadEvents();
  }

  document.addEventListener('change', (event) => {
    if (event.target?.id === 'sch') {
      activeSchedule = '';
      loadEvents();
    }
  });

  const root = document.getElementById('root') || document.body;
  const observer = new MutationObserver(syncUi);
  observer.observe(root, { childList: true, subtree: true });
  syncUi();
})();
