// @ts-check
/**
 * Dashboard + HR-dashboard Highcharts moved out of `@script` blocks
 * (#1352, Step 3 / R3).
 *
 * WHY THIS EXISTS
 * ---------------
 * No `@script` body can execute under the CSP-safe Alpine build (the
 * CSP expression parser cannot parse Livewire's IIFE wrapper). Both
 * bodies are plain JS that only ever ran because `@script` evaluated
 * them outside the parser; they move here verbatim, with mechanical
 * translations:
 *
 * - Dashboard: `@json($this->ticketChartData)` /
 *   `@json($this->ticketStatusData)` become one inert JSON block
 *   (`#dashboard-chart-data`) rendered inside the component root,
 *   next to the chart containers. Each render re-reads the block,
 *   so a theme switch after a morph paints the fresh payload —
 *   the same direction the #1042 report pattern already chose
 *   (the original re-used the init-time literal).
 * - HR: the chart payload is an inert JSON block (`#hr-chart-data`)
 *   rendered inside the component root, next to the chart containers.
 *   The `morphed` hook re-reads that block only — never the server.
 *   A request inside a `morphed` hook re-morphs and loops (#1499):
 *   the morph wipes the chart SVG, so the repaint itself is mandatory.
 * - Both `theme-changed` window listeners are once-guarded: the
 *   module re-runs setup on every navigation, while the originals
 *   registered once per `@script` evaluation.
 *
 * Entry points mirror map-pages.js: bootstrap calls
 * `setupDashboardCharts()` from its `alpine:init` handler, and
 * this module re-runs setup on `livewire:init` / `livewire:navigated`.
 */

import { configureHighcharts } from './highcharts-setup';

const themeListenersRegistered = new Set();
const hrHooksRegistered = new Set();
/** @type {any} */
let hrChartData = null;

/* ---------------- main dashboard: ticket charts ---------------- */

/** @type {Record<string, string>} */
const statusLabels = {
  created: 'جدید',
  accepted: 'پذیرفته شده',
  completed: 'تکمیل شده',
  forwarded: 'ارجاع شده',
  rejected: 'رد شده',
};

// #1224: series colours follow the active theme family. daisyUI's
// `color-scheme` is the same light/dark signal App\Support\ThemeFamilies
// uses, so a newly enabled theme needs no entry here. The old hard-coded
// sky-500 line measured 2.74:1 on the light poles (below the 3:1
// non-text minimum); the pairs below clear 4:1 on every enabled theme.
const CHART_COLORS = {
  light: {
    trend: '#0284c7',
    created: '#2563eb',
    accepted: '#b45309',
    completed: '#15803d',
    forwarded: '#6d28d9',
    rejected: '#b91c1c',
    text: '#3f3f46',
  },
  dark: {
    trend: '#38bdf8',
    created: '#60a5fa',
    accepted: '#fbbf24',
    completed: '#4ade80',
    forwarded: '#a78bfa',
    rejected: '#f87171',
    text: '#d4d4d8',
  },
};

/** @returns {Record<string, string>} */
function chartPalette() {
  const style = getComputedStyle(document.documentElement);
  const scheme = (style.colorScheme || '').includes('dark') ? 'dark' : 'light';
  return {
    ...CHART_COLORS[scheme],
    text: style.getPropertyValue('--color-base-content').trim() || CHART_COLORS[scheme].text,
  };
}

/**
 * @param {() => void} callback
 * @param {number} [attempts]
 */
function waitForHighcharts(callback, attempts = 0) {
  if (typeof window.Highcharts !== 'undefined') {
    configureHighcharts(window.Highcharts);
    callback();
    return;
  }
  if (attempts > 100) {
    console.error('Highcharts failed to load');
    return;
  }
  setTimeout(() => waitForHighcharts(callback, attempts + 1), 50);
}

