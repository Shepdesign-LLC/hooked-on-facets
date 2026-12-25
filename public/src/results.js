// Putting the filtered products on the page.
//
// The server renders the right list for the new address. This decides how to
// show it without a page load, and says so when that can't be done:
//
//   - A block list (Query Loop, Product Collection) that WordPress can update
//     itself goes through its router. Replacing its HTML by hand would leave
//     every "Add to cart" in it dead.
//   - A list without interactive parts, or a region marked with `hof-results`,
//     gets its HTML replaced.
//   - Anything else, such as a classic theme's product grid, needs the page to
//     load. A full page is always right; an old list under new filters never is.

import DOMPurify from 'dompurify';

const MARKED = '.hof-results';
const BLOCKS = '.wp-block-query, .wp-block-woocommerce-product-collection';
// A WooCommerce shortcode whose products follow the filters. The server marks it.
const SHORTCODE = '[data-hof-follows]';
const ROUTED = '[data-wp-router-region]';
const FACET = '[data-hof-facet]';
const BAR = '[data-hof-active-filters]';
const RETURN_KEY = 'hof:return';

// WordPress serves this module, and the browser finds it through the page's
// import map. As a variable, so that the build leaves it alone.
const ROUTER = '@wordpress/interactivity-router';

/** The lists that can be changed here: the regions the site marked, and every block list. */
function lists(root) {
    return [...root.querySelectorAll(`${MARKED}, ${BLOCKS}`)]
        .filter((el, _, all) => !all.some((other) => other !== el && other.contains(el)));
}

const usesRouter = (list) => list.matches(ROUTED) || list.querySelector(ROUTED) !== null;
const isPlain = (list) => !list.matches('[data-wp-interactive]') && list.querySelector('[data-wp-interactive]') === null;

/**
 * Whether WordPress has switched its router off for a page. One block in a list
 * that can't be updated is enough, such as a shortcode in the description of a
 * product. The router then loads the page itself, a second time and from its top.
 */
function routerIsOff(root) {
    const data = root.getElementById('wp-script-module-data-@wordpress/interactivity') ?? root.getElementById('wp-interactivity-data');
    try {
        return JSON.parse(data.textContent).config['core/router'].clientNavigationDisabled === true;
    } catch {
        return false; // The page says nothing about it.
    }
}

/** Whether filters have anything to do with this page. */
export function isFilterable() {
    return document.querySelector(FACET) !== null || lists(document).length > 0;
}

/**
 * Whether a change of filters can be shown without loading the page: every list
 * that follows them has to be among those found here. The site says so itself by
 * marking a region, unless it has left out a shortcode. Otherwise the server does,
 * in the footer: a news block in a classic theme's footer says nothing about the
 * products above it. When it names the shop, there is no such list here.
 */
export function canUpdateInPlace() {
    if (window.hofPublic?.shop) return false;
    const all = lists(document);
    const known = document.querySelector(MARKED) === null
        ? window.hofPublic?.onlyBlocks === true
        : [...document.querySelectorAll(SHORTCODE)].every((list) => list.closest(MARKED));
    return known && all.length > 0 && all.every((list) => (usesRouter(list) ? !routerIsOff(document) : isPlain(list)));
}

/** Dim the lists while others are on their way, and tell a screen reader that they are not done. */
export function showLoading(on) {
    for (const list of on ? lists(document) : document.querySelectorAll('[data-hof-loading]')) {
        list.toggleAttribute('data-hof-loading', on);
        if (on) list.setAttribute('aria-busy', 'true');
        else list.removeAttribute('aria-busy');
    }
}

/**
 * Load WordPress's router before the first change of address. It remembers the
 * page as it finds it, under the address it finds, for the Back button.
 */
export function prepareRouter() {
    if (lists(document).some(usesRouter)) router().catch(() => {});
}

function router() {
    return import(/* @vite-ignore */ ROUTER);
}

let changed = null;

/** The list that has changed last. News next to the products don't. */
export function changedList() {
    return changed;
}

/**
 * Show the lists of a freshly fetched page.
 *
 * @param {Document} doc  The fetched page, parsed.
 * @param {string}   html The same page as text, for the router.
 * @param {string}   url  Its address.
 * @returns {Promise<boolean>} False when only loading the page will do.
 */
export async function updateLists(doc, html, url) {
    const current = lists(document);
    const incoming = lists(doc);
    const before = current.map((list) => list.textContent);
    changed = null;
    const paired = canUpdateInPlace() && current.length === incoming.length;
    if (!paired || !current.every((list, i) => (usesRouter(list) ? usesRouter(incoming[i]) && !routerIsOff(doc) : isPlain(incoming[i])))) {
        return false;
    }

    if (current.some(usesRouter)) {
        try {
            const { actions } = await router();
            await actions.navigate(url, { html, force: true, replace: true });
        } catch {
            return false;
        }
    }
    current.forEach((list, i) => {
        if (!usesRouter(list)) list.innerHTML = DOMPurify.sanitize(incoming[i].innerHTML);
    });
    changed = lists(document).find((list, i) => list.textContent !== before[i]) ?? null;
    return true;
}

