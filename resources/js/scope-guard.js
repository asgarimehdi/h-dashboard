// @ts-check
/**
 * #2074 — the client half of the web cache-control contract.
 *
 * `Cache-Control: no-store` (NoStoreAuthenticatedResponses) closes the
 * on-disk/shared-proxy copy, but two in-memory caches ignore it:
 *
 *  - Chrome's bfcache restores a `no-store` document from memory (it only
 *    evicts on cookie change, and unit revocation does not change a cookie);
 *  - Livewire v4 keeps up to ten full `document.documentElement.outerHTML`
 *    snapshots in JS and restores a Back/Forward click from memory, with no
 *    network request.
 *
 * A page can therefore outlive the `user_units` row that allowed it. The
 * layout embeds a scope fingerprint; this guard re-reads it before trusting a
 * restored document and reloads when the server's scope no longer matches.
 *
 * The probe is deliberately a JSON endpoint (`/scope/fingerprint`) rather than
 * a page: it answers 401 with JSON when the session is gone, so the guard can
 * tell "session expired" from "page is stale" without following a redirect
 * into the login HTML.
 */

/** @typedef {{ scope?: unknown }} FingerprintPayload */

/**
 * @param {Document} doc
 * @returns {string|null}
 */
export function readScopeFingerprint(doc) {
  const meta = doc.querySelector('meta[name="scope-fingerprint"]');
  const content = meta?.getAttribute('content');

  return content ? content : null;
}

/**
 * @typedef {{
 *   window: Window,
 *   document: Document,
 *   fetch: typeof globalThis.fetch,
 *   reload: () => void,
 *   endpoint?: string,
 * }} ScopeGuardOptions
 */

/**
 * @param {ScopeGuardOptions} options
 */
export function createScopeGuard(options) {
  const { window, document, fetch, reload, endpoint = '/scope/fingerprint' } = options;

  /** @type {Promise<boolean>|null} */
  let inFlight = null;
  let restorePending = false;

  /**
   * @returns {Promise<boolean>} true when a reload was requested
   */
  function check() {
    if (inFlight !== null) {
      return inFlight;
    }

    inFlight = (async () => {
      const expected = readScopeFingerprint(document);

      // No fingerprint means this document is not scope-protected (the guest
      // layout never renders this script's host meta tag).
      if (expected === null) {
        return false;
      }

      try {
        const response = await fetch(endpoint, {
          method: 'GET',
          credentials: 'same-origin',
          cache: 'no-store',
          headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
        });

        // 401/419: the session is gone; the restored document is stale.
        if (response.status === 401 || response.status === 419) {
          reload();

          return true;
        }

        if (!response.ok) {
          return false;
        }

        /** @type {FingerprintPayload} */
        const payload = await response.json();

        if (typeof payload.scope !== 'string' || payload.scope === expected) {
          return false;
        }

        reload();

        return true;
      } catch {
        // Offline or malformed body: leave the page alone. The next real
        // navigation is a server request and renders fresh scope anyway.
        return false;
      }
    })().finally(() => {
      inFlight = null;
    });

    return inFlight;
  }

  function start() {
    // bfcache restore (Chrome/Safari/Firefox) hands back a document that may
    // predate a unit revocation.
    window.addEventListener('pageshow', (event) => {
      if (/** @type {PageTransitionEvent} */ (event).persisted) {
        void check();
      }
    });

    // Livewire restores an in-memory `wire:navigate` snapshot on Back/Forward
    // (`popstate`). Check before trusting it.
    window.addEventListener('popstate', () => {
      restorePending = true;
      void check();
    });

    // The post-restore hook: in case the popstate probe raced the snapshot
    // swap, run once more. `inFlight` dedupes the common case.
    document.addEventListener('livewire:navigated', () => {
      if (!restorePending) {
        return;
      }

      restorePending = false;
      void check();
    });
  }

  return { start, check };
}

/** Wire the guard against the real browser globals (called from bootstrap.js). */
export function setupScopeGuard() {
  createScopeGuard({
    window: globalThis.window,
    document: globalThis.document,
    fetch: globalThis.fetch,
    reload: () => globalThis.window.location.reload(),
  }).start();
}
