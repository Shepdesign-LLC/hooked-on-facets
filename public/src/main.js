// Public runtime entry. Wires delegated event listeners on the document so
// they survive page swaps (no re-attaching on every refresh).
//
// Flow:
//   change → store.set() → subscriber → pushState + refresh()
//   refresh() → fetch(currentUrl) → show the new list + swap each facet
//   popstate → store.hydrateFromUrl() → refresh(), if the address is another
//
// Where the list can only change with the page (results.js), the subscriber
// loads the filtered page instead. On a product or the cart, which have no list
// to filter, that is the shop.

import './styles/facets.css';
import { Store, buildUrl, withoutCart } from './state.js';
import { isShown, refresh, retarget } from './refresh.js';
import { canUpdateInPlace, isFilterable, loadPage, onPageShow, prepareRouter, restorePlace, showLoading } from './results.js';
import { initSwiper } from './swiper.js';
import { initSpinWheel } from './spin.js';
import { initBin } from './bin.js';
import { initAsk } from './ask.js';
import { initVisualDna } from './visual-dna.js';
import { initPagination } from './pagination.js';
import { markOnDark, watchColors } from './on-dark.js';
import { settleBranch } from './hierarchy.js';
import { BUTTON_SELECTOR, pressButton } from './buttons.js';

// A link can put a product into the cart, and that is done by now. Going Back
// to its address would do it again, so it goes out of the address.
const address = withoutCart(window.location.href);
if (address !== window.location.href && isFilterable()) history.replaceState(history.state, '', address);

const store = new Store();
store.hydrateFromUrl();

initSwiper();
initSpinWheel();
initBin(store);
initAsk(store);
initVisualDna(store);
initPagination();
bootPrettyLinks();
prepareRouter();
restorePlace();
watchColors();

const DEBOUNCE_MS = 250;

// ── State → URL → refresh ──────────────────────────────────────────────────

let pending = null;
store.subscribe((state) => {
    const shop = Object.keys(state).length ? window.hofPublic?.shop : '';
    const url = buildUrl(state, shop || undefined).toString();
    retarget(url);
    clearTimeout(pending);
    pending = setTimeout(() => {
        if (!canUpdateInPlace()) {
            loadPage(url, { samePlace: !shop });
            return;
        }
        if (url !== window.location.href) {
            history.pushState(null, '', url);
        } else if (isShown(url)) {
            return; // A price that is applied already is reported again when its field is left.
        }
        refresh(url);
    }, 0);
});

window.addEventListener('popstate', () => {
    // A link to a place on this page fires this too, and so does the history of
    // any other script. Neither is a reason to fetch the page, or to load it.
    if (isShown(window.location.href) || !isFilterable()) return;
    store.hydrateFromUrl();
    refresh(window.location.href, { fromHistory: true });
});

window.addEventListener('pageshow', onPageShow);

document.addEventListener('hof:refresh', (e) => {
    const phase = e.detail?.phase;
    showLoading(phase === 'start');

    // refresh.js's swapFacets() replaces a facet's whole innerHTML (checkbox,
    // radio, hierarchy, dropdown) with freshly server-rendered markup on
    // every completed refresh — including brand-new, untouched
    // .hof-facet-link / .hof-facet-seo-links elements. Re-run the sweep so
    // they don't reappear tabbable/visible. Swatch/swiper facets patch counts
    // in place instead of replacing innerHTML, so their links are unaffected
    // and re-running the sweep on them is simply a no-op.
    if (phase === 'end') {
        syncPrettyLinkA11y();
        markOnDark(); // A facet that came in new has no mark yet.
    }
});

// ── DOM events → state ────────────────────────────────────────────────────

