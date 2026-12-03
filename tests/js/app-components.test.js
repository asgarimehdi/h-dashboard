import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// #1914: `dashboardRefresh` must stop polling in a hidden tab and refresh once
// on return. The factory is registered through `registerAppComponents`, so the
// test grabs it from a fake Alpine rather than re-implementing the component.
function makeDocument(visibility = 'visible') {
  const listeners = new Map();

  return {
    visibilityState: visibility,
    addEventListener(type, callback) {
      if (!listeners.has(type)) listeners.set(type, new Set());
      listeners.get(type).add(callback);
    },
    removeEventListener(type, callback) {
      listeners.get(type)?.delete(callback);
    },
    dispatch(type) {
      for (const callback of [...(listeners.get(type) || [])]) callback();
    },
    listenerCount(type) {
      return listeners.get(type)?.size ?? 0;
    },
  };
}

async function makeDashboardRefresh(doc, interval = '1000') {
  vi.stubGlobal('document', doc);

  const factories = new Map();
  const { registerAppComponents } = await import('../../resources/js/app-components.js');
  registerAppComponents({
    data: (name, callback) => factories.set(name, callback),
  });

  const factory = factories.get('dashboardRefresh');
  const wire = { refreshStats: vi.fn() };
  const instance = factory();
  instance.$el = { dataset: { interval } };
  instance.$wire = wire;

  return { instance, wire };
}

beforeEach(() => {
  vi.useFakeTimers();
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.resetModules();
});

describe('dashboardRefresh visibility', () => {
  it('schedules no timer when the tab is hidden at init', async () => {
    const doc = makeDocument('hidden');
    const { instance, wire } = await makeDashboardRefresh(doc);

    instance.init();

    expect(vi.getTimerCount()).toBe(0);
    expect(wire.refreshStats).not.toHaveBeenCalled();
  });

  it('refreshes immediately and schedules one timer on hidden → visible', async () => {
    const doc = makeDocument('hidden');
    const { instance, wire } = await makeDashboardRefresh(doc);
    instance.init();

    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');

    expect(wire.refreshStats).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(1);
  });

  it('stops the timer on visible → hidden without refreshing again', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeDashboardRefresh(doc);
    instance.init();
    expect(vi.getTimerCount()).toBe(1);

    doc.visibilityState = 'hidden';
    doc.dispatch('visibilitychange');

    expect(vi.getTimerCount()).toBe(0);
    expect(wire.refreshStats).not.toHaveBeenCalled();
  });

  it('removes the listener and timer on destroy', async () => {
    const doc = makeDocument('visible');
    const { instance } = await makeDashboardRefresh(doc);
    instance.init();
    expect(doc.listenerCount('visibilitychange')).toBe(1);
    expect(vi.getTimerCount()).toBe(1);

    instance.destroy();

    expect(doc.listenerCount('visibilitychange')).toBe(0);
    expect(vi.getTimerCount()).toBe(0);
  });

  it('creates neither a timer nor a listener when interval is 0', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeDashboardRefresh(doc, '0');

    instance.init();

    expect(vi.getTimerCount()).toBe(0);
    expect(doc.listenerCount('visibilitychange')).toBe(0);

    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');
    expect(wire.refreshStats).not.toHaveBeenCalled();
  });
});

// #2063: the import wizard poll must fire only while the tab is visible, stop
// on hidden, resume on visible, and request nothing while offline.
async function makeImportStatusPoll(doc, interval = '3000') {
  vi.stubGlobal('document', doc);
  vi.stubGlobal('navigator', { onLine: true });

  const factories = new Map();
  const { registerAppComponents } = await import('../../resources/js/app-components.js');
  registerAppComponents({
    data: (name, callback) => factories.set(name, callback),
  });

  const factory = factories.get('importStatusPoll');
  const wire = { checkImportStatus: vi.fn() };
  const instance = factory();
  instance.$el = { dataset: { interval } };
  instance.$wire = wire;

  return { instance, wire };
}

