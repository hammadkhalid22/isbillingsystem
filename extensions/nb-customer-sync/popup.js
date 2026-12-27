(function () {
  const TARGET_FIELDS = [
    { value: '', label: '-- Ignore (Do Not Collect) --' },
    { value: 'external_user_id', label: 'User ID / Username *' },
    { value: 'name', label: 'Customer Name' },
    { value: 'phone', label: 'Phone / Mobile' },
    { value: 'package_name', label: 'Package / Plan' },
    { value: 'expiry_date', label: 'Expiry Date' },
    { value: 'status', label: 'Status (Active/Inactive)' },
    { value: 'address', label: 'Area / Address' }
  ];

  let portalMeta = null;
  let inspection = null;
  let fetchedPayload = null;
  let activeTabId = null;
  let activeFrameId = 0;

  const $ = (id) => document.getElementById(id);

  function showMsg(el, kind, text) {
    el.className = `msg ${kind}`;
    el.textContent = text;
    el.classList.remove('hidden');
  }

  function hideMsg(el) {
    el.classList.add('hidden');
    el.textContent = '';
  }

  function showTabBar(ok, text) {
    const bar = $('activeTabBar');
    bar.className = `tab-bar ${ok ? 'ok' : 'err'}`;
    bar.textContent = text;
    bar.classList.remove('hidden');
  }

  function showInspectError(text) {
    $('inspectBody').classList.add('hidden');
    const empty = $('inspectEmpty');
    empty.className = 'hint err';
    empty.textContent = text;
    empty.classList.remove('hidden');
    $('btnFetch').disabled = true;
  }

  function normalizePortalUrl(raw) {
    const val = String(raw || '').trim().replace(/\/+$/, '');
    if (!val) return '';
    const u = new URL(val);
    if (u.protocol !== 'http:' && u.protocol !== 'https:') {
      throw new Error('Portal URL must use http:// or https://');
    }
    return u.origin + u.pathname.replace(/\/+$/, '');
  }

  function baseDomain(hostname) {
    const h = String(hostname || '').toLowerCase().replace(/^www\./, '');
    const parts = h.split('.').filter(Boolean);
    if (parts.length <= 2) return h;
    const secondLast = parts[parts.length - 2];
    if (['co', 'com', 'net', 'org', 'edu', 'gov', 'pk'].includes(secondLast) && parts.length >= 3 && parts[parts.length - 1].length === 2) {
      return parts.slice(-3).join('.');
    }
    return parts.slice(-2).join('.');
  }

  function selectedConnection() {
    const connId = Number($('connectionSelect').value || 0);
    return (portalMeta && portalMeta.connections || []).find((c) => Number(c.id) === connId) || null;
  }

  function validateTargetTab(tab) {
    if (!tab || !tab.id) {
      return { ok: false, error: 'No active browser tab found.' };
    }
    if (!tab.url || !/^https?:\/\//i.test(tab.url)) {
      return { ok: false, error: 'Wrong tab: Active tab is not an HTTP/HTTPS web page. Switch to your logged-in National Broadband tab.' };
    }

    let tabUrl;
    try {
      tabUrl = new URL(tab.url);
    } catch (_) {
      return { ok: false, error: 'Active tab URL is invalid.' };
    }

    const cleanTabUrl = `${tabUrl.origin}${tabUrl.pathname}`;

    // 1. Block reading from the ISP Billing Portal itself (prevents detecting sync logs / billing tables)
    let portalBase = '';
    try {
      portalBase = normalizePortalUrl($('portalUrl').value);
    } catch (_) {}

    if (portalBase) {
      const pUrl = new URL(portalBase);
      const pPrefix = (pUrl.pathname || '').replace(/\/+$/, '');
      if (tabUrl.origin === pUrl.origin && (pPrefix === '' || tabUrl.pathname.toLowerCase().startsWith(pPrefix.toLowerCase()))) {
        return {
          ok: false,
          tabUrl: cleanTabUrl,
          error: `Wrong tab active (${cleanTabUrl}): This is your ISP Billing portal, not National Broadband. Switch to the logged-in National Broadband tab first.`
        };
      }
    }

    // Fallback self-portal check even if Portal URL field wasn't filled yet
    if (/\/(dealer_panel_sync|customers|dealers|bills|payments)\.php$/i.test(tabUrl.pathname) && (tabUrl.hostname === 'localhost' || tabUrl.hostname === '127.0.0.1')) {
      return {
        ok: false,
        tabUrl: cleanTabUrl,
        error: `Wrong tab active (${cleanTabUrl}): This looks like ISP Billing, not National Broadband. Switch to your National Broadband tab.`
      };
    }

    // 2. Validate against selected Panel Connection's domain when configured
    const conn = selectedConnection();
    if (conn && conn.login_url) {
      try {
        const connUrl = new URL(conn.login_url);
        if (baseDomain(tabUrl.hostname) !== baseDomain(connUrl.hostname)) {
          return {
            ok: false,
            tabUrl: cleanTabUrl,
            error: `Wrong domain active (${tabUrl.hostname}). Selected connection expects ${connUrl.hostname}. Switch to your National Broadband tab first.`
          };
        }
      } catch (_) {}
    }

    // 3. Warn clearly if still on a login URL
    if (/\/(site\/login|login|signin)(\/|$|\?)/i.test(tabUrl.pathname)) {
      return {
        ok: false,
        tabUrl: cleanTabUrl,
        error: `Login page detected (${cleanTabUrl}). Log in manually and solve CAPTCHA on National Broadband, then open the Customer Listing page.`
      };
    }

    return { ok: true, tabUrl: cleanTabUrl, host: tabUrl.hostname };
  }

  async function ensurePortalPermission(portalBase) {
    const u = new URL(portalBase);
    const originPattern = `${u.origin}/*`;
    const has = await chrome.permissions.contains({ origins: [originPattern] });
    if (has) return true;
    return await chrome.permissions.request({ origins: [originPattern] });
  }

  async function loadSavedConfig() {
    const data = await chrome.storage.local.get(['portalUrl', 'apiToken', 'lastConnectionId', 'lastOwnershipMode', 'lastDealerId']);
    $('portalUrl').value = data.portalUrl || 'http://localhost/isp_billing';
    $('apiToken').value = data.apiToken || '';
    return data;
  }

  function syncOwnershipControls() {
    const conn = selectedConnection();
    const ownerSel = $('ownershipMode');
    const dealerWrap = $('dealerSelectWrap');
    const dealerSel = $('dealerSelect');

    if (conn && conn.connection_scope === 'dealer') {
      ownerSel.value = 'dealer';
      ownerSel.disabled = true;
      dealerSel.value = String(conn.dealer_id || '');
      dealerSel.disabled = true;
      dealerWrap.classList.remove('hidden');
      return;
    }

    ownerSel.disabled = false;
    if (ownerSel.value === 'direct') {
      dealerWrap.classList.add('hidden');
      dealerSel.disabled = true;
    } else {
      dealerWrap.classList.remove('hidden');
      dealerSel.disabled = false;
    }
  }

  function populatePortalMeta(meta, saved) {
    portalMeta = meta;
    const connSel = $('connectionSelect');
    const dealerSel = $('dealerSelect');
    connSel.innerHTML = '';
    dealerSel.innerHTML = '';

    const conns = meta.connections || [];
    if (!conns.length) {
      const opt = document.createElement('option');
      opt.value = '';
      opt.textContent = '-- No active connections in ISP Panel Sync --';
      connSel.appendChild(opt);
    } else {
      for (const c of conns) {
        const opt = document.createElement('option');
        opt.value = String(c.id);
        const scopeTag = c.connection_scope === 'master' ? 'Master' : `Dealer: ${c.dealer_name || ('#' + c.dealer_id)}`;
        const lbl = c.connection_label ? ` · ${c.connection_label}` : '';
        opt.textContent = `[${scopeTag}] ${c.isp_network}${lbl}`;
        connSel.appendChild(opt);
      }
      if (saved && saved.lastConnectionId && conns.some((c) => String(c.id) === String(saved.lastConnectionId))) {
        connSel.value = String(saved.lastConnectionId);
      }
    }

    const dealers = meta.dealers || [];
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = '-- Select Dealer --';
    dealerSel.appendChild(placeholder);
    for (const d of dealers) {
      const opt = document.createElement('option');
      opt.value = String(d.id);
      opt.textContent = `${d.name}${d.code ? ' (' + d.code + ')' : ''}`;
      dealerSel.appendChild(opt);
    }

    if (saved && saved.lastOwnershipMode) {
      $('ownershipMode').value = saved.lastOwnershipMode;
    }
    if (saved && saved.lastDealerId) {
      dealerSel.value = String(saved.lastDealerId);
    }

    $('targetWrap').classList.remove('hidden');
    syncOwnershipControls();
  }

  async function connectToPortal(quiet) {
    const portalMsg = $('portalMsg');
    hideMsg(portalMsg);

    let portalBase = '';
    try {
      portalBase = normalizePortalUrl($('portalUrl').value);
    } catch (e) {
      if (!quiet) showMsg(portalMsg, 'err', e.message);
      return false;
    }
    const token = $('apiToken').value.trim();
    if (!portalBase || !token) {
      if (!quiet) showMsg(portalMsg, 'err', 'Enter both Portal Base URL and Extension Import Token.');
      return false;
    }

    try {
      const granted = await ensurePortalPermission(portalBase);
      if (!granted) {
        showMsg(portalMsg, 'err', 'Host permission was denied for the Portal URL.');
        return false;
      }

      const resp = await fetch(`${portalBase}/api.php?a=panel_sync_meta`, {
        method: 'GET',
        headers: { 'X-Api-Token': token }
      });
      const json = await resp.json().catch(() => null);
      if (!resp.ok || !json || !json.ok) {
        showMsg(portalMsg, 'err', (json && json.error) || `Portal returned HTTP ${resp.status}. Verify URL and Token.`);
        return false;
      }
      if (!json.tables_ready) {
        showMsg(portalMsg, 'warn', 'Connected to portal, but the panel sync tables from schema.sql are not installed yet.');
      } else if (!json.hierarchy_ready) {
        showMsg(portalMsg, 'warn', 'Connected. Note: Direct Customer import requires the Master Panel hierarchy fields from schema.sql.');
      } else {
        showMsg(portalMsg, 'ok', `Portal connected (${(json.connections || []).length} active connection(s)).`);
      }

      const saved = await chrome.storage.local.get(['lastConnectionId', 'lastOwnershipMode', 'lastDealerId']);
      await chrome.storage.local.set({ portalUrl: portalBase, apiToken: token });
      populatePortalMeta(json, saved);
      if (!quiet) {
        $('setupBox').classList.add('hidden');
      }
      return true;
    } catch (err) {
      if (!quiet) {
        showMsg(portalMsg, 'err', `Could not reach portal: ${err && err.message ? err.message : 'Network error'}`);
      }
      return false;
    }
  }

  function renderInspection(res) {
    inspection = res;
    $('inspectEmpty').classList.add('hidden');
    $('inspectBody').classList.remove('hidden');

    const tblPickerWrap = $('tablePickerWrap');
    const tblPicker = $('tablePicker');
    if (res.tableCount > 1) {
      tblPicker.innerHTML = '';
      for (const t of res.tables) {
        const opt = document.createElement('option');
        opt.value = String(t.index);
        opt.textContent = `Table #${t.index + 1} (${t.rows} rows · ${t.preview})`;
        tblPicker.appendChild(opt);
      }
      tblPicker.value = String(res.tableIndex);
      tblPickerWrap.classList.remove('hidden');
    } else {
      tblPickerWrap.classList.add('hidden');
    }

    $('pageMeta').textContent = `Visible rows: ${res.visibleRowCount}${res.frameId > 0 ? ' (iframe)' : ''}`;
    const p = res.pagination || {};
    $('pagerModeSummary').textContent = p.detected ? `${p.label}${p.disabled ? ' (End/Disabled)' : ''}` : 'Single Page';
    $('pagerMeta').textContent = p.infoText ? p.infoText : (p.detected ? `Pagination: ${p.label}` : 'No Next page button found');

    const tbody = $('mappingRows');
    tbody.innerHTML = '';
    for (const col of res.columns) {
      const tr = document.createElement('tr');

      const tdHdr = document.createElement('td');
      tdHdr.textContent = col.header;

      const tdSample = document.createElement('td');
      tdSample.className = 'muted';
      tdSample.textContent = col.samples.filter(Boolean).slice(0, 2).join(', ') || '—';

      const tdMap = document.createElement('td');
      if (col.sensitive) {
        const tag = document.createElement('span');
        tag.className = 'tag-excl';
        tag.textContent = 'Excluded (Privacy)';
        tdMap.appendChild(tag);
      } else {
        const sel = document.createElement('select');
        sel.dataset.colIndex = String(col.index);
        for (const tf of TARGET_FIELDS) {
          const opt = document.createElement('option');
          opt.value = tf.value;
          opt.textContent = tf.label;
          sel.appendChild(opt);
        }
        sel.value = col.suggestedField || '';
        tdMap.appendChild(sel);
      }

      tr.appendChild(tdHdr);
      tr.appendChild(tdSample);
      tr.appendChild(tdMap);
      tbody.appendChild(tr);
    }

    $('btnFetch').disabled = false;
  }

  function currentColumnMapping() {
    const map = {};
    const selects = $('mappingRows').querySelectorAll('select[data-col-index]');
    for (const sel of selects) {
      if (sel.value) {
        map[sel.dataset.colIndex] = sel.value;
      }
    }
    return map;
  }

  async function inspectCurrentTab(explicitTableIdx) {
    const statusEl = $('fetchStatus');
    hideMsg($('importResult'));
    fetchedPayload = null;
    $('previewBox').classList.add('hidden');

    try {
      const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
      const check = validateTargetTab(tab);
      if (!check.ok) {
        showTabBar(false, check.tabUrl ? `Active Tab: ${check.tabUrl} (Blocked)` : 'Active Tab: Unsupported');
        showInspectError(check.error);
        return;
      }

      activeTabId = tab.id;
      showTabBar(true, `Active Tab: ${check.tabUrl}`);

      const opts = {
        tableIndex: typeof explicitTableIdx === 'number' ? explicitTableIdx : -1,
        paginationSelector: $('customNextSelector').value.trim()
      };

      let frameResults = [];
      try {
        await chrome.scripting.executeScript({
          target: { tabId: tab.id, allFrames: true },
          files: ['content.js']
        });
        frameResults = await chrome.scripting.executeScript({
          target: { tabId: tab.id, allFrames: true },
          func: (o) => (typeof window.__ispNbInspect === 'function' ? window.__ispNbInspect(o) : null),
          args: [opts]
        });
      } catch (_) {
        // Fallback to top-level frame if a third-party iframe blocks injection
        await chrome.scripting.executeScript({
          target: { tabId: tab.id },
          files: ['content.js']
        });
        frameResults = await chrome.scripting.executeScript({
          target: { tabId: tab.id },
          func: (o) => (typeof window.__ispNbInspect === 'function' ? window.__ispNbInspect(o) : null),
          args: [opts]
        });
      }

      const okFrames = [];
      const errFrames = [];
      for (const fr of frameResults || []) {
        if (!fr || !fr.result) continue;
        if (fr.result.ok) {
          okFrames.push({ frameId: fr.frameId || 0, ...fr.result });
        } else {
          errFrames.push({ frameId: fr.frameId || 0, ...fr.result });
        }
      }

      if (!okFrames.length) {
        const emptyErr = errFrames.find((e) => e.code === 'EMPTY_RESULTS');
        const loginErr = errFrames.find((e) => e.code === 'LOGIN_REQUIRED');
        const pickedErr = emptyErr || loginErr || errFrames[0];
        showInspectError((pickedErr && pickedErr.error) || 'No customer data table was found on this tab.');
        return;
      }

      okFrames.sort((a, b) => (b.bestScore || 0) - (a.bestScore || 0));
      const best = okFrames[0];
      activeFrameId = best.frameId;
      renderInspection(best);
      statusEl.textContent = 'Columns inspected from active tab. Verify mapping above, then click Fetch Customers.';
    } catch (err) {
      showInspectError(err && err.message ? err.message : 'Unable to inspect active tab.');
    }
  }

  function renderPreview(rows) {
    const tbody = $('previewRows');
    tbody.innerHTML = '';
    const slice = rows.slice(0, 15);
    for (const r of slice) {
      const tr = document.createElement('tr');
      for (const k of ['external_user_id', 'name', 'phone', 'package_name', 'expiry_date', 'status']) {
        const td = document.createElement('td');
        td.textContent = r[k] || '—';
        tr.appendChild(td);
      }
      tbody.appendChild(tr);
    }
    $('readyCount').textContent = `${rows.length} unique customer(s) ready${rows.length > 15 ? ' (showing first 15)' : ''}`;
    $('previewBox').classList.remove('hidden');
  }

  async function fetchCustomersManual() {
    if (!inspection || !activeTabId) return;
    hideMsg($('importResult'));
    const mapping = currentColumnMapping();
    if (!Object.values(mapping).includes('external_user_id') && !Object.values(mapping).includes('name')) {
      showMsg($('importResult'), 'err', 'Map at least User ID / Username or Customer Name before fetching.');
      return;
    }

    $('btnFetch').disabled = true;
    $('btnInspect').disabled = true;
    $('btnStop').classList.remove('hidden');
    $('previewBox').classList.add('hidden');
    $('fetchStatus').textContent = 'Reading page 1 from active tab...';

    try {
      const res = await chrome.tabs.sendMessage(
        activeTabId,
        {
          type: 'NB_FETCH',
          options: {
            mapping,
            tableIndex: inspection.tableIndex,
            fetchAllPages: $('fetchAllPages').checked,
            maxPages: Math.max(1, Math.min(200, Number($('maxPages').value || 50))),
            paginationSelector: $('customNextSelector').value.trim()
          }
        },
        { frameId: activeFrameId }
      );

      if (!res || !res.ok) {
        $('fetchStatus').textContent = (res && res.error) || 'Fetch failed.';
      } else {
        fetchedPayload = res;
        const msg = `Fetched ${res.rows.length} unique customer(s) across ${res.pagesFetched} page(s).`
          + (res.stopped ? ' (Stopped by user)' : '')
          + (res.warning ? ` Note: ${res.warning}` : '');
        $('fetchStatus').textContent = msg;
        if (res.rows.length > 0) {
          renderPreview(res.rows);
        }
      }
    } catch (err) {
      $('fetchStatus').textContent = err && err.message ? err.message : 'Tab communication error during fetch.';
    } finally {
      $('btnFetch').disabled = false;
      $('btnInspect').disabled = false;
      $('btnStop').classList.add('hidden');
    }
  }

  async function importToPortal() {
    const resEl = $('importResult');
    hideMsg(resEl);
    if (!fetchedPayload || !fetchedPayload.rows || !fetchedPayload.rows.length) {
      showMsg(resEl, 'err', 'Fetch customer rows first.');
      return;
    }

    let portalBase = '';
    try {
      portalBase = normalizePortalUrl($('portalUrl').value);
    } catch (e) {
      showMsg(resEl, 'err', e.message);
      return;
    }
    const token = $('apiToken').value.trim();
    const connId = Number($('connectionSelect').value || 0);
    const ownershipMode = $('ownershipMode').value;
    const dealerId = Number($('dealerSelect').value || 0);

    if (!portalBase || !token) {
      showMsg(resEl, 'err', 'Configure Portal URL and Extension Token in Section 1 first.');
      return;
    }
    if (!connId) {
      showMsg(resEl, 'err', 'Select an active Panel Connection in Section 1 first.');
      return;
    }
    if (ownershipMode === 'dealer' && !dealerId) {
      showMsg(resEl, 'err', 'Select the Target Dealer for dealer-owned customer import.');
      return;
    }

    $('btnImport').disabled = true;
    $('btnImport').textContent = 'Importing...';

    try {
      const granted = await ensurePortalPermission(portalBase);
      if (!granted) {
        showMsg(resEl, 'err', 'Portal host permission denied.');
        return;
      }

      await chrome.storage.local.set({
        lastConnectionId: String(connId),
        lastOwnershipMode: ownershipMode,
        lastDealerId: dealerId ? String(dealerId) : ''
      });

      const resp = await fetch(`${portalBase}/api.php?a=panel_sync_import_customers`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Api-Token': token
        },
        body: JSON.stringify({
          connection_id: connId,
          ownership_mode: ownershipMode,
          dealer_id: dealerId || 0,
          page_count: fetchedPayload.pagesFetched || 1,
          source_url: fetchedPayload.sourceUrl || '',
          detected_headers: fetchedPayload.detectedHeaders || [],
          customers: fetchedPayload.rows
        })
      });

      const json = await resp.json().catch(() => null);
      if (!resp.ok || !json || !json.ok) {
        showMsg(resEl, 'err', (json && json.error) || `Portal import failed (HTTP ${resp.status}).`);
        return;
      }

      const warnPkg = json.warnings && json.warnings.unmapped_pkg ? Object.keys(json.warnings.unmapped_pkg) : [];
      let text = json.message || 'Import complete.';
      if (warnPkg.length) {
        text += ` Unmapped packages (${warnPkg.length}): ${warnPkg.slice(0, 6).join(', ')}. Map them under External ISP Panel Sync.`;
      }
      showMsg(resEl, json.status === 'partial' ? 'warn' : 'ok', text);
    } catch (err) {
      showMsg(resEl, 'err', err && err.message ? err.message : 'Failed to send customers to portal.');
    } finally {
      $('btnImport').disabled = false;
      $('btnImport').textContent = 'Import to Portal';
    }
  }

  chrome.runtime.onMessage.addListener((msg) => {
    if (msg && msg.type === 'NB_FETCH_PROGRESS') {
      $('fetchStatus').textContent = `Fetching page ${msg.page}... (${msg.total} unique customer(s) read so far)`;
    }
  });

  document.addEventListener('DOMContentLoaded', async () => {
    const saved = await loadSavedConfig();
    if (saved.portalUrl && saved.apiToken) {
      await connectToPortal(true);
    }

    // Show current active tab immediately on popup open
    try {
      const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
      const check = validateTargetTab(tab);
      if (check.ok) {
        showTabBar(true, `Active Tab: ${check.tabUrl}`);
      } else {
        showTabBar(false, check.tabUrl ? `Active Tab: ${check.tabUrl}` : 'Active Tab: Not an ISP Panel page');
      }
    } catch (_) {}

    $('btnToggleSetup').addEventListener('click', () => {
      $('setupBox').classList.toggle('hidden');
    });
    $('btnConnectPortal').addEventListener('click', () => connectToPortal(false));
    $('connectionSelect').addEventListener('change', syncOwnershipControls);
    $('ownershipMode').addEventListener('change', syncOwnershipControls);
    $('btnInspect').addEventListener('click', () => inspectCurrentTab());
    $('tablePicker').addEventListener('change', () => inspectCurrentTab(Number($('tablePicker').value)));
    $('btnFetch').addEventListener('click', fetchCustomersManual);
    $('btnStop').addEventListener('click', async () => {
      if (activeTabId) {
        try { await chrome.tabs.sendMessage(activeTabId, { type: 'NB_STOP' }, { frameId: activeFrameId }); } catch (_) {}
      }
    });
    $('btnImport').addEventListener('click', importToPortal);
  });
})();