/** @param {HTMLElement} container */
function destroyChartEl(container) {
  if (!container || typeof Highcharts === 'undefined') {
    return;
  }
  const existing = Highcharts.charts?.find((c) => c && c.renderTo === container);
  if (existing) {
    /** @type {any} */ (existing).destroy();
  }
  container.innerHTML = '';
}

function renderTicketCharts() {
  waitForHighcharts(() => {
    const block = document.getElementById('dashboard-chart-data');
    let payload;
    try {
      payload = block ? JSON.parse(block.textContent || '{}') : {};
    } catch {
      payload = {};
    }
    const trendData = payload.trend || {};
    const statusData = payload.status || {};
    const palette = chartPalette();

    const trendContainer = document.getElementById('ticketTrendChart');
    const statusContainer = document.getElementById('ticketStatusChart');

    if (!trendContainer || !statusContainer) {
      return;
    }

    destroyChartEl(trendContainer);
    destroyChartEl(statusContainer);

    Highcharts.chart(trendContainer, {
      chart: { type: 'areaspline', backgroundColor: 'transparent' },
      title: { text: null },
      credits: { enabled: false },
      xAxis: {
        categories: trendData.categories?.length ? trendData.categories : ['بدون داده'],
        labels: { style: { fontSize: '10px' } },
      },
      yAxis: { title: { text: 'تعداد' }, min: 0, allowDecimals: false },
      plotOptions: {
        areaspline: {
          fillColor: {
            linearGradient: { x1: 0, y1: 0, x2: 0, y2: 1 },
            stops: [
              [0, Highcharts.color(palette.trend).setOpacity(0.3).get('rgba')],
              [1, Highcharts.color(palette.trend).setOpacity(0.05).get('rgba')],
            ],
          },
          lineColor: palette.trend,
          marker: { enabled: false },
        },
      },
      series: [{ name: 'تیکت‌ها', data: trendData.series?.length ? trendData.series : [0], color: palette.trend }],
      legend: { enabled: false },
    });

    const pieData = Object.keys(statusData).length
      ? Object.entries(statusData).map(([key, val]) => ({
          name: statusLabels[key] || key,
          y: val,
          color: palette[key] || '#6b7280',
        }))
      : [{ name: 'بدون داده', y: 0, color: '#6b7280' }];

    Highcharts.chart(statusContainer, {
      chart: { type: 'pie', backgroundColor: 'transparent' },
      title: { text: null },
      credits: { enabled: false },
      plotOptions: {
        pie: {
          innerSize: '55%',
          dataLabels: {
            enabled: true,
            format: '<b>{point.name}</b>: {point.y}',
            // Highcharts defaults to #333 with a white halo —
            // unreadable on the dark poles.
            style: { color: palette.text, textOutline: 'none' },
          },
        },
      },
      series: [{ name: 'تیکت‌ها', data: pieData }],
    });
  });
}

/* ---------------- HR dashboard: bar charts ---------------- */

// Bars need a per-family palette (daisyUI's own `color-scheme` is the same
// signal App\Support\ThemeFamilies uses: light/cupcake/fantasy = light,
// dark/synthwave/coffee/luxury = dark). Text and grid read the active
// theme's tokens, so a newly enabled theme needs no table entry here.
const HR_CHART_COLORS = {
  light: ['#4f46e5', '#047857', '#0369a1', '#b45309'],
  dark: ['#a78bfa', '#34d399', '#38bdf8', '#fbbf24'],
};

// #1536: the dead column-0 <style> in hr/dashboard.blade.php never applied
// (Livewire extracts that block verbatim — Blade untranslated). Heights are
// data-driven, so the rule lives here: one px budget per row, scaled from the
// same `rows` array that feeds the series. CSSOM assignment on the container,
// NOT a style attribute and NOT a nonce'd <style> (#1496).
const HR_MIN_HEIGHT = 240;
/** @type {Record<string, number>} */
const HR_ROW_HEIGHT = {
  hrChartByUnit: 28,
  hrChartBySemat: 28,
  hrChartByTahsil: 32,
  hrChartByEstekhdam: 32,
};

