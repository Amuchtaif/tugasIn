/**
 * TugasIn - Root Access Verification Gate (PIN / Password)
 * Handles session verification, first-time setup, PIN boxes, numpad,
 * brute-force lockout countdown, theme toggle, and clean lock/unlock transitions.
 */

class AuthGate {
  constructor() {
    this.root = document.getElementById('auth-gate');
    this.isLocked = true;
    this.isSubmitting = false;
    this.status = {
      configured: false,
      enabled: true,
      authenticated: false,
      mode: 'pin',
      pin_length: 6,
      from_env: false,
      active_devices: 0,
      locked: false,
      retry_after: 0,
      remaining_attempts: 5
    };
    this.setupMode = 'pin';
    this.setupPinLength = 6;
    this.showPin = false;
    this.showNumpad = this.isTouchOrMobile();
    this.countdownTimer = null;
    this.globalKeyBound = false;

    this.initPromise = null;
    this.resolveReady = null;
  }

  isTouchOrMobile() {
    return Boolean(window.matchMedia && window.matchMedia('(pointer: coarse), (max-width: 640px)').matches);
  }

  init() {
    if (this.initPromise) return this.initPromise;
    this.syncThemeButton();
    this.bindGlobalPinKeyboard();
    this.initPromise = new Promise((resolve) => {
      this.resolveReady = resolve;
      this.checkStatus();
    });
    return this.initPromise;
  }

  getCurrentTheme() {
    return document.documentElement.getAttribute('data-theme') || localStorage.getItem('tugasin_theme') || 'light';
  }

  toggleTheme() {
    const next = this.getCurrentTheme() === 'dark' ? 'light' : 'dark';
    const root = document.documentElement;
    root.classList.add('theme-swap-atomic');
    root.setAttribute('data-theme', next);
    root.style.colorScheme = next;
    try { localStorage.setItem('tugasin_theme', next); } catch (e) {}
    const metaTheme = document.querySelector('meta[name="theme-color"]');
    if (metaTheme) metaTheme.setAttribute('content', next === 'dark' ? '#17191C' : '#FFFFFF');
    this.syncThemeButton();
    // Keep app top-bar theme icon in sync if present
    const appIcon = document.getElementById('theme-toggle-icon');
    const appBtn = document.getElementById('theme-toggle-btn');
    if (appIcon) appIcon.innerHTML = `<i class="fa-solid ${next === 'dark' ? 'fa-sun' : 'fa-moon'}"></i>`;
    if (appBtn) appBtn.title = next === 'dark' ? 'Beralih ke Mode Terang (Glassline)' : 'Beralih ke Mode Gelap (Graphite)';
    void root.offsetHeight;
    requestAnimationFrame(() => {
      requestAnimationFrame(() => {
        root.classList.remove('theme-swap-atomic');
      });
    });
  }

  syncThemeButton() {
    const btn = document.getElementById('auth-theme-toggle-btn');
    const icon = document.getElementById('auth-theme-toggle-icon');
    const isDark = this.getCurrentTheme() === 'dark';
    if (icon) icon.className = isDark ? 'fa-solid fa-sun' : 'fa-solid fa-moon';
    if (btn) btn.title = isDark ? 'Beralih ke Mode Terang (Glassline)' : 'Beralih ke Mode Gelap (Graphite)';
  }

  async checkStatus() {
    this.clearCountdown();
    this.renderLoading('Memeriksa keamanan sesi...');

    try {
      const res = await fetch('api.php?action=auth_status', {
        cache: 'no-store',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });

      const text = await res.text();
      let data = null;
      try {
        data = JSON.parse(text);
      } catch (e) {
        const snippet = text.replace(/<[^>]*>?/gm, '').trim().slice(0, 180);
        throw new Error(snippet || `Respon server bukan format JSON (HTTP ${res.status}).`);
      }

      if (!data || !data.ok) {
        const msg = data && data.hint ? `${data.error}\n${data.hint}` : ((data && data.error) || 'Gagal memeriksa status verifikasi.');
        throw new Error(msg);
      }

      this.status = { ...this.status, ...data };
      this.updateAppLockButtonVisibility();

      if (data.authenticated) {
        this.unlock(false);
        return;
      }

      if (!data.configured) {
        this.renderSetup();
      } else {
        this.renderVerify();
        if (data.locked && data.retry_after > 0) {
          this.startCountdown(data.retry_after);
        }
      }
    } catch (e) {
      this.renderError(e.message || 'Tidak dapat terhubung ke server.');
    }
  }