document.addEventListener('change', (e) => {
    const facetEl = e.target.closest('[data-hof-facet]');
    if (!facetEl) return;

    const name = facetEl.getAttribute('data-hof-facet');
    const display = facetEl.getAttribute('data-hof-display');
    if (!name) return;

    if (display === 'checkbox' || display === 'swatch' || display === 'swiper' || display === 'hierarchy' || display === 'matrix') {
        if (display === 'hierarchy') settleBranch(e.target);

        const values = Array.from(
            facetEl.querySelectorAll('input[type="checkbox"]:checked')
        ).map((cb) => cb.value);

        if (display === 'swatch') {
            // Optimistic selected-state flip so the tile updates before the
            // server round-trip completes. refresh() will reconcile.
            facetEl.querySelectorAll('[data-hof-swatch-value]').forEach((tile) => {
                const cb = tile.querySelector('input[type="checkbox"]');
                if (cb?.checked) tile.setAttribute('data-hof-selected', '1');
                else tile.removeAttribute('data-hof-selected');
            });
        }

        if (display === 'matrix') {
            // Same optimistic flip for matrix rows — the selected-state dot
            // updates immediately; refresh() reconciles counts.
            facetEl.querySelectorAll('.hof-matrix-cell').forEach((cell) => {
                const cb = cell.querySelector('input[type="checkbox"]');
                if (cb?.checked) cell.setAttribute('data-hof-selected', '1');
                else cell.removeAttribute('data-hof-selected');
            });
        }

        store.set(name, values);
        return;
    }

    if (display === 'radio' || display === 'spin_the_wheel') {
        const v = facetEl.querySelector('input[type="radio"]:checked')?.value ?? '';
        store.set(name, v === '' ? [] : [v]);
        return;
    }

    if (display === 'dropdown') {
        const v = facetEl.querySelector('[data-hof-select]')?.value ?? '';
        store.set(name, v === '' ? [] : [v]);
        return;
    }

    if (display === 'toggle') {
        const cb = facetEl.querySelector('[data-hof-toggle]');
        const trueValue = facetEl.getAttribute('data-hof-true-value') || '1';
        store.set(name, cb?.checked ? [trueValue] : []);
        return;
    }

    if (display === 'range') {
        const min = facetEl.querySelector('[data-hof-input="min"]')?.value ?? '';
        const max = facetEl.querySelector('[data-hof-input="max"]')?.value ?? '';
        store.set(name, { min, max });
        return;
    }

    if (display === 'date_range') {
        typed = typing && !(canUpdateInPlace() && isWhole(facetEl)) ? facetEl : null;
        if (!typed) store.set(name, datesIn(facetEl));
        return;
    }

    if (display === 'search') {
        // change fires on Enter and blur; the input handler below handles live typing.
        store.set(name, e.target.value);
    }
});

// A date is typed one digit at a time, and the browser reports a whole date
// after most of them: the year 2 on the way to 2024, January on the way to
// December. Where filtering loads the page, a typed date waits for Enter or for
// leaving the field, and in place at least for the last digit of the year. One
// picked in the calendar has no key before it.
let typing = false;
let typed = null;

document.addEventListener('keydown', (e) => {
    if (!isDate(e.target)) return;
    const opensCalendar = e.altKey || ['Enter', ' ', 'F4'].includes(e.key);
    typing = !opensCalendar;
    if (e.key === 'Enter') applyTypedDate();
});
document.addEventListener('pointerdown', (e) => {
    if (isDate(e.target)) typing = false;
});
document.addEventListener('focusout', applyTypedDate);

function isDate(el) {
    return el.type === 'date' && el.closest('[data-hof-facet]') !== null;
}

function applyTypedDate() {
    if (!typed) return;
    store.set(typed.getAttribute('data-hof-facet'), datesIn(typed));
    typed = null;
}

/** Whether no date there has the year 2, 20 or 202, or a part that is missing. */
function isWhole(facetEl) {
    return [...facetEl.querySelectorAll('[data-hof-input]')].every((el) => !el.validity.badInput && (el.value === '' || el.value >= '1000'));
}

/** The first and the last day of a date range, as the filter wants them. */
function datesIn(facetEl) {
    const day = (end) => facetEl.querySelector(`[data-hof-input="${end}"]`)?.value ?? '';
    return { min: isoToEpoch(day('min'), false), max: isoToEpoch(day('max'), true) };
}

// ISO yyyy-mm-dd → Unix epoch seconds (UTC).
// `endOfDay`: if true, snap to 23:59:59 so the day is fully included as a max bound.
function isoToEpoch(iso, endOfDay) {
    if (!iso) return '';
    const ts = Date.parse(iso + 'T' + (endOfDay ? '23:59:59' : '00:00:00') + 'Z');
    return Number.isFinite(ts) ? Math.floor(ts / 1000) : '';
}

// Live search + live range updates while typing. Debounced so we don't
// flood the network with one request per keystroke. Where filtering loads the
// page, typing waits for Enter or for leaving the field (the change event above):
// a page load mid-word would eat the rest of it.
const debouncedSet = debounce((name, value) => store.set(name, value), DEBOUNCE_MS);