/**
 * @param {string} id
 * @param {Array<{ name: string, total: number }> | undefined} rows
 */
function applyHrChartHeight(id, rows) {
  const container = document.getElementById(id);
  if (!container) return;
  const rowHeight = HR_ROW_HEIGHT[id] ?? 28;
  container.style.height = `${Math.max(HR_MIN_HEIGHT, (rows || []).length * rowHeight)}px`;
}

function hrPalette() {
  const root = document.documentElement;
  const style = getComputedStyle(root);
  const scheme = (style.colorScheme || '').includes('dark') ? 'dark' : 'light';
  const token = (/** @type {string} */ name, /** @type {string} */ fallback) =>
    style.getPropertyValue(name).trim() || fallback;
  return {
    colors: HR_CHART_COLORS[scheme],
    text: token('--color-base-content', scheme === 'dark' ? '#d4d4d8' : '#3f3f46'),
    grid: token('--color-base-300', scheme === 'dark' ? '#3f3f46' : '#e4e4e7'),
  };
}

/** @param {string} id */
function destroyHrChart(id) {
  const container = document.getElementById(id);
  if (!container || typeof Highcharts === 'undefined') {
    return;
  }
  const existing = Highcharts.charts?.find((c) => c && c.renderTo === container);
  if (existing) {
    /** @type {any} */ (existing).destroy();
  }
  container.innerHTML = '';
}

/**
 * @param {string} id
 * @param {Array<{ name: string, total: number }> | undefined} rows
 * @param {string} color
 * @param {{ text: string, grid: string }} palette
 */
function renderHrBar(id, rows, color, palette) {
  destroyHrChart(id);
  applyHrChartHeight(id, rows); // must precede Highcharts.chart(): it measures the box
  const data = (rows || [])
    .slice()
    .sort((a, b) => b.total - a.total)
    .map((r) => ({ name: r.name, y: r.total }));

  if (!data.length || typeof Highcharts === 'undefined') {
    return; // the box keeps the 240px floor
  }

  Highcharts.chart(id, {
    chart: { type: 'bar' },
    title: { text: '' },
    xAxis: {
      type: 'category',
      labels: { style: { fontSize: '12px', color: palette.text } },
    },
    yAxis: {
      title: { text: 'تعداد', style: { color: palette.text } },
      labels: { style: { color: palette.text } },
      gridLineColor: palette.grid,
      allowDecimals: false,
      minRange: 1,
    },
    legend: { enabled: false },
    credits: { enabled: false },
    tooltip: { style: { color: palette.text } },
    series: [
      {
        name: 'تعداد پرسنل',
        data,
        color,
        dataLabels: {
          enabled: true,
          align: 'left',
          format: '{y}',
          // #1530: the label sits on the card, outside the bar, so the
          // `textOutline: '1px contrast'` default has nothing to protect. Worse,
          // `getContrast()` understands only hex/rgb/named, so the oklch
          // `--color-base-content` falls back to #000000 and `applyTextOutline`
          // doubles it to a 2px black halo — a smudge behind 11px bold digits.
          // Pin all three inherited defaults explicitly instead of relying on
          // Highcharts' deep merge; `12px` matches `xAxis.labels`.
          style: {
            color: palette.text,
            textOutline: 'none',
            fontWeight: 'normal',
            fontSize: '12px',
          },
        },
      },
    ],
  });
}

// Cached so a theme switch repaints instantly without a server round-trip.
function paintHrCharts() {
  if (!hrChartData) {
    return;
  }
  const palette = hrPalette();
  renderHrBar('hrChartByUnit', hrChartData.byUnit, palette.colors[0], palette);
  renderHrBar('hrChartBySemat', hrChartData.bySemat, palette.colors[1], palette);
  renderHrBar('hrChartByTahsil', hrChartData.byTahsil, palette.colors[2], palette);
  renderHrBar('hrChartByEstekhdam', hrChartData.byEstekhdam, palette.colors[3], palette);
}

