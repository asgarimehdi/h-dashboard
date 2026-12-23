import { describe, expect, it } from 'vitest';

import {
  DISEASE_HEAT_ZERO_COLOR,
  DISEASE_SUPPRESSED_COLOR,
  diseaseColor,
  numericOrNull,
  regionHeatClass,
  regionHeatWeight,
  unitHeatFill,
  unitHeatWeight,
} from '../../resources/js/disease-heat.js';

describe('disease heat weights (#2432)', () => {
  it('gives a suppressed unit cell no heat weight even when cases is null', () => {
    expect(unitHeatWeight({ cases: null, suppressed: true })).toBeNull();
    expect(unitHeatWeight({ cases: 2, suppressed: true })).toBeNull();
    expect(unitHeatFill(unitHeatWeight({ cases: null, suppressed: true }), 20)).toBeNull();
  });

  it('never converts a null count into zero', () => {
    expect(unitHeatWeight({ cases: null, suppressed: false })).toBeNull();
    expect(unitHeatWeight({ cases: null, suppressed: false })).not.toBe(0);
    expect(unitHeatWeight({})).toBeNull();
    expect(unitHeatWeight({ cases: 0, suppressed: false })).toBe(0);
    expect(unitHeatFill(0, 20)).toBe(DISEASE_HEAT_ZERO_COLOR);
  });

  it('weights only non-suppressed unit counts >= MIN_CELL', () => {
    expect(unitHeatWeight({ cases: 5, suppressed: false })).toBe(5);
    expect(unitHeatWeight({ cases: 12, suppressed: false })).toBe(12);
    // Defensive contract violation: 1..4 without the flag is not heat.
    expect(unitHeatWeight({ cases: 3, suppressed: false })).toBeNull();
  });

  it('uses the server class for region heat and never a null rate', () => {
    const meta = { classes: 5, breaks: [1, 2, 3, 4] };

    expect(regionHeatClass({ rate: null, class: null, suppressed: true }, meta)).toBeNull();
    expect(regionHeatClass({ rate: null, class: null, suppressed: false }, meta)).toBeNull();
    expect(regionHeatClass({ rate: 7, class: 2, suppressed: false }, meta)).toBe(2);
    expect(regionHeatWeight({ rate: 7, class: 2, suppressed: false }, meta)).toBeCloseTo(0.6);
    expect(regionHeatWeight({ rate: 7, class: 9, suppressed: false }, meta)).toBeNull();
  });

  it('maps classes into the accessible sequential palette', () => {
    expect(diseaseColor(0)).toBe('#eff3ff');
    expect(diseaseColor(4)).toBe('#08519c');
    expect(diseaseColor(99)).toBe('#08519c');
    expect(unitHeatFill(20, 20)).toBe('#08519c');
  });

  it('numericOrNull distinguishes null/empty from zero', () => {
    expect(numericOrNull(null)).toBeNull();
    expect(numericOrNull(undefined)).toBeNull();
    expect(numericOrNull('')).toBeNull();
    expect(numericOrNull('—')).toBeNull();
    expect(numericOrNull(0)).toBe(0);
    expect(numericOrNull('0')).toBe(0);
    expect(DISEASE_SUPPRESSED_COLOR).toBeTruthy();
  });
});
