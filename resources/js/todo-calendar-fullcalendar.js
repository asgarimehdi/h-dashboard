// @ts-check
/**
 * FullCalendar 7.x dynamic chunk (#2081).
 *
 * WHY THIS IS A SEPARATE MODULE
 * -----------------------------
 * `resources/js/bootstrap.js` imports `todo-calendar.js` statically on every
 * page. In v7 the library is ESM-only — there is no `.global.min.js` bundle and
 * the theme CSS is a separate asset — so a top-level `import 'fullcalendar'`
 * in `todo-calendar.js` would put ~300 KB of JS plus the theme CSS back on all
 * ~30 pages and silently undo the #984/#1182 page split.
 *
 * Instead `todo-calendar.js` calls `import('./todo-calendar-fullcalendar')`
 * only when the `/todo` page's `#calendar` element exists. Vite emits this
 * module (and the CSS it imports) as an async chunk, so the browser fetches it
 * on `/todo` alone.
 *
 * The theme is the owner's chosen `classic` (#2081 decision 2); the `fa` locale
 * is imported explicitly because v7 no longer ships global locale bundles.
 */

import { Calendar } from 'fullcalendar';
import dayGridPlugin from 'fullcalendar/daygrid';
import timeGridPlugin from 'fullcalendar/timegrid';
import interactionPlugin from 'fullcalendar/interaction';
import classicThemePlugin from 'fullcalendar/themes/classic';
import faLocale from 'fullcalendar/locales/fa';

import 'fullcalendar/skeleton.css';
import 'fullcalendar/themes/classic/theme.css';
import 'fullcalendar/themes/classic/palette.css';

/**
 * The v7 `Calendar` constructor is typed against the full `CalendarOptions`
 * surface. `todo-calendar.js` builds its options as a plain object with `any`
 * callbacks (matching the old global-bundle contract), so expose the
 * constructor through the same loose shape.
 *
 * @type {new (el: HTMLElement, options: Record<string, unknown>) => any}
 */
const CalendarCtor = /** @type {any} */ (Calendar);

/** @type {any[]} */
const plugins = [dayGridPlugin, timeGridPlugin, interactionPlugin, classicThemePlugin];

/** @type {any[]} */
const locales = [faLocale];

export { CalendarCtor as Calendar, plugins, locales };