document.addEventListener('input', (e) => {
    const facetEl = e.target.closest('[data-hof-facet]');
    if (!facetEl || !canUpdateInPlace()) return;
    const name = facetEl.getAttribute('data-hof-facet');
    const display = facetEl.getAttribute('data-hof-display');
    if (!name) return;

    if (display === 'search') {
        debouncedSet(name, e.target.value);
        return;
    }

    if (display === 'range' && e.target.matches('[data-hof-input]')) {
        const min = facetEl.querySelector('[data-hof-input="min"]')?.value ?? '';
        const max = facetEl.querySelector('[data-hof-input="max"]')?.value ?? '';
        debouncedSet(name, { min, max });
    }
});

/** Whether a click is to open a link in another tab or window, or to save it. */
const opensElsewhere = (e) => e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey;

// Reset link hijack — clear all and refresh in place.
document.addEventListener('click', (e) => {
    // Button-style checkbox / radio: a press is the same as a change on the
    // matching input, and lands in the store the same way.
    const pressed = e.target.closest(BUTTON_SELECTOR);
    if (pressed) {
        const result = pressButton(pressed);
        if (result) store.set(result.name, result.values);
        return;
    }

    // The rest are links. A click that opens a new tab is for the browser.
    if (opensElsewhere(e)) return;

    const reset = e.target.closest('[data-hof-reset]');
    if (reset) {
        e.preventDefault();
        store.clear();
        return;
    }

    // Active-filters chip ✕ — remove a single filter (one value, or whole
    // range/search facet when value is empty).
    const chip = e.target.closest('[data-hof-active-chip]');
    if (chip) {
        e.preventDefault();
        const facet = chip.getAttribute('data-hof-active-facet');
        const value = chip.getAttribute('data-hof-active-value') || '';
        if (!facet) return;

        const current = store.get()[facet];
        if (value === '') {
            // Range / search / whole-facet removal.
            store.set(facet, null);
        } else if (Array.isArray(current)) {
            store.set(facet, current.filter((v) => String(v) !== value));
        } else {
            // Scalar value — same as a whole-facet removal.
            store.set(facet, null);
        }
        return;
    }

});

// ── Pretty-link boot ─────────────────────────────────────────────────────
//
// The server renders crawlable <a class="hof-facet-link"> anchors as SIBLINGS
// of each option's <label> (never inside it — see Renderer.php) so no-JS
// visitors and crawlers get real working links. Once this runtime owns
// interaction, those anchors should route through the same store → AJAX +
// pushState path as clicking the underlying input, the dropdown's visible SEO
// fallback list should hide, and the anchors should leave the tab order (the
// inputs are the interactive controls, not their duplicate labels).
//
// Every pretty_link() call site wraps its anchor (or the dropdown's SEO <li>)
// in an <li> — checkbox/radio options, both hierarchy row shapes, and swatch
// tiles all use <li> as the nearest common ancestor that also contains the
// option's <input>; the dropdown's hidden-list <li> contains no input, which
// is exactly how bots/no-JS visitors are meant to fall through to a real
// navigation instead of being intercepted.

/** Idempotent — safe to call again after AJAX re-renders new facet markup. */
function syncPrettyLinkA11y() {
    for (const list of document.querySelectorAll('.hof-facet-seo-links')) {
        list.hidden = true;
    }
    for (const link of document.querySelectorAll('.hof-facet-link')) {
        link.setAttribute('tabindex', '-1');
    }
}

function bootPrettyLinks() {
    syncPrettyLinkA11y();

    // Delegated on document, registered once: keeps working for anchors
    // swapped in by later refreshes without re-attaching.
    document.addEventListener('click', (e) => {
        // e.defaultPrevented means some other handler already dealt with
        // this click; don't double-handle it.
        if (e.defaultPrevented || opensElsewhere(e)) return;

        const link = e.target.closest('.hof-facet-link');
        if (!link) return;
        const input = link.closest('li')?.querySelector('input');
        if (!input) return; // dropdown SEO list — let no-JS/bots navigate
        e.preventDefault();
        input.click();
    });
}

// ── Helpers ───────────────────────────────────────────────────────────────

function debounce(fn, ms) {
    let t;
    return (...args) => {
        clearTimeout(t);
        t = setTimeout(() => fn(...args), ms);
    };
}
