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

/**
 * Warm sequential palette for the choropleth view (#2446). It is sampled from
 * the same warm gradient as the continuous heat surface so the two views and
 * their legends stay coherent.
 */
export const DISEASE_COLORS = ['#ffffb2', '#fecc5c', '#fd8d3c', '#f03b20', '#6a0dad'];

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

// ---------------------------------------------------------------------------
// Continuous heat surface (#2436)
//
// The renderer is a plain Canvas layer drawn on the existing Leaflet 1.9.4
// map — no new dependency. One gradient is the single source of truth for the
// painted surface and the legend, so the two can never drift apart.
// ---------------------------------------------------------------------------

/** Maximum alpha at a heat blob centre; keeps basemap and boundaries readable. */
export const DISEASE_HEAT_MAX_OPACITY = 0.75;

/**
 * Warm multi-stop density gradient (#2446), shared by the Canvas surface and
 * every legend swatch/bar. Pale yellow at low density, yellow → orange → red
 * → dark red → purple at the peak. Chosen for contrast on both the muted
 * light and inverted dark basemaps; there is no blue stop in the heat scale.
 */
export const DISEASE_HEAT_GRADIENT = [
  { offset: 0, color: '#ffffb2' },
  { offset: 0.25, color: '#fecc5c' },
  { offset: 0.45, color: '#fd8d3c' },
  { offset: 0.65, color: '#f03b20' },
  { offset: 0.85, color: '#bd0026' },
  { offset: 1, color: '#6a0dad' },
];

/** Non-linear alpha shaping for the LUT: low density stays visible, peaks stay capped. */
export const DISEASE_HEAT_ALPHA_GAMMA = 0.6;

/** Minimum pre-cap alpha for any non-zero field value (visibility floor). */
export const DISEASE_HEAT_ALPHA_FLOOR = 0.12;

/** Zoom-aware surface radius anchors: ~64px at province zoom → ~30px at close zoom. */
export const DISEASE_HEAT_RADIUS_LOW = 64;
export const DISEASE_HEAT_RADIUS_HIGH = 30;

/** Intensity anchors: full effect at low zoom, eased to 0.7 at close zoom. */
export const DISEASE_HEAT_INTENSITY_LOW = 1;
export const DISEASE_HEAT_INTENSITY_HIGH = 0.7;

/**
 * Map theme preferences (#2446). The mode is persisted separately from the
 * global app theme (`mary-theme` / `mary-class`) so a manual map choice never
 * mutates the application theme.
 */
export const MAP_THEME_STORAGE_KEY = 'disease-map-theme';
export const MAP_THEME_MODES = ['auto', 'light', 'dark'];
export const DARK_APP_THEMES = [
  'dark',
  'synthwave',
  'coffee',
  'luxury',
  'abyss',
  'aqua',
  'black',
  'business',
  'dim',
  'dracula',
  'forest',
  'halloween',
  'night',
  'sunset',
];

/**
 * Normalize a stored/selected map theme mode; invalid values fall back to auto.
 * @param {any} value
 * @returns {'auto' | 'light' | 'dark'}
 */
export function normalizeMapThemeMode(value) {
  const normalized = typeof value === 'string' ? value.trim().toLowerCase() : '';

  return MAP_THEME_MODES.includes(normalized) ? /** @type {'auto' | 'light' | 'dark'} */ (normalized) : 'auto';
}

/**
 * Parse a localStorage value using the app's JSON-stringified preference
 * format, tolerating legacy plain strings and invalid storage.
 * @param {string | null | undefined} raw
 * @returns {'auto' | 'light' | 'dark'}
 */
export function parseMapThemeMode(raw) {
  if (raw === null || raw === undefined) return 'auto';

  let parsed = raw;

  if (typeof raw === 'string') {
    const trimmed = raw.trim();

    if (trimmed.startsWith('"') && trimmed.endsWith('"')) {
      try {
        parsed = JSON.parse(trimmed);
      } catch {
        parsed = trimmed.replaceAll('"', '');
      }
    } else {
      parsed = trimmed;
    }
  }

  return normalizeMapThemeMode(parsed);
}

