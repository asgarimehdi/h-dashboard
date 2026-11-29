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
