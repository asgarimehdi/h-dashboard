import { afterEach, describe, expect, it, vi } from 'vitest';
import { createScopeGuard, readScopeFingerprint } from '../../resources/js/scope-guard.js';

function fakeWindow() {
  return new EventTarget();
}

function fakeDocument(scope) {
  const target = new EventTarget();
  target.querySelector = (selector) => {
    if (selector !== 'meta[name="scope-fingerprint"]') {
      return null;
    }

    return scope === null ? null : { getAttribute: () => scope };
  };

  return target;
}

function jsonResponse(body, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function mount({ scope = 'scope-a', fetchImpl, reload = vi.fn() } = {}) {
  const window = fakeWindow();
  const document = fakeDocument(scope);
  const fetch = fetchImpl ?? vi.fn(async () => jsonResponse({ scope }));
  const guard = createScopeGuard({ window, document, fetch, reload, endpoint: '/scope/fingerprint' });

  guard.start();

  return { window, document, fetch, reload, guard };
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

  it('dedupes concurrent checks', async () => {
    const fetchImpl = vi.fn(async () => jsonResponse({ scope: 'scope-a' }));
    const { guard } = mount({ fetchImpl });

    await Promise.all([guard.check(), guard.check(), guard.check()]);

    expect(fetchImpl).toHaveBeenCalledTimes(1);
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
