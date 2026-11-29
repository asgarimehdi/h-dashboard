import { afterEach, describe, expect, it, vi } from 'vitest';

// zabbix-gauges.js touches `window` and `document` at module scope, so the
// globals are stubbed BEFORE the dynamic import. The gauge getters themselves
// need no DOM: a bare factory instance is enough.
async function makeGauge() {
  vi.stubGlobal('window', {});
  vi.stubGlobal('document', { addEventListener() {} });

  const { registerSignalGauge } = await import('../../resources/js/zabbix-gauges.js');
  let factory;
  registerSignalGauge({
    data: (name, cb) => {
      if (name === 'signalGauge') factory = cb;
    },
  });

  return factory();
}

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.resetModules();
});

describe('signalGauge formatting', () => {
  it('displaySignal renders one decimal or an em dash', async () => {
    const gauge = await makeGauge();

    expect(gauge.displaySignal).toBe('—');
    gauge.signal = 50;
    expect(gauge.displaySignal).toBe('50.0');
    gauge.signal = 50.04;
    expect(gauge.displaySignal).toBe('50.0');
  });

  it('displayFrequency renders one decimal or an em dash', async () => {
    const gauge = await makeGauge();

    expect(gauge.displayFrequency).toBe('—');
    gauge.frequency = 2412.54;
    expect(gauge.displayFrequency).toBe('2412.5');
  });

  it('displayResponseTime always returns a string', async () => {
    const gauge = await makeGauge();

    expect(gauge.displayResponseTime).toBe('—');
    gauge.responseTime = 0.0004;
    expect(gauge.displayResponseTime).toBe('0.4');
    gauge.responseTime = 0.0009;
    expect(gauge.displayResponseTime).toBe('0.9');
    gauge.responseTime = 0.001;
    expect(gauge.displayResponseTime).toBe('1');
    gauge.responseTime = 0.0042;
    expect(gauge.displayResponseTime).toBe('4');
    gauge.responseTime = 0.012;
    expect(gauge.displayResponseTime).toBe('12');
  });

  it('responseTimeColorClass follows the 3ms / 7ms thresholds', async () => {
    const gauge = await makeGauge();

    expect(gauge.responseTimeColorClass).toBe('text-base-content');
    gauge.responseTime = 0.002;
    expect(gauge.responseTimeColorClass).toBe('text-success');
    gauge.responseTime = 0.003;
    expect(gauge.responseTimeColorClass).toBe('text-warning');
    gauge.responseTime = 0.007;
    expect(gauge.responseTimeColorClass).toBe('text-warning');
    gauge.responseTime = 0.02;
    expect(gauge.responseTimeColorClass).toBe('text-error');
  });
});

describe('signalGauge dashOffset', () => {
  it('is the full circumference without a signal', async () => {
    const gauge = await makeGauge();

    expect(gauge.dashOffset).toBeCloseTo(2 * Math.PI * 45);
  });

  it('is zero at full signal and clamps above 100', async () => {
    const gauge = await makeGauge();

    gauge.signal = 100;
    expect(gauge.dashOffset).toBeCloseTo(0);

    gauge.signal = 150;
    expect(gauge.dashOffset).toBeCloseTo(0);
  });

  it('is half the circumference at 50%', async () => {
    const gauge = await makeGauge();

    gauge.signal = 50;
    expect(gauge.dashOffset).toBeCloseTo(Math.PI * 45);
  });
});

// #1914: the wireless poller must honour Page Visibility. These tests run the
// real `setupZabbixPoller()` against a fake `document` so the timer/listener
// lifecycle is observed, not just the source text.
function makeDocument({ visibility = 'visible', block = '["1"]' } = {}) {
  const listeners = new Map();

  return {
    visibilityState: visibility,
    block,
    getElementById(id) {
      return id === 'wireless-item-ids' && this.block != null ? { textContent: this.block } : null;
    },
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

async function setupPoller(doc) {
  const fetchMock = vi.fn(async () => ({ ok: true, status: 200, json: async () => ({}) }));
  vi.stubGlobal('window', {});
  vi.stubGlobal('document', doc);
  vi.stubGlobal('localStorage', { getItem: () => null });
  vi.stubGlobal('fetch', fetchMock);

  const { setupZabbixPoller } = await import('../../resources/js/zabbix-gauges.js');
  setupZabbixPoller();

  return fetchMock;
}

async function flush() {
  await vi.advanceTimersByTimeAsync(0);
}

describe('setupZabbixPoller visibility', () => {
  it('does not fetch or schedule a timer when the tab is hidden at setup', async () => {
    vi.useFakeTimers();
    const doc = makeDocument({ visibility: 'hidden' });

    const fetchMock = await setupPoller(doc);
    await flush();

    expect(fetchMock).not.toHaveBeenCalled();
    expect(vi.getTimerCount()).toBe(0);
  });

  it('fetches once and schedules one timer on hidden → visible', async () => {
    vi.useFakeTimers();
    const doc = makeDocument({ visibility: 'hidden' });

    const fetchMock = await setupPoller(doc);
    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');
    await flush();

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(1);
  });

  it('stops the timer on visible → hidden without fetching again', async () => {
    vi.useFakeTimers();
    const doc = makeDocument({ visibility: 'visible' });

    const fetchMock = await setupPoller(doc);
    await flush();
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(1);

    doc.visibilityState = 'hidden';
    doc.dispatch('visibilitychange');
    await flush();

    expect(vi.getTimerCount()).toBe(0);
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('removes the previous visibility listener before the no-gauges early return', async () => {
    vi.useFakeTimers();
    const doc = makeDocument({ visibility: 'visible' });

    const fetchMock = await setupPoller(doc);
    await flush();
    expect(doc.listenerCount('visibilitychange')).toBe(1);

    // Navigation to a page without gauges: the poller re-runs, hits the
    // `#wireless-item-ids` guard, and must still tear the old listener down.
    doc.block = null;
    const { setupZabbixPoller } = await import('../../resources/js/zabbix-gauges.js');
    setupZabbixPoller();

    expect(doc.listenerCount('visibilitychange')).toBe(0);
    expect(vi.getTimerCount()).toBe(0);

    doc.visibilityState = 'visible';
    doc.dispatch('visibilitychange');
    await flush();
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });
});
