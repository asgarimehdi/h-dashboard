// @ts-check
/**
 * App-owned Alpine components (#1352 CSP-compat).
 *
 * WHY THIS EXISTS
 * ---------------
 * Five app templates carried component logic in `x-data` object literals
 * and `x-init` attributes. The CSP-safe Alpine build evaluates directive
 * expressions with a small interpreter that rejects method shorthand,
 * `function` expressions, and arrow functions in those literals, so the
 * data objects evaluated EMPTY and the components never initialized
 * (theme toggle, toast, help modal, dashboard refresh, unit tree picker).
 *
 * The logic therefore lives here, in plain JS, registered as
 * `Alpine.data()` components on `alpine:init` (same static-import
 * discipline as the map store in bootstrap.js). Templates carry only
 * `x-data="<name>"` plus data attributes for server config. Directive
 * expressions in the templates use ONLY the Step-1 proven subset:
 * property access, assignments, method calls, $store/$dispatch/$refs,
 * ternaries, and :class/:style literal bindings.
 */

/**
 * One row of the unit-tree picker's flat data block
 * (`<script class="picker-flat-data">` in unit-tree-picker.blade.php).
 *
 * @typedef {object} UnitRow
 * @property {number | string} id
 * @property {string} name
 * @property {number | string | null} [parent_id]
 */

/** @param {string} key */
function readStoredTheme(key) {
  const raw = localStorage.getItem(key);
  if (raw == null) return null;
  try {
    return JSON.parse(raw);
  } catch {
    // Legacy plain values: the pre-CSP inline script stripped quotes.
    return raw.replaceAll('"', '');
  }
}

