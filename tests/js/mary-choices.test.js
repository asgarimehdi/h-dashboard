import { describe, expect, it } from 'vitest';

import { registerMaryComponents } from '../../resources/js/mary-components.js';

// The component factory is registered through `Alpine.data()`; a minimal stub
// captures it without mounting Alpine. `optionValueKey()` reads `$el.dataset`,
// so every instance gets a bare element stand-in.
function makeChoices({ single = false, options = [], selection = null } = {}) {
  let factory;
  registerMaryComponents({
    data: (name, cb) => {
      if (name === 'maryChoices') factory = cb;
    },
  });

  const choices = factory();
  choices.$el = { dataset: {} };
  choices.isSingle = single;
  choices.options = options;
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
    const choices = makeChoices({ single: true, options: [{ value: 'a', label: 'A' }], selection: 'a' });
    choices.$el.dataset.optionValue = 'value';

    expect(choices.selectedOptions).toEqual([{ value: 'a', label: 'A' }]);
  });
});

describe('maryChoices selected label rendering (#2408)', () => {
  it('resolves the visible label for the server-rendered option-label key', () => {
    const options = [
      { id: 1, name: 'admin', label: 'مدیر سامانه' },
      { id: 2, name: 'operator', label: 'اپراتور' },
    ];
    const choices = makeChoices({ options, selection: [1, 2] });
    choices.$el.dataset.optionLabel = 'label';

    expect(choices.selectedOptions.map((o) => choices.optionLabel(o))).toEqual(['مدیر سامانه', 'اپراتور']);
  });

  it('uses the configured option-label key for permission name options', () => {
    const options = [
      { id: 1, name: 'manage_users', label: 'مدیریت کاربران' },
      { id: 2, name: 'manage_roles', label: 'مدیریت نقش‌ها' },
    ];
    const choices = makeChoices({ options, selection: ['manage_roles'] });
    choices.$el.dataset.optionValue = 'name';
    choices.$el.dataset.optionLabel = 'label';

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
