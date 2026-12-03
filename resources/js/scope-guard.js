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
 *
 * ## Document lifecycle
 *
 * A promise is only meaningful for the document it was started for. The guard
 * therefore keys every request by `(generation, rendered fingerprint)`:
 *
 *  - `generation` increments on every bfcache / history restore, so a restore
 *    always starts a fresh validation even when the restored markup happens
 *    to carry the same fingerprint as the document it replaced;
 *  - the fingerprint is re-read when `check()` starts, so two checks for the
 *    same document still share one request;
 *  - every response is re-validated against the document that is showing when
 *    it arrives; a response for a superseded generation/fingerprint is
 *    discarded instead of reloading (or "validating") the restored page.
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

  /** Bumped whenever the history/bfcache may have swapped the document. */
  let generation = 0;
  /** @type {{ key: string, promise: Promise<boolean> } | null} */
  let inFlight = null;
  let restorePending = false;
  let checkScheduled = false;
  let started = false;

  function scheduleRestoreCheck() {
    if (checkScheduled) {
      return;
    }

    checkScheduled = true;
    queueMicrotask(() => {
      checkScheduled = false;
      void check();
    });
  }

  /**
   * Mark the current document as restored from memory: the next check must be
   * independent of anything that started before this point.
   */
  function markRestored() {
    generation += 1;
    scheduleRestoreCheck();
  }

  /**
   * @returns {Promise<boolean>} true when a reload was requested
   */
  function check() {
    const checkGeneration = generation;
    const expected = readScopeFingerprint(document);

    // Two callers looking at the same document share one probe. A restore
    // bumps `generation`, so its check never joins the old document's request.
    const key = `${checkGeneration}:${expected}`;

    if (inFlight !== null && inFlight.key === key) {
      return inFlight.promise;
    }

    // No fingerprint means this document is not scope-protected (the guest
    // layout never renders this script's host meta tag).
    if (expected === null) {
      return Promise.resolve(false);
    }

    const promise = (async () => {
      /** The response may only act if it still belongs to the visible page. */
      const isCurrentDocument = () => generation === checkGeneration && readScopeFingerprint(document) === expected;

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

        // A restore happened while the probe was pending: the old document's
        // verdict must not reload (or vouch for) the newly restored page.
        if (!isCurrentDocument()) {
          return false;
        }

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

        if (!isCurrentDocument()) {
          return false;
        }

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
      // A newer document may already own the slot; only clear our own entry.
      if (inFlight !== null && inFlight.promise === promise) {
        inFlight = null;
      }
    });

    inFlight = { key, promise };

    return promise;
  }

  function start() {
    // `start()` is called once from bootstrap.js, but guard it: a second call
    // must not stack a second set of listeners (each restore would then bump
    // the generation twice and fire duplicate probes).
    if (started) {
      return;
    }

    started = true;

    // bfcache restore (Chrome/Safari/Firefox) hands back a document that may
    // predate a unit revocation.
    window.addEventListener('pageshow', (event) => {
      if (/** @type {PageTransitionEvent} */ (event).persisted) {
        markRestored();
      }
    });

    // Livewire restores an in-memory `wire:navigate` snapshot on Back/Forward
    // (`popstate`). Check before trusting it. The probe is deferred one
    // microtask so Livewire's own `popstate` handler has swapped the snapshot
    // in; the `livewire:navigated` check below dedupes with it.
    window.addEventListener('popstate', () => {
      restorePending = true;
      markRestored();
    });

    // The post-restore hook: in case the popstate probe raced the snapshot
    // swap, run once more. The `(generation, fingerprint)` key dedupes the
    // common case, and a genuinely different restored page starts its own
    // probe instead of reusing the old document's result.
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
