import { describe, expect, it } from 'vitest';

import {
  DISEASE_COLORS,
  DISEASE_HEAT_MAX_OPACITY,
  DISEASE_HEAT_ZERO_COLOR,
  DISEASE_SUPPRESSED_COLOR,
  DISEASE_HEAT_GRADIENT,
  buildRegionHeatLegendRows,
  buildRegionHeatPoints,
  buildUnitHeatLegendRows,
  buildUnitHeatPoints,
  diseaseColor,
  heatBlobRadius,
  heatBlobStrength,
  heatGradientColorAt,
  heatGradientCss,
  heatZoomBucket,
  heatZoomConfig,
  numericOrNull,
  pointInGeometry,
  regionHeatClass,
  regionHeatWeight,
  representativePoint,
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

describe('disease continuous heat surface (#2436)', () => {
  it('derives a multi-stop gradient from the existing DISEASE_COLORS palette', () => {
    expect(DISEASE_HEAT_GRADIENT.map((stop) => stop.color)).toEqual(DISEASE_COLORS);
    expect(DISEASE_HEAT_GRADIENT[0].offset).toBe(0);
    expect(DISEASE_HEAT_GRADIENT[DISEASE_HEAT_GRADIENT.length - 1].offset).toBe(1);
    expect(heatGradientColorAt(0)).toBe(DISEASE_COLORS[0]);
    expect(heatGradientColorAt(1)).toBe(DISEASE_COLORS[DISEASE_COLORS.length - 1]);
    expect(heatGradientCss()).toContain(DISEASE_COLORS[0]);
    expect(heatGradientCss()).toContain(DISEASE_COLORS[DISEASE_COLORS.length - 1]);
  });

  it('configures radius/intensity/opacity smoothly with zoom and caps opacity', () => {
    const low = heatZoomConfig(7);
    const mid = heatZoomConfig(8);
    const high = heatZoomConfig(13);

    expect(low.radius).toBeGreaterThan(mid.radius);
    expect(mid.radius).toBeGreaterThan(high.radius);
    expect(low.intensity).toBeGreaterThan(high.intensity);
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
    expect(Math.abs(heatZoomConfig(9).radius - heatZoomConfig(9.05).radius)).toBeLessThan(0.25);
    expect(Math.abs(heatZoomConfig(8.99).radius - heatZoomConfig(9.01).radius)).toBeLessThan(0.1);
    expect(Math.abs(heatZoomConfig(8).radius - heatZoomConfig(8.25).radius)).toBeLessThan(1);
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
    expect(unitRows[0].background).toBe(heatGradientCss());
    expect(unitRows.map((row) => row.label).join(' ')).toContain('شدت نسبی موارد گزارش‌شده');
    expect(unitRows.map((row) => row.label).join(' ')).toContain('کمتر از ۵');
    expect(unitRows.map((row) => row.label).join(' ')).toContain('بدون مورد');
    expect(buildUnitHeatLegendRows(false)).toHaveLength(2);

    const regionRows = buildRegionHeatLegendRows([1, 2, 3, 4], true, (value, digits = 0) => value.toFixed(digits));
    expect(regionRows[0].label).toBe('≤ 1.0');
    expect(regionRows[1].label).toBe('1.0 – 2.0');
    expect(regionRows[regionRows.length - 2].label).toBe('> 4.0');
    expect(regionRows[0].background).toBe(heatGradientColorAt(0));
    expect(regionRows[1].background).toBe(heatGradientColorAt(0.25));
    expect(regionRows[regionRows.length - 1].label).toContain('کمتر از ۵');

    const noRateRows = buildRegionHeatLegendRows([], false, (value) => String(value));
    expect(noRateRows[0].label).toContain('نرخ قابل محاسبه نیست');
    expect(noRateRows[noRateRows.length - 1].label).toContain('کمتر از ۵');
  });
});