/** @param {AlpineStatic} Alpine */
export function registerAppComponents(Alpine) {
  // Theme toggle (components/csp-theme-toggle.blade.php). Persistence
  // matches the $persist format it replaces: JSON-stringified values
  // under the same keys, so the nonce'd no-flash script in the template
  // and this component read/write the same stored values.
  Alpine.data('themeToggle', () => ({
    theme: 'light',
    class: 'light',
    lightTheme: 'light',
    darkTheme: 'dark',
    lightClass: 'light',
    darkClass: 'dark',

    init() {
      const ds = this.$el.dataset;
      this.lightTheme = ds.lightTheme || 'light';
      this.darkTheme = ds.darkTheme || 'dark';
      this.lightClass = ds.lightClass || 'light';
      this.darkClass = ds.darkClass || 'dark';

      const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
      this.theme = readStoredTheme('mary-theme') ?? (prefersDark ? this.darkTheme : this.lightTheme);
      this.class = readStoredTheme('mary-class') ?? (prefersDark ? this.darkClass : this.lightClass);

      if (this.theme === this.darkTheme) {
        this.$refs.sun.classList.add('swap-off');
        this.$refs.sun.classList.remove('swap-on');
        this.$refs.moon.classList.add('swap-on');
        this.$refs.moon.classList.remove('swap-off');
      }
      this.setToggle();
    },

    setToggle() {
      document.documentElement.setAttribute('data-theme', this.theme);
      document.documentElement.setAttribute('class', this.class);
      try {
        localStorage.setItem('mary-theme', JSON.stringify(this.theme));
        localStorage.setItem('mary-class', JSON.stringify(this.class));
      } catch {
        // Private mode / blocked storage must not break the toggle.
      }
      this.$dispatch('theme-changed', this.theme);
      this.$dispatch('theme-changed-class', this.class);
    },

    toggle() {
      // #1469: the poles are read from the DOM at click time, not from the
      // values cached in `init()`. The settings page re-renders its own
      // `<x-theme-selector>` after a save, so the livewire morph swaps the
      // `data-light-theme`/`data-dark-theme` attributes while the Alpine
      // state keeps the pre-save pair — the first click then landed on a
      // theme the user had just unselected (measured: 'fantasy' after
      // saving cupcake/coffee).
      //
      // `$root`, not `$el`: the handler is on the <input>, and Alpine binds
      // `$el` to the element carrying the directive, so `$el.dataset` has no
      // poles here (measured). `$root` is the `x-data` <label>.
      const ds = (this.$root ?? this.$el).dataset;
      this.lightTheme = ds.lightTheme || this.lightTheme;
      this.darkTheme = ds.darkTheme || this.darkTheme;
      this.lightClass = ds.lightClass || this.lightClass;
      this.darkClass = ds.darkClass || this.darkClass;

      this.theme = this.theme === this.lightTheme ? this.darkTheme : this.lightTheme;
      this.class = this.theme === this.lightTheme ? this.lightClass : this.darkClass;
      this.setToggle();
    },
  }));

  // Toast (components/csp-toast.blade.php, decision D3). The mary-toast
  // listener is attached in plain JS: `@mary-toast.window="start(...)"`
  // would pass the payload through the parser. Title/description render
  // with x-text (plain text); the icon is static markup.
  //
  // #1377 — the `toast` function itself. MaryUI's Toast trait emits a BARE
  // `toast({...})` JS expression from `$this->js(...)` (vendor/.../Toast.php:33),
  // and the CSP-safe Livewire build resolves bare identifiers against the
  // evaluator scope ONLY — never window (livewire.csp.js:5311-5322, closestDataStack
  // at 2965). The old `window.toast` in the inline <script nonce> of
  // csp-toast.blade.php was therefore invisible to Livewire's evaluator and
  // every toast was silently dropped. This method lives on the layout-level
  // Alpine data (`<body x-data="...">`), whose scope walks up to the nearest
  // `_x_dataStack` ancestor — so it is reachable from ANY descendant Livewire
  // component's `$this->js('toast({...})')`. The inline script is deleted;
  // `window.toast` is undefined BY DESIGN (do not assert it is a function).
  Alpine.data('globalToast', () => ({
    /** @param {Record<string, any>} payload */
    toast(payload) {
      window.dispatchEvent(new CustomEvent('mary-toast', { detail: payload }));
    },

    // #1379 — «اعلان مرورگر» toggle (livewire/settings/index.blade.php).
    // The old logic lived in the `x-on:change` expression, where Livewire's
    // CSP evaluator threw on `'Notification' in window` (tokenises `in`,
    // never evaluates it) and on the arrow callbacks. Plain JS here is never
    // CSP-parsed; the directive is a bare call.
    //
    // The notify helpers are Livewire component methods that only toast, so
    // every failure path must also reset the bound property or the toggle
    // stays ON after a denial / an unsupported browser.
    /** @param {boolean} checked */
    toggleBrowserNotifications(checked) {
      if (!checked) return; // user un-checked: plain uncheck, no toast
      if (typeof Notification === 'undefined') {
        this.$wire.set('browserNotifications', false);
        this.$wire.notifyUnsupported();
        return;
      }
      Notification.requestPermission().then((p) => {
        if (p !== 'granted') {
          this.$wire.set('browserNotifications', false);
          this.$wire.notifyPermissionDenied();
        }
      });
    },
  }));

  Alpine.data('cspToast', () => ({
    show: false,
    /** @type {Record<string, any>} */
    toast: {},
    /** @type {any} */
    timer: null,
    /** @type {any} */
    interval: null,

    maxProgress: 100,
    progress: 100,
    initialProgress: 0,

    startTime: 0,
    remaining: 0,

    /** @type {((event: any) => void) | null} */
    _toastListener: null,

    init() {
      this._toastListener = (event) => this.start(event.detail.toast);
      window.addEventListener('mary-toast', this._toastListener);
    },

    destroy() {
      if (this._toastListener) {
        window.removeEventListener('mary-toast', this._toastListener);
        this._toastListener = null;
      }
      this.clearTimers();
    },

    /** @param {Record<string, any>} toast */
    start(toast) {
      this.clearTimers();

      this.toast = toast;
      this.progress = this.maxProgress;

      this.remaining = toast.timeout;

      this.initialProgress = this.progress;
      this.startTime = Date.now();

      // delay for DOM initiation
      setTimeout(() => {
        this.show = true;
      }, 50);

      this.startProgress();
      this.startCloseTimer();
    },

    startProgress() {
      if (this.toast.noProgress) return;

      const intervalRefreshRate = 8;
      this.startTime = Date.now();

      const startProgressValue = this.initialProgress;

      this.interval = setInterval(() => {
        const elapsed = Date.now() - this.startTime;
        const ratio = elapsed / this.remaining;

        this.progress = startProgressValue * (1 - ratio);

        if (this.progress <= 0) {
          this.progress = 0;
          clearInterval(this.interval);
          this.interval = null;
        }
      }, intervalRefreshRate);
    },

    startCloseTimer() {
      this.startTime = Date.now();

      this.timer = setTimeout(() => {
        this.close();
      }, this.remaining);
    },

    pause() {
      if (!this.show) return;

      const elapsed = Date.now() - this.startTime;
      this.remaining -= elapsed;

      this.initialProgress = this.progress;

      this.clearTimers();
    },

    resume() {
      if (!this.show || this.remaining <= 0) return;

      this.startProgress();
      this.startCloseTimer();
    },

    close() {
      this.show = false;
      this.clearTimers();
    },

    dismiss() {
      this.show = false;
      clearInterval(this.interval);
    },

    clearTimers() {
      clearTimeout(this.timer);
      clearInterval(this.interval);
      this.timer = null;
      this.interval = null;
    },
  }));

  // Help modal (components/help/modal.blade.php). The x-init listener
  // (arrow function + optional chaining) cannot run under the CSP
  // build, so it lives here. noHelpContent() keeps the fallback
  // paragraph's array check out of the template expression.
  Alpine.data('helpModal', () => ({
    helpSection: 'default',

    /** @type {((event: any) => void) | null} */
    _helpListener: null,

    init() {
      this.helpSection = this.$el.dataset.section || 'default';
      this._helpListener = (event) => {
        if (event.detail && event.detail.section) {
          this.helpSection = event.detail.section;
        }
      };
      document.addEventListener('help-open', this._helpListener);
    },

    destroy() {
      if (this._helpListener) {
        document.removeEventListener('help-open', this._helpListener);
        this._helpListener = null;
      }
    },

    noHelpContent() {
      // #1535: the section list is rendered from config('help.sections') as
      // `data-sections` on the modal root; keep no second list here.
      const sections = (this.$el.dataset.sections || '').split(',');

      return !sections.includes(this.helpSection);
    },
  }));

  // Dashboard stats refresh (livewire/dashboard.blade.php).
  Alpine.data('dashboardRefresh', () => ({
    interval: 0,
    /** @type {any} */
    timer: null,
    /** @type {(() => void) | null} */
    _onVisibility: null,

    init() {
      this.interval = parseInt(this.$el.dataset.interval || '0', 10) || 0;
      if (this.interval <= 0) {
        return;
      }

      if (this._onVisibility) {
        document.removeEventListener('visibilitychange', this._onVisibility);
      }
      this._onVisibility = this.handleVisibilityChange.bind(this);
      document.addEventListener('visibilitychange', this._onVisibility);

      // #1914: no immediate refresh on init — the page was just rendered.
      if (document.visibilityState === 'visible') {
        this.scheduleTimer();
      }
    },

    scheduleTimer() {
      if (this.timer || this.interval <= 0) {
        return;
      }
      this.timer = setInterval(() => this.$wire.refreshStats(), this.interval);
    },

    stopTimer() {
      if (this.timer) {
        clearInterval(this.timer);
        this.timer = null;
      }
    },

    handleVisibilityChange() {
      if (this.interval <= 0) {
        return;
      }
      if (document.visibilityState === 'hidden') {
        this.stopTimer();

        return;
      }
      if (this.timer) {
        return;
      }
      this.scheduleTimer();
      // One immediate refresh on return: the numbers may be hours old.
      this.$wire.refreshStats();
    },

    destroy() {
      this.stopTimer();
      if (this._onVisibility) {
        document.removeEventListener('visibilitychange', this._onVisibility);
        this._onVisibility = null;
      }
    },
  }));

  // Import wizard status poll (livewire/partials/import-wizard.blade.php).
  // #2063: the wizard's `wire:poll` only *throttles* while the tab is in the
  // background (Livewire drops ~95% of ticks, so it still requests) and it
  // never stopped when the queued job published nothing. This timer runs only
  // while the tab is visible; the server-side deadline (30 min from dispatch)
  // stops it for good. No immediate check on init: the page was just rendered.
  Alpine.data('importStatusPoll', () => ({
    interval: 0,
    /** @type {any} */
    timer: null,
    /** @type {(() => void) | null} */
    _onVisibility: null,
    /**
     * #2063: a slow request must not stack a second check. Livewire serialises
     * calls on its own, but dropping ticks while one is in flight keeps the
     * cadence honest (and testable) instead of relying on that detail.
     *
     * @type {boolean}
     */
    _checking: false,

    init() {
      this.interval = parseInt(this.$el.dataset.interval || '0', 10) || 0;
      if (this.interval <= 0) {
        return;
      }

      if (this._onVisibility) {
        document.removeEventListener('visibilitychange', this._onVisibility);
      }
      this._onVisibility = this.handleVisibilityChange.bind(this);
      document.addEventListener('visibilitychange', this._onVisibility);

      if (document.visibilityState === 'visible') {
        this.scheduleTimer();
      }
    },

    /**
     * Single-flight check: ticks that land while the previous request is still
     * pending are dropped. The next interval tick after the response resumes
     * the cadence, so a slow worker delays a check but never doubles it.
     */
    requestStatus() {
      if (this._checking) {
        return;
      }
      this._checking = true;

      let pending;

      try {
        pending = this.$wire.checkImportStatus();
      } catch (error) {
        this._checking = false;

        throw error;
      }

      Promise.resolve(pending).finally(() => {
        this._checking = false;
      });
    },

    scheduleTimer() {
      if (this.timer || this.interval <= 0) {
        return;
      }
      this.timer = setInterval(() => {
        // Defence in depth: a tick that lands between a visibility change and
        // the listener, or while the browser is offline, must not request.
        if (document.visibilityState !== 'visible') return;
        if (typeof navigator !== 'undefined' && navigator.onLine === false) return;
        this.requestStatus();
      }, this.interval);
    },

    stopTimer() {
      if (this.timer) {
        clearInterval(this.timer);
        this.timer = null;
      }
    },

    handleVisibilityChange() {
      if (this.interval <= 0) {
        return;
      }
      if (document.visibilityState === 'hidden') {
        this.stopTimer();

        return;
      }
      if (this.timer) {
        return;
      }
      this.scheduleTimer();
      // One immediate check on return: the result may have been published
      // while the tab was hidden and no tick will arrive for `interval` ms.
      this.requestStatus();
    },

    destroy() {
      this.stopTimer();
      if (this._onVisibility) {
        document.removeEventListener('visibilitychange', this._onVisibility);
        this._onVisibility = null;
      }
    },
  }));

  // Unit tree picker (livewire/partials/unit-tree-picker.blade.php).
  // The $watch calls from the old x-init (arrows) live in init() as
  // plain-JS getter functions, so no parser is involved. `selected`
  // is seeded from $wire in init() and kept in sync by the $watch —
  // the same contract the x-init watches provided.
  Alpine.data('unitTreePicker', () => ({
    search: '',
    open: false,
    /** @type {Record<string, boolean>} */
    expanded: {},
    /** @type {Array<number | string>} */
    matchedIds: [],
    /** @type {Array<number | string>} */
    autoExpanded: [],
    /** @type {UnitRow[]} */
    flat: [],
    multiple: false,
    alwaysOpen: false,
    /** @type {any} */
    selected: null,
    modelName: '',

    init() {
      const ds = this.$el.dataset;
      this.modelName = ds.model || '';
      this.multiple = ds.multiple === 'true';
      this.alwaysOpen = ds.alwaysOpen === 'true';
      this.open = ds.open === 'true';
      const flatBlock = this.$el.querySelector('script.picker-flat-data');
      try {
        this.flat = JSON.parse((flatBlock ? flatBlock.textContent : '') || '[]');
      } catch (e) {
        console.warn('[picker] invalid flat JSON block, starting empty', e);
        this.flat = [];
      }
      if (this.modelName) {
        this.selected = this.$wire[this.modelName];
        this.$watch(/** @type {any} */ (() => this.$wire[this.modelName]), (value) => {
          this.selected = value;
        });
      }
      this.$watch(/** @type {any} */ (() => this.search), () => this.expandForSearch());
    },

    /** @param {number | string} id */
    isSelected(id) {
      if (this.multiple) return Array.isArray(this.selected) && this.selected.map(Number).includes(Number(id));
      return String(this.selected) === String(id);
    },

    /** @param {number | string} id */
    toggle(id) {
      if (this.multiple) {
        /** @type {any[]} */
        const arr = Array.isArray(this.selected) ? this.selected : [];
        const idx = arr.findIndex((x) => String(x) === String(id));
        if (idx === -1) this.$wire[this.modelName] = [...arr, Number(id)];
        else this.$wire[this.modelName] = arr.filter((x) => String(x) !== String(id));
      } else {
        this.$wire[this.modelName] = Number(id);
        if (!this.alwaysOpen) this.open = false;
      }
    },

    /** @param {number | string} id */
    toggleExpanded(id) {
      this.expanded[id] = !this.expanded[id];
    },

    /** @param {number | string} id */
    remove(id) {
      if (this.multiple) {
        this.$wire[this.modelName] = (this.selected ?? []).filter((/** @type {any} */ x) => String(x) !== String(id));
      } else {
        this.$wire[this.modelName] = null;
        if (!this.alwaysOpen) this.open = false;
      }
    },

    /** @param {number | string} id */
    nameOf(id) {
      return this.flat.find((u) => String(u.id) === String(id))?.name ?? '-';
    },

    /** @param {number | string} id */
    isMatched(id) {
      return this.matchedIds.some((m) => String(m) === String(id));
    },

    /** @param {number | string} id */
    parentOf(id) {
      const u = this.flat.find((x) => String(x.id) === String(id));
      return u && u.parent_id !== null && u.parent_id !== undefined ? u.parent_id : null;
    },

    /** @param {number | string} id */
    rowClass(id) {
      return (this.isSelected(id) ? 'font-bold text-primary' : '') + (this.isMatched(id) ? 'bg-warning/25' : '');
    },

    expandForSearch() {
      // Undo auto-expansions from the previous query so manual state is preserved
      this.autoExpanded.forEach((id) => {
        delete this.expanded[id];
      });
      this.autoExpanded = [];
      this.matchedIds = [];
      const s = this.search.trim().toLowerCase();
      if (!s) return;
      const matches = this.flat.filter((u) => u.name.toLowerCase().includes(s)).map((u) => u.id);
      this.matchedIds = matches;
      // Expand every ancestor chain of each match so results are actually visible
      const ancestors = new Set();
      matches.forEach((id) => {
        const guard = new Set([Number(id)]);
        let cur = id;
        while (true) {
          const p = this.parentOf(cur);
          if (p === null || guard.has(Number(p))) break;
          guard.add(Number(p));
          ancestors.add(p);
          cur = p;
        }
      });
      ancestors.forEach((id) => {
        this.expanded[id] = true;
        this.autoExpanded.push(id);
      });
    },
  }));
}
