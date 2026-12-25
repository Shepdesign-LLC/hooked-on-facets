// Page refresh after a filter change.
//
// Strategy: fetch the page at its new address, then swap the filter bar and
// each facet, and show the new list (results.js). The QueryHook on the server
// reads the same address and filters accordingly, so the fetched HTML reflects
// the new state exactly.
//
// Focus preservation: if the user is actively interacting with a facet
// (mid-type in a search box, mid-edit in a range input), don't swap that
// facet's inputs — only update the count badges. Stops focus loss and
// stops debounced typing from being clobbered.
//
// Back and Forward are the exception: the shopper is asking for an earlier
// state of the page, so every facet is swapped, focused or not. Whenever the
// focused control was replaced, focus is put back on the same one or next to it.

import { patchButtons } from './buttons.js';
import { keepBranchesOpen } from './hierarchy.js';
import { describeFocus, loadPage, restoreFocus, updateLists } from './results.js';
import DOMPurify from 'dompurify';

const SWATCHES = '.hof-facet-swatches';
const CARDS = '[data-hof-swiper-value]';

let inflight = null;

// The address of what the page shows, or is about to, and the one it had at the
// last click. Other scripts change it too, to take out a tracking code or for a
// lightbox, and a link to a place on the page starts from what they made of it.
let shown = withoutPlace(window.location.href);
let clicked = shown;
document.addEventListener('click', () => { clicked = withoutPlace(window.location.href); }, true);

/** Whether an address is the one shown, on another place on the page at most. */
export function isShown(url) {
    return [shown, clicked].includes(withoutPlace(url));
}

/** The address without its #place. */
function withoutPlace(url) {
    return new URL(url, window.location.href).href.split('#')[0];
}

// Cancel any in-flight refetch when the page goes away. Without this,
// the fetch rejects as TypeError('Failed to fetch') on navigation, which
// the catch below would log as a real error.
if (typeof window !== 'undefined') {
    window.addEventListener('pagehide', () => inflight?.controller.abort());
}

export async function refresh(targetUrl = window.location.href, { fromHistory = false } = {}) {
    shown = clicked = withoutPlace(targetUrl);
    if (inflight) {
        // Coalesce rapid changes — the latest URL wins.
        inflight.target = targetUrl;
        inflight.fromHistory = fromHistory;
        return inflight.promise;
    }

    const controller = new AbortController();
    inflight = { target: targetUrl, fromHistory, controller, promise: null };

    inflight.promise = (async () => {
        const filtered = matches() !== undefined;
        try {
            announceRefresh('start');
            // Loop in case `target` was updated by a coalesced call.
            // eslint-disable-next-line no-constant-condition
            while (true) {
                const url = inflight.target;
                const html = await fetchHtml(url, controller.signal);
                if (inflight.target !== url) continue;

                if (!(await applyHtml(html, url, inflight.fromHistory))) {
                    loadPage(inflight.target);
                    return;
                }
                if (inflight.target !== url) continue;
                announceRefresh('end');
                sayResult(filtered);
                return;
            }
        } catch (err) {
            if (err?.name !== 'AbortError') {
                console.error('[HOF] refresh failed', err);
                announceRefresh('error', err);
                // The page as it should be, or the browser says what is wrong.
                loadPage(inflight.target);
            }
        } finally {
            inflight = null;
        }
    })();

    return inflight.promise;
}

/** A filter was just picked. The answer on its way doesn't have it, and must not take it back. */
export function retarget(url) {
    if (inflight) inflight.target = url;
}

async function fetchHtml(url, signal) {
    const res = await fetch(url, {
        credentials: 'same-origin',
        headers: { 'X-HOF-Refresh': '1' },
        signal,
    });
    if (!res.ok) throw new Error(`Refresh fetch ${res.status}`);
    return res.text();
}

