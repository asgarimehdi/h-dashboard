// @ts-check
/**
 * Safe heat-weight helpers for the disease map (#2432).
 *
 * Small-cell suppression (#2430) turns counts in 1..4 into `cases: null` /
 * `rate: null` with `suppressed: true`. A suppressed cell must never receive a
 * numeric heat weight: `null` is not `0`, and `Number(null) || 0` would make a
 * hidden 1..4 cell indistinguishable from a precise zero.
 *
 * Region weights come from the server's `class` and `meta.classes` / `breaks`
 * (#1245 decision ه); the client never recomputes quantile breaks.
 */

/** Quantile classes, light → dark (sequential blues, readable for colour-vision deficiency). */
export const DISEASE_COLORS = ['#eff3ff', '#bdd7e7', '#6baed6', '#3182bd', '#08519c'];

/** No rate can be computed (e.g. missing population) — neutral grey. */
export const DISEASE_NO_DATA_COLOR = '#9ca3af';

/** Suppressed cell (count 1..4) — neutral grey, no heat weight. */
export const DISEASE_SUPPRESSED_COLOR = '#6b7280';

/** Exact zero cases — neutral, not heat. */
export const DISEASE_HEAT_ZERO_COLOR = '#cbd5e1';

/** Single client mirror of `DiseaseAggregationService::MIN_CELL`. */
export const DISEASE_MIN_CELL = 5;

/**
 * Parse a numeric value without turning null/empty into zero.
 * @param {any} value
 * @returns {number | null}
 */
export function numericOrNull(value) {
  if (value === null || value === undefined || value === '' || value === '—') return null;

  const number = Number(value);

  return Number.isFinite(number) ? number : null;
}

/**
 * Heat weight for a unit feature. Suppressed/missing counts have no weight
 * (`null`); exact zero has weight 0; a non-suppressed count below MIN_CELL is
 * defensive-only and also gets no weight.
 * @param {Record<string, any>} props
 * @returns {number | null}
 */
export function unitHeatWeight(props) {
  if (!props || props.suppressed === true) return null;

  const cases = numericOrNull(props.cases);

  if (cases === null) return null;
  if (cases === 0) return 0;
  if (cases >= DISEASE_MIN_CELL) return cases;

  return null;
}

/**
 * Server-assigned quantile class for a region heat cell, or null when the
 * cell is suppressed / has no computable rate / carries no valid class.
 * @param {Record<string, any>} props
 * @param {Record<string, any> | null | undefined} meta
 * @returns {number | null}
 */
export function regionHeatClass(props, meta) {
  if (!props || props.suppressed === true) return null;
  if (numericOrNull(props.rate) === null) return null;

  const classValue = numericOrNull(props.class);

  if (classValue === null || !Number.isInteger(classValue)) return null;

  const classesValue = meta ? numericOrNull(meta.classes) : null;
  const classes = classesValue !== null && classesValue > 0 ? Math.floor(classesValue) : DISEASE_COLORS.length;

  if (classValue < 0 || classValue >= classes) return null;

  return classValue;
}

/**
 * Normalized region heat weight in (0, 1] from the server class (never from a
 * client-side break recomputation).
 * @param {Record<string, any>} props
 * @param {Record<string, any> | null | undefined} meta
 * @returns {number | null}
 */
export function regionHeatWeight(props, meta) {
  const cls = regionHeatClass(props, meta);

  if (cls === null) return null;

  const classesValue = meta ? numericOrNull(meta.classes) : null;
  const classes = classesValue !== null && classesValue > 0 ? Math.floor(classesValue) : DISEASE_COLORS.length;

  return (cls + 1) / classes;
}

/**
 * @param {any} classIndex
 * @returns {string}
 */
export function diseaseColor(classIndex) {
  const index = Number.isInteger(Number(classIndex)) ? Number(classIndex) : 0;

  return DISEASE_COLORS[Math.min(Math.max(index, 0), DISEASE_COLORS.length - 1)];
}

/**
 * Continuous heat fill for a unit weight, scaled against the largest weight in
 * the current payload. Returns null for suppressed/weightless cells.
 * @param {number | null} weight
 * @param {number | null} maxWeight
 * @returns {string | null}
 */
export function unitHeatFill(weight, maxWeight) {
  if (weight === null) return null;
  if (weight <= 0) return DISEASE_HEAT_ZERO_COLOR;

  const max = maxWeight !== null && maxWeight > 0 ? maxWeight : weight;
  const ratio = Math.max(0, Math.min(1, weight / max));
  const index = Math.min(DISEASE_COLORS.length - 1, Math.floor(ratio * DISEASE_COLORS.length));

  return diseaseColor(index);
}