/** @returns {Record<string, any> | null} */
function readHrChartData() {
  const block = document.getElementById('hr-chart-data');
  if (!block) {
    return null;
  }
  try {
    return JSON.parse(block.getAttribute('data-chart') || '{}');
  } catch {
    return null;
  }
}

// Repaint from the server-rendered block — never from the server. A `morphed`
// hook that makes a request re-morphs and loops (#1499).
function renderHrCharts() {
  const data = readHrChartData();
  if (!data) {
    return;
  }
  hrChartData = data;
  paintHrCharts();
}

/** @param {() => void} fn */
function waitForHighchartsHr(fn) {
  if (typeof Highcharts !== 'undefined') {
    configureHighcharts(Highcharts);
    return fn();
  }
  setTimeout(() => waitForHighchartsHr(fn), 100);
}

function setupHrCharts() {
  const anchor = document.getElementById('hrChartByUnit');
  if (!anchor) {
    return;
  }
  waitForHighchartsHr(renderHrCharts);
  const id = anchor.closest('[wire\\:id]')?.getAttribute('wire:id');
  if (id && !hrHooksRegistered.has(id) && typeof window.Livewire !== 'undefined') {
    hrHooksRegistered.add(id);
    Livewire.hook('morphed', ({ component: morphed }) => {
      if (morphed.id === id) {
        renderHrCharts();
      }
    });
  }
  if (!themeListenersRegistered.has('hr')) {
    themeListenersRegistered.add('hr');
    // maryUI x-theme-toggle dispatches this bubbling CustomEvent on switch.
    window.addEventListener('theme-changed', () => paintHrCharts());
  }
}

/* ---------------- main dashboard: HR + organization analytics (#2417) ---------------- */

// Semantic palette per theme family. Light/dark poles follow daisyUI's
// `color-scheme`, the same signal `chartPalette()`/`hrPalette()` read, and the
// pairs clear the 3:1 non-text minimum on every enabled theme (same doctrine
// as #1224). Text/grid still come from the live theme tokens.
const ANALYTICS_COLORS = {
  light: {
    status: { active: '#15803d', inactive: '#b45309', retired: '#6b7280' },
    employment: ['#4f46e5', '#047857', '#0369a1', '#b45309', '#be123c', '#52525b'],
    unit: '#0284c7',
    semat: '#6d28d9',
    type: '#0f766e',
    coverage: { with: '#15803d', without: '#b91c1c' },
    active: { on: '#15803d', off: '#b45309' },
  },
  dark: {
    status: { active: '#4ade80', inactive: '#fbbf24', retired: '#a1a1aa' },
    employment: ['#a78bfa', '#34d399', '#38bdf8', '#fbbf24', '#f87171', '#a1a1aa'],
    unit: '#38bdf8',
    semat: '#a78bfa',
    type: '#2dd4bf',
    coverage: { with: '#4ade80', without: '#f87171' },
    active: { on: '#4ade80', off: '#fbbf24' },
  },
};

const ANALYTICS_MIN_HEIGHT = 240;
const ANALYTICS_ROW_HEIGHT = 30;

/** @type {Record<string, any> | null} */
let analyticsData = null;

const analyticsHooksRegistered = new Set();

/** @returns {Record<string, any>} */
function analyticsPalette() {
  const style = getComputedStyle(document.documentElement);
  const scheme = (style.colorScheme || '').includes('dark') ? 'dark' : 'light';
  const token = (/** @type {string} */ name, /** @type {string} */ fallback) =>
    style.getPropertyValue(name).trim() || fallback;
  return {
    ...ANALYTICS_COLORS[scheme],
    text: token('--color-base-content', scheme === 'dark' ? '#d4d4d8' : '#3f3f46'),
    grid: token('--color-base-300', scheme === 'dark' ? '#3f3f46' : '#e4e4e7'),
  };
}