/** Show the fetched page. False when it takes a page load to show its list. */
async function applyHtml(html, url, fromHistory) {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const inUse = document.activeElement;
    const place = describeFocus();

    // The list first: new filters above an old list are worse than a wait.
    if (!(await updateLists(doc, html, url))) return false;
    // This would take back what was picked in the meantime. The next answer has it.
    if (inflight.target !== url) return true;

    document.title = doc.title;
    swapActiveFilters(doc);
    swapFacets(doc, fromHistory ? null : document.activeElement);

    // Unless the shopper has gone somewhere else in the meantime.
    if (!inUse.isConnected && document.activeElement === document.body) restoreFocus(place);
    return true;
}

/** "4 of 12 products match.", if there is a filter and a bar that says so. */
function matches() {
    return document.querySelector('.hof-active-filters-count')?.textContent.trim();
}

/** Tell a screen reader what others can see: how many match, or that there is no filter any more. */
function sayResult(wasFiltered) {
    const allOff = wasFiltered ? document.querySelector('[data-hof-all-off]')?.getAttribute('data-hof-all-off') : '';
    let status = document.getElementById('hof-status');
    if (!status) {
        status = document.createElement('div');
        status.id = 'hof-status';
        status.className = 'hof-sr-only';
        status.setAttribute('role', 'status');
        document.body.append(status);
    }
    status.textContent = matches() ?? allOff;
}

/**
 * Everything on the page that matches, each with what it is on the fetched page,
 * and whether there is more than one: a facet can be in a sidebar and in a drawer.
 */
function pairs(doc, selector) {
    const incoming = doc.querySelectorAll(selector);
    return [...document.querySelectorAll(selector)].map((current, i, all) => [current, incoming[i] ?? incoming[0], all.length > 1]);
}

let questions = 0;

/**
 * Radio buttons of one name are one question to the browser, with one dot. The
 * server gives every copy of a facet its own, but a theme's script can have
 * copied or moved one since. So a copy that comes in gets a name nothing else has.
 */
function makeOwnQuestion(facet) {
    questions += 1;
    facet.querySelectorAll('[type=radio]').forEach((button) => { button.name = `hof-${questions}`; });
}

function swapActiveFilters(doc) {
    pairs(doc, '[data-hof-active-filters]').forEach(([current, incoming]) => {
        if (!incoming) return;

        // Replace innerHTML AND mirror the `hidden` attribute so the block
        // collapses when no filters are active.
        current.innerHTML = DOMPurify.sanitize(incoming.innerHTML);
        if (incoming.hasAttribute('hidden')) current.setAttribute('hidden', '');
        else                                  current.removeAttribute('hidden');
    });
}

/** @param {Element|null} focused The control in use, or null to swap every facet. */
function swapFacets(doc, focused) {
    const names = new Set([...doc.querySelectorAll('[data-hof-facet]')].map((el) => el.getAttribute('data-hof-facet')));
    const facets = [...names].flatMap((name) => pairs(doc, `[data-hof-facet="${cssEscape(name)}"]`));

    facets.forEach(([current, incomingEl, isCopy]) => {
        // A wheel is in use until its dial stops, wherever the focus is by then.
        const inUse = current.contains(focused) || current.hasAttribute('data-hof-wheel-spinning');
        if (isCopy) makeOwnQuestion(incomingEl);

        // Page numbers follow the list, also when one of them was just pressed,
        // and hide when it fits on one page. And a facet can be of another kind
        // than when this page was opened.
        const display = incomingEl.getAttribute('data-hof-display');
        if (display === 'pagination' || current.getAttribute('data-hof-display') !== display) {
            current.replaceWith(sanitized(incomingEl));
            return;
        }

        // Without a match there are no swatches to patch, only a sentence.
        if (current.querySelector(SWATCHES) && incomingEl.querySelector(SWATCHES)) {
            patchSwatch(current, incomingEl);
            return;
        }

        // Swiper deck: never replace innerHTML while it has cards. The user's
        // skip-history and deck position live only in the client DOM.
        if (display === 'swiper') {
            patchSwiper(current, incomingEl);
            return;
        }

        // Visual DNA: the color it took from an image is known in this browser
        // only, and nothing the server draws there depends on the filters.
        if (display === 'visual_dna') return;

        // Button-style facets: patch in place while a button has focus so a
        // keyboard user isn't dropped out of the row. Otherwise the normal
        // swap below re-renders the row from the server.
        if (
            inUse
            && current.getAttribute('data-hof-style') === 'buttons'
            && incomingEl.getAttribute('data-hof-style') === 'buttons'
        ) {
            patchButtons(current, incomingEl);
            return;
        }

        // A list gets back the options that a filter taken off a moment ago had
        // left out. The focus goes to the same control of the new list.
        const isList = ['checkbox', 'radio', 'hierarchy'].includes(display);
        if (inUse && !(isList && hasNewOptions(current, incomingEl))) {
            // User is editing this facet: only update what stands around the
            // input, so we don't clobber its value or steal focus.
            patchCounts(current, incomingEl);
            patchDropdown(current, incomingEl);
            patchTexts(current, incomingEl);
            return;
        }

        keepBranchesOpen(current, () => {
            current.innerHTML = DOMPurify.sanitize(incomingEl.innerHTML);
        });
    });
}

