import { afterEach, describe, expect, it, vi } from 'vitest';
import { createScopeGuard, readScopeFingerprint } from '../../resources/js/scope-guard.js';

function fakeWindow() {
  return new EventTarget();
}

/**
 * A fake `Document` whose rendered fingerprint can be swapped the way
 * Livewire swaps a restored `document.documentElement.outerHTML` snapshot in.
 */
function fakeDocument(scope) {
  const target = new EventTarget();
  let rendered = scope;

  target.querySelector = (selector) => {
    if (selector !== 'meta[name="scope-fingerprint"]') {
      return null;
    }

    return rendered === null ? null : { getAttribute: () => rendered };
  };

  target.render = (next) => {
    rendered = next;
  };

  return target;
}

function jsonResponse(body, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function deferred() {
  let resolve;
  let reject;

  const promise = new Promise((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });

  return { promise, resolve, reject };
}

function mount({ scope = 'scope-a', fetchImpl, reload = vi.fn() } = {}) {
  const window = fakeWindow();
  const document = fakeDocument(scope);
  const fetch = fetchImpl ?? vi.fn(async () => jsonResponse({ scope }));
  const guard = createScopeGuard({ window, document, fetch, reload, endpoint: '/scope/fingerprint' });

  guard.start();

  return { window, document, fetch, reload, guard };
}

/**
 * Emulate Livewire restoring an in-memory snapshot: the document content is
 * swapped, then `popstate` and the resulting `livewire:navigated` both fire.
 */
function restore(window, document, scope) {
  document.render(scope);
  window.dispatchEvent(new Event('popstate'));
  document.dispatchEvent(new Event('livewire:navigated'));
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('readScopeFingerprint', () => {
  it('returns the meta content', () => {
    expect(readScopeFingerprint(fakeDocument('abc'))).toBe('abc');
  });

  it('returns null when the meta tag is absent', () => {
    expect(readScopeFingerprint(fakeDocument(null))).toBeNull();
  });
});

describe('createScopeGuard.check', () => {
  it('does nothing when the page carries no fingerprint', async () => {
    const { guard, fetch, reload } = mount({ scope: null });

    await expect(guard.check()).resolves.toBe(false);
    expect(fetch).not.toHaveBeenCalled();
    expect(reload).not.toHaveBeenCalled();
  });

  it('validates the initially rendered document, and only when asked', async () => {
    const fetchImpl = vi.fn(async () => jsonResponse({ scope: 'scope-a' }));
    const { guard, fetch, reload } = mount({ scope: 'scope-a', fetchImpl });

    // `start()` only attaches listeners; the initial server-rendered page is
    // trusted until a restore/check asks for validation.
    expect(fetch).not.toHaveBeenCalled();

    await expect(guard.check()).resolves.toBe(false);
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch.mock.calls[0][0]).toBe('/scope/fingerprint');
    expect(reload).not.toHaveBeenCalled();
  });

  it('leaves the page alone when the scope still matches', async () => {
    const { guard, fetch, reload } = mount();

    await expect(guard.check()).resolves.toBe(false);
    expect(fetch).toHaveBeenCalledTimes(1);

    const [, init] = fetch.mock.calls[0];
    expect(init.credentials).toBe('same-origin');
    expect(init.cache).toBe('no-store');
    expect(init.headers).toEqual({
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
    });
    expect(reload).not.toHaveBeenCalled();
  });

  it('reloads when the server scope differs from the rendered scope', async () => {
    const { guard, reload } = mount({
      scope: 'old-scope',
      fetchImpl: vi.fn(async () => jsonResponse({ scope: 'new-scope' })),
    });

    await expect(guard.check()).resolves.toBe(true);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('reloads when the session is gone (401)', async () => {
    const { guard, reload } = mount({
      fetchImpl: vi.fn(async () => jsonResponse({ message: 'Unauthenticated.' }, 401)),
    });

    await expect(guard.check()).resolves.toBe(true);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('leaves the page alone on a server error', async () => {
    const { guard, reload } = mount({
      fetchImpl: vi.fn(async () => jsonResponse({ message: 'boom' }, 500)),
    });

    await expect(guard.check()).resolves.toBe(false);
    expect(reload).not.toHaveBeenCalled();
  });

  it('leaves the page alone when the probe cannot be reached', async () => {
    const { guard, reload } = mount({
      fetchImpl: vi.fn(async () => {
        throw new Error('offline');
      }),
    });

    await expect(guard.check()).resolves.toBe(false);
    expect(reload).not.toHaveBeenCalled();
  });

  it('dedupes concurrent checks for the same document', async () => {
    const fetchImpl = vi.fn(async () => jsonResponse({ scope: 'scope-a' }));
    const { guard } = mount({ fetchImpl });

    await Promise.all([guard.check(), guard.check(), guard.check()]);

    expect(fetchImpl).toHaveBeenCalledTimes(1);
  });
});

describe('scope guard restoration lifecycle', () => {
  it('validates a restored document independently while the old check is pending', async () => {
    const first = deferred();
    const second = deferred();
    const fetchImpl = vi.fn().mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    const { window, document, guard, fetch, reload } = mount({ scope: 'scope-old', fetchImpl });

    const oldCheck = guard.check();
    expect(fetch).toHaveBeenCalledTimes(1);

    // The in-memory snapshot was rendered under a different scope.
    restore(window, document, 'scope-new');

    // The restored page must not reuse the old document's promise.
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
    expect(fetch.mock.calls[1][0]).toBe('/scope/fingerprint');

    // The superseded probe still answers for the old document.
    first.resolve(jsonResponse({ scope: 'scope-old' }));
    await expect(oldCheck).resolves.toBe(false);
    expect(reload).not.toHaveBeenCalled();

    // The restored document gets its own verdict.
    second.resolve(jsonResponse({ scope: 'scope-new' }));
    await vi.waitFor(() => expect(reload).not.toHaveBeenCalled());
  });

  it('reloads the restored page when the server scope moved, even if the old probe said "fine"', async () => {
    const first = deferred();
    const second = deferred();
    const fetchImpl = vi.fn().mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    const { window, document, guard, fetch, reload } = mount({ scope: 'scope-a', fetchImpl });

    const oldCheck = guard.check();
    restore(window, document, 'scope-b');

    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));

    // Old probe resolves for its own (pre-restore) document. If it were
    // reused, the restored page would be treated as validated and never
    // reloaded despite the server's newer scope.
    first.resolve(jsonResponse({ scope: 'scope-a' }));
    await oldCheck;
    expect(reload).not.toHaveBeenCalled();

    second.resolve(jsonResponse({ scope: 'scope-c' }));
    await vi.waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
  });

  it('discards a superseded probe that would have reloaded the restored page', async () => {
    const first = deferred();
    const second = deferred();
    const fetchImpl = vi.fn().mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    const { window, document, guard, fetch, reload } = mount({ scope: 'scope-a', fetchImpl });

    const oldCheck = guard.check();
    restore(window, document, 'scope-b');

    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));

    // A stale result must not act on the document that replaced it.
    first.resolve(jsonResponse({ scope: 'scope-c' }));
    await expect(oldCheck).resolves.toBe(false);
    expect(reload).not.toHaveBeenCalled();

    second.resolve(jsonResponse({ scope: 'scope-b' }));
    await vi.waitFor(() => expect(reload).not.toHaveBeenCalled());
  });

  it('revalidates a restored document even when the fingerprint is unchanged', async () => {
    const first = deferred();
    const second = deferred();
    const fetchImpl = vi.fn().mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    const { window, document, guard, fetch } = mount({ scope: 'scope-a', fetchImpl });

    const oldCheck = guard.check();
    restore(window, document, 'scope-a');

    // A new document lifecycle, not a cache hit on the old promise.
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));

    first.resolve(jsonResponse({ scope: 'scope-a' }));
    second.resolve(jsonResponse({ scope: 'scope-a' }));

    await expect(oldCheck).resolves.toBe(false);
  });

  it('attaches each restore listener exactly once across repeated start() calls', () => {
    const window = fakeWindow();
    const document = fakeDocument('scope-a');
    const windowAdd = vi.spyOn(window, 'addEventListener');
    const documentAdd = vi.spyOn(document, 'addEventListener');
    const guard = createScopeGuard({ window, document, fetch: vi.fn(), reload: vi.fn() });

    guard.start();
    guard.start();
    guard.start();

    const windowEvents = windowAdd.mock.calls.map(([type]) => type);
    const documentEvents = documentAdd.mock.calls.map(([type]) => type);

    expect(windowEvents.filter((type) => type === 'pageshow')).toHaveLength(1);
    expect(windowEvents.filter((type) => type === 'popstate')).toHaveLength(1);
    expect(documentEvents.filter((type) => type === 'livewire:navigated')).toHaveLength(1);
  });

  it('keeps one probe per restore across repeated Livewire navigation', async () => {
    const fetchImpl = vi.fn(async () => jsonResponse({ scope: 'scope-a' }));
    const { window, document, fetch, reload } = mount({ fetchImpl });

    for (let round = 1; round <= 3; round += 1) {
      restore(window, document, 'scope-a');
      await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(round));
    }

    expect(fetch).toHaveBeenCalledTimes(3);
    expect(reload).not.toHaveBeenCalled();
  });
});

