(function () {
  const ALLOWED_FIELDS = [
    'external_user_id',
    'name',
    'phone',
    'package_name',
    'expiry_date',
    'status',
    'address'
  ];

  // Sensitive columns excluded from collection and transmission
  const SENSITIVE_HEADER_RE = /(?:^|[\s_\-./()])(cnic|nic|national[\s_]?id|pass(?:word)?|pwd|pin|secret|token|cookie|session|auth|csrf|otp|card[\s_]?no|cvv|ssn)(?:$|[\s_\-./()])/i;
  const DANGEROUS_BTN_RE = /\b(delete|remove|destroy|trash|suspend|block|terminate|edit|update|save|submit|logout|sign\s*out|pay|bill|reset|create|add\s+user)\b/i;
  const EMPTY_TABLE_MSG_RE = /^(no results found\.?|no matching records found\.?|no data available(?:\s+in\s+table)?\.?|nothing found\.?|0 records\.?|empty)$/i;

  let stopRequested = false;

  function cleanText(el) {
    if (!el) return '';
    const inner = el.innerText !== undefined ? String(el.innerText).replace(/\s+/g, ' ').trim() : '';
    if (inner !== '') return inner;
    return String(el.textContent || '').replace(/\s+/g, ' ').trim();
  }

  function cleanHeaderText(cell) {
    if (!cell) return '';
    const clone = cell.cloneNode(true);
    clone.querySelectorAll('input, select, textarea, script, style').forEach((n) => n.remove());
    let txt = String(clone.textContent || '').replace(/[▲▼⇅↑↓]/g, ' ').replace(/\s+/g, ' ').trim();
    if (txt !== '') return txt;
    return cleanText(cell);
  }

  function isVisible(el) {
    if (!el || el.nodeType !== 1) return false;
    const style = window.getComputedStyle(el);
    if (style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') return false;
    const rect = el.getBoundingClientRect();
    return rect.width > 0 && rect.height > 0;
  }

  function isSensitiveHeader(headerText) {
    return SENSITIVE_HEADER_RE.test(String(headerText || '').trim());
  }

  function suggestField(headerText) {
    if (!headerText || isSensitiveHeader(headerText)) return '';
    const h = String(headerText).toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
    if (!h) return '';

    if (/^(username|user\s*name|user\s*id|userid|customer\s*id|pppoe|subscriber\s*id|login(\s*name|\s*id)?|account(\s*id)?|uid)$/.test(h)) {
      return 'external_user_id';
    }
    if (/\b(username|pppoe|user\s*id|userid|customer\s*id|login\s*name|login\s*id|subscriber\s*id)\b/.test(h)) {
      return 'external_user_id';
    }
    if (/\b(full\s*name|customer\s*name|subscriber\s*name|client\s*name|name)\b/.test(h) && !/user\s*name|package|plan/.test(h)) {
      return 'name';
    }
    if (/\b(phone|mobile|cell|whatsapp|contact|tel)\b/.test(h)) {
      return 'phone';
    }
    if (/\b(package|plan|profile|service|speed|bandwidth|tariff)\b/.test(h)) {
      return 'package_name';
    }
    if (/\b(expiry|expire|expiration|valid\s*(until|till|upto)|due\s*date|end\s*date)\b/.test(h)) {
      return 'expiry_date';
    }
    if (/\b(status|state|online|connection)\b/.test(h)) {
      return 'status';
    }
    if (/\b(address|area|zone|colony|sector|location|city)\b/.test(h)) {
      return 'address';
    }
    return '';
  }

  function isFilterOrInputRow(tr) {
    if (!tr) return false;
    const cls = String(tr.className || '').toLowerCase();
    if (/\b(filters?|search-row|dt-filter)\b/.test(cls)) return true;
    const cells = Array.from(tr.children).filter((c) => c.tagName === 'TD' || c.tagName === 'TH');
    if (!cells.length) return true;
    let inputOnly = 0;
    let nonEmptyLabel = 0;
    for (const c of cells) {
      const hasInput = Boolean(c.querySelector('input, select'));
      const labelTxt = cleanHeaderText(c);
      if (labelTxt !== '') nonEmptyLabel++;
      if (hasInput && labelTxt === '') inputOnly++;
    }
    return inputOnly > 0 && nonEmptyLabel === 0;
  }

  function directTableRows(tbl, sectionSelector) {
    const rows = Array.from(tbl.querySelectorAll(sectionSelector));
    return rows.filter((tr) => tr.closest('table') === tbl);
  }

  function extractTableHeaders(tbl) {
    const theadRows = directTableRows(tbl, 'thead tr');
    let headerCells = [];

    if (theadRows.length > 0) {
      // Skip Yii2 GridView <tr class="filters"> or search input rows inside <thead>
      const validHeaderRows = theadRows.filter((tr) => !isFilterOrInputRow(tr));
      const pool = validHeaderRows.length ? validHeaderRows : theadRows;
      // Pick the row with the most th/text cells
      let bestRow = pool[0];
      let bestScore = -1;
      for (const r of pool) {
        const cells = Array.from(r.children).filter((c) => c.tagName === 'TH' || c.tagName === 'TD');
        const textCount = cells.filter((c) => cleanHeaderText(c) !== '').length;
        const thCount = cells.filter((c) => c.tagName === 'TH').length;
        const sc = textCount * 10 + thCount * 3 + cells.length;
        if (sc > bestScore) {
          bestScore = sc;
          bestRow = r;
        }
      }
      if (bestRow) {
        headerCells = Array.from(bestRow.children).filter((c) => c.tagName === 'TH' || c.tagName === 'TD');
      }
    }

    let headers = headerCells.map((c, ci) => cleanHeaderText(c) || `Column ${ci + 1}`);

    // DataTables scrollX puts real visible headers in sibling .dataTables_scrollHead / .dt-scroll-head
    const emptyHeaderCount = headers.filter((h) => /^Column \d+$/.test(h)).length;
    if (headers.length === 0 || emptyHeaderCount === headers.length) {
      const scrollWrap = tbl.closest('.dataTables_scroll, .dt-scroll');
      if (scrollWrap) {
        const headTbl = scrollWrap.querySelector('.dataTables_scrollHead table, .dt-scroll-head table');
        if (headTbl && headTbl !== tbl) {
          const headTrs = directTableRows(headTbl, 'thead tr').filter((tr) => !isFilterOrInputRow(tr));
          if (headTrs.length > 0) {
            const cells = Array.from(headTrs[0].children).filter((c) => c.tagName === 'TH' || c.tagName === 'TD');
            const paired = cells.map((c, ci) => cleanHeaderText(c) || `Column ${ci + 1}`);
            if (paired.some((h) => !/^Column \d+$/.test(h))) {
              headers = paired;
            }
          }
        }
      }
    }

    return headers;
  }

  function isEmptyPlaceholderRow(tr) {
    if (!tr) return true;
    const cls = String(tr.className || '').toLowerCase();
    if (/\b(dataTables_empty|empty|no-data|empty-row)\b/.test(cls)) return true;
    if (tr.querySelector('.empty, .dataTables_empty')) {
      const txt = cleanText(tr);
      if (EMPTY_TABLE_MSG_RE.test(txt) || /no results found/i.test(txt)) return true;
    }
    const cells = Array.from(tr.children).filter((c) => c.tagName === 'TD' || c.tagName === 'TH');
    if (cells.length === 0) return true;
    if (cells.length === 1) {
      const colspan = Number(cells[0].getAttribute('colspan') || '1');
      const txt = cleanText(cells[0]);
      if (colspan > 1 && (EMPTY_TABLE_MSG_RE.test(txt) || /no results found|no matching|no data/i.test(txt))) {
        return true;
      }
      if (EMPTY_TABLE_MSG_RE.test(txt)) return true;
    }
    return false;
  }

  function scoreCustomerTable(t) {
    let score = t.dataRows.length * 10 + t.headers.length * 2;
    if (t.visible) score += 200;

    // Customer listing signals vs internal portal sync-log signals
    let customerSignals = 0;
    let portalLogSignals = 0;
    for (const h of t.headers) {
      if (suggestField(h) !== '') customerSignals++;
      if (/\b(trigger|imported|updated|skipped|dlr cust|sync status|scope \/ panel)\b/i.test(h)) {
        portalLogSignals++;
      }
    }
    score += customerSignals * 50;
    score -= portalLogSignals * 80;
    return score;
  }

  function listTables(doc, liveOnly) {
    const tables = Array.from(doc.querySelectorAll('table'));
    const out = [];

    for (let idx = 0; idx < tables.length; idx++) {
      const tbl = tables[idx];
      // Skip DataTables duplicated header-only container table
      if (tbl.closest('.dataTables_scrollHead, .dt-scroll-head')) continue;

      const visible = liveOnly ? isVisible(tbl) : true;
      let headers = extractTableHeaders(tbl);

      const allTrs = directTableRows(tbl, 'tr');
      const tbodyTrs = directTableRows(tbl, 'tbody tr');
      let rawBodyRows = tbodyTrs.length > 0
        ? tbodyTrs
        : allTrs.filter((tr) => !tr.closest('thead') && !tr.closest('tfoot'));

      if (headers.length === 0 && rawBodyRows.length > 1) {
        const firstCells = Array.from(rawBodyRows[0].children).filter((c) => c.tagName === 'TH' || c.tagName === 'TD');
        if (firstCells.length >= 2) {
          headers = firstCells.map((c, ci) => cleanHeaderText(c) || `Column ${ci + 1}`);
          rawBodyRows = rawBodyRows.slice(1);
        }
      }

      let hasEmptyBanner = false;
      const dataRows = [];
      for (const tr of rawBodyRows) {
        if (isFilterOrInputRow(tr)) continue;
        if (isEmptyPlaceholderRow(tr)) {
          hasEmptyBanner = true;
          continue;
        }
        const cells = Array.from(tr.children).filter((c) => c.tagName === 'TD' || c.tagName === 'TH');
        if (cells.length >= 2 || (headers.length >= 2 && cells.some((c) => cleanText(c) !== ''))) {
          dataRows.push(tr);
        }
      }

      if (headers.length >= 2 && (dataRows.length >= 1 || hasEmptyBanner)) {
        const item = { tbl, idx, visible, headers, dataRows, hasEmptyBanner };
        item.score = scoreCustomerTable(item);
        out.push(item);
      }
    }
    return out;
  }

  function pickBestTable(doc, preferredIndex) {
    const tables = listTables(doc, doc === document);
    if (!tables.length) return null;
    if (typeof preferredIndex === 'number' && preferredIndex >= 0) {
      const exact = tables.find((t) => t.idx === preferredIndex);
      if (exact) return exact;
    }
    const nonEmpty = tables.filter((t) => t.dataRows.length > 0);
    const pool = nonEmpty.length ? nonEmpty : tables;
    pool.sort((a, b) => b.score - a.score);
    return pool[0];
  }

  function extractRowsFromTable(tableInfo, mappingByColIdx) {
    if (!tableInfo || !tableInfo.dataRows.length) return [];
    const rows = [];
    for (const tr of tableInfo.dataRows) {
      if (isEmptyPlaceholderRow(tr) || isFilterOrInputRow(tr)) continue;
      const cells = Array.from(tr.children).filter((c) => c.tagName === 'TD' || c.tagName === 'TH');
      if (cells.length === 1 && Number(cells[0].getAttribute('colspan') || '1') > 1) continue;

      const rec = {};
      let hasAny = false;
      for (const [colIdxStr, targetField] of Object.entries(mappingByColIdx)) {
        const colIdx = Number(colIdxStr);
        if (!ALLOWED_FIELDS.includes(targetField)) continue;
        if (isSensitiveHeader(tableInfo.headers[colIdx])) continue;
        if (colIdx < 0 || colIdx >= cells.length) continue;

        const val = cleanText(cells[colIdx]);
        if (val !== '') {
          rec[targetField] = rec[targetField] ? `${rec[targetField]} ${val}` : val;
          hasAny = true;
        }
      }
      if (hasAny && (rec.external_user_id || rec.name)) {
        rows.push(rec);
      }
    }
    return rows;
  }

  function isElementDisabled(el) {
    if (!el) return true;
    if (el.disabled) return true;
    if (el.getAttribute('aria-disabled') === 'true') return true;
    const cls = (el.className || '') + ' ' + ((el.parentElement && el.parentElement.className) || '');
    return /\b(disabled|unavailable|inactive)\b/i.test(cls);
  }

  function isSafePaginationControl(el) {
    if (!el) return false;
    const text = cleanText(el);
    const aria = el.getAttribute('aria-label') || '';
    const cls = String(el.className || '');
    const href = el.getAttribute('href') || '';
    if (DANGEROUS_BTN_RE.test(text) || DANGEROUS_BTN_RE.test(aria) || DANGEROUS_BTN_RE.test(cls)) {
      return false;
    }
    if (el.closest('form[method="post" i]')) {
      return false;
    }
    if (/^javascript:/i.test(href.trim()) && !/page|paginate|next/i.test(href)) {
      const inPager = Boolean(el.closest('.pagination, .dataTables_paginate, .dt-paging, nav, [role="navigation"]'));
      if (!inPager) return false;
    }
    return true;
  }

  function resolveSameOriginUrl(baseHref, targetHref) {
    try {
      if (!targetHref || targetHref.trim() === '' || targetHref.trim() === '#') return '';
      if (/^javascript:/i.test(targetHref.trim())) return '';
      const base = new URL(baseHref);
      const target = new URL(targetHref, base);
      if (target.origin !== base.origin) return '';
      if (target.href === base.href) return '';
      return target.href;
    } catch (_) {
      return '';
    }
  }

  function findPaginationControl(doc, customSelector, baseHref) {
    const selectors = [];
    if (customSelector && customSelector.trim() !== '') {
      selectors.push({ sel: customSelector.trim(), label: 'Custom selector' });
    }
    selectors.push(
      { sel: 'a[rel="next"]', label: 'Link rel="next"' },
      { sel: '.dataTables_paginate a.paginate_button.next, .dataTables_paginate li.next a', label: 'DataTables Next' },
      { sel: '.dt-paging button.dt-paging-button.next, .dt-paging a.dt-paging-button.next', label: 'DataTables v2 Next' },
      { sel: 'ul.pagination li.next a, ul.pagination a[aria-label*="Next" i], ul.pagination button[aria-label*="Next" i], nav[aria-label*="pagination" i] a[aria-label*="Next" i]', label: 'Bootstrap/Yii2 Next' },
      { sel: '.pagination a, .pagination button, nav a, nav button', label: 'Generic Next Control' }
    );

    let detectedEl = null;
    let detectedLabel = '';

    for (const entry of selectors) {
      let candidates = [];
      try {
        candidates = Array.from(doc.querySelectorAll(entry.sel));
      } catch (_) {
        continue;
      }
      for (const el of candidates) {
        if (entry.label === 'Generic Next Control') {
          const txt = cleanText(el);
          const aria = el.getAttribute('aria-label') || '';
          if (!/^(next|next\s*page|›|»)$/i.test(txt) && !/\bnext\b/i.test(aria)) continue;
        }
        if (!isSafePaginationControl(el)) continue;
        detectedEl = el;
        detectedLabel = entry.label;
        break;
      }
      if (detectedEl) break;
    }

    const infoEl = doc.querySelector('.dataTables_info, .dt-info, .grid-view .summary, .kv-grid-bs3 .summary, [role="status"].dataTables_info');
    const infoText = cleanText(infoEl);

    if (!detectedEl) {
      return { detected: false, disabled: true, mode: 'none', label: 'Single page / no Next control detected', infoText, nextHref: '', el: null };
    }

    const disabled = isElementDisabled(detectedEl);
    const hrefAttr = detectedEl.tagName === 'A' ? (detectedEl.getAttribute('href') || '') : '';
    const nextHref = !disabled ? resolveSameOriginUrl(baseHref || doc.location.href, hrefAttr) : '';
    const mode = nextHref !== '' ? 'link' : 'dom_click';

    return {
      detected: true,
      disabled,
      mode,
      label: detectedLabel,
      infoText,
      nextHref,
      el: detectedEl
    };
  }

  function hasLoginOrCaptcha(doc) {
    return Boolean(doc.querySelector('input[type="password"]'));
  }

  function inspectPage(options) {
    const opts = options || {};
    const tables = listTables(document, true);
    const nonEmptyTables = tables.filter((t) => t.dataRows.length > 0);

    if (hasLoginOrCaptcha(document) && !nonEmptyTables.length) {
      return {
        ok: false,
        code: 'LOGIN_REQUIRED',
        error: 'Login / CAPTCHA form detected on this tab. Please log in manually, solve the CAPTCHA, and open the Customer Listing page first.'
      };
    }

    if (!tables.length) {
      return {
        ok: false,
        code: 'NO_TABLE',
        error: 'No readable customer data table was found in this page/frame. Open the customer listing table first.'
      };
    }

    const chosen = pickBestTable(document, typeof opts.tableIndex === 'number' ? opts.tableIndex : -1);
    if (!chosen || (chosen.dataRows.length === 0 && chosen.hasEmptyBanner)) {
      return {
        ok: false,
        code: 'EMPTY_RESULTS',
        error: 'Customer table found, but it currently shows "No results found." (0 rows). On National Broadband, select a Status filter (e.g. Active) or search first, then re-inspect.'
      };
    }

    const usedTargets = new Set();
    const columns = chosen.headers.map((header, index) => {
      const sensitive = isSensitiveHeader(header);
      let suggested = sensitive ? '' : suggestField(header);
      if (suggested && usedTargets.has(suggested)) {
        suggested = '';
      }
      if (suggested) usedTargets.add(suggested);

      const samples = [];
      for (let r = 0; r < Math.min(3, chosen.dataRows.length); r++) {
        const cells = Array.from(chosen.dataRows[r].children).filter((c) => c.tagName === 'TD' || c.tagName === 'TH');
        samples.push(sensitive ? '[Excluded]' : cleanText(cells[index]).slice(0, 45));
      }

      return {
        index,
        header,
        sensitive,
        suggestedField: suggested,
        samples
      };
    });

    const pager = findPaginationControl(document, opts.paginationSelector || '', window.location.href);
    const cleanUrl = window.location.origin + window.location.pathname;
    const selectableTables = (nonEmptyTables.length ? nonEmptyTables : tables);

    return {
      ok: true,
      sourceUrl: cleanUrl,
      tableIndex: chosen.idx,
      tableCount: selectableTables.length,
      bestScore: chosen.score,
      tables: selectableTables.map((t) => ({ index: t.idx, rows: t.dataRows.length, cols: t.headers.length, preview: t.headers.slice(0, 4).join(' | ') })),
      visibleRowCount: chosen.dataRows.length,
      columns,
      pagination: {
        detected: pager.detected,
        disabled: pager.disabled,
        mode: pager.mode,
        label: pager.label,
        infoText: pager.infoText,
        nextHref: pager.nextHref
      }
    };
  }

  function rowSignature(rows) {
    if (!rows.length) return 'empty';
    const first = JSON.stringify(rows[0]);
    const last = JSON.stringify(rows[rows.length - 1]);
    return `${rows.length}:${first}:${last}`;
  }

  function waitForTableUpdate(tableEl, prevSig, mappingByColIdx, tableIdx, timeoutMs) {
    return new Promise((resolve) => {
      let settled = false;
      let timer = null;
      let settleDebounce = null;
      const obs = new MutationObserver(() => {
        if (settled) return;
        clearTimeout(settleDebounce);
        settleDebounce = setTimeout(() => {
          const info = pickBestTable(document, tableIdx);
          const rows = extractRowsFromTable(info, mappingByColIdx);
          const sig = rowSignature(rows);
          if (sig !== prevSig && rows.length > 0) {
            cleanup();
            resolve({ changed: true, rows, info });
          }
        }, 250);
      });

      function cleanup() {
        settled = true;
        clearTimeout(timer);
        clearTimeout(settleDebounce);
        obs.disconnect();
      }

      obs.observe(tableEl.parentElement || document.body, { childList: true, subtree: true, characterData: true });
      timer = setTimeout(() => {
        if (settled) return;
        cleanup();
        const info = pickBestTable(document, tableIdx);
        const rows = extractRowsFromTable(info, mappingByColIdx);
        const sig = rowSignature(rows);
        resolve({ changed: sig !== prevSig && rows.length > 0, rows, info });
      }, timeoutMs || 9000);
    });
  }

  async function fetchAllPages(opts) {
    stopRequested = false;
    const mapping = opts.mapping || {};
    const fetchAll = opts.fetchAllPages !== false;
    const maxPages = Math.max(1, Math.min(200, Number(opts.maxPages || 50)));
    const tableIdx = typeof opts.tableIndex === 'number' ? opts.tableIndex : -1;
    const customSelector = opts.paginationSelector || '';

    const chosen = pickBestTable(document, tableIdx);
    if (!chosen || !chosen.dataRows.length) {
      return { ok: false, error: 'Customer table with data rows was not found in the selected tab/frame.' };
    }

    const validMap = {};
    for (const [colIdx, target] of Object.entries(mapping)) {
      if (ALLOWED_FIELDS.includes(target) && !isSensitiveHeader(chosen.headers[Number(colIdx)])) {
        validMap[colIdx] = target;
      }
    }
    if (!Object.values(validMap).includes('external_user_id') && !Object.values(validMap).includes('name')) {
      return { ok: false, error: 'Map at least Username / User ID or Customer Name before fetching.' };
    }

    const collected = [];
    const seenRowKeys = new Set();
    const seenPageSigs = new Set();
    let pagesFetched = 0;
    let warning = '';

    function appendRows(pageRows) {
      let added = 0;
      for (const r of pageRows) {
        const key = String(r.external_user_id || r.name || '').toLowerCase().trim();
        if (!key || seenRowKeys.has(key)) continue;
        seenRowKeys.add(key);
        collected.push(r);
        added++;
      }
      return added;
    }

    const firstRows = extractRowsFromTable(chosen, validMap);
    const firstSig = rowSignature(firstRows);
    seenPageSigs.add(firstSig);
    appendRows(firstRows);
    pagesFetched = 1;

    try {
      chrome.runtime.sendMessage({ type: 'NB_FETCH_PROGRESS', page: pagesFetched, total: collected.length });
    } catch (_) {}

    if (fetchAll && maxPages > 1) {
      let currentPager = findPaginationControl(document, customSelector, window.location.href);

      if (currentPager.detected && !currentPager.disabled) {
        if (currentPager.mode === 'link' && currentPager.nextHref) {
          const visitedUrls = new Set([window.location.href]);
          let nextUrl = currentPager.nextHref;

          while (!stopRequested && nextUrl && pagesFetched < maxPages) {
            if (visitedUrls.has(nextUrl)) break;
            visitedUrls.add(nextUrl);

            await new Promise((r) => setTimeout(r, 300));
            if (stopRequested) break;

            let html = '';
            try {
              const resp = await fetch(nextUrl, { method: 'GET', credentials: 'same-origin' });
              if (!resp.ok) {
                warning = `Stopped at page ${pagesFetched + 1}: HTTP ${resp.status}.`;
                break;
              }
              html = await resp.text();
            } catch (err) {
              warning = `Stopped at page ${pagesFetched + 1}: ${err && err.message ? err.message : 'Network error'}.`;
              break;
            }

            const parsedDoc = new DOMParser().parseFromString(html, 'text/html');
            if (hasLoginOrCaptcha(parsedDoc) && !listTables(parsedDoc, false).some((t) => t.dataRows.length > 0)) {
              warning = 'Panel session expired or CAPTCHA appeared while reading next page. Partial rows kept.';
              break;
            }

            const nextTable = pickBestTable(parsedDoc, tableIdx);
            if (!nextTable) break;
            const pageRows = extractRowsFromTable(nextTable, validMap);
            const sig = rowSignature(pageRows);
            if (!pageRows.length || seenPageSigs.has(sig)) break;
            seenPageSigs.add(sig);

            appendRows(pageRows);
            pagesFetched++;

            try {
              chrome.runtime.sendMessage({ type: 'NB_FETCH_PROGRESS', page: pagesFetched, total: collected.length });
            } catch (_) {}

            const nextPager = findPaginationControl(parsedDoc, customSelector, nextUrl);
            nextUrl = (nextPager.detected && !nextPager.disabled && nextPager.nextHref) ? nextPager.nextHref : '';
          }
        } else if (currentPager.mode === 'dom_click' && currentPager.el) {
          let prevSig = firstSig;
          while (!stopRequested && pagesFetched < maxPages) {
            currentPager = findPaginationControl(document, customSelector, window.location.href);
            if (!currentPager.detected || currentPager.disabled || !currentPager.el || !isSafePaginationControl(currentPager.el)) {
              break;
            }

            const activeInfo = pickBestTable(document, tableIdx);
            const tableEl = (activeInfo && activeInfo.tbl) || chosen.tbl;
            const waitPromise = waitForTableUpdate(tableEl, prevSig, validMap, tableIdx, 9000);
            currentPager.el.click();

            const res = await waitPromise;
            if (hasLoginOrCaptcha(document) && !listTables(document, true).some((t) => t.dataRows.length > 0)) {
              warning = 'Login/CAPTCHA appeared during pagination. Stopped safely.';
              break;
            }
            if (!res.changed || !res.rows.length) {
              break;
            }
            const sig = rowSignature(res.rows);
            if (seenPageSigs.has(sig)) break;
            seenPageSigs.add(sig);
            prevSig = sig;

            appendRows(res.rows);
            pagesFetched++;

            try {
              chrome.runtime.sendMessage({ type: 'NB_FETCH_PROGRESS', page: pagesFetched, total: collected.length });
            } catch (_) {}

            await new Promise((r) => setTimeout(r, 250));
          }
        }
      }
    }

    return {
      ok: true,
      rows: collected,
      pagesFetched,
      stopped: stopRequested,
      warning,
      sourceUrl: window.location.origin + window.location.pathname,
      detectedHeaders: chosen.headers.filter((h) => !isSensitiveHeader(h))
    };
  }

  // Expose live references so extension reloads replace old implementations cleanly
  window.__ispNbInspect = inspectPage;
  window.__ispNbFetch = fetchAllPages;
  window.__ispNbStop = function () { stopRequested = true; return { ok: true }; };

  if (!window.__ispNbMsgRegistered) {
    window.__ispNbMsgRegistered = true;
    chrome.runtime.onMessage.addListener((msg, _sender, sendResponse) => {
      if (!msg || typeof msg !== 'object') return;
      if (msg.type === 'NB_INSPECT') {
        sendResponse(window.__ispNbInspect(msg.options || {}));
        return;
      }
      if (msg.type === 'NB_STOP') {
        sendResponse(window.__ispNbStop());
        return;
      }
      if (msg.type === 'NB_FETCH') {
        window.__ispNbFetch(msg.options || {})
          .then((res) => sendResponse(res))
          .catch((err) => sendResponse({ ok: false, error: err && err.message ? err.message : 'Unexpected fetch error.' }));
        return true;
      }
    });
  }
})();