/**
 * Resolve the applied map theme from the selected mode, the app's
 * `data-theme` value, and the OS preference fallback for a fresh visit.
 * @param {any} mode
 * @param {string | null | undefined} appTheme
 * @param {boolean} [prefersDark]
 * @returns {'light' | 'dark'}
 */
export function resolveMapTheme(mode, appTheme, prefersDark = false) {
  const normalized = normalizeMapThemeMode(mode);

  if (normalized === 'light' || normalized === 'dark') return normalized;

  const theme = typeof appTheme === 'string' ? appTheme.trim().toLowerCase() : '';

  if (theme) return DARK_APP_THEMES.includes(theme) ? 'dark' : 'light';

  return prefersDark ? 'dark' : 'light';
}

/**
 * Per-theme surface configuration (#2446). The same 0.75 cap and warm gradient
 * are used on both poles so the heat stays visible; tile filters live in the
 * scoped CSS. Kept pure so the four app-theme × map-theme combinations are
 * unit-testable.
 * @param {any} theme
 * @returns {{ theme: 'light' | 'dark', gradient: 'warm', opacityCap: number, tileFilter: 'muted' | 'inverted' }}
 */
export function heatMapThemeConfig(theme) {
  const resolved = theme === 'dark' ? 'dark' : 'light';

  return {
    theme: resolved,
    gradient: 'warm',
    opacityCap: DISEASE_HEAT_MAX_OPACITY,
    tileFilter: resolved === 'dark' ? 'inverted' : 'muted',
  };
}

/**
 * @param {number} value
 * @returns {number}
 */
function clamp01(value) {
  if (!Number.isFinite(value)) return 0;

  return Math.max(0, Math.min(1, value));
}

/**
 * @param {string} hex
 * @returns {[number, number, number]}
 */
function hexToRgb(hex) {
  const raw = String(hex).replace('#', '');
  const full =
    raw.length === 3
      ? raw
          .split('')
          .map((char) => char + char)
          .join('')
      : raw;

  return [
    parseInt(full.slice(0, 2), 16) || 0,
    parseInt(full.slice(2, 4), 16) || 0,
    parseInt(full.slice(4, 6), 16) || 0,
  ];
}

/**
 * @param {number} red
 * @param {number} green
 * @param {number} blue
 * @returns {string}
 */
function rgbToHex(red, green, blue) {
  const part = (/** @type {number} */ value) =>
    Math.max(0, Math.min(255, Math.round(value)))
      .toString(16)
      .padStart(2, '0');

  return `#${part(red)}${part(green)}${part(blue)}`;
}

/**
 * Sample the shared continuous gradient at a normalized intensity in [0, 1].
 * @param {number} ratio
 * @returns {string}
 */
export function heatGradientColorAt(ratio) {
  const value = clamp01(ratio);

  for (let index = 0; index < DISEASE_HEAT_GRADIENT.length - 1; index++) {
    const start = DISEASE_HEAT_GRADIENT[index];
    const end = DISEASE_HEAT_GRADIENT[index + 1];

    if (value <= end.offset) {
      const span = end.offset - start.offset;
      const local = span > 0 ? (value - start.offset) / span : 0;
      const from = hexToRgb(start.color);
      const to = hexToRgb(end.color);

      return rgbToHex(
        from[0] + (to[0] - from[0]) * local,
        from[1] + (to[1] - from[1]) * local,
        from[2] + (to[2] - from[2]) * local,
      );
    }
  }

  return DISEASE_HEAT_GRADIENT[DISEASE_HEAT_GRADIENT.length - 1].color;
}

/**
 * CSS gradient used by the legend bar/swatches — built from the same stops as
 * the painted heat surface. `to left` keeps the low end on the right for the
 * RTL Persian legend (کم → بسیار زیاد reads right-to-left matching the bar).
 * @returns {string}
 */
export function heatGradientCss() {
  const stops = DISEASE_HEAT_GRADIENT.map((stop) => `${stop.color} ${Math.round(stop.offset * 100)}%`).join(', ');

  return `linear-gradient(to left, ${stops})`;
}

