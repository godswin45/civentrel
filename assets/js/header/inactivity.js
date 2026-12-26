// Inactivity Countdown Timer (5 Minutes) with Session-Expired Prompt
let countdownInterval;
const INACTIVITY_LIMIT = 5 * 60 * 1000;
const HEARTBEAT_INTERVAL = 60 * 1000; // Refresh session at most once every 60s when active
const ACTIVITY_THROTTLE_MS = 5000;

let expiresAt = Date.now() + INACTIVITY_LIMIT;
let lastHeartbeatTime = Date.now();
let lastActivityResetAt = 0;
let isSessionTimedOut = false;
let isServerSessionExpired = false;
let isExtendingSession = false;

function getTreasuryBasePath() {
  return (typeof window.civentralBasePath !== 'undefined') ? window.civentralBasePath : '../';
}

function getSafeCurrentReturnPath() {
  const path = window.location.pathname || '';
  if (!path.startsWith('/') || path.startsWith('//') || /\/(login|logout)\.php$/i.test(path)) {
    return '';
  }
  return path + (window.location.search || '');
}

function isTimeoutModalOpen() {
  const modal = document.getElementById('sessionTimeoutModal');
  return Boolean(modal && !modal.classList.contains('hidden'));
}

function openSessionTimeoutModal(serverExpired = false) {
  const modal = document.getElementById('sessionTimeoutModal');
  if (!modal) return;

  isSessionTimedOut = true;
  if (serverExpired) {
    isServerSessionExpired = true;
  }

  const titleEl = document.getElementById('sessionTimeoutTitle');
  const msgEl = document.getElementById('sessionTimeoutMessage');
  const resumeBtn = document.getElementById('btnTimeoutResumeSession');
  const signInBtn = document.getElementById('btnTimeoutSignInAgain');
  const iconWrap = document.getElementById('sessionTimeoutIconWrap');
  const iconEl = document.getElementById('sessionTimeoutIcon');

  if (isServerSessionExpired) {
    if (titleEl) titleEl.textContent = 'Session Expired';
    if (msgEl) {
      msgEl.textContent = 'Your session has expired or is no longer authenticated. Please sign in again to continue where you left off.';
    }
    if (resumeBtn) resumeBtn.classList.add('hidden');
    if (signInBtn) {
      signInBtn.className = 'flex-1 px-4 py-2.5 bg-[#176B87] hover:bg-[#12556b] text-white font-bold text-xs rounded-xl text-center transition focus:outline-none cursor-pointer shadow-xs';
    }
    if (iconWrap) {
      iconWrap.className = 'flex items-center justify-center w-12 h-12 mx-auto bg-rose-100 dark:bg-rose-950/60 border border-rose-200 dark:border-rose-800/50 rounded-full mb-4';
    }
    if (iconEl) {
      iconEl.className = 'fa-solid fa-lock text-rose-600 dark:text-rose-400 text-xl';
    }
  } else {
    if (titleEl) titleEl.textContent = 'Session Timed Out';
    if (msgEl) {
      msgEl.textContent = 'Your session has been idle for 5 minutes. Stay signed in to keep working, or sign in again to re-authenticate.';
    }
    if (resumeBtn) resumeBtn.classList.remove('hidden');
    if (signInBtn) {
      signInBtn.className = 'flex-1 px-4 py-2.5 bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 font-bold text-xs rounded-xl text-center transition focus:outline-none cursor-pointer border border-slate-200 dark:border-slate-700';
    }
    if (iconWrap) {
      iconWrap.className = 'flex items-center justify-center w-12 h-12 mx-auto bg-amber-100 dark:bg-amber-950/60 border border-amber-200 dark:border-amber-800/50 rounded-full mb-4';
    }
    if (iconEl) {
      iconEl.className = 'fa-solid fa-hourglass-end text-amber-600 dark:text-amber-400 text-xl';
    }
  }

  if (modal.classList.contains('hidden')) {
    modal.classList.remove('hidden');
    setTimeout(() => {
      modal.classList.remove('opacity-0');
      const card = modal.querySelector('.transform');
      if (card) {
        card.classList.remove('scale-95');
        card.classList.add('scale-100');
      }
    }, 10);
  }
}

function closeSessionTimeoutModal() {
  const modal = document.getElementById('sessionTimeoutModal');
  if (!modal || modal.classList.contains('hidden')) return;
  modal.classList.add('opacity-0');
  const card = modal.querySelector('.transform');
  if (card) {
    card.classList.remove('scale-100');
    card.classList.add('scale-95');
  }
  setTimeout(() => {
    modal.classList.add('hidden');
  }, 200);
}

function redirectToTimeoutLogin() {
  if (countdownInterval) clearInterval(countdownInterval);
  const basePath = getTreasuryBasePath();
  const returnPath = getSafeCurrentReturnPath();
  const params = new URLSearchParams({ reason: 'timeout' });
  if (returnPath) {
    params.set('redirect', returnPath);
  }
  window.location.href = basePath + 'pages/logout.php?' + params.toString();
}

