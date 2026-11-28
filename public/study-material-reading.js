import * as pdfjsLib from './assets/vendor/pdfjs/pdf.min.mjs';

(function () {
  const config = window.studyMaterial;
  if (!config) return;

  const stage = document.getElementById('pdf-reader-stage');
  const pageList = document.getElementById('pdf-reader-pages-list');
  const loading = document.getElementById('pdf-reader-loading');
  const errorPanel = document.getElementById('pdf-reader-error');
  const errorMessage = document.getElementById('pdf-reader-error-message');
  const notice = document.getElementById('pdf-reader-notice');
  const readerStatus = document.getElementById('pdf-reader-status');
  const pageInput = document.getElementById('pdf-current-page');
  const totalPages = document.getElementById('pdf-total-pages');
  const zoomLabel = document.getElementById('pdf-zoom-label');
  const sessionTime = document.getElementById('pdf-session-time');
  const materialTime = document.getElementById('pdf-material-time');
  const todayTime = document.getElementById('pdf-today-time');
  const allTime = document.getElementById('pdf-all-time');
  const sessionCount = document.getElementById('pdf-session-count');
  const lastAccessed = document.getElementById('pdf-last-accessed');
  const records = [];
  const pageCache = new Map();
  const tabId = createEventKey();
  const fallbackLockKey = 'fees-study-material-reader-active';
  const sessionChannel = typeof BroadcastChannel === 'function'
    ? new BroadcastChannel('fees-study-material-reader')
    : null;

  let documentHandle = null;
  let pageObserver = null;
  let zoom = 1;
  let currentPage = 1;
  let sessionToken = null;
  let sessionId = null;
  let serverMetrics = {
    session_seconds: 0,
    total_seconds: 0,
    today_seconds: 0,
    all_materials_seconds: 0,
    session_count: 0,
    last_accessed: null,
  };
  let owner = false;
  let ownerTimer = null;
  let displayTimer = null;
  let fallbackLeaseTimer = null;
  let retryStartTimer = null;
  let releaseLock = null;
  let acquiring = false;
  let startRequest = null;
  let heartbeatRequest = null;
  let pendingHeartbeat = null;
  let explicitExit = false;

  pdfjsLib.GlobalWorkerOptions.workerSrc = config.workerUrl;

  function formatDuration(seconds) {
    const total = Math.max(0, Math.floor(Number(seconds) || 0));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const remaining = total % 60;
    return [hours, minutes, remaining].map(value => String(value).padStart(2, '0')).join(':');
  }

  function schedulePageRender(record) {
    if (record.renderTask) record.renderTask.cancel();
    if (record.rendering) {
      record.rendering.then(function () {
        if (record.canvas) renderPage(record);
      });
      return;
    }
    renderPage(record);
  }

  function setNotice(message, state) {
    notice.textContent = message;
    notice.dataset.state = state || 'info';
    notice.hidden = !message;
  }

  function applySummary(result) {
    serverMetrics = {
      session_seconds: Number(result.session_seconds) || 0,
      total_seconds: Number(result.total_seconds) || 0,
      today_seconds: Number(result.today_seconds) || 0,
      all_materials_seconds: Number(result.all_materials_seconds) || 0,
      session_count: Number(result.session_count) || 0,
      last_accessed: result.last_accessed || null,
      receivedAt: performance.now(),
    };
    sessionCount.textContent = String(serverMetrics.session_count);
    if (serverMetrics.last_accessed) {
      const timestamp = String(serverMetrics.last_accessed).replace(' ', 'T');
      const date = new Date(timestamp);
      lastAccessed.textContent = Number.isNaN(date.getTime()) ? '—' : date.toLocaleString();
    } else {
      lastAccessed.textContent = '—';
    }
    updateTimers();
  }

  function updateTimers() {
    const liveSeconds = owner ? Math.floor((performance.now() - serverMetrics.receivedAt) / 1000) : 0;
    sessionTime.textContent = formatDuration(serverMetrics.session_seconds + liveSeconds);
    materialTime.textContent = formatDuration(serverMetrics.total_seconds + liveSeconds);
    todayTime.textContent = formatDuration(serverMetrics.today_seconds + liveSeconds);
    allTime.textContent = formatDuration(serverMetrics.all_materials_seconds + liveSeconds);
  }

  async function trackingRequest(action, extra, keepalive) {
    const response = await fetch(config.trackingUrl, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      keepalive: Boolean(keepalive),
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({
        csrf_token: config.csrfToken,
        action,
        material_id: config.id,
        session_token: sessionToken,
      }, extra || {})),
    });
    if (response.redirected) {
      const requestError = new Error('Student access is no longer available.');
      requestError.status = 403;
      throw requestError;
    }
    let result;
    try {
      result = await response.json();
    } catch {
      const requestError = new Error('The reading-time service returned an invalid response.');
      requestError.status = response.status;
      throw requestError;
    }
    if (!response.ok || !result.ok) {
      const requestError = new Error(result.error || 'Reading time could not be updated.');
      requestError.status = response.status;
      throw requestError;
    }
    return result;
  }

  function createEventKey() {
    if (typeof crypto !== 'undefined' && crypto.getRandomValues) {
      const bytes = crypto.getRandomValues(new Uint8Array(32));
      return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    }
    if (typeof crypto !== 'undefined' && crypto.randomUUID) {
      return (crypto.randomUUID() + crypto.randomUUID()).replace(/-/g, '');
    }
    return Array.from({ length: 64 }, () => Math.floor(Math.random() * 16).toString(16)).join('');
  }

  async function startSession() {
    if (startRequest || sessionToken) return startRequest;
    startRequest = (async function () {
      try {
        const result = await trackingRequest('start');
        sessionToken = result.session_token;
        sessionId = Number(result.session_id);
        serverMetrics.receivedAt = performance.now();
        applySummary(result);
        if (sessionChannel) sessionChannel.postMessage({ type: 'active-session', session_id: sessionId });
        readerStatus.textContent = 'Ready · ' + totalPages.textContent + ' pages';
        clearInterval(retryStartTimer);
        retryStartTimer = null;
        setNotice('', '');
        await tryAcquireReaderLock();
      } catch (requestError) {
        setNotice('Reading-time tracking is unavailable. The PDF remains open; reconnect to resume tracking.', 'error');
        if (!retryStartTimer) {
          retryStartTimer = setInterval(function () {
            if (navigator.onLine) {
              startRequest = null;
              startSession();
            }
          }, 15000);
        }
      } finally {
        startRequest = null;
      }
    })();
    return startRequest;
  }

  function canTrack() {
    return document.visibilityState === 'visible' && document.hasFocus();
  }

  function setOwner(value) {
    owner = value;
    if (owner) {
      serverMetrics.receivedAt = performance.now();
      readerStatus.textContent = 'Reading timer active';
      displayTimer = setInterval(updateTimers, 1000);
    } else {
      clearInterval(displayTimer);
      displayTimer = null;
      if (readerStatus.textContent === 'Reading timer active') {
        readerStatus.textContent = 'Reading timer paused';
      }
      updateTimers();
    }
  }

  function stopOwnerTracking() {
    clearInterval(ownerTimer);
    ownerTimer = null;
    setOwner(false);
    if (navigator.locks && typeof navigator.locks.request === 'function') {
      if (releaseLock) releaseLock();
    } else {
      releaseFallbackLease();
    }
  }

  async function resumeSession() {
    const result = await trackingRequest('resume');
    sessionToken = result.session_token;
    sessionId = Number(result.session_id);
    applySummary(result);
    if (sessionChannel) sessionChannel.postMessage({ type: 'active-session', session_id: sessionId });
    setNotice('Reading tracking resumed. Time during the inactive gap was not counted.', 'info');
  }

  function createHeartbeatPayload() {
    return {
      event_key: createEventKey(),
      page: currentPage,
      page_count: records.length || null,
    };
  }

  async function sendHeartbeat(keepalive) {
    if (!sessionToken || !owner) return false;
    if (heartbeatRequest) return heartbeatRequest;
    if (!pendingHeartbeat) pendingHeartbeat = createHeartbeatPayload();
    heartbeatRequest = (async function () {
      try {
        const result = await trackingRequest('heartbeat', pendingHeartbeat, keepalive);
        pendingHeartbeat = null;
        serverMetrics.receivedAt = performance.now();
        applySummary(result);
        if (result.gap_expired) {
          setNotice('A connection or idle gap exceeded 35 seconds and was not counted.', 'error');
        } else if (navigator.onLine) {
          setNotice('', '');
        }
        return true;
      } catch (requestError) {
        if (requestError.status === 400
          && requestError.message === 'The reading session is invalid or expired.'
          && !keepalive
          && canTrack()) {
          try {
            await resumeSession();
            return false;
          } catch (resumeError) {
            requestError = resumeError;
          }
        }
        if (requestError.status === 409) {
          setNotice(requestError.message, 'error');
          stopOwnerTracking();
          return false;
        }
        if (requestError.status === 403 || requestError.status === 400) {
          const message = requestError.status === 403
            ? (requestError.message === 'Invalid request token.'
              ? 'The reader security token is no longer valid. Reload the PDF to continue tracking.'
              : 'Student access is no longer available. Reload the page and sign in again if prompted.')
            : requestError.message;
          setNotice(message || 'Reading-time tracking could not continue. Reload the PDF to resume.', 'error');
          stopOwnerTracking();
          return false;
        }
        setNotice('Connection interrupted. Retrying; time during gaps over 35 seconds is not counted.', 'error');
        return false;
      } finally {
        heartbeatRequest = null;
      }
    })();
    return heartbeatRequest;
  }

  async function runAsReaderOwner() {
    let unlock;
    const lockReleased = new Promise(resolve => {
      unlock = resolve;
    });
    releaseLock = unlock;
    setOwner(true);
    await sendHeartbeat(false);
    if (owner) ownerTimer = setInterval(function () { sendHeartbeat(false); }, 30000);
    await lockReleased;
    clearInterval(ownerTimer);
    ownerTimer = null;
    releaseLock = null;
    setOwner(false);
  }

  async function tryAcquireReaderLock() {
    if (!sessionToken || !canTrack() || owner || acquiring) return;
    acquiring = true;
    if (navigator.locks && typeof navigator.locks.request === 'function') {
      try {
        await navigator.locks.request('fees-study-material-reader-active', { ifAvailable: true }, async function (lock) {
          if (!lock || !canTrack()) {
            setNotice('Reading-time tracking is active in another tab. This tab is paused.', 'info');
            return;
          }
          await runAsReaderOwner();
        });
      } catch (lockError) {
        setNotice('This browser could not coordinate reading across tabs. Reading time is paused.', 'error');
      } finally {
        acquiring = false;
      }
    } else {
      const lease = acquireFallbackLease();
      if (!lease) {
        setNotice('Reading-time tracking is active in another tab. This tab is paused.', 'info');
        acquiring = false;
        setTimeout(tryAcquireReaderLock, 2500);
        return;
      }
      fallbackLeaseTimer = setInterval(function () {
        try {
          const current = JSON.parse(localStorage.getItem(fallbackLockKey) || 'null');
          if (!current || current.owner !== tabId) {
            clearInterval(fallbackLeaseTimer);
            fallbackLeaseTimer = null;
            if (owner) {
              clearInterval(ownerTimer);
              ownerTimer = null;
              setOwner(false);
              if (canTrack()) setTimeout(tryAcquireReaderLock, 1500);
            }
            return;
          }
          current.expires = Date.now() + 45000;
          localStorage.setItem(fallbackLockKey, JSON.stringify(current));
        } catch (lockError) {
          setNotice('The reading lock could not be renewed.', 'error');
        }
      }, 10000);
      setOwner(true);
      await sendHeartbeat(false);
      if (owner) ownerTimer = setInterval(function () { sendHeartbeat(false); }, 30000);
      acquiring = false;
      return;
    }
    if (canTrack() && !owner) {
      setTimeout(tryAcquireReaderLock, 2500);
    }
  }

  function acquireFallbackLease() {
    try {
      const current = JSON.parse(localStorage.getItem(fallbackLockKey) || 'null');
      if (current && current.owner !== tabId && current.expires > Date.now()) return false;
      localStorage.setItem(fallbackLockKey, JSON.stringify({ owner: tabId, expires: Date.now() + 45000 }));
      const confirmed = JSON.parse(localStorage.getItem(fallbackLockKey) || 'null');
      return Boolean(confirmed && confirmed.owner === tabId);
    } catch (lockError) {
      return false;
    }
  }

  function releaseFallbackLease() {
    clearInterval(fallbackLeaseTimer);
    fallbackLeaseTimer = null;
    try {
      const current = JSON.parse(localStorage.getItem(fallbackLockKey) || 'null');
      if (current && current.owner === tabId) localStorage.removeItem(fallbackLockKey);
    } catch (lockError) {
      setNotice('The reading lock could not be released cleanly.', 'error');
    }
  }

  async function releaseReaderLock(flush) {
    if (owner && flush) await sendHeartbeat(true);
    if (navigator.locks && typeof navigator.locks.request === 'function') {
      if (releaseLock) releaseLock();
    } else {
      releaseFallbackLease();
      if (owner) {
        clearInterval(ownerTimer);
        ownerTimer = null;
        setOwner(false);
      }
    }
  }

  function sendFinalHeartbeat() {
    if (explicitExit || !owner || !sessionToken || !navigator.sendBeacon) return;
    if (!pendingHeartbeat) pendingHeartbeat = createHeartbeatPayload();
    const payload = Object.assign({
      csrf_token: config.csrfToken,
      action: 'heartbeat',
      material_id: config.id,
      session_token: sessionToken,
    }, pendingHeartbeat);
    navigator.sendBeacon(
      config.trackingUrl,
      new Blob([JSON.stringify(payload)], { type: 'application/json' })
    );
    if (!navigator.locks || typeof navigator.locks.request !== 'function') {
      releaseFallbackLease();
    }
  }

  function setCurrentPage(pageNumber) {
    const page = Math.max(1, Math.min(records.length || 1, pageNumber));
    currentPage = page;
    pageInput.value = String(page);
    document.getElementById('pdf-page-previous').disabled = page <= 1;
    document.getElementById('pdf-page-next').disabled = page >= records.length;
  }

  function updateVisiblePage() {
    const stageRect = stage.getBoundingClientRect();
    const stageMiddle = stageRect.top + stageRect.height / 2;
    let nearest = null;
    let nearestDistance = Infinity;
    records.forEach(function (record) {
      const rect = record.container.getBoundingClientRect();
      if (rect.bottom <= stageRect.top || rect.top >= stageRect.bottom) return;
      const distance = Math.abs((rect.top + rect.bottom) / 2 - stageMiddle);
      if (distance < nearestDistance) {
        nearestDistance = distance;
        nearest = record.pageNumber;
      }
    });
    if (nearest !== null) setCurrentPage(nearest);
  }

  async function renderPage(record) {
    if (record.rendering) return record.rendering;
    record.rendering = (async function () {
      const page = pageCache.has(record.pageNumber)
        ? pageCache.get(record.pageNumber)
        : await documentHandle.getPage(record.pageNumber);
      pageCache.set(record.pageNumber, page);
      const base = page.getViewport({ scale: 1 });
      const availableWidth = Math.max(240, Math.min(850, stage.clientWidth - 32));
      const scale = Math.max(.25, availableWidth / base.width) * zoom;
      const viewport = page.getViewport({ scale });
      const pixelRatio = Math.min(window.devicePixelRatio || 1, 2);
      const canvas = record.canvas || document.createElement('canvas');
      const context = canvas.getContext('2d', { alpha: false });
      if (!context) throw new Error('Canvas rendering is unavailable in this browser.');

      if (record.renderTask) {
        record.renderTask.cancel();
        record.renderTask = null;
      }
      canvas.width = Math.ceil(viewport.width * pixelRatio);
      canvas.height = Math.ceil(viewport.height * pixelRatio);
      canvas.style.width = Math.ceil(viewport.width) + 'px';
      canvas.style.height = Math.ceil(viewport.height) + 'px';
      record.container.style.width = Math.ceil(viewport.width) + 'px';
      record.container.style.height = Math.ceil(viewport.height) + 'px';
      record.container.style.aspectRatio = base.width + ' / ' + base.height;
      if (canvas.parentElement !== record.container) record.container.appendChild(canvas);
      record.canvas = canvas;
      const task = page.render({
        canvasContext: context,
        viewport,
        transform: pixelRatio === 1 ? null : [pixelRatio, 0, 0, pixelRatio, 0, 0],
      });
      record.renderTask = task;
      try {
        await task.promise;
        record.container.querySelector('.pdf-reader-page-placeholder')?.remove();
      } finally {
        if (record.renderTask === task) record.renderTask = null;
      }
    })().catch(function (renderError) {
      if (renderError && renderError.name !== 'RenderingCancelledException') {
        setNotice('A PDF page could not be rendered. Try reducing zoom or reload the document.', 'error');
      }
    }).finally(function () {
      record.rendering = null;
    });
    return record.rendering;
  }

  function releasePage(record) {
    if (!record.canvas || record.rendering) return;
    record.canvas.width = 0;
    record.canvas.height = 0;
    record.canvas.remove();
    record.canvas = null;
    record.container.style.width = '';
    record.container.style.height = '';
    const placeholder = document.createElement('span');
    placeholder.className = 'pdf-reader-page-placeholder';
    placeholder.textContent = 'Page ' + record.pageNumber;
    record.container.appendChild(placeholder);
  }

  async function loadPdf() {
    loading.hidden = false;
    errorPanel.hidden = true;
    if (pageObserver) pageObserver.disconnect();
    document.getElementById('pdf-page-previous').disabled = true;
    document.getElementById('pdf-page-next').disabled = true;
    pageInput.disabled = true;
    document.getElementById('pdf-zoom-out').disabled = true;
    document.getElementById('pdf-zoom-in').disabled = true;
    pageList.replaceChildren();
    records.length = 0;
    pageCache.clear();
    try {
      if (documentHandle) {
        await documentHandle.destroy();
        documentHandle = null;
      }
      const loadingTask = pdfjsLib.getDocument({
        url: config.fileUrl,
        withCredentials: true,
        cMapUrl: config.cMapUrl,
        cMapPacked: true,
        standardFontDataUrl: config.standardFontDataUrl,
        wasmUrl: config.wasmUrl,
      });
      documentHandle = await loadingTask.promise;
      totalPages.textContent = String(documentHandle.numPages);
      pageInput.max = String(documentHandle.numPages);
      pageInput.disabled = false;
      document.getElementById('pdf-page-previous').disabled = false;
      document.getElementById('pdf-page-next').disabled = false;
      document.getElementById('pdf-zoom-out').disabled = false;
      document.getElementById('pdf-zoom-in').disabled = false;
      for (let pageNumber = 1; pageNumber <= documentHandle.numPages; pageNumber++) {
        const container = document.createElement('div');
        container.className = 'pdf-reader-page';
        container.dataset.pageNumber = String(pageNumber);
        const placeholder = document.createElement('span');
        placeholder.className = 'pdf-reader-page-placeholder';
        placeholder.textContent = 'Page ' + pageNumber;
        container.appendChild(placeholder);
        pageList.appendChild(container);
        records.push({ pageNumber, container, canvas: null, rendering: null, renderTask: null });
      }
      if (pageObserver) pageObserver.disconnect();
      pageObserver = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          const record = records[Number(entry.target.dataset.pageNumber) - 1];
          if (!record) return;
          if (entry.isIntersecting) {
            renderPage(record);
          } else {
            const stageRect = stage.getBoundingClientRect();
            const rect = record.container.getBoundingClientRect();
            if (rect.bottom < stageRect.top - stageRect.height * 2
                || rect.top > stageRect.bottom + stageRect.height * 2) {
              releasePage(record);
            }
          }
        });
        updateVisiblePage();
      }, { root: stage, rootMargin: '900px 0px', threshold: [0, .25, .6] });
      records.forEach(record => pageObserver.observe(record.container));
      setCurrentPage(1);
      readerStatus.textContent = 'Ready · ' + documentHandle.numPages + ' pages';
      loading.hidden = true;
      startSession();
    } catch (loadError) {
      loading.hidden = true;
      errorMessage.textContent = loadError && loadError.message
        ? loadError.message
        : 'Check your connection and try again.';
      errorPanel.hidden = false;
      readerStatus.textContent = 'PDF unavailable';
    }
  }

  function scrollToPage(pageNumber) {
    const target = records[Math.max(1, Math.min(records.length, pageNumber)) - 1];
    if (!target) return;
    setCurrentPage(target.pageNumber);
    target.container.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function changeZoom(amount) {
    zoom = Math.max(.5, Math.min(2.5, Math.round((zoom + amount) * 100) / 100));
    zoomLabel.textContent = zoom === 1 ? 'Fit' : Math.round(zoom * 100) + '%';
    records.forEach(function (record) {
      const rect = record.container.getBoundingClientRect();
      const stageRect = stage.getBoundingClientRect();
      const nearby = rect.bottom >= stageRect.top - stageRect.height
        && rect.top <= stageRect.bottom + stageRect.height;
      if (record.canvas && nearby) {
        schedulePageRender(record);
      } else if (record.canvas) {
        releasePage(record);
      }
    });
  }

  document.getElementById('pdf-page-previous').addEventListener('click', function () {
    scrollToPage(currentPage - 1);
  });
  document.getElementById('pdf-page-next').addEventListener('click', function () {
    scrollToPage(currentPage + 1);
  });
  pageInput.addEventListener('change', function () {
    const page = Number.parseInt(pageInput.value, 10);
    if (!Number.isFinite(page)) {
      pageInput.value = String(currentPage);
      return;
    }
    scrollToPage(page);
  });
  document.getElementById('pdf-zoom-out').addEventListener('click', function () { changeZoom(-.1); });
  document.getElementById('pdf-zoom-in').addEventListener('click', function () { changeZoom(.1); });
  document.getElementById('pdf-fullscreen').addEventListener('click', async function () {
    try {
      if (document.fullscreenElement) {
        await document.exitFullscreen();
      } else {
        await document.getElementById('pdf-reader').requestFullscreen();
      }
    } catch (fullscreenError) {
      setNotice('Fullscreen is unavailable in this browser.', 'error');
    }
  });
  document.addEventListener('fullscreenchange', function () {
    const button = document.getElementById('pdf-fullscreen');
    const isFullscreen = Boolean(document.fullscreenElement);
    button.setAttribute('aria-label', isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen');
    button.title = isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen';
    button.querySelector('i').className = isFullscreen ? 'bi bi-fullscreen-exit' : 'bi bi-fullscreen';
  });
  document.getElementById('pdf-reader-retry').addEventListener('click', loadPdf);
  document.getElementById('pdf-reader-stage').addEventListener('scroll', updateVisiblePage, { passive: true });
  document.querySelector('.pdf-reader-back').addEventListener('click', async function (event) {
    if (!owner || !sessionToken) return;
    event.preventDefault();
    const backUrl = event.currentTarget.href;
    explicitExit = true;
    try {
      await trackingRequest('stop');
    } catch (stopError) {
      setNotice('The reader is closing. Any unconfirmed time may not be saved.', 'error');
    }
    await releaseReaderLock(false);
    window.location.assign(backUrl);
  });

  if (sessionChannel) {
    sessionChannel.addEventListener('message', function (event) {
      if (event.data
          && event.data.type === 'active-session'
          && Number(event.data.session_id) !== sessionId) {
        releaseReaderLock(false);
      }
    });
  }

  document.addEventListener('visibilitychange', function () {
    if (canTrack()) {
      tryAcquireReaderLock();
    } else {
      releaseReaderLock(true);
    }
  });
  window.addEventListener('blur', function () { releaseReaderLock(true); });
  window.addEventListener('focus', tryAcquireReaderLock);
  window.addEventListener('online', function () {
    if (owner) sendHeartbeat(false);
    else if (!sessionToken) startSession();
  });
  window.addEventListener('offline', function () {
    setNotice('Offline. Reading time will resume when the connection returns.', 'error');
  });
  window.addEventListener('pagehide', sendFinalHeartbeat);
  window.addEventListener('resize', function () {
    records.forEach(function (record) {
      if (!record.canvas) return;
      const rect = record.container.getBoundingClientRect();
      const stageRect = stage.getBoundingClientRect();
      if (rect.bottom >= stageRect.top - stageRect.height
          && rect.top <= stageRect.bottom + stageRect.height) {
        schedulePageRender(record);
      }
    });
  });

  loadPdf();
})();