/**
 * Smooth, clamped zoom-dependent surface configuration (#2446).
 *
 * Radius is ~64px at province zoom (z<=7) easing by smoothstep to ~30px at
 * close zoom (z>=13); intensity eases 1 → 0.7 and opacity stays under the
 * shared cap. No jump at the region/unit switch or between zoom steps.
 * @param {number | null | undefined} zoom
 * @returns {{ zoom: number, radius: number, intensity: number, opacity: number }}
 */
export function heatZoomConfig(zoom) {
  const parsed = numericOrNull(zoom);
  const z = parsed === null ? 8 : parsed;
  const t = clamp01((z - 7) / 6);
  const eased = t * t * (3 - 2 * t);

  return {
    zoom: z,
    radius: DISEASE_HEAT_RADIUS_LOW - (DISEASE_HEAT_RADIUS_LOW - DISEASE_HEAT_RADIUS_HIGH) * eased,
    intensity: DISEASE_HEAT_INTENSITY_LOW - (DISEASE_HEAT_INTENSITY_LOW - DISEASE_HEAT_INTENSITY_HIGH) * eased,
    opacity: DISEASE_HEAT_MAX_OPACITY * (1 - 0.12 * eased),
  };
}

/**
 * Non-linear LUT alpha for a normalized field ratio (#2446):
 * alpha = max(floor, ratio^gamma) * opacityCap, clamped to the cap.
 * Zero stays fully transparent; any positive cell gets a small visibility
 * floor so low-density yellow is readable, while hotspots reach the cap.
 * @param {number} ratio
 * @param {number} [opacityCap]
 * @returns {number}
 */
export function heatAlphaForRatio(ratio, opacityCap = DISEASE_HEAT_MAX_OPACITY) {
  const value = clamp01(ratio);

  if (value <= 0) return 0;

  const capValue = numericOrNull(opacityCap);
  const cap = Math.max(0, Math.min(DISEASE_HEAT_MAX_OPACITY, capValue === null ? DISEASE_HEAT_MAX_OPACITY : capValue));

  if (cap <= 0) return 0;

  const shaped = Math.max(DISEASE_HEAT_ALPHA_FLOOR, Math.pow(value, DISEASE_HEAT_ALPHA_GAMMA));

  return Math.min(cap, shaped * cap);
}

/**
 * Grid/cache bucket for a zoom level (#2436). Half-zoom steps keep the cache
 * small while avoiding visible recomputation on tiny zoom changes.
 * @param {number | null | undefined} zoom
 * @returns {number}
 */
export function heatZoomBucket(zoom) {
  const parsed = numericOrNull(zoom);
  const z = parsed === null ? 8 : parsed;

  return Math.round(z * 2) / 2;
}

/**
 * @param {number} weightRatio
 * @param {number | null | undefined} zoom
 * @returns {number}
 */
export function heatBlobRadius(weightRatio, zoom) {
  return heatZoomConfig(zoom).radius * (0.7 + 0.5 * clamp01(weightRatio));
}

/**
 * @param {number} weightRatio
 * @param {number | null | undefined} zoom
 * @returns {number}
 */
export function heatBlobStrength(weightRatio, zoom) {
  return Math.min(1, (0.35 + 0.65 * clamp01(weightRatio)) * heatZoomConfig(zoom).intensity);
}

/**
 * Normalize a GeoJSON Polygon/MultiPolygon into polygons of lenient rings
 * (`[[ring], ...]` outer first, then holes), skipping malformed coordinates.
 * @param {any} geometry
 * @returns {Array<Array<Array<[number, number]>>>}
 */
export function geometryPolygons(geometry) {
  if (!geometry || !Array.isArray(geometry.coordinates)) return [];

  const raw =
    geometry.type === 'Polygon' ? [geometry.coordinates] : geometry.type === 'MultiPolygon' ? geometry.coordinates : [];

  /** @type {Array<Array<Array<[number, number]>>>} */
  const polygons = [];

  for (const polygon of raw) {
    if (!Array.isArray(polygon) || polygon.length === 0) continue;

    const outer = ringPoints(polygon[0]);

    if (outer.length < 3) continue;

    const rings = [outer];

    for (let index = 1; index < polygon.length; index++) {
      const hole = ringPoints(polygon[index]);

      if (hole.length >= 3) rings.push(hole);
    }

    polygons.push(rings);
  }

  return polygons;
}