async function resumeSessionFromTimeout() {
  if (isExtendingSession) return;
  isExtendingSession = true;

  const resumeBtn = document.getElementById('btnTimeoutResumeSession');
  const originalText = resumeBtn ? resumeBtn.textContent : 'Stay Signed In';
  if (resumeBtn) {
    resumeBtn.disabled = true;
    resumeBtn.textContent = 'Extending...';
  }

  try {
    const basePath = getTreasuryBasePath();
    const res = await fetch(basePath + 'api/heartbeat.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    });
    if (res.status === 401) {
      openSessionTimeoutModal(true);
      return;
    }
    if (res.ok) {
      isSessionTimedOut = false;
      isServerSessionExpired = false;
      expiresAt = Date.now() + INACTIVITY_LIMIT;
      lastHeartbeatTime = Date.now();
      closeSessionTimeoutModal();
      updateCountdownDisplay();
      if (!countdownInterval) {
        countdownInterval = setInterval(updateCountdownDisplay, 1000);
      }
      return;
    }
  } catch (_) {
    // Keep modal open on transient network failure
  } finally {
    isExtendingSession = false;
    if (resumeBtn) {
      resumeBtn.disabled = false;
      resumeBtn.textContent = originalText;
    }
  }
}

function updateCountdownDisplay() {
  if (isSessionTimedOut) {
    const countdownEl = document.getElementById('inactivityCountdown');
    if (countdownEl) {
      countdownEl.textContent = '00:00';
      countdownEl.classList.add('text-rose-500');
    }
    openSessionTimeoutModal(isServerSessionExpired);
    return;
  }

  const remaining = Math.max(0, expiresAt - Date.now());
  const secondsLeft = Math.ceil(remaining / 1000);
  const minutes = Math.floor(secondsLeft / 60);
  const seconds = secondsLeft % 60;

  const displayStr = `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
  const countdownEl = document.getElementById('inactivityCountdown');

  if (countdownEl) {
    countdownEl.textContent = displayStr;
    if (secondsLeft <= 60) {
      countdownEl.classList.add('text-rose-500');
    } else {
      countdownEl.classList.remove('text-rose-500');
    }
  }

  if (remaining <= 0) {
    if (countdownInterval) {
      clearInterval(countdownInterval);
      countdownInterval = null;
    }
    openSessionTimeoutModal(false);
  }
}

function sendHeartbeat() {
  const basePath = getTreasuryBasePath();
  fetch(basePath + 'api/heartbeat.php', {
    credentials: 'same-origin',
    headers: { 'Accept': 'application/json' }
  })
    .then(r => {
      if (r.status === 401) {
        if (countdownInterval) {
          clearInterval(countdownInterval);
          countdownInterval = null;
        }
        openSessionTimeoutModal(true);
      }
    })
    .catch(() => {});
}

function resetInactivityTimer() {
  if (isSessionTimedOut || isTimeoutModalOpen()) {
    return;
  }
  const now = Date.now();
  if (now >= expiresAt) {
    updateCountdownDisplay();
    return;
  }
  if (now - lastActivityResetAt < ACTIVITY_THROTTLE_MS) {
    return;
  }
  lastActivityResetAt = now;
  expiresAt = now + INACTIVITY_LIMIT;
  updateCountdownDisplay();

  // If user is active and 60 seconds have elapsed since last server sync, refresh PHP session
  if (now - lastHeartbeatTime >= HEARTBEAT_INTERVAL) {
    lastHeartbeatTime = now;
    sendHeartbeat();
  }
}

// Re-evaluate wall-clock expiration when tab regains focus/visibility
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') {
    updateCountdownDisplay();
  }
});
window.addEventListener('focus', updateCountdownDisplay);

// Global fetch 401 watcher: prompt user instead of silent landing-page redirect
(function installFetch401Watcher() {
  if (typeof window.fetch !== 'function' || window.__treasuryFetch401Installed) return;
  window.__treasuryFetch401Installed = true;
  const nativeFetch = window.fetch.bind(window);
  window.fetch = async function (...args) {
    const response = await nativeFetch(...args);
    try {
      const reqUrl = typeof args[0] === 'string' ? args[0] : (args[0] && args[0].url) || '';
      const isAuthEndpoint = /(^|\/)(login|logout|api\/employee\/login|api\/employee\/verify-otp|api\/citizen\/)/i.test(reqUrl);
      if (response.status === 401 && !isAuthEndpoint) {
        openSessionTimeoutModal(true);
      }
    } catch (_) {}
    return response;
  };
})();

window.resumeSessionFromTimeout = resumeSessionFromTimeout;
window.redirectToTimeoutLogin = redirectToTimeoutLogin;