/**
 * @param {string} id
 * @param {Array<{ name: string, y: number, color: string }>} points
 * @param {Record<string, any>} palette
 */
function renderAnalyticsDonut(id, points, palette) {
  const container = document.getElementById(id);
  if (!container) {
    return;
  }
  destroyChartEl(container);
  const data = points.filter((p) => p.y > 0);
  if (!data.length || typeof Highcharts === 'undefined') {
    return;
  }
  Highcharts.chart(id, {
    chart: { type: 'pie', backgroundColor: 'transparent' },
    title: { text: null },
    credits: { enabled: false },
    tooltip: {
      pointFormat: '<b>{point.y}</b> نفر ({point.percentage:.0f}٪)',
      style: { color: palette.text },
    },
    plotOptions: {
      pie: {
        innerSize: '55%',
        dataLabels: {
          enabled: true,
          format: '<b>{point.name}</b>: {point.y}',
          // Same #1530 reasoning as the HR bars: pin the inherited outline.
          style: { color: palette.text, textOutline: 'none', fontSize: '11px' },
        },
      },
    },
    series: [{ name: 'تعداد', data }],
  });
}

/**
 * @param {string} id
 * @param {Array<{ name: string, total: number }>} rows
 * @param {string} color
 * @param {Record<string, any>} palette
 */
function renderAnalyticsBar(id, rows, color, palette) {
  const container = document.getElementById(id);
  if (!container) {
    return;
  }
  destroyChartEl(container);
  const data = (rows || [])
    .slice()
    .sort((a, b) => b.total - a.total)
    .map((r) => ({ name: r.name, y: r.total }));
  // Must precede Highcharts.chart(): it measures the box (#1536).
  container.style.height = `${Math.max(ANALYTICS_MIN_HEIGHT, data.length * ANALYTICS_ROW_HEIGHT)}px`;
  if (!data.length || typeof Highcharts === 'undefined') {
    return;
  }
  Highcharts.chart(id, {
    chart: { type: 'bar', backgroundColor: 'transparent' },
    title: { text: '' },
    credits: { enabled: false },
    xAxis: {
      type: 'category',
      labels: { style: { fontSize: '12px', color: palette.text } },
    },
    yAxis: {
      title: { text: 'تعداد', style: { color: palette.text } },
      labels: { style: { color: palette.text } },
      gridLineColor: palette.grid,
      allowDecimals: false,
      minRange: 1,
    },
    legend: { enabled: false },
    tooltip: {
      headerFormat: '<b>{point.key}</b><br/>',
      pointFormat: '{point.y} نفر',
      style: { color: palette.text },
    },
    series: [
      {
        name: 'تعداد',
        data,
        color,
        dataLabels: {
          enabled: true,
          align: 'left',
          format: '{y}',
          style: {
            color: palette.text,
            textOutline: 'none',
            fontWeight: 'normal',
            fontSize: '12px',
          },
        },
      },
    ],
  });
}

/**
 * Roll the capped remainder back into one visible bucket so no headcount is
 * silently dropped from the chart (the cap is a display bound, not a filter).
 *
 * @param {Array<{ name: string, total: number }> | undefined} rows
 * @param {{ units?: number, groups?: number, total?: number } | undefined} other
 * @param {string} label
 * @returns {Array<{ name: string, total: number }>}
 */
function withOtherBucket(rows, other, label) {
  const list = (rows || []).slice();
  const rest = other || {};
  const count = rest.units ?? rest.groups ?? 0;
  if ((rest.total ?? 0) > 0) {
    list.push({ name: `${label} (${count})`, total: Number(rest.total) });
  }
  return list;
}