/**
 * @param {any} ring
 * @returns {Array<[number, number]>}
 */
function ringPoints(ring) {
  if (!Array.isArray(ring)) return [];

  /** @type {Array<[number, number]>} */
  const points = [];

  for (const point of ring) {
    if (Array.isArray(point) && point.length >= 2 && Number.isFinite(point[0]) && Number.isFinite(point[1])) {
      points.push([point[0], point[1]]);
    }
  }

  return points;
}

/**
 * @param {Array<[number, number]>} ring
 * @returns {number}
 */
function ringArea(ring) {
  let area = 0;

  for (let index = 0; index < ring.length; index++) {
    const next = (index + 1) % ring.length;
    area += ring[index][0] * ring[next][1] - ring[next][0] * ring[index][1];
  }

  return area / 2;
}

/**
 * @param {Array<[number, number]>} ring
 * @returns {[number, number]} [lng, lat]
 */
function ringCentroid(ring) {
  let twiceArea = 0;
  let cx = 0;
  let cy = 0;

  for (let index = 0; index < ring.length; index++) {
    const next = (index + 1) % ring.length;
    const factor = ring[index][0] * ring[next][1] - ring[next][0] * ring[index][1];
    twiceArea += factor;
    cx += (ring[index][0] + ring[next][0]) * factor;
    cy += (ring[index][1] + ring[next][1]) * factor;
  }

  if (Math.abs(twiceArea) < 1e-12) {
    const sum = ring.reduce(
      (acc, point) => {
        acc[0] += point[0];
        acc[1] += point[1];

        return acc;
      },
      [0, 0],
    );

    return [sum[0] / ring.length, sum[1] / ring.length];
  }

  return [cx / (3 * twiceArea), cy / (3 * twiceArea)];
}

/**
 * @param {number} lng
 * @param {number} lat
 * @param {Array<[number, number]>} ring
 * @returns {boolean}
 */
function pointInRing(lng, lat, ring) {
  let inside = false;

  for (let index = 0, previous = ring.length - 1; index < ring.length; previous = index++) {
    const [xi, yi] = ring[index];
    const [xj, yj] = ring[previous];
    const intersects = yi > lat !== yj > lat && lng < ((xj - xi) * (lat - yi)) / (yj - yi) + xi;

    if (intersects) inside = !inside;
  }

  return inside;
}

/**
 * @param {number} lng
 * @param {number} lat
 * @param {Array<Array<[number, number]>>} rings
 * @returns {boolean}
 */
function pointInRings(lng, lat, rings) {
  if (rings.length === 0 || !pointInRing(lng, lat, rings[0])) return false;

  for (let index = 1; index < rings.length; index++) {
    if (pointInRing(lng, lat, rings[index])) return false;
  }

  return true;
}

/**
 * @param {any} geometry
 * @param {number} lat
 * @param {number} lng
 * @returns {boolean}
 */
export function pointInGeometry(geometry, lat, lng) {
  return geometryPolygons(geometry).some((rings) => pointInRings(lng, lat, rings));
}

/**
 * Widest horizontal scanline interval inside the polygon, used when the
 * centroid falls outside a concave shape.
 * @param {Array<Array<[number, number]>>} rings
 * @returns {{ lat: number, lng: number } | null}
 */
