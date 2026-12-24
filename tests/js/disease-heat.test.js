import { describe, expect, it } from 'vitest';

import {
  DISEASE_COLORS,
  DISEASE_HEAT_ALPHA_FLOOR,
  DISEASE_HEAT_ALPHA_GAMMA,
  DISEASE_HEAT_MAX_OPACITY,
  DISEASE_HEAT_RADIUS_HIGH,
  DISEASE_HEAT_RADIUS_LOW,
  DISEASE_HEAT_ZERO_COLOR,
  DISEASE_SUPPRESSED_COLOR,
  DISEASE_HEAT_GRADIENT,
  MAP_THEME_STORAGE_KEY,
  buildRegionHeatLegendRows,
  buildRegionHeatPoints,
  buildUnitHeatLegendRows,
  buildUnitHeatPoints,
  diseaseColor,
  heatAlphaForRatio,
  heatBlobRadius,
  heatBlobStrength,
  heatGradientColorAt,
  heatGradientCss,
  heatMapThemeConfig,
  heatZoomBucket,
  heatZoomConfig,
  normalizeMapThemeMode,
  numericOrNull,
  parseMapThemeMode,
  pointInGeometry,
  regionHeatClass,
  regionHeatWeight,
  representativePoint,
  resolveMapTheme,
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

  it('maps classes into the warm sequential palette shared with the heat gradient', () => {
    expect(diseaseColor(0)).toBe('#ffffb2');
    expect(diseaseColor(4)).toBe('#6a0dad');
    expect(diseaseColor(99)).toBe('#6a0dad');
    expect(unitHeatFill(20, 20)).toBe('#6a0dad');
    expect(DISEASE_COLORS.every((color) => DISEASE_HEAT_GRADIENT.some((stop) => stop.color === color))).toBe(true);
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

describe('disease continuous heat surface (#2436, #2446)', () => {
  it('uses a warm multi-stop gradient shared by the canvas and legend CSS', () => {
    const stops = DISEASE_HEAT_GRADIENT.map((stop) => stop.color);

    expect(DISEASE_HEAT_GRADIENT[0].offset).toBe(0);
    expect(DISEASE_HEAT_GRADIENT[DISEASE_HEAT_GRADIENT.length - 1].offset).toBe(1);
    expect(stops).toEqual(['#ffffb2', '#fecc5c', '#fd8d3c', '#f03b20', '#bd0026', '#6a0dad']);
    expect(heatGradientColorAt(0)).toBe('#ffffb2');
    expect(heatGradientColorAt(0.25)).toBe('#fecc5c');
    expect(heatGradientColorAt(1)).toBe('#6a0dad');

    // Blue sequential stops are gone from the heat scale.
    expect(stops).not.toContain('#eff3ff');
    expect(stops).not.toContain('#08519c');

    const css = heatGradientCss();
    expect(css).toContain('linear-gradient');
    expect(css).toContain('to left');
    for (const stop of DISEASE_HEAT_GRADIENT) {
      expect(css).toContain(`${stop.color} ${Math.round(stop.offset * 100)}%`);
    }
    expect(css).toBe(buildUnitHeatLegendRows(true)[0].background);
  });

  it('configures radius/intensity/opacity smoothly with zoom and caps opacity', () => {
    const low = heatZoomConfig(7);
    const mid = heatZoomConfig(8);
    const high = heatZoomConfig(13);

    expect(low.radius).toBeGreaterThan(mid.radius);
    expect(mid.radius).toBeGreaterThan(high.radius);
    expect(low.radius).toBe(DISEASE_HEAT_RADIUS_LOW);
    expect(high.radius).toBe(DISEASE_HEAT_RADIUS_HIGH);
    // Province zoom fills into a continuous surface (55–65px), close zoom stays controlled (~28–34px).
    expect(mid.radius).toBeGreaterThanOrEqual(55);
    expect(mid.radius).toBeLessThanOrEqual(65);
    expect(high.radius).toBeGreaterThanOrEqual(28);
    expect(high.radius).toBeLessThanOrEqual(34);
    expect(low.intensity).toBeGreaterThan(high.intensity);
    expect(high.intensity).toBeCloseTo(0.7);
    expect(low.opacity).toBeGreaterThan(high.opacity);
    const top = heatZoomConfig(20);
    const bottom = heatZoomConfig(2);
    expect(top.radius).toBe(high.radius);
    expect(top.intensity).toBe(high.intensity);
    expect(top.opacity).toBe(high.opacity);
    expect(bottom.radius).toBe(low.radius);
    expect(bottom.intensity).toBe(low.intensity);
    expect(bottom.opacity).toBe(low.opacity);
    expect(high.opacity).toBeGreaterThan(0.5);
    expect(low.opacity).toBeLessThanOrEqual(DISEASE_HEAT_MAX_OPACITY);
    expect(DISEASE_HEAT_MAX_OPACITY).toBeCloseTo(0.75);

    // No jump across the zoom range or the region/unit switch.
    expect(Math.abs(heatZoomConfig(9).radius - heatZoomConfig(9.05).radius)).toBeLessThan(0.5);
    expect(Math.abs(heatZoomConfig(8.99).radius - heatZoomConfig(9.01).radius)).toBeLessThan(0.2);
    expect(Math.abs(heatZoomConfig(8).radius - heatZoomConfig(8.25).radius)).toBeLessThan(1.5);
  });

  it('shapes alpha non-linearly with a visibility floor and hard opacity cap', () => {
    const cap = DISEASE_HEAT_MAX_OPACITY;

    expect(heatAlphaForRatio(0, cap)).toBe(0);
    expect(heatAlphaForRatio(-1, cap)).toBe(0);
    expect(heatAlphaForRatio(0.001, cap)).toBeCloseTo(DISEASE_HEAT_ALPHA_FLOOR * cap);
    expect(heatAlphaForRatio(0.01, cap)).toBeGreaterThan(0);
    expect(heatAlphaForRatio(0.25, cap)).toBeCloseTo(Math.pow(0.25, DISEASE_HEAT_ALPHA_GAMMA) * cap);
    expect(heatAlphaForRatio(0.5, cap)).toBeGreaterThan(heatAlphaForRatio(0.25, cap));
    expect(heatAlphaForRatio(0.9, cap)).toBeGreaterThan(heatAlphaForRatio(0.5, cap));
    expect(heatAlphaForRatio(1, cap)).toBeCloseTo(cap);
    expect(heatAlphaForRatio(5, cap)).toBeCloseTo(cap);
    expect(heatAlphaForRatio(0.5, 5)).toBeLessThanOrEqual(cap);
    expect(heatAlphaForRatio(0.5, 0)).toBe(0);
    expect(DISEASE_HEAT_ALPHA_GAMMA).toBeGreaterThanOrEqual(0.55);
    expect(DISEASE_HEAT_ALPHA_GAMMA).toBeLessThanOrEqual(0.7);
  });

  it('exposes the same warm gradient and cap on both map themes', () => {
    const light = heatMapThemeConfig('light');
    const dark = heatMapThemeConfig('dark');

    expect(light.gradient).toBe('warm');
    expect(dark.gradient).toBe('warm');
    expect(light.opacityCap).toBe(DISEASE_HEAT_MAX_OPACITY);
    expect(dark.opacityCap).toBe(DISEASE_HEAT_MAX_OPACITY);
    expect(light.tileFilter).toBe('muted');
    expect(dark.tileFilter).toBe('inverted');
    expect(heatAlphaForRatio(0.5, light.opacityCap)).toBeGreaterThan(0);
    expect(heatAlphaForRatio(0.5, dark.opacityCap)).toBeGreaterThan(0);
  });

  it('normalizes and resolves persisted map theme modes without touching app theme', () => {
    expect(MAP_THEME_STORAGE_KEY).toBe('disease-map-theme');
    expect(normalizeMapThemeMode('light')).toBe('light');
    expect(normalizeMapThemeMode(' DARK ')).toBe('dark');
    expect(normalizeMapThemeMode('auto')).toBe('auto');
    expect(normalizeMapThemeMode('sepia')).toBe('auto');
    expect(normalizeMapThemeMode(null)).toBe('auto');

    expect(parseMapThemeMode(null)).toBe('auto');
    expect(parseMapThemeMode('"dark"')).toBe('dark');
    expect(parseMapThemeMode('light')).toBe('light');
    expect(parseMapThemeMode('"nonsense"')).toBe('auto');
    expect(parseMapThemeMode('{broken')).toBe('auto');

    expect(resolveMapTheme('auto', 'dark')).toBe('dark');
    expect(resolveMapTheme('auto', 'synthwave')).toBe('dark');
    expect(resolveMapTheme('auto', 'light')).toBe('light');
    expect(resolveMapTheme('auto', 'fantasy')).toBe('light');
    expect(resolveMapTheme('auto', '', true)).toBe('dark');
    expect(resolveMapTheme('auto', '', false)).toBe('light');
    expect(resolveMapTheme('light', 'dark')).toBe('light');
    expect(resolveMapTheme('dark', 'light')).toBe('dark');
  });

  it('scales blob radius and strength by relative weight and zoom', () => {
    expect(heatZoomBucket(8.24)).toBe(8);
    expect(heatZoomBucket(8.26)).toBe(8.5);
    expect(heatBlobRadius(0, 8)).toBeLessThan(heatBlobRadius(1, 8));
    expect(heatBlobRadius(1, 12)).toBeLessThan(heatBlobRadius(1, 8));
    expect(heatBlobStrength(0, 8)).toBeGreaterThan(0);
    expect(heatBlobStrength(1, 8)).toBeLessThanOrEqual(1);
    expect(heatBlobStrength(1, 8)).toBeGreaterThan(heatBlobStrength(0.2, 8));
  });

  it('finds a representative interior point for non-convex polygons', () => {
    // Thin L-shape: the bounding-box centre (5,5) is outside the polygon.
    const concave = {
      type: 'Polygon',
      coordinates: [
        [
          [0, 0],
          [10, 0],
          [10, 2],
          [2, 2],
          [2, 10],
          [0, 10],
          [0, 0],
        ],
      ],
    };

    expect(pointInGeometry(concave, 5, 5)).toBe(false);

    const point = representativePoint(concave);
    expect(point).not.toBeNull();
    expect(pointInGeometry(concave, point.lat, point.lng)).toBe(true);

    const square = {
      type: 'Polygon',
      coordinates: [
        [
          [0, 0],
          [10, 0],
          [10, 10],
          [0, 10],
          [0, 0],
        ],
      ],
    };
    const center = representativePoint(square);
    expect(center.lat).toBeCloseTo(5);
    expect(center.lng).toBeCloseTo(5);
  });

  it('builds unit heat points from valid non-zero weights only', () => {
    const features = [
      {
        type: 'Feature',
        properties: { cases: 10, suppressed: false },
        geometry: { type: 'Point', coordinates: [51.1, 35.1] },
      },
      {
        type: 'Feature',
        properties: { cases: 5, suppressed: false },
        geometry: { type: 'Point', coordinates: [51.2, 35.2] },
      },
      {
        type: 'Feature',
        properties: { cases: null, suppressed: true },
        geometry: { type: 'Point', coordinates: [51.3, 35.3] },
      },
      {
        type: 'Feature',
        properties: { cases: 0, suppressed: false },
        geometry: { type: 'Point', coordinates: [51.4, 35.4] },
      },
      {
        type: 'Feature',
        properties: { cases: 3, suppressed: false },
        geometry: { type: 'Point', coordinates: [51.5, 35.5] },
      },
    ];

    const points = buildUnitHeatPoints(features);
    expect(points).toHaveLength(2);
    expect(points[0].ratio).toBe(1);
    expect(points[1].ratio).toBeCloseTo(0.5);
    expect(points.every((point) => point.lat > 0 && point.lng > 50)).toBe(true);
  });

  it('builds region heat points from the server class and skips suppressed/null cells', () => {
    const meta = { classes: 5, breaks: [1, 2, 3, 4] };
    const polygon = {
      type: 'Polygon',
      coordinates: [
        [
          [0, 0],
          [10, 0],
          [10, 2],
          [2, 2],
          [2, 10],
          [0, 10],
          [0, 0],
        ],
      ],
    };
    const features = [
      {
        type: 'Feature',
        properties: { name: 'valid', rate: 7, class: 2, suppressed: false },
        geometry: polygon,
      },
      {
        type: 'Feature',
        properties: { name: 'suppressed', rate: null, class: null, suppressed: true },
        geometry: polygon,
      },
      {
        type: 'Feature',
        properties: { name: 'missing-rate', rate: null, class: null, suppressed: false },
        geometry: polygon,
      },
    ];

    const points = buildRegionHeatPoints(features, meta);
    expect(points).toHaveLength(1);
    expect(points[0].ratio).toBeCloseTo(0.6);
    expect(points[0].cls).toBe(2);
    expect(pointInGeometry(polygon, points[0].lat, points[0].lng)).toBe(true);
  });

  it('keeps unit and region legends synced with the shared gradient and real breaks', () => {
    const unitRows = buildUnitHeatLegendRows(true);
    expect(unitRows[0].gradient).toBe(true);
    expect(unitRows[0].background).toBe(heatGradientCss());
    expect(unitRows[0].background).toContain('#ffffb2');
    expect(unitRows[0].background).toContain('#6a0dad');
    expect(unitRows.map((row) => row.label).join(' ')).toContain('شدت نسبی موارد گزارش‌شده');
    expect(unitRows.map((row) => row.label).join(' ')).toContain('کمتر از ۵');
    expect(unitRows.map((row) => row.label).join(' ')).toContain('بدون مورد');
    expect(unitRows.filter((row) => row.swatch)).toHaveLength(2);
    expect(buildUnitHeatLegendRows(false)).toHaveLength(2);
    expect(buildUnitHeatLegendRows(false).every((row) => row.swatch)).toBe(true);

    const regionRows = buildRegionHeatLegendRows([1, 2, 3, 4], true, (value, digits = 0) => value.toFixed(digits));
    expect(regionRows[0].gradient).toBe(true);
    expect(regionRows[0].background).toBe(heatGradientCss());
    expect(regionRows[1].label).toBe('≤ 1.0');
    expect(regionRows[2].label).toBe('1.0 – 2.0');
    expect(regionRows[5].label).toBe('> 4.0');
    expect(regionRows[1].background).toBe(heatGradientColorAt(0));
    expect(regionRows[2].background).toBe(heatGradientColorAt(0.25));
    expect(regionRows[5].background).toBe(heatGradientColorAt(1));
    expect(regionRows.map((row) => row.label).join(' ')).toContain('نرخ قابل محاسبه نیست');
    expect(regionRows[regionRows.length - 1].label).toContain('کمتر از ۵');
    expect(regionRows.filter((row) => row.swatch).length).toBe(7);

    const noRateRows = buildRegionHeatLegendRows([], false, (value) => String(value));
    expect(noRateRows[0].label).toContain('نرخ قابل محاسبه نیست');
    expect(noRateRows[0].background).toBe('#9ca3af');
    expect(noRateRows[noRateRows.length - 1].label).toContain('کمتر از ۵');
    expect(noRateRows.every((row) => row.swatch)).toBe(true);
  });
});