  unlock(animate = true) {
    this.clearCountdown();
    this.isLocked = false;
    this.updateAppLockButtonVisibility();

    const finish = () => {
      document.documentElement.classList.remove('auth-locked');
      if (this.root) this.root.classList.remove('auth-unlocking');
      if (this.resolveReady) {
        const cb = this.resolveReady;
        this.resolveReady = null;
        cb(true);
      }
      // If app already exists and needs fresh data after re-lock
      if (window.store && !window.store.dbConnected && typeof window.store.fetchFromBackend === 'function') {
        window.store.fetchFromBackend();
      }
    };

    if (animate && this.root) {
      this.root.classList.add('auth-unlocking');
      setTimeout(finish, 210);
    } else {
      finish();
    }
  }

  async lock(callServerLogout = true) {
    this.clearCountdown();
    this.isLocked = true;
    document.documentElement.classList.add('auth-locked');
    this.syncThemeButton();

    if (callServerLogout) {
      this.renderLoading('Mengunci TugasIn...');
      try {
        await fetch('api.php?action=auth_logout', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({})
        });
      } catch (e) {}
    }

    // Clear sensitive in-memory state when locked
    if (window.store && typeof window.store.resetInMemoryState === 'function') {
      window.store.resetInMemoryState();
    }

    await this.checkStatus();
  }

  updateAppLockButtonVisibility() {
    const topBtn = document.getElementById('lock-app-btn');
    const sideBtn = document.getElementById('sidebar-lock-btn');
    const visible = Boolean(this.status && this.status.configured && this.status.enabled);
    if (topBtn) topBtn.style.display = visible ? '' : 'none';
    if (sideBtn) sideBtn.style.display = visible ? '' : 'none';
  }

  escapeHtml(str) {
    if (str == null || str === '') return '';
    return String(str).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
  }

  renderLoading(label = 'Memuat...') {
    if (!this.root) return;
    this.root.innerHTML = `
      <div class="auth-topbar">
        <button type="button" id="auth-theme-toggle-btn" class="btn btn-secondary btn-icon" onclick="window.authGate.toggleTheme()" aria-label="Ganti Tema">
          <i id="auth-theme-toggle-icon" class="fa-solid ${this.getCurrentTheme() === 'dark' ? 'fa-sun' : 'fa-moon'}"></i>
        </button>
      </div>
      <div class="auth-shell">
        <div class="auth-card">
          <div class="auth-loading-state">
            <div class="auth-spinner"></div>
            <div class="mono-label">${this.escapeHtml(label)}</div>
          </div>
        </div>
      </div>
    `;
  }

  renderError(message) {
    if (!this.root) return;
    this.root.innerHTML = `
      <div class="auth-topbar">
        <button type="button" id="auth-theme-toggle-btn" class="btn btn-secondary btn-icon" onclick="window.authGate.toggleTheme()" aria-label="Ganti Tema">
          <i id="auth-theme-toggle-icon" class="fa-solid ${this.getCurrentTheme() === 'dark' ? 'fa-sun' : 'fa-moon'}"></i>
        </button>
      </div>
      <div class="auth-shell">
        <div class="auth-card">
          <div class="auth-header">
            <div class="auth-brand-mark-wrap">
              <span>T</span>
              <span class="auth-lock-badge" style="background: var(--color-danger);"><i class="fa-solid fa-exclamation"></i></span>
            </div>
            <h1 class="auth-title">Koneksi Server Bermasalah</h1>
            <p class="auth-subtitle">Tidak dapat memuat status keamanan TugasIn dari server database.</p>
          </div>
          <div class="auth-alert is-error">
            <i class="fa-solid fa-circle-exclamation"></i>
            <div style="white-space: pre-line; word-break: break-word;">${this.escapeHtml(message)}</div>
          </div>
          <button type="button" class="btn btn-primary auth-submit-btn" onclick="window.authGate.checkStatus()">
            <i class="fa-solid fa-rotate"></i> Coba Hubungkan Lagi
          </button>
        </div>
      </div>
    `;
  }

  renderVerify() {
    if (!this.root) return;
    const isPin = this.status.mode !== 'password';
    const pinLen = this.status.pin_length || 6;

    const inputHtml = isPin
      ? `
        <div class="auth-pin-boxes len-${pinLen}" id="auth-pin-boxes" role="group" aria-label="Input PIN ${pinLen} digit">
          ${Array.from({ length: pinLen }).map((_, i) => `
            <input
              type="text"
              inputmode="${this.showNumpad ? 'none' : 'numeric'}"
              ${this.showNumpad ? 'readonly' : ''}
              pattern="[0-9]*"
              maxlength="1"
              autocomplete="${i === 0 ? 'one-time-code' : 'off'}"
              class="auth-pin-box ${this.showPin ? 'revealed' : ''}"
              data-index="${i}"
              aria-label="Digit PIN ${i + 1}"
            >
          `).join('')}
        </div>
        <div class="auth-pin-tools">
          <button type="button" class="auth-link-btn" onclick="window.authGate.toggleShowPin()">
            <i class="fa-regular ${this.showPin ? 'fa-eye-slash' : 'fa-eye'}"></i>
            <span>${this.showPin ? 'Sembunyikan' : 'Tampilkan'}</span>
          </button>
          <button type="button" class="auth-link-btn" onclick="window.authGate.toggleNumpad()">
            <i class="fa-solid fa-table-cells"></i>
            <span>${this.showNumpad ? 'Sembunyikan Keypad' : 'Keypad'}</span>
          </button>
        </div>
        <div class="auth-numpad" id="auth-numpad" ${this.showNumpad ? '' : 'hidden'}>
          ${[1, 2, 3, 4, 5, 6, 7, 8, 9].map(n => `
            <button type="button" class="auth-num-btn" onclick="window.authGate.pressNumpad('${n}')">${n}</button>
          `).join('')}
          <button type="button" class="auth-num-btn is-action" onclick="window.authGate.clearPinBoxes()" title="Hapus Semua">C</button>
          <button type="button" class="auth-num-btn" onclick="window.authGate.pressNumpad('0')">0</button>
          <button type="button" class="auth-num-btn is-action" onclick="window.authGate.backspacePinBox()" aria-label="Hapus digit">
            <i class="fa-solid fa-delete-left"></i>
          </button>
        </div>
      `
      : `
        <div class="auth-field">
          <label for="auth-password-input">Password Akses</label>
          <div class="auth-input-wrap">
            <input
              type="${this.showPin ? 'text' : 'password'}"
              id="auth-password-input"
              class="auth-input"
              placeholder="Masukkan password..."
              autocomplete="current-password"
              required
            >
            <button type="button" class="auth-eye-btn" onclick="window.authGate.toggleShowPin()" aria-label="Tampilkan/Sembunyikan Password">
              <i class="fa-regular ${this.showPin ? 'fa-eye-slash' : 'fa-eye'}"></i>
            </button>
          </div>
        </div>
      `;

    this.root.innerHTML = `
      <div class="auth-topbar">
        <button type="button" id="auth-theme-toggle-btn" class="btn btn-secondary btn-icon" onclick="window.authGate.toggleTheme()" aria-label="Ganti Tema">
          <i id="auth-theme-toggle-icon" class="fa-solid ${this.getCurrentTheme() === 'dark' ? 'fa-sun' : 'fa-moon'}"></i>
        </button>
      </div>
      <div class="auth-shell">
        <div class="auth-card" id="auth-card">
          <div class="auth-header">
            <div class="auth-brand-mark-wrap">
              <span>T</span>
              <span class="auth-lock-badge"><i class="fa-solid fa-lock"></i></span>
            </div>
            <h1 class="auth-title">Verifikasi Akses TugasIn</h1>
            <p class="auth-subtitle">
              ${isPin
                ? `Masukkan PIN ${pinLen} digit untuk membuka ruang kerja tugas Anda.`
                : 'Masukkan password untuk membuka ruang kerja tugas Anda.'}
            </p>
          </div>

          <div id="auth-alert" class="auth-alert is-error" hidden>
            <i class="fa-solid fa-circle-exclamation"></i>
            <span id="auth-alert-text"></span>
          </div>

          <form class="auth-form" id="auth-verify-form" onsubmit="window.authGate.submitVerify(event)" novalidate>
            ${inputHtml}

            <div class="auth-options-row">
              <label class="custom-checkbox">
                <input type="checkbox" id="auth-remember-check">
                <span class="custom-checkbox-box"><i class="fa-solid fa-check custom-checkbox-check"></i></span>
                <span style="font-size: 0.82rem; color: var(--color-secondary);">Ingat perangkat ini (7 hari)</span>
              </label>
            </div>

            <button type="submit" id="auth-submit-btn" class="btn btn-primary auth-submit-btn">
              <i class="fa-solid fa-unlock-keyhole"></i>
              <span>Buka TugasIn</span>
            </button>
          </form>
        </div>

        <div class="auth-footer-meta">
          <i class="fa-solid fa-shield-halved"></i>
          <span>Dilindungi verifikasi sesi server</span>
        </div>
      </div>
    `;

    if (isPin) {
      this.bindPinBoxEvents();
      this.syncActivePinBox();
      if (!this.showNumpad) {
        setTimeout(() => {
          const first = this.root.querySelector('.auth-pin-box[data-index="0"]');
          if (first && !first.disabled) first.focus();
        }, 60);
      }
    } else {
      setTimeout(() => {
        const inp = document.getElementById('auth-password-input');
        if (inp && !inp.disabled) inp.focus();
      }, 60);
    }
  }

  renderSetup() {
    if (!this.root) return;
    const isPin = this.setupMode === 'pin';
    const pinLen = this.setupPinLength;

    this.root.innerHTML = `
      <div class="auth-topbar">
        <button type="button" id="auth-theme-toggle-btn" class="btn btn-secondary btn-icon" onclick="window.authGate.toggleTheme()" aria-label="Ganti Tema">
          <i id="auth-theme-toggle-icon" class="fa-solid ${this.getCurrentTheme() === 'dark' ? 'fa-sun' : 'fa-moon'}"></i>
        </button>
      </div>
      <div class="auth-shell">
        <div class="auth-card" id="auth-card">
          <div class="auth-header">
            <div class="auth-brand-mark-wrap">
              <span>T</span>
              <span class="auth-lock-badge"><i class="fa-solid fa-shield-halved"></i></span>
            </div>
            <h1 class="auth-title">Atur Verifikasi Akses</h1>
            <p class="auth-subtitle">Buat PIN atau password pertama kali untuk melindungi akses TugasIn Anda.</p>
          </div>

          <div class="auth-segmented" role="tablist" aria-label="Pilih metode verifikasi">
            <button type="button" class="auth-seg-btn ${isPin ? 'active' : ''}" role="tab" aria-selected="${isPin}" onclick="window.authGate.setSetupMode('pin')">
              <i class="fa-solid fa-hashtag"></i> PIN Angka
            </button>
            <button type="button" class="auth-seg-btn ${!isPin ? 'active' : ''}" role="tab" aria-selected="${!isPin}" onclick="window.authGate.setSetupMode('password')">
              <i class="fa-solid fa-key"></i> Password
            </button>
          </div>

          <div id="auth-alert" class="auth-alert is-error" hidden>
            <i class="fa-solid fa-circle-exclamation"></i>
            <span id="auth-alert-text"></span>
          </div>

          <form class="auth-form" id="auth-setup-form" onsubmit="window.authGate.submitSetup(event)" novalidate>
            ${isPin ? `
              <div class="auth-length-group">
                <span class="auth-length-label">Panjang PIN:</span>
                <div class="auth-length-pills">
                  ${[4, 6, 8].map(len => `
                    <button type="button" class="auth-pill-btn ${pinLen === len ? 'active' : ''}" onclick="window.authGate.setSetupPinLength(${len})">${len} Digit</button>
                  `).join('')}
                </div>
              </div>
              <div class="auth-field">
                <label for="auth-setup-secret">PIN Baru (${pinLen} digit angka)</label>
                <div class="auth-input-wrap">
                  <input type="${this.showPin ? 'text' : 'password'}" id="auth-setup-secret" class="auth-input is-pin-text" inputmode="numeric" maxlength="${pinLen}" placeholder="${'•'.repeat(pinLen)}" autocomplete="new-password">
                  <button type="button" class="auth-eye-btn" onclick="window.authGate.toggleSetupShow()" aria-label="Tampilkan/Sembunyikan">
                    <i class="fa-regular ${this.showPin ? 'fa-eye-slash' : 'fa-eye'}"></i>
                  </button>
                </div>
              </div>
              <div class="auth-field">
                <label for="auth-setup-confirm">Ulangi PIN Baru</label>
                <div class="auth-input-wrap">
                  <input type="${this.showPin ? 'text' : 'password'}" id="auth-setup-confirm" class="auth-input is-pin-text" inputmode="numeric" maxlength="${pinLen}" placeholder="${'•'.repeat(pinLen)}" autocomplete="new-password">
                </div>
              </div>
            ` : `
              <div class="auth-field">
                <label for="auth-setup-secret">Password Baru (min. 4 karakter)</label>
                <div class="auth-input-wrap">
                  <input type="${this.showPin ? 'text' : 'password'}" id="auth-setup-secret" class="auth-input" placeholder="Masukkan password baru..." autocomplete="new-password">
                  <button type="button" class="auth-eye-btn" onclick="window.authGate.toggleSetupShow()" aria-label="Tampilkan/Sembunyikan">
                    <i class="fa-regular ${this.showPin ? 'fa-eye-slash' : 'fa-eye'}"></i>
                  </button>
                </div>
              </div>
              <div class="auth-field">
                <label for="auth-setup-confirm">Ulangi Password Baru</label>
                <div class="auth-input-wrap">
                  <input type="${this.showPin ? 'text' : 'password'}" id="auth-setup-confirm" class="auth-input" placeholder="Ulangi password..." autocomplete="new-password">
                </div>
              </div>
            `}

            <div class="auth-options-row">
              <label class="custom-checkbox">
                <input type="checkbox" id="auth-remember-check" checked>
                <span class="custom-checkbox-box"><i class="fa-solid fa-check custom-checkbox-check"></i></span>
                <span style="font-size: 0.82rem; color: var(--color-secondary);">Ingat perangkat ini (7 hari)</span>
              </label>
            </div>

            <button type="submit" id="auth-submit-btn" class="btn btn-primary auth-submit-btn">
              <i class="fa-solid fa-check"></i>
              <span>Simpan & Buka TugasIn</span>
            </button>
          </form>
        </div>

        <div class="auth-footer-meta">
          <i class="fa-solid fa-lock"></i>
          <span>Disimpan terenkripsi (bcrypt) di database server</span>
        </div>
      </div>
    `;

    // Restrict PIN inputs to digits only
    if (isPin) {
      ['auth-setup-secret', 'auth-setup-confirm'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) {
          el.addEventListener('input', () => {
            el.value = el.value.replace(/\D/g, '').slice(0, pinLen);
          });
        }
      });
    }

    setTimeout(() => {
      const inp = document.getElementById('auth-setup-secret');
      if (inp) inp.focus();
    }, 60);
  }

  setSetupMode(mode) {
    this.setupMode = mode === 'password' ? 'password' : 'pin';
    this.renderSetup();
  }

  setSetupPinLength(len) {
    this.setupPinLength = [4, 6, 8].includes(len) ? len : 6;
    this.renderSetup();
  }

  toggleSetupShow() {
    this.showPin = !this.showPin;
    const type = this.showPin ? 'text' : 'password';
    const s = document.getElementById('auth-setup-secret');
    const c = document.getElementById('auth-setup-confirm');
    if (s) s.type = type;
    if (c) c.type = type;
    const icon = this.root.querySelector('.auth-eye-btn i');
    if (icon) icon.className = `fa-regular ${this.showPin ? 'fa-eye-slash' : 'fa-eye'}`;
  }

  toggleShowPin() {
    this.showPin = !this.showPin;
    if (this.status.mode === 'password') {
      const inp = document.getElementById('auth-password-input');
      if (inp) inp.type = this.showPin ? 'text' : 'password';
      const icon = this.root.querySelector('.auth-eye-btn i');
      if (icon) icon.className = `fa-regular ${this.showPin ? 'fa-eye-slash' : 'fa-eye'}`;
    } else {
      this.root.querySelectorAll('.auth-pin-box').forEach((box) => {
        box.classList.toggle('revealed', this.showPin);
      });
      const btn = this.root.querySelector('.auth-pin-tools .auth-link-btn');
      if (btn) {
        btn.innerHTML = `<i class="fa-regular ${this.showPin ? 'fa-eye-slash' : 'fa-eye'}"></i><span>${this.showPin ? 'Sembunyikan' : 'Tampilkan'}</span>`;
      }
    }
  }

  syncActivePinBox() {
    const boxes = this.getPinBoxes();
    if (!boxes.length) return;
    boxes.forEach(b => b.classList.remove('is-active'));
    if (this.status.locked) return;
    const target = boxes.find(b => !b.value) || boxes[boxes.length - 1];
    if (target) target.classList.add('is-active');
  }

  applyPinInputMode() {
    this.getPinBoxes().forEach((b) => {
      if (this.showNumpad) {
        b.setAttribute('inputmode', 'none');
        b.setAttribute('readonly', 'readonly');
      } else {
        b.setAttribute('inputmode', 'numeric');
        b.removeAttribute('readonly');
      }
    });
  }

  bindGlobalPinKeyboard() {
    if (this.globalKeyBound) return;
    this.globalKeyBound = true;
    window.addEventListener('keydown', (e) => {
      if (!this.isLocked || this.status.mode === 'password' || this.isSubmitting || this.status.locked) return;
      if (!document.getElementById('auth-verify-form')) return;
      // Skip if user is already typing into a non-readonly input inside the verify form
      const active = document.activeElement;
      if (active && active.tagName === 'INPUT' && !active.readOnly && active.classList.contains('auth-pin-box')) {
        return;
      }
      if (/^[0-9]$/.test(e.key) && !e.ctrlKey && !e.metaKey && !e.altKey) {
        e.preventDefault();
        this.pressNumpad(e.key);
      } else if (e.key === 'Backspace') {
        e.preventDefault();
        this.backspacePinBox();
      } else if (e.key === 'Delete') {
        e.preventDefault();
        this.clearPinBoxes(false);
      } else if (e.key === 'Enter') {
        const pinLen = this.status.pin_length || 6;
        if (this.getPinValue().length === pinLen) {
          e.preventDefault();
          this.submitVerify();
        }
      }
    });
  }

  toggleNumpad() {
    this.showNumpad = !this.showNumpad;
    const pad = document.getElementById('auth-numpad');
    if (pad) pad.hidden = !this.showNumpad;
    this.applyPinInputMode();
    const buttons = this.root.querySelectorAll('.auth-pin-tools .auth-link-btn');
    if (buttons[1]) {
      buttons[1].innerHTML = `<i class="fa-solid fa-table-cells"></i><span>${this.showNumpad ? 'Sembunyikan Keypad' : 'Keypad'}</span>`;
    }
    if (this.showNumpad) {
      if (document.activeElement && typeof document.activeElement.blur === 'function') {
        document.activeElement.blur();
      }
      this.syncActivePinBox();
    } else {
      const boxes = this.getPinBoxes();
      const target = boxes.find(b => !b.value) || boxes[boxes.length - 1];
      if (target && !target.disabled) target.focus();
    }
  }

  getPinBoxes() {
    return Array.from(this.root.querySelectorAll('.auth-pin-box'));
  }

  getPinValue() {
    return this.getPinBoxes().map(b => b.value).join('');
  }

  clearPinBoxes(refocus = true) {
    const boxes = this.getPinBoxes();
    boxes.forEach((b) => {
      b.value = '';
      b.classList.remove('filled', 'is-error');
    });
    this.syncActivePinBox();
    if (refocus && !this.showNumpad && boxes[0] && !boxes[0].disabled) {
      boxes[0].focus();
    }
  }

  pressNumpad(digit) {
    if (this.isSubmitting || this.status.locked) return;
    const boxes = this.getPinBoxes();
    const target = boxes.find(b => !b.value);
    if (!target) return;
    target.value = String(digit);
    target.classList.add('filled');
    target.classList.remove('is-error');
    this.syncActivePinBox();
    if (!this.showNumpad) {
      const idx = parseInt(target.dataset.index, 10);
      if (idx + 1 < boxes.length) {
        boxes[idx + 1].focus();
      }
    }
    if (this.getPinValue().length === boxes.length) {
      this.submitVerify();
    }
  }

  backspacePinBox() {
    if (this.isSubmitting || this.status.locked) return;
    const boxes = this.getPinBoxes();
    for (let i = boxes.length - 1; i >= 0; i--) {
      if (boxes[i].value) {
        boxes[i].value = '';
        boxes[i].classList.remove('filled', 'is-error');
        this.syncActivePinBox();
        if (!this.showNumpad) boxes[i].focus();
        return;
      }
    }
    this.syncActivePinBox();
    if (!this.showNumpad && boxes[0]) boxes[0].focus();
  }

  bindPinBoxEvents() {
    const boxes = this.getPinBoxes();
    boxes.forEach((box, idx) => {
      box.addEventListener('pointerdown', (e) => {
        if (this.showNumpad) {
          e.preventDefault();
          if (document.activeElement && document.activeElement.classList?.contains('auth-pin-box')) {
            document.activeElement.blur();
          }
          this.syncActivePinBox();
        }
      });

      box.addEventListener('input', (e) => {
        if (this.showNumpad) return;
        const cleaned = box.value.replace(/\D/g, '');
        if (!cleaned) {
          box.value = '';
          box.classList.remove('filled');
          this.syncActivePinBox();
          return;
        }
        // Handle multi-char input (autofill / fast typing)
        if (cleaned.length > 1) {
          this.fillPinFromIndex(idx, cleaned);
          return;
        }
        box.value = cleaned;
        box.classList.add('filled');
        box.classList.remove('is-error');
        this.syncActivePinBox();
        if (idx + 1 < boxes.length) {
          boxes[idx + 1].focus();
        } else if (this.getPinValue().length === boxes.length) {
          this.submitVerify();
        }
      });

      box.addEventListener('keydown', (e) => {
        if (this.showNumpad) return;
        if (e.key === 'Backspace') {
          if (!box.value && idx > 0) {
            e.preventDefault();
            boxes[idx - 1].value = '';
            boxes[idx - 1].classList.remove('filled', 'is-error');
            boxes[idx - 1].focus();
          } else {
            box.classList.remove('filled', 'is-error');
          }
          this.syncActivePinBox();
        } else if (e.key === 'ArrowLeft' && idx > 0) {
          e.preventDefault();
          boxes[idx - 1].focus();
        } else if (e.key === 'ArrowRight' && idx + 1 < boxes.length) {
          e.preventDefault();
          boxes[idx + 1].focus();
        }
      });

      box.addEventListener('paste', (e) => {
        e.preventDefault();
        const text = (e.clipboardData || window.clipboardData).getData('text') || '';
        const digits = text.replace(/\D/g, '');
        if (digits) {
          this.fillPinFromIndex(0, digits);
        }
      });

      box.addEventListener('focus', () => {
        if (this.showNumpad) {
          box.blur();
          this.syncActivePinBox();
          return;
        }
        box.select();
      });
    });
  }

  fillPinFromIndex(startIdx, digits) {
    const boxes = this.getPinBoxes();
    let lastFilled = startIdx;
    for (let i = 0; i < digits.length && (startIdx + i) < boxes.length; i++) {
      const b = boxes[startIdx + i];
      b.value = digits[i];
      b.classList.add('filled');
      b.classList.remove('is-error');
      lastFilled = startIdx + i;
    }
    this.syncActivePinBox();
    if (!this.showNumpad) {
      if (lastFilled + 1 < boxes.length) {
        boxes[lastFilled + 1].focus();
      } else {
        boxes[lastFilled].focus();
      }
    }
    if (this.getPinValue().length === boxes.length) {
      this.submitVerify();
    }
  }

  showAlert(message, type = 'error') {
    const alert = document.getElementById('auth-alert');
    const text = document.getElementById('auth-alert-text');
    if (!alert || !text) return;
    alert.className = `auth-alert is-${type}`;
    const icon = alert.querySelector('i');
    if (icon) {
      icon.className = type === 'warning'
        ? 'fa-solid fa-clock'
        : type === 'info'
          ? 'fa-solid fa-circle-info'
          : 'fa-solid fa-circle-exclamation';
    }
    text.textContent = message;
    alert.hidden = false;
  }

  hideAlert() {
    const alert = document.getElementById('auth-alert');
    if (alert) alert.hidden = true;
  }

  triggerShake() {
    const card = document.getElementById('auth-card');
    if (!card) return;
    card.classList.remove('auth-shake');
    void card.offsetWidth;
    card.classList.add('auth-shake');
  }

  setInputsDisabled(disabled) {
    const btn = document.getElementById('auth-submit-btn');
    if (btn) btn.disabled = disabled;
    this.root.querySelectorAll('.auth-pin-box, .auth-num-btn, #auth-password-input, #auth-setup-secret, #auth-setup-confirm').forEach((el) => {
      el.disabled = disabled;
    });
  }

  startCountdown(seconds) {
    this.clearCountdown();
    let remaining = Math.max(1, parseInt(seconds, 10) || 60);
    this.status.locked = true;
    this.setInputsDisabled(true);

    const tick = () => {
      if (remaining <= 0) {
        this.clearCountdown();
        this.status.locked = false;
        this.setInputsDisabled(false);
        this.hideAlert();
        if (this.status.mode !== 'password') {
          this.clearPinBoxes(true);
        } else {
          const inp = document.getElementById('auth-password-input');
          if (inp) inp.focus();
        }
        return;
      }
      this.showAlert(`Terlalu banyak percobaan gagal. Silakan coba lagi dalam ${remaining} detik.`, 'warning');
      remaining--;
    };

    tick();
    this.countdownTimer = setInterval(tick, 1000);
  }

  clearCountdown() {
    if (this.countdownTimer) {
      clearInterval(this.countdownTimer);
      this.countdownTimer = null;
    }
  }

  async submitVerify(event = null) {
    if (event) event.preventDefault();
    if (this.isSubmitting || this.status.locked) return;

    const isPin = this.status.mode !== 'password';
    const pinLen = this.status.pin_length || 6;
    const secret = isPin ? this.getPinValue() : (document.getElementById('auth-password-input')?.value || '');
    const remember = Boolean(document.getElementById('auth-remember-check')?.checked);

    if (isPin && secret.length !== pinLen) {
      this.showAlert(`Masukkan lengkap ${pinLen} digit PIN.`);
      this.triggerShake();
      return;
    }
    if (!isPin && !secret) {
      this.showAlert('Masukkan password terlebih dahulu.');
      this.triggerShake();
      return;
    }

    this.isSubmitting = true;
    this.hideAlert();
    const submitBtn = document.getElementById('auth-submit-btn');
    const origHtml = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i><span>Memverifikasi...</span>';
    }

    try {
      const res = await fetch('api.php?action=auth_verify', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ secret, remember })
      });
      const data = await res.json();

      if (data && data.ok && data.authenticated) {
        if (submitBtn) {
          submitBtn.innerHTML = '<i class="fa-solid fa-check"></i><span>Terverifikasi</span>';
        }
        this.unlock(true);
        return;
      }

      if (data && data.setup_required) {
        this.renderSetup();
        return;
      }

      this.triggerShake();
      if (isPin) {
        this.getPinBoxes().forEach(b => b.classList.add('is-error'));
        setTimeout(() => this.clearPinBoxes(!data?.locked), 320);
      } else {
        const inp = document.getElementById('auth-password-input');
        if (inp) {
          inp.value = '';
          if (!data?.locked) inp.focus();
        }
      }

      if (data && data.locked && data.retry_after > 0) {
        this.startCountdown(data.retry_after);
      } else {
        this.showAlert((data && data.error) || 'Verifikasi gagal.');
      }
    } catch (e) {
      this.showAlert('Gagal menghubungi server. Periksa koneksi Anda.');
    } finally {
      this.isSubmitting = false;
      if (submitBtn && !this.status.locked && this.isLocked) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = origHtml;
      }
    }
  }

  async submitSetup(event) {
    if (event) event.preventDefault();
    if (this.isSubmitting) return;

    const secret = document.getElementById('auth-setup-secret')?.value || '';
    const confirm = document.getElementById('auth-setup-confirm')?.value || '';
    const remember = Boolean(document.getElementById('auth-remember-check')?.checked);

    if (this.setupMode === 'pin') {
      if (!/^\d+$/.test(secret) || secret.length !== this.setupPinLength) {
        this.showAlert(`PIN harus terdiri dari ${this.setupPinLength} digit angka.`);
        this.triggerShake();
        return;
      }
    } else if (secret.length < 4) {
      this.showAlert('Password minimal 4 karakter.');
      this.triggerShake();
      return;
    }

    if (secret !== confirm) {
      this.showAlert(`Konfirmasi ${this.setupMode === 'pin' ? 'PIN' : 'Password'} tidak cocok.`);
      this.triggerShake();
      return;
    }

    this.isSubmitting = true;
    this.hideAlert();
    const submitBtn = document.getElementById('auth-submit-btn');
    const origHtml = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i><span>Menyimpan...</span>';
    }

    try {
      const res = await fetch('api.php?action=auth_setup', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          mode: this.setupMode,
          pin_length: this.setupPinLength,
          secret,
          confirm,
          remember
        })
      });
      const data = await res.json();
      if (data && data.ok) {
        this.status.configured = true;
        this.status.enabled = true;
        this.status.mode = data.mode || this.setupMode;
        this.status.pin_length = data.pin_length || this.setupPinLength;
        this.status.authenticated = true;
        this.unlock(true);
        return;
      }
      this.showAlert((data && data.error) || 'Gagal menyimpan pengaturan verifikasi.');
      this.triggerShake();
    } catch (e) {
      this.showAlert('Gagal menghubungi server untuk menyimpan verifikasi.');
    } finally {
      this.isSubmitting = false;
      if (submitBtn && this.isLocked) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = origHtml;
      }
    }
  }
}

window.authGate = new AuthGate();