/**
 * Bring the swatches in line with the freshly rendered ones: which there are,
 * their order and everything on them. The ones that stay keep their nodes, so
 * they grow and shrink smoothly, and the one in use keeps the focus.
 */
export function patchSwatch(current, incoming) {
    const list = current.querySelector(SWATCHES);
    const value = (item) => item.querySelector('input').value;
    const items = new Map([...list.children].map((item) => [value(item), item]));

    const wanted = [...sanitized(incoming.querySelector(SWATCHES)).children].map((next) => {
        const item = items.get(value(next));
        if (!item) return next;
        items.delete(value(next));
        patchTile(item, next);
        return item;
    });
    items.forEach((gone) => gone.remove());

    // A node that moves loses the focus. So where the one in use has to go
    // forward, those before it go to the end, and are put in place from there.
    const inUse = document.activeElement?.closest('li');
    let at = list.firstElementChild;
    for (const item of wanted) {
        while (item === inUse && item !== at) {
            const next = at.nextElementSibling;
            list.append(at);
            at = next;
        }
        if (item === at) at = at.nextElementSibling;
        else list.insertBefore(item, at);
    }
}

/** What the server says about one swatch: its size, its number, and whether it is picked. */
function patchTile(item, next) {
    const [tile, nextTile] = [item, next].map((li) => li.querySelector('[data-hof-swatch-value]'));
    const [input, nextInput] = [item, next].map((li) => li.querySelector('input'));
    const [link, nextLink] = [item, next].map((li) => li.querySelector('.hof-facet-link'));

    tile.style.setProperty('--hof-swatch-weight', nextTile.style.getPropertyValue('--hof-swatch-weight'));
    // The tooltip and what a screen reader hears name the number too.
    tile.setAttribute('data-hof-tooltip', nextTile.getAttribute('data-hof-tooltip'));
    input.setAttribute('aria-label', nextInput.getAttribute('aria-label'));
    input.checked = nextInput.checked;
    if (input.checked) tile.setAttribute('data-hof-selected', '1');
    else tile.removeAttribute('data-hof-selected');

    // The number stands below the tile, next to the name.
    item.querySelector('[data-hof-count]').textContent = next.querySelector('[data-hof-count]').textContent;
    if (link && nextLink) link.href = nextLink.href;
}

/**
 * Bring the deck in line with the freshly rendered one: which cards there are,
 * their counts, and which are in. The ones that stay keep their nodes, and one
 * that comes in goes below them.
 */
