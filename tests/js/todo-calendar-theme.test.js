import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * #2393: FullCalendar v7's classic theme switches its palette on the
 * `data-color-scheme` attribute driven by the `colorScheme` option. The
 * calendar used to be built without it and never followed runtime theme
 * changes, so it stayed light in every dark theme.
 */

let mod;

async function load() {
  vi.resetModules();
  mod = await import('../../resources/js/todo-calendar.js');
}

function makeWindow() {
  const listeners = new Map();
  return {
    calendarInstance: undefined,
    addEventListener(type, callback) {
      if (!listeners.has(type)) listeners.set(type, new Set());
      listeners.get(type).add(callback);
    },
    removeEventListener(type, callback) {
      listeners.get(type)?.delete(callback);
    },
    dispatch(type, event = {}) {
      for (const callback of [...(listeners.get(type) || [])]) callback(event);
    },
    listenerCount(type) {
      return listeners.get(type)?.size ?? 0;
    },
  };
}

function stubDocumentColorScheme(colorScheme) {
  const root = {};
  vi.stubGlobal('document', { documentElement: root });
  vi.stubGlobal('getComputedStyle', () => ({ colorScheme }));
}

beforeEach(async () => {
  await load();
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.resetModules();
});

describe('resolveCalendarColorScheme', () => {
  it('returns dark when the root computed color-scheme includes dark', () => {
    stubDocumentColorScheme('dark');
    expect(mod.resolveCalendarColorScheme()).toBe('dark');
  });

  it('returns light for a light color-scheme and when the DOM is unavailable', () => {
    stubDocumentColorScheme('light');
    expect(mod.resolveCalendarColorScheme()).toBe('light');

    vi.stubGlobal('document', undefined);
    expect(mod.resolveCalendarColorScheme()).toBe('light');
  });
});

describe('syncCalendarColorScheme', () => {
  it('sets the FullCalendar colorScheme option once per actual change', () => {
    const calendar = { setOption: vi.fn() };

    expect(mod.syncCalendarColorScheme(calendar, 'dark')).toBe(true);
    expect(calendar.setOption).toHaveBeenCalledWith('colorScheme', 'dark');

    // Same scheme again is a no-op (listeners can fire repeatedly).
    expect(mod.syncCalendarColorScheme(calendar, 'dark')).toBe(false);
    expect(calendar.setOption).toHaveBeenCalledTimes(1);

    expect(mod.syncCalendarColorScheme(calendar, 'light')).toBe(true);
    expect(calendar.setOption).toHaveBeenLastCalledWith('colorScheme', 'light');
  });

  it('tolerates missing instances or setOption', () => {
    expect(mod.syncCalendarColorScheme(null, 'dark')).toBe(false);
    expect(mod.syncCalendarColorScheme(undefined, 'dark')).toBe(false);
    expect(mod.syncCalendarColorScheme({}, 'dark')).toBe(false);
  });
});

describe('attachCalendarThemeListeners', () => {
  it('syncs on theme-changed / theme-changed-class and removes all listeners on detach', () => {
    const win = makeWindow();
    const calendar = { setOption: vi.fn() };
    win.calendarInstance = calendar;

    stubDocumentColorScheme('dark');
    const detach = mod.attachCalendarThemeListeners(win);

    expect(win.listenerCount('theme-changed')).toBe(1);
    expect(win.listenerCount('theme-changed-class')).toBe(1);
    expect(win.listenerCount('storage')).toBe(1);

    win.dispatch('theme-changed');
    expect(calendar.setOption).toHaveBeenCalledWith('colorScheme', 'dark');

    stubDocumentColorScheme('light');
    win.dispatch('theme-changed-class');
    expect(calendar.setOption).toHaveBeenLastCalledWith('colorScheme', 'light');

    detach();
    expect(win.listenerCount('theme-changed')).toBe(0);
    expect(win.listenerCount('theme-changed-class')).toBe(0);
    expect(win.listenerCount('storage')).toBe(0);
  });

  it('syncs on cross-tab storage events only for the app theme keys', () => {
    const win = makeWindow();
    const calendar = { setOption: vi.fn() };
    win.calendarInstance = calendar;

    stubDocumentColorScheme('dark');
    const detach = mod.attachCalendarThemeListeners(win);

    win.dispatch('storage', { key: 'unrelated' });
    expect(calendar.setOption).not.toHaveBeenCalled();

    win.dispatch('storage', { key: 'mary-theme' });
    expect(calendar.setOption).toHaveBeenCalledWith('colorScheme', 'dark');

    detach();
  });
});