/**
 * Load the filtered page, and come back to the same place on it.
 *
 * @param {string}  url
 * @param {object}  options
 * @param {boolean} options.samePlace False when it is another page, to start at its top.
 */
export function loadPage(url, { samePlace = true } = {}) {
    try {
        if (samePlace) sessionStorage.setItem(RETURN_KEY, JSON.stringify({ url, y: window.scrollY, focus: describeFocus() }));
    } catch {
        // No storage: the page opens at the top.
    }
    left = true;
    if (url === window.location.href) window.location.reload();
    else window.location.assign(url);
}

let left = false;

/**
 * Back to a page loadPage() left: the browser shows the controls the way they
 * were at that moment, so with the filter that was picked last still ticked
 * above the list from before it. What the server rendered is what this page
 * shows. The same goes for a page that was left while its list was on its way.
 *
 * @param {PageTransitionEvent} e
 */
export function onPageShow(e) {
    if (e.persisted) {
        if (left || document.querySelector('[data-hof-loading]')) window.location.reload();
        return;
    }
    if (performance.getEntriesByType('navigation')[0]?.type === 'navigate') return;
    document.querySelectorAll('[data-hof-facet] input, [data-hof-facet] option').forEach((el) => {
        if (el.tagName === 'OPTION') el.selected = el.defaultSelected;
        else if (el.type === 'checkbox' || el.type === 'radio') el.checked = el.defaultChecked;
        else el.value = el.defaultValue;
    });
}

/** After loadPage(): scroll and focus to where the shopper was. */
export function restorePlace() {
    let place = null;
    try {
        place = JSON.parse(sessionStorage.getItem(RETURN_KEY));
        sessionStorage.removeItem(RETURN_KEY);
    } catch {
        return;
    }
    if (place?.url !== window.location.href) return;
    window.scrollTo(0, place.y);
    restoreFocus(place.focus);
}

/**
 * Which control of a facet has the focus, or which link in the bar of active
 * filters, in terms that survive a new copy of the page.
 */
export function describeFocus() {
    const el = document.activeElement;
    const facet = el?.closest?.(FACET);
    if (facet) {
        const name = facet.getAttribute('data-hof-facet');
        return { facet: name, copy: facets(name).indexOf(facet), control: identity(el) };
    }
    const bar = el?.closest?.(BAR);
    if (!bar) return null;
    // Following it takes off the filter it stands for, so that is what comes next.
    const chip = el.closest('[data-hof-active-chip]');
    const value = chip?.getAttribute('data-hof-active-value');
    return {
        bar: [...document.querySelectorAll(BAR)].indexOf(bar),
        link: [...bar.querySelectorAll('a')].indexOf(el),
        facet: chip?.getAttribute('data-hof-active-facet') ?? null,
        control: value ? `|${value}|` : null,
    };
}

/** Put the focus back there, or on the nearest thing that can have it now. */
export function restoreFocus(place) {
    for (const el of place ? nearest(place) : []) {
        if (el.tabIndex < 0) el.tabIndex = -1;
        el.focus({ preventScroll: true });
        if (document.activeElement !== el) continue; // Not to be seen, as in a closed drawer.
        // The browser puts the cursor before the text. The shopper was behind it.
        if (el.type === 'search') el.setSelectionRange(el.value.length, el.value.length);
        return;
    }
}

/**
 * What could have the focus, the best first: the link that is in this place
 * now, the same control, its facet, the list that changed, any facet.
 */
function nearest({ bar, link, facet, copy, control }) {
    const copies = facets(facet);
    const here = copies[copy ?? bar]; // The second bar has the second copy next to it.
    if (here) copies.unshift(here);
    const same = (el) => [...el.querySelectorAll('input, select, button, a, [aria-current]')].find((c) => identity(c) === control);
    return [
        document.querySelectorAll(BAR)[bar]?.querySelectorAll('a')[link],
        ...copies.map(same),
        ...copies,
        changed,
        document.querySelector(FACET),
    ].filter(Boolean);
}

/** Every copy of a facet. It can be in a sidebar and in a drawer. */
function facets(name) {
    return [...document.querySelectorAll(FACET)].filter((el) => el.getAttribute('data-hof-facet') === name);
}

/** What tells a control from the others in its facet. Page numbers and links go by their text. */
function identity(el) {
    const isChoice = el.type === 'checkbox' || el.type === 'radio';
    return [
        el.getAttribute('data-hof-input'),
        isChoice ? el.value : el.getAttribute('data-value'),
        el.matches('a, [aria-current]') ? el.textContent.trim() : '',
    ].join('|');
}