export function patchSwiper(current, incoming) {
    const cards = new Map([...current.querySelectorAll(CARDS)].map((card) => [card.getAttribute('data-hof-swiper-value'), card]));
    const wanted = sanitized(incoming).querySelectorAll(CARDS);
    // Without an option there is no deck, only a sentence.
    if (cards.size === 0 || wanted.length === 0) {
        current.innerHTML = DOMPurify.sanitize(incoming.innerHTML);
        return;
    }
    const last = [...cards.values()].at(-1);
    const [deck, below] = [last.parentElement, last.nextElementSibling];

    wanted.forEach((next) => {
        const value = next.getAttribute('data-hof-swiper-value');
        const card = cards.get(value);
        if (!card) {
            deck.insertBefore(next, below);
            return;
        }
        cards.delete(value);

        // Counts
        const incomingCount = next.querySelector(`[data-hof-count="${cssEscape(value)}"]`);
        const currentCount = card.querySelector(`[data-hof-count="${cssEscape(value)}"]`);
        if (incomingCount && currentCount) {
            currentCount.textContent = incomingCount.textContent;
        }

        // Reconcile right-swiped (included) state from the URL. The server's
        // copy of the card has data-hof-swiped="right" + hidden iff the value
        // is in the URL filter; mirror that locally. Left-swipes (skips) live
        // only in the client and are preserved.
        const serverIncluded = next.getAttribute('data-hof-swiped') === 'right';
        const localSwipe     = card.getAttribute('data-hof-swiped');

        if (serverIncluded && localSwipe !== 'right') {
            card.setAttribute('data-hof-swiped', 'right');
            card.hidden = true;
            const cb = card.querySelector('input[type="checkbox"]');
            if (cb && !cb.checked) cb.checked = true;
        } else if (!serverIncluded && localSwipe === 'right') {
            // Server says not included but we have it as right-swiped — must
            // mean a popstate / external reset. Restore the card.
            card.removeAttribute('data-hof-swiped');
            card.hidden = false;
            card.style.removeProperty('--hof-swipe-x');
            const cb = card.querySelector('input[type="checkbox"]');
            if (cb && cb.checked) cb.checked = false;
        }
    });
    cards.forEach((gone) => gone.remove());
}

// A shopper can pick something in one facet, and before the answer is there
// something in another. The page then comes with both, so in the facet used
// last more may have changed than its own choice does.

const counts = (facet) => new Map([...facet.querySelectorAll('[data-hof-count]')].map((el) => [el.getAttribute('data-hof-count'), el]));

function hasNewOptions(current, incoming) {
    const known = counts(current);
    return [...counts(incoming).keys()].some((value) => !known.has(value));
}

/** The number behind each option, 0 when the other filters leave nothing of it, and where the option leads when it is a link. */
function patchCounts(current, incoming) {
    const fresh = counts(incoming);
    counts(current).forEach((count, value) => {
        const next = fresh.get(value);
        count.textContent = next?.textContent ?? '0';
        const [link, nextLink] = [count, next].map((el) => el?.parentElement.querySelector('.hof-facet-link'));
        if (link && nextLink) link.href = nextLink.href;
    });
}

/** The options of a dropdown. It may be open, so each keeps its place, and new ones come last. */
function patchDropdown(current, incoming) {
    const select = current.querySelector('select');
    if (!select) return;
    const fresh = new Map([...incoming.querySelectorAll('option')].map((option) => [option.value, option.text]));
    for (const option of select.options) {
        const text = fresh.get(option.value) ?? option.text.replace(/\([^()]*\)$/, '(0)');
        if (option.text !== text) option.text = text;
        fresh.delete(option.value);
    }
    fresh.forEach((text, value) => select.add(new Option(text, value)));
}

/** What a toggle says next to its switch, "In stock only" or "All products", and what the prices or dates go from and to. */
function patchTexts(current, incoming) {
    for (const part of ['.hof-toggle-text-state', '.hof-facet-range-bounds']) {
        const [text, next] = [current, incoming].map((el) => el.querySelector(part));
        if (text && next) text.textContent = next.textContent;
    }
}

/** A copy of the element without anything that could run. */
function sanitized(el) {
    return DOMPurify.sanitize(el.outerHTML, { RETURN_DOM_FRAGMENT: true }).firstElementChild;
}

function announceRefresh(phase, detail = null) {
    document.dispatchEvent(
        new CustomEvent('hof:refresh', { detail: { phase, error: detail } })
    );
}

// CSS.escape polyfill — IE/old browsers might not have it, but more
// importantly we still need it on values that contain quotes.
function cssEscape(value) {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
        return CSS.escape(value);
    }
    return String(value).replace(/["\\]/g, '\\$&');
}
