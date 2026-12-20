import { describe, expect, it, vi } from 'vitest';

import { registerMaryComponents } from '../../resources/js/mary-components.js';

// The component factory is registered through `Alpine.data()`; a minimal stub
// captures it without mounting Alpine. `init()` reads the options block and
// caches the root element's data attributes on the instance, so the helper
// supplies both through a stand-in root element.
function makeChoices({ single = false, options = [], selection = null, optionValue = 'id', optionLabel = 'label' } = {}) {
  let factory;
  registerMaryComponents({
    data: (name, cb) => {
      if (name === 'maryChoices') factory = cb;
    },
  });

  vi.stubGlobal('document', { addEventListener: () => {} });
  const choices = factory();
  choices.$el = {
    dataset: { single: String(single), optionValue, optionLabel },
    querySelector: () => ({ textContent: JSON.stringify(options) }),
  };
  choices.$watch = () => {};
  choices.$nextTick = () => {};
  choices.init();
  vi.unstubAllGlobals();

  choices.selection = selection;

  return choices;
}

describe('maryChoices single selection', () => {
  it('selectedOptions matches the option loosely (string selection vs numeric id)', () => {
    const options = [
      { id: 1, label: 'A' },
      { id: 2, label: 'B' },
    ];
    const choices = makeChoices({ single: true, options, selection: '1' });

    expect(choices.selectedOptions).toEqual([{ id: 1, label: 'A' }]);
  });

  it('isSelectionEmpty is true for null and empty string', () => {
    expect(makeChoices({ single: true, selection: null }).isSelectionEmpty).toBe(true);
    expect(makeChoices({ single: true, selection: '' }).isSelectionEmpty).toBe(true);
    expect(makeChoices({ single: true, selection: 5 }).isSelectionEmpty).toBe(false);
  });

  it('honours a custom option value key', () => {
    const choices = makeChoices({
      single: true,
      options: [{ value: 'a', label: 'A' }],
      selection: 'a',
      optionValue: 'value',
    });

    expect(choices.selectedOptions).toEqual([{ value: 'a', label: 'A' }]);
  });

  it('keeps the root option keys when evaluated from a descendant element', () => {
    const choices = makeChoices({
      options: [{ id: 1, name: 'manage_roles', label: 'مدیریت نقش‌ها' }],
      selection: ['manage_roles'],
      optionValue: 'name',
      optionLabel: 'label',
    });

    // Alpine evaluates selectedOptions on the x-for <template> and
    // optionLabel() on the chip's <span>, whose `$el` has no option data.
    choices.$el = { dataset: {} };

    expect(choices.selectedOptions).toEqual([{ id: 1, name: 'manage_roles', label: 'مدیریت نقش‌ها' }]);
    expect(choices.optionLabel(choices.selectedOptions[0])).toBe('مدیریت نقش‌ها');
  });
});

