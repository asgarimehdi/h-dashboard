import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * #2151: Highcharts 13 injects its palette CSS at runtime with a hard-coded
 * nonce, which `CspPolicy` blocks (style-src-elem) on every chart page. The
 * fix is the documented `palette.injectCSS: false` + app.css import; this
 * test pins the wiring so a future palette change can't silently turn the
 * injection back on.
 */
let configureHighcharts;

async function load() {
  vi.resetModules();
  ({ configureHighcharts } = await import('../../resources/js/highcharts-setup.js'));
}

/** @returns {{ setOptions: ReturnType<typeof vi.fn> }} */
function fakeHighcharts() {
  return { setOptions: vi.fn() };
}

beforeEach(async () => {
  await load();
});

afterEach(() => {
  vi.resetModules();
});

describe('configureHighcharts', () => {
  it('disables runtime CSS injection and follows the app colour scheme', () => {
    const highcharts = fakeHighcharts();

    configureHighcharts(highcharts);

    expect(highcharts.setOptions).toHaveBeenCalledTimes(1);
    expect(highcharts.setOptions).toHaveBeenCalledWith({
      palette: { injectCSS: false, colorScheme: 'inherit' },
    });
  });

  it('is idempotent across chart modules (one setOptions per page)', () => {
    const first = fakeHighcharts();
    const second = fakeHighcharts();

    configureHighcharts(first);
    configureHighcharts(second);

    expect(first.setOptions).toHaveBeenCalledTimes(1);
    expect(second.setOptions).not.toHaveBeenCalled();
  });

  it('does nothing before Highcharts has loaded', () => {
    expect(() => configureHighcharts(undefined)).not.toThrow();
    expect(() => configureHighcharts(null)).not.toThrow();

    // A later call still configures the real instance.
    const highcharts = fakeHighcharts();
    configureHighcharts(highcharts);

    expect(highcharts.setOptions).toHaveBeenCalledTimes(1);
  });

  it('tolerates an instance without setOptions', () => {
    expect(() => configureHighcharts({})).not.toThrow();
  });
});