// `requestStatus()` clears its in-flight flag in a promise callback, so a
// timer advance needs a microtask flush before the next tick can request.
async function flushMicrotasks() {
  await Promise.resolve();
  await Promise.resolve();
}

describe('importStatusPoll visibility', () => {
  it('polls every interval while the tab is visible, with no immediate check', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeImportStatusPoll(doc);

    instance.init();
    expect(vi.getTimerCount()).toBe(1);
    expect(wire.checkImportStatus).not.toHaveBeenCalled();

    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(1);
    await flushMicrotasks();

    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(2);
  });

  it('schedules no timer when the tab is hidden at init', async () => {
    const doc = makeDocument('hidden');
    const { instance, wire } = await makeImportStatusPoll(doc);

    instance.init();

    expect(vi.getTimerCount()).toBe(0);
    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).not.toHaveBeenCalled();
  });

  it('stops on visible → hidden and resumes with one check on hidden → visible', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeImportStatusPoll(doc);
    instance.init();

    doc.visibilityState = 'hidden';
    doc.dispatch('visibilitychange');
    expect(vi.getTimerCount()).toBe(0);

    vi.advanceTimersByTime(9000);
    expect(wire.checkImportStatus).not.toHaveBeenCalled();

    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(1);
    await flushMicrotasks();

    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(2);
  });

  it('requests nothing while the browser is offline', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeImportStatusPoll(doc);
    instance.init();

    vi.stubGlobal('navigator', { onLine: false });
    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).not.toHaveBeenCalled();

    vi.stubGlobal('navigator', { onLine: true });
    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(1);
  });

  it('removes the listener and timer on destroy', async () => {
    const doc = makeDocument('visible');
    const { instance } = await makeImportStatusPoll(doc);
    instance.init();
    expect(doc.listenerCount('visibilitychange')).toBe(1);
    expect(vi.getTimerCount()).toBe(1);

    instance.destroy();

    expect(doc.listenerCount('visibilitychange')).toBe(0);
    expect(vi.getTimerCount()).toBe(0);
  });

  it('creates neither a timer nor a listener when interval is 0', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeImportStatusPoll(doc, '0');

    instance.init();

    expect(vi.getTimerCount()).toBe(0);
    expect(doc.listenerCount('visibilitychange')).toBe(0);

    doc.dispatch('visibilitychange');
    expect(wire.checkImportStatus).not.toHaveBeenCalled();
  });

  it('drops ticks while a status check is still in flight', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeImportStatusPoll(doc);

    /** @type {(value?: unknown) => void} */
    let resolveCheck;
    wire.checkImportStatus.mockImplementation(
      () => new Promise((resolve) => {
        resolveCheck = resolve;
      }),
    );

    instance.init();
    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(1);
    expect(instance._checking).toBe(true);

    // Two ticks land while the request is pending: neither may stack a call.
    vi.advanceTimersByTime(6000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(1);

    resolveCheck();
    await flushMicrotasks();
    expect(instance._checking).toBe(false);

    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(2);
  });

  it('does not duplicate the immediate check when a tick is still in flight', async () => {
    const doc = makeDocument('visible');
    const { instance, wire } = await makeImportStatusPoll(doc);

    /** @type {(value?: unknown) => void} */
    let resolveCheck;
    wire.checkImportStatus.mockImplementation(
      () => new Promise((resolve) => {
        resolveCheck = resolve;
      }),
    );

    instance.init();
    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(1);

    doc.visibilityState = 'hidden';
    doc.dispatch('visibilitychange');
    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');

    // The return-to-tab check is dropped; the in-flight one still owns the
    // request, so no second call is issued.
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(1);

    resolveCheck();
    await flushMicrotasks();

    vi.advanceTimersByTime(3000);
    expect(wire.checkImportStatus).toHaveBeenCalledTimes(2);
  });
});