function paintAnalyticsCharts() {
  if (!analyticsData) {
    return;
  }
  const palette = analyticsPalette();
  const hr = analyticsData.hr || null;
  const org = analyticsData.org || {};

  if (hr && hr.total > 0) {
    renderAnalyticsDonut(
      'dashboardHrStatusChart',
      (hr.byStatus || []).map((/** @type {any} */ r) => ({
        name: r.name,
        y: r.total,
        color: palette.status[r.key] || '#6b7280',
      })),
      palette,
    );
    renderAnalyticsDonut(
      'dashboardHrEmploymentChart',
      (hr.byEstekhdam || []).map((/** @type {any} */ r, /** @type {number} */ i) => ({
        name: r.name,
        y: r.total,
        color: palette.employment[i % palette.employment.length],
      })),
      palette,
    );
    renderAnalyticsBar(
      'dashboardHrUnitChart',
      withOtherBucket(hr.byUnit, hr.unitOther, 'سایر واحدها'),
      palette.unit,
      palette,
    );
    renderAnalyticsBar(
      'dashboardHrSematChart',
      withOtherBucket(hr.bySemat, hr.sematOther, 'سایر سمت‌ها'),
      palette.semat,
      palette,
    );
  }

  if ((org.total || 0) > 0) {
    renderAnalyticsBar('dashboardOrgTypeChart', org.byType || [], palette.type, palette);
    if (hr) {
      renderAnalyticsDonut(
        'dashboardOrgCoverageChart',
        [
          { name: 'دارای پرسنل', y: hr.unitsWithPersonnel || 0, color: palette.coverage.with },
          { name: 'بدون پرسنل', y: hr.unitsWithoutPersonnel || 0, color: palette.coverage.without },
        ],
        palette,
      );
    } else {
      renderAnalyticsDonut(
        'dashboardOrgActiveChart',
        [
          { name: 'فعال', y: org.active || 0, color: palette.active.on },
          { name: 'غیرفعال', y: org.inactive || 0, color: palette.active.off },
        ],
        palette,
      );
    }
  }
}

/** @returns {Record<string, any> | null} */
function readAnalyticsData() {
  const block = document.getElementById('dashboard-analytics-data');
  if (!block) {
    return null;
  }
  try {
    return JSON.parse(block.textContent || '{}');
  } catch {
    return null;
  }
}

function setupAnalyticsCharts() {
  const anchor = document.getElementById('dashboard-analytics-data');
  if (!anchor) {
    return;
  }
  analyticsData = readAnalyticsData();
  waitForHighchartsHr(paintAnalyticsCharts);
  const id = anchor.closest('[wire\\:id]')?.getAttribute('wire:id');
  if (id && !analyticsHooksRegistered.has(id) && typeof window.Livewire !== 'undefined') {
    analyticsHooksRegistered.add(id);
    // Repaint from the server-rendered block only — never call the server
    // from a `morphed` hook (#1499).
    Livewire.hook('morphed', ({ component: morphed }) => {
      if (morphed.id === id) {
        analyticsData = readAnalyticsData();
        paintAnalyticsCharts();
      }
    });
  }
  if (!themeListenersRegistered.has('analytics')) {
    themeListenersRegistered.add('analytics');
    window.addEventListener('theme-changed', paintAnalyticsCharts);
  }
}

export function setupDashboardCharts() {
  if (document.getElementById('dashboard-chart-data')) {
    // Runs on full page load and Livewire wire:navigate.
    renderTicketCharts();
    if (!themeListenersRegistered.has('dashboard')) {
      themeListenersRegistered.add('dashboard');
      // maryUI x-theme-toggle dispatches this bubbling CustomEvent on switch.
      window.addEventListener('theme-changed', renderTicketCharts);
    }
  }
  setupHrCharts();
  setupAnalyticsCharts();
}

document.addEventListener('livewire:init', setupDashboardCharts);
document.addEventListener('livewire:navigated', setupDashboardCharts);