describe('createScopeGuard.start', () => {
  it('checks on a bfcache pageshow (persisted)', async () => {
    const { window, fetch, reload } = mount({
      fetchImpl: vi.fn(async () => jsonResponse({ scope: 'new-scope' })),
    });

    const event = new Event('pageshow');
    Object.defineProperty(event, 'persisted', { value: true });
    window.dispatchEvent(event);

    await vi.waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    expect(fetch).toHaveBeenCalledTimes(1);
  });

  it('ignores an ordinary pageshow', async () => {
    const { window, fetch } = mount();

    const event = new Event('pageshow');
    Object.defineProperty(event, 'persisted', { value: false });
    window.dispatchEvent(event);

    await Promise.resolve();
    expect(fetch).not.toHaveBeenCalled();
  });

  it('checks on popstate (Livewire snapshot restore) and dedupes livewire:navigated', async () => {
    const { window, document, fetch } = mount();

    window.dispatchEvent(new Event('popstate'));
    document.dispatchEvent(new Event('livewire:navigated'));

    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
  });

  it('does not check a plain livewire:navigated (forward navigation is server-rendered)', async () => {
    const { document, fetch } = mount();

    document.dispatchEvent(new Event('livewire:navigated'));

    await Promise.resolve();
    expect(fetch).not.toHaveBeenCalled();
  });
});