function scanlineInteriorPoint(rings) {
  const outer = rings[0];
  const xs = outer.map((point) => point[0]);
  const ys = outer.map((point) => point[1]);
  const minX = Math.min(...xs);
  const maxX = Math.max(...xs);
  const minY = Math.min(...ys);
  const maxY = Math.max(...ys);
  const spans = [0.5, 0.35, 0.65, 0.2, 0.8, 0.1, 0.9];
  let best = null;
  let bestWidth = -1;

  for (const fraction of spans) {
    const y = minY + (maxY - minY) * fraction;

    if (!(y > minY && y < maxY)) continue;

    /** @type {number[]} */
    const crossings = [];

    for (let index = 0; index < outer.length; index++) {
      const next = (index + 1) % outer.length;
      const [x1, y1] = outer[index];
      const [x2, y2] = outer[next];

      if (y1 > y !== y2 > y) {
        crossings.push(x1 + ((y - y1) * (x2 - x1)) / (y2 - y1));
      }
    }

    crossings.sort((a, b) => a - b);

    for (let index = 0; index + 1 < crossings.length; index += 2) {
      const left = Math.max(crossings[index], minX);
      const right = Math.min(crossings[index + 1], maxX);
      const width = right - left;

      if (width <= 0 || width <= bestWidth) continue;

      const x = left + width / 2;

      if (pointInRings(x, y, rings)) {
        best = { lat: y, lng: x };
        bestWidth = width;
      }
    }
  }

  return best;
}

/**
 * Representative interior point of a GeoJSON Polygon/MultiPolygon (#2436).
 * The bounding-box centre can fall outside a non-convex polygon; use the
 * largest polygon's centroid only when it is inside, otherwise a scanline
 * interior interval.
 * @param {any} geometry
 * @returns {{ lat: number, lng: number } | null}
 */
export function representativePoint(geometry) {
  const polygons = geometryPolygons(geometry);

  if (polygons.length === 0) return null;

  let chosen = polygons[0];
  let largest = Math.abs(ringArea(chosen[0]));

  for (let index = 1; index < polygons.length; index++) {
    const area = Math.abs(ringArea(polygons[index][0]));

    if (area > largest) {
      chosen = polygons[index];
      largest = area;
    }
  }

  const [lng, lat] = ringCentroid(chosen[0]);

  if (Number.isFinite(lng) && Number.isFinite(lat) && pointInRings(lng, lat, chosen)) {
    return { lat, lng };
  }

  return scanlineInteriorPoint(chosen);
}

/**
 * Valid weighted unit heat points. Suppressed / missing / zero cells carry no
 * weight and are absent (never fabricated); ratios are relative to the
 * payload's largest valid weight.
 * @param {any[]} features
 * @returns {Array<{ lat: number, lng: number, weight: number, ratio: number, props: Record<string, any> }>}
 */
export function buildUnitHeatPoints(features) {
  /** @type {Array<{ lat: number, lng: number, weight: number, ratio: number, props: Record<string, any> }>} */
  const points = [];
  let maxWeight = 0;

  for (const feature of features ?? []) {
    if (feature?.geometry?.type !== 'Point') continue;

    const coords = Array.isArray(feature.geometry.coordinates) ? feature.geometry.coordinates : [];
    const [lng, lat] = coords;

    if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;

    const props = feature.properties ?? {};
    const weight = unitHeatWeight(props);

    if (weight === null || weight <= 0) continue;

    if (weight > maxWeight) maxWeight = weight;

    points.push({ lat, lng, weight, ratio: 0, props });
  }

  return points.map((point) => ({
    ...point,
    ratio: maxWeight > 0 ? clamp01(point.weight / maxWeight) : 0,
  }));
}

/**
 * Valid weighted region heat points from the server-assigned class. Cells
 * without a valid rate/class or suppressed cells produce no point; each point
 * carries the polygon geometry used to clip the painted surface.
 * @param {any[]} features
 * @param {Record<string, any> | null | undefined} meta
 * @returns {Array<{ lat: number, lng: number, weight: number, ratio: number, cls: number, props: Record<string, any>, geometry: any }>}
 */
export function buildRegionHeatPoints(features, meta) {
  /** @type {Array<{ lat: number, lng: number, weight: number, ratio: number, cls: number, props: Record<string, any>, geometry: any }>} */
  const points = [];

  for (const feature of features ?? []) {
    const props = feature?.properties ?? {};
    const cls = regionHeatClass(props, meta);
    const weight = regionHeatWeight(props, meta);

    if (cls === null || weight === null) continue;

    const point = representativePoint(feature?.geometry);

    if (!point) continue;

    points.push({
      lat: point.lat,
      lng: point.lng,
      weight,
      ratio: clamp01(weight),
      cls,
      props,
      geometry: feature.geometry,
    });
  }

  return points;
}