describe('maryChoices selected label rendering (#2408)', () => {
  it('resolves the visible label for the server-rendered option-label key', () => {
    const options = [
      { id: 1, name: 'admin', label: 'مدیر سامانه' },
      { id: 2, name: 'operator', label: 'اپراتور' },
    ];
    const choices = makeChoices({ options, selection: [1, 2], optionLabel: 'label' });

    expect(choices.selectedOptions.map((o) => choices.optionLabel(o))).toEqual(['مدیر سامانه', 'اپراتور']);
  });

  it('uses the configured option-label key for permission name options', () => {
    const options = [
      { id: 1, name: 'manage_users', label: 'مدیریت کاربران' },
      { id: 2, name: 'manage_roles', label: 'مدیریت نقش‌ها' },
    ];
    const choices = makeChoices({
      options,
      selection: ['manage_roles'],
      optionValue: 'name',
      optionLabel: 'label',
    });

    expect(choices.selectedOptions.map((o) => choices.optionLabel(o))).toEqual(['مدیریت نقش‌ها']);
  });

  it('renders an empty label instead of throwing for an unresolved selection', () => {
    const choices = makeChoices({ options: [{ id: 1, label: 'A' }], selection: [1, 3] });

    expect(choices.optionLabel(undefined)).toBe('');
    expect(choices.optionLabel({ id: 2 })).toBe('');
  });

  it('shows the label immediately after adding and keeps other labels after removing', () => {
    const options = [
      { id: 1, label: 'نقش یک' },
      { id: 2, label: 'نقش دو' },
      { id: 3, label: 'نقش سه' },
    ];
    const choices = makeChoices({ options, selection: [1, 2] });
    choices.$refs = {
      searchInput: { focus: () => {}, dispatchEvent: () => {} },
    };

    choices.toggle(3);
    expect(choices.selection).toEqual([1, 2, 3]);
    expect(choices.selectedOptions.map((o) => choices.optionLabel(o))).toEqual(['نقش یک', 'نقش دو', 'نقش سه']);

    choices.toggle(2);
    expect(choices.selection).toEqual([1, 3]);
    expect(choices.selectedOptions.map((o) => choices.optionLabel(o))).toEqual(['نقش یک', 'نقش سه']);
  });
  it('removes a chip without reopening the list', () => {
    const options = [
      { id: 1, label: 'نقش یک' },
      { id: 2, label: 'نقش دو' },
    ];
    const choices = makeChoices({ options, selection: [1, 2] });
    const focus = vi.fn();
    const dispatchEvent = vi.fn();
    choices.$refs = { searchInput: { focus, dispatchEvent } };
    choices.focused = false;

    // The chip remove icon calls toggle(value, true) with @click.stop.prevent:
    // keepOpen must leave a closed list closed, and .prevent stops the wrapping
    // label's activation from forwarding focus to the search input (whose
    // @focus calls focus() and reopens the list over the save button) (#2408).
    choices.toggle(2, true);

    expect(choices.selection).toEqual([1]);
    expect(choices.focused).toBe(false);
    expect(focus).not.toHaveBeenCalled();
    expect(dispatchEvent).toHaveBeenCalledWith(expect.objectContaining({ detail: { value: [1] } }));
    expect(choices.selectedOptions.map((o) => choices.optionLabel(o))).toEqual(['نقش یک']);
  });
});

describe('maryChoices multi selection', () => {
  it('maps each selected value to its option, keeping order', () => {
    const options = [
      { id: 1, label: 'A' },
      { id: 2, label: 'B' },
    ];
    const choices = makeChoices({ single: false, options, selection: [2, 1] });

    expect(choices.selectedOptions).toEqual([
      { id: 2, label: 'B' },
      { id: 1, label: 'A' },
    ]);
  });

  it('pins the current behaviour: a value absent from options yields undefined', () => {
    // Known rough edge, pinned deliberately (issue #1944 finding) — do NOT fix here.
    const choices = makeChoices({ single: false, options: [{ id: 1, label: 'A' }], selection: [1, 3] });

    expect(choices.selectedOptions).toEqual([{ id: 1, label: 'A' }, undefined]);
  });

  it('isAllSelected is false when there are no options', () => {
    const choices = makeChoices({ single: false, options: [], selection: [] });

    expect(choices.isAllSelected).toBe(false);
    expect(choices.isSelectionEmpty).toBe(true);
  });

  it('isAllSelected is false when the selection does not cover every option', () => {
    const options = [
      { id: 1, label: 'A' },
      { id: 2, label: 'B' },
    ];
    const choices = makeChoices({ single: false, options, selection: [1, 3] });

    expect(choices.isAllSelected).toBe(false);
  });

  it('isAllSelected is true only when every option value is selected', () => {
    const options = [
      { id: 1, label: 'A' },
      { id: 2, label: 'B' },
    ];

    expect(makeChoices({ options, selection: [1, 2] }).isAllSelected).toBe(true);
    expect(makeChoices({ options, selection: [1] }).isAllSelected).toBe(false);
  });
});