/**
 * Unit legend rows. Suppression and exact-zero rows are always present; the
 * gradient row is built from the shared gradient constants.
 * @param {boolean} hasWeighted
 * @returns {Array<{ color: string, background: string, gradient?: boolean, swatch?: boolean, label: string }>}
 */
export function buildUnitHeatLegendRows(hasWeighted) {
  /** @type {Array<{ color: string, background: string, gradient?: boolean, swatch?: boolean, label: string }>} */
  const rows = [];

  if (hasWeighted) {
    rows.push({
      color: DISEASE_HEAT_GRADIENT[DISEASE_HEAT_GRADIENT.length - 1].color,
      background: heatGradientCss(),
      gradient: true,
      label: 'شدت نسبی موارد گزارش‌شده (کم‌رنگ → پررنگ)',
    });
  }

  rows.push({
    color: DISEASE_HEAT_ZERO_COLOR,
    background: DISEASE_HEAT_ZERO_COLOR,
    swatch: true,
    label: 'بدون مورد (۰)',
  });
  rows.push({
    color: DISEASE_SUPPRESSED_COLOR,
    background: DISEASE_SUPPRESSED_COLOR,
    swatch: true,
    label: 'کمتر از ۵ (سرکوب‌شده)',
  });

  return rows;
}

/**
 * Region legend rows: a wide gradient bar from the shared stops, the server's
 * real `meta.breaks` swatches when a rate exists, plus separate no-data and
 * suppressed swatches. Swatch colours are sampled from the same gradient as
 * the painted surface.
 * @param {number[]} breaks
 * @param {boolean} hasRate
 * @param {(value: number, digits?: number) => string} [formatNumber]
 * @returns {Array<{ color: string, background: string, gradient?: boolean, swatch?: boolean, label: string }>}
 */
export function buildRegionHeatLegendRows(breaks, hasRate, formatNumber) {
  /** @type {Array<{ color: string, background: string, gradient?: boolean, swatch?: boolean, label: string }>} */
  const rows = [];
  const fa =
    typeof formatNumber === 'function'
      ? formatNumber
      : (/** @type {number} */ value, /** @type {number} */ digits = 0) =>
          Number(value).toLocaleString('fa-IR', {
            minimumFractionDigits: digits,
            maximumFractionDigits: digits,
          });

  if (hasRate && breaks.length > 0) {
    rows.push({
      color: DISEASE_HEAT_GRADIENT[DISEASE_HEAT_GRADIENT.length - 1].color,
      background: heatGradientCss(),
      gradient: true,
      label: 'شدت نسبی نرخ در ۱۰٬۰۰۰ نفر (کم‌رنگ → پررنگ)',
    });

    const step = Math.max(1, breaks.length);

    breaks.forEach((upper, index) => {
      const color = heatGradientColorAt(Math.min(1, index / step));

      rows.push({
        color,
        background: color,
        swatch: true,
        label: index === 0 ? `≤ ${fa(upper, 1)}` : `${fa(breaks[index - 1], 1)} – ${fa(upper, 1)}`,
      });
    });

    const topColor = heatGradientColorAt(1);

    rows.push({
      color: topColor,
      background: topColor,
      swatch: true,
      label: `> ${fa(breaks[breaks.length - 1], 1)}`,
    });
  }

  rows.push({
    color: DISEASE_NO_DATA_COLOR,
    background: DISEASE_NO_DATA_COLOR,
    swatch: true,
    label: 'نرخ قابل محاسبه نیست (جمعیت ثبت نشده)',
  });
  rows.push({
    color: DISEASE_SUPPRESSED_COLOR,
    background: DISEASE_SUPPRESSED_COLOR,
    swatch: true,
    label: 'کمتر از ۵ (سرکوب‌شده)',
  });

  return rows;
}
