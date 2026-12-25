import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { patchSwatch, patchSwiper, refresh } from '../../public/src/refresh.js';
import { canUpdateInPlace, loadPage, onPageShow, restorePlace } from '../../public/src/results.js';
import swatches from '../fixtures/swatches.json';

const navigate = vi.fn();
vi.mock('@wordpress/interactivity-router', () => ({ actions: { navigate: (...args) => navigate(...args) } }));

// Build a facet wrapper as either the live DOM copy (`current`) or the
// freshly server-rendered copy (`incoming`). `included` controls whether
// the server marks a value as right-swiped (i.e. present in the URL).
function buildFacet({ values, counts = {}, included = [] }) {
    const includedSet = new Set(included);
    const html = values.map((value) => {
        const swiped = includedSet.has(value) ? 'data-hof-swiped="right" hidden' : '';
        const checked = includedSet.has(value) ? 'checked' : '';
        const count = counts[value] ?? 0;
        return `
            <div class="hof-swiper-card" data-hof-swiper-card data-hof-swiper-value="${value}" ${swiped}>
                <input type="checkbox" name="hof[color][]" value="${value}" ${checked}>
                <span class="hof-facet-count" data-hof-count="${value}">${count}</span>
            </div>
        `;
    }).join('');

    const wrapper = document.createElement('div');
    wrapper.setAttribute('data-hof-facet', 'color');
    wrapper.setAttribute('data-hof-display', 'swiper');
    wrapper.innerHTML = html;
    return wrapper;
}

function card(root, value) {
    return root.querySelector(`[data-hof-swiper-value="${value}"]`);
}

describe('patchSwiper — counts', () => {
    it('updates count text on existing cards from the incoming copy', async () => {
        const current = buildFacet({ values: ['red', 'blue'], counts: { red: 12, blue: 8 } });
        const incoming = buildFacet({ values: ['red', 'blue'], counts: { red: 3, blue: 0 } });

        patchSwiper(current, incoming);

        expect(card(current, 'red').querySelector('[data-hof-count]').textContent).toBe('3');
        expect(card(current, 'blue').querySelector('[data-hof-count]').textContent).toBe('0');
    });
});

describe('patchSwiper — right-swipe reconcile', () => {
    it('marks card right-swiped + hidden + checked when the server says included', () => {
        const current = buildFacet({ values: ['red'], counts: { red: 12 } });
        const incoming = buildFacet({ values: ['red'], counts: { red: 12 }, included: ['red'] });

        patchSwiper(current, incoming);

        const c = card(current, 'red');
        expect(c.getAttribute('data-hof-swiped')).toBe('right');
        expect(c.hidden).toBe(true);
        expect(c.querySelector('input').checked).toBe(true);
    });

    it('restores card when server clears it but local has it right-swiped (popstate / reset)', () => {
        const current = buildFacet({ values: ['red'], counts: { red: 12 }, included: ['red'] });
        // Sanity-check the fixture set us up as right-swiped + hidden.
        expect(card(current, 'red').hidden).toBe(true);
        card(current, 'red').style.setProperty('--hof-swipe-x', '2000');

        const incoming = buildFacet({ values: ['red'], counts: { red: 12 } });

        patchSwiper(current, incoming);

        const c = card(current, 'red');
        expect(c.getAttribute('data-hof-swiped')).toBeNull();
        expect(c.hidden).toBe(false);
        expect(c.style.getPropertyValue('--hof-swipe-x')).toBe('');
        expect(c.querySelector('input').checked).toBe(false);
    });

    it('preserves a local left-swipe (skip) when the server has no opinion on the value', () => {
        const current = buildFacet({ values: ['red'] });
        const c = card(current, 'red');
        // Simulate a left-swipe the user already performed locally.
        c.setAttribute('data-hof-swiped', 'left');

        const incoming = buildFacet({ values: ['red'] });

        patchSwiper(current, incoming);

        expect(c.getAttribute('data-hof-swiped')).toBe('left');
        expect(c.querySelector('input').checked).toBe(false);
    });
});

// ── patchSwatch ───────────────────────────────────────────────────────

describe('patchSwiper: which cards there are', () => {
    const values = (root) => [...root.querySelectorAll('[data-hof-swiper-value]')].map((c) => c.getAttribute('data-hof-swiper-value'));

    it('takes out what the other filters leave nothing of, whatever became of it before', () => {
        const current = buildFacet({ values: ['red', 'blue', 'green', 'gray'], counts: { red: 12, blue: 8, green: 5, gray: 2 }, included: ['blue'] });
        card(current, 'green').setAttribute('data-hof-swiped', 'left');

        patchSwiper(current, buildFacet({ values: ['red'], counts: { red: 3 } }));

        expect(values(current)).toEqual(['red']);
        expect(current.querySelectorAll(':checked'), 'the next swipe would bring it back').toHaveLength(0);
    });

    it('puts what has products again below the others, and keeps in mind what was skipped', () => {
        const current = buildFacet({ values: ['red', 'blue'], counts: { red: 3, blue: 1 } });
        current.insertAdjacentHTML('beforeend', '<p data-hof-swiper-done hidden></p>');
        card(current, 'red').setAttribute('data-hof-swiped', 'left');

        patchSwiper(current, buildFacet({ values: ['green', 'red', 'blue'], counts: { green: 5, red: 12, blue: 8 } }));

        expect(values(current)).toEqual(['red', 'blue', 'green']);
        expect(card(current, 'red').getAttribute('data-hof-swiped')).toBe('left');
        expect(card(current, 'green').textContent.trim()).toBe('5');
        expect(current.lastElementChild.matches('[data-hof-swiper-done]')).toBe(true);
    });

    it('says so when there is nothing to choose from, until there is', () => {
        const current = buildFacet({ values: ['red'], counts: { red: 3 } });
        const nothing = buildFacet({ values: [] });
        nothing.innerHTML = '<p class="hof-facet-empty">No options available.</p>';

        patchSwiper(current, nothing);
        expect(current.textContent.trim()).toBe('No options available.');

        patchSwiper(current, buildFacet({ values: ['red', 'blue'], counts: { red: 3, blue: 1 } }));
        expect(values(current)).toEqual(['red', 'blue']);
        expect(current.textContent).not.toContain('No options');
    });
});

// The markup is what src/Facets/Renderer.php prints: tests/php/RendererSwatchTest.php keeps it so.
const swatchesAt = (state) => new DOMParser().parseFromString(swatches[state].html, 'text/html').body.firstElementChild;
const tile = (value) => document.querySelector(`input[value="${value}"]`);

/** Markup with the state of each box in it, to compare. */
function reading(facet) {
    const copy = facet.cloneNode(true);
    copy.querySelectorAll('input').forEach((box, i) => {
        box.removeAttribute('checked');
        box.toggleAttribute('checked', facet.querySelectorAll('input')[i].checked);
    });
    return copy.outerHTML.replace(/\s+/g, ' ').replace(/> | </g, (gap) => gap.trim());
}

describe('patchSwatch', () => {
    /** The page shows one state, and the server sends another. */
    function patch(from, to) {
        document.body.innerHTML = swatches[from].html;
        const facet = document.body.firstElementChild;
        patchSwatch(facet, swatchesAt(to));
        return facet;
    }

    const states = Object.keys(swatches).filter((state) => swatches[state].buckets.length);
    it.each(states.flatMap((from) => states.map((to) => [from, to])))('from "%s" to "%s", shows what the server sent', (from, to) => {
        expect(reading(patch(from, to))).toBe(reading(swatchesAt(to)));
    });

    it('keeps the tiles that stay, so that they grow and shrink smoothly', () => {
        document.body.innerHTML = swatches.all.html;
        const [hook, , rust] = document.querySelectorAll('.hof-facet-swatch-item');

        patchSwatch(document.body.firstElementChild, swatchesAt('in stock only'));

        const items = [...document.querySelectorAll('.hof-facet-swatch-item')];
        expect(items.map((li) => li.textContent.replace(/\s+/g, ' ').trim())).toEqual(['M Moss 4', 'H Hook 3', 'R Rust 3']);
        expect(items.slice(1)).toEqual([hook, rust]);
        expect(tile('hook').closest('label').style.getPropertyValue('--hof-swatch-weight')).toBe('0.0000');
    });

    it.each(['hook', 'moss', 'rust'])('leaves the focus on %s, wherever its tile ends up', (value) => {
        const lost = vi.fn();
        for (const from of states) {
            for (const to of states) {
                document.body.innerHTML = swatches[from].html;
                if (!tile(value) || !swatches[to].buckets.some(([name]) => name === value)) continue;
                tile(value).focus();
                tile(value).addEventListener('blur', () => lost(from, to));

                patchSwatch(document.body.firstElementChild, swatchesAt(to));

                expect(document.activeElement, `${from}, ${to}`).toBe(tile(value));
            }
        }
        expect(lost).not.toHaveBeenCalled();
    });

    it('leads on from the filters there are now, where the names are links', () => {
        const linked = (state, href) => {
            const facet = swatchesAt(state);
            facet.querySelectorAll('.hof-facet-swatch-name').forEach((name) => { name.outerHTML = `<a class="hof-facet-link hof-facet-swatch-name" href="${href}">${name.textContent}</a>`; });
            return facet;
        };
        document.body.replaceChildren(linked('all', '/shop/filter/color/moss/'));
        const link = document.querySelector('a');
        link.focus();

        patchSwatch(document.body.firstElementChild, linked('in stock only', '/shop/filter/color/moss/in_stock/yes/'));

        expect(document.activeElement).toBe(link);
        expect(link.getAttribute('href')).toContain('/shop/filter/color/moss/in_stock/yes/');
    });

    it('does not bring scripts along with a new tile', () => {
        document.body.innerHTML = swatches['up to $30'].html;
        const incoming = swatchesAt('all');
        incoming.querySelector('.hof-facet-swatch-name').innerHTML = 'Hook<img src="x" onerror="alert(1)">';

        patchSwatch(document.body.firstElementChild, incoming);

        expect(document.body.innerHTML).toContain('Hook');
        expect(document.body.innerHTML).not.toContain('onerror');
    });
});

// The page as the server renders it for a set of picked brands and a search.
function page({ picked = [], search = '', count = 4, list = '<div class="hof-results"></div>' }) {
    const box = (value) => `
        <li><label><input type="checkbox" name="hof[brand][]" value="${value}" ${picked.includes(value) ? 'checked' : ''}></label>
        <span data-hof-count="${value}">${count}</span></li>`;
    return `
        <div data-hof-facet="brand" data-hof-display="checkbox"><ul>${box('alder')}${box('kestrel')}</ul></div>
        <div data-hof-facet="q" data-hof-display="search"><input type="search" name="hof[q]" value="${search}"></div>
        ${list}`;
}

function serve(state) {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, text: async () => `<html><body>${page(state)}</body></html>` })));
}

const brand = (value) => document.querySelector(`input[value="${value}"]`);
const search = () => document.querySelector('[type="search"]');

describe('refresh and swatches', () => {
    afterEach(() => vi.unstubAllGlobals());

    const checkboxes = '<div class="hof-facet hof-facet-checkbox" data-hof-facet="color" data-hof-display="checkbox"><ul><li>Hook</li></ul></div>';

    /** The page shows one facet, and the server answers with another. */
    async function swap(from, to) {
        document.body.innerHTML = `${from}<div class="hof-results"></div>`;
        vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, text: async () => `<body>${to}<div class="hof-results"></div></body>` })));
        await refresh('http://localhost/shop/?hof[price][max]=1');
        return reading(document.querySelector('[data-hof-facet="color"]'));
    }

    it('says so when no color is left, and shows them again after that', async () => {
        const none = swatches['nothing left'].html;
        expect(await swap(swatches.all.html, none)).toBe(reading(swatchesAt('nothing left')));
        expect(await swap(none, swatches.all.html)).toBe(reading(swatchesAt('all')));
    });

    it('draws the facet anew when the site shows it another way by now', async () => {
        expect(await swap(swatches.all.html, checkboxes)).toBe(checkboxes);
        expect(await swap(checkboxes, swatches.all.html)).toBe(reading(swatchesAt('all')));
    });
});

describe('refresh and Visual DNA', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('leaves it as it is: only this browser knows the color, and what listens to its fields', async () => {
        const facet = '<div class="hof-facet-visual-dna" data-hof-facet="dna" data-hof-display="visual_dna"><input type="file"><div data-hof-visual-result hidden></div></div><div class="hof-results"></div>';
        document.body.innerHTML = facet;
        const [field, result] = document.querySelectorAll('[type="file"], [data-hof-visual-result]');
        result.hidden = false;
        vi.stubGlobal('fetch', vi.fn(async () => new Response(facet)));

        await refresh('http://localhost/shop/?hof[brand][0]=alder');

        expect(document.querySelector('[type="file"]')).toBe(field);
        expect(document.querySelector('[data-hof-visual-result]').hidden).toBe(false);
    });
});

describe('refresh and the wheel', () => {
    afterEach(() => vi.unstubAllGlobals());

    const wheel = (count, spinning = '') => `<div data-hof-facet="brand" data-hof-display="spin_the_wheel" ${spinning}>
        <div data-hof-wheel-dial></div><input type="radio" value="alder"><span data-hof-count="alder">${count}</span></div><div class="hof-results"></div>`;

    it('lets the dial turn to its result when the answer to another filter comes first', async () => {
        document.body.innerHTML = wheel(17, 'data-hof-wheel-spinning="1"');
        const dial = document.querySelector('[data-hof-wheel-dial]');
        vi.stubGlobal('fetch', vi.fn(async () => new Response(wheel(8))));

        await refresh('http://localhost/shop/?hof[color][0]=hook');

        expect(document.querySelector('[data-hof-wheel-dial]')).toBe(dial);
        expect(document.querySelector('[data-hof-count]').textContent).toBe('8');
    });
});

describe('refresh and the control that has focus', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('leaves a facet alone while the shopper is using it, apart from its counts', async () => {
        document.body.innerHTML = page({ count: 4 });
        const input = search();
        input.focus();
        input.value = 'boo';
        serve({ search: 'bo', count: 2 });

        await refresh('http://localhost/shop/?hof[q]=bo');

        expect(search()).toBe(input);
        expect(input.value).toBe('boo');
        expect(document.querySelector('[data-hof-count="alder"]').textContent).toBe('2');
    });

    // Two choices, the second before the answer to the first: that one never shows, and the facet used last still is as before both.
    describe('knows what an earlier choice has changed', () => {
        const row = ([value, count]) => `<li><label><input type="checkbox" value="${value}" ${value === 'alder' ? 'checked' : ''}></label><span data-hof-count="${value}">${count}</span></li>`;
        const brands = (...counts) => `<div data-hof-facet="brand" data-hof-display="checkbox"><ul>${counts.map(row).join('')}</ul></div>`;
        const option = ([value, count]) => `<option value="${value}" ${value === 'alder' ? 'selected' : ''}>
            ${value} (${count})
        </option>`;
        const dropdown = (...counts) => `<div data-hof-facet="brand" data-hof-display="dropdown"><select><option value="">Any</option>${counts.map(option).join('')}</select></div>`;

        /** The facet as it is, with its first control in use, and as the server answers. */
        async function answer(from, to) {
            document.body.innerHTML = `${from}<div class="hof-results"></div>`;
            const used = document.querySelector('input, select');
            used.focus();
            vi.stubGlobal('fetch', vi.fn(async () => new Response(`${to}<div class="hof-results"></div>`)));
            await refresh('http://localhost/shop/?hof[brand][0]=alder');
            return used;
        }
        const numbers = () => [...document.querySelectorAll('[data-hof-count]')].map((count) => `${count.dataset.hofCount} ${count.textContent}`);
        const options = () => [...document.querySelector('select').options].map((el) => el.text);

        it('when it left nothing of some options: they say 0, and stay where they are', async () => {
            const used = await answer(brands(['alder', 17], ['kestrel', 12], ['orin', 11]), brands(['orin', 5], ['alder', 2]));
            expect(numbers()).toEqual(['alder 2', 'kestrel 0', 'orin 5']);
            expect(document.activeElement).toBe(used);
        });

        it('when it brought options back: they are there, and the focus is where it was', async () => {
            await answer(brands(['alder', 1]), brands(['alder', 17], ['kestrel', 12]));
            expect(numbers()).toEqual(['alder 17', 'kestrel 12']);
            expect([document.activeElement.value, document.activeElement.checked]).toEqual(['alder', true]);
        });

        it('in a dropdown too, which may be open: none of its options changes places', async () => {
            const used = await answer(dropdown(['alder', 17], ['kestrel', '1,200']), dropdown(['orin', 5], ['alder', 2]));
            expect(options()).toEqual(['Any', 'alder (2)', 'kestrel (0)', 'orin (5)']);
            expect([document.activeElement, used.value]).toEqual([used, 'alder']);
        });

        it('but gets no new wheel, whose dial has just stopped', async () => {
            const wheel = (...counts) => brands(...counts).replace('"checkbox"', '"spin_the_wheel"');
            const used = await answer(wheel(['alder', 1]), wheel(['alder', 17], ['kestrel', 12]));
            expect(numbers()).toEqual(['alder 17']);
            expect(document.activeElement).toBe(used);
        });

        it('in what a price says about its range', async () => {
            const price = (to) => `<div data-hof-facet="price" data-hof-display="range"><input type="number"><p class="hof-facet-range-bounds">Range: 12 to ${to}</p></div>`;
            await answer(price(144), price(134));
            expect(document.querySelector('p').textContent).toBe('Range: 12 to 134');
        });
    });

    it('leads on from the filters there are now, where the options are links', async () => {
        const brands = (path) => `<div data-hof-facet="brand" data-hof-display="checkbox"><ul><li>
            <input type="checkbox" value="alder">
            <a class="hof-facet-link" href="/shop/filter/${path}">Alder</a><span data-hof-count="alder">3</span>
        </li></ul></div><div class="hof-results"></div>`;
        document.body.innerHTML = brands('brand/alder/');
        document.querySelector('input').focus();
        vi.stubGlobal('fetch', vi.fn(async () => new Response(brands('brand/alder/brand/orin/'))));

        await refresh('http://localhost/shop/filter/brand/orin/');

        expect(document.querySelector('a').getAttribute('href')).toContain('/shop/filter/brand/alder/brand/orin/');
    });

    it('puts every control back when the shopper goes Back, and keeps their place', async () => {
        document.body.innerHTML = page({ picked: ['kestrel'] });
        brand('kestrel').focus();
        serve({ picked: [] });

        await refresh('http://localhost/shop/', { fromHistory: true });

        expect(brand('kestrel').checked).toBe(false);
        expect(document.activeElement).toBe(brand('kestrel'));
    });

    it('restores typed text on Back too', async () => {
        document.body.innerHTML = page({ search: 'boots' });
        search().focus();
        search().value = 'boots';
        serve({ search: '' });

        await refresh('http://localhost/shop/', { fromHistory: true });

        expect(search().value).toBe('');
        expect(document.activeElement).toBe(search());
    });

    it('does not take focus from outside the facets', async () => {
        document.body.innerHTML = `<button id="menu">Menu</button>${page({ picked: ['alder'] })}`;
        document.getElementById('menu').focus();
        serve({ picked: [] });

        await refresh('http://localhost/shop/', { fromHistory: true });

        expect(document.activeElement.id).toBe('menu');
    });
});

// The core of the plugin: products under new filters are the filtered ones.
// Filters used to change and the products stay, on every page without a
// hof-results region, which is every shop page nobody edited.
describe('the list of products', () => {
    const plain = (items) => `<div class="wp-block-query"><ul><li>${items}</li></ul></div>`;
    const cart = '<button data-wp-interactive="woocommerce/product-button" data-wp-on--click="actions.addCartItem">Add to cart</button>';
    const routed = (items) => `<div class="wp-block-woocommerce-product-collection" data-wp-router-region="r1">${items}${cart}</div>`;
    const interactive = (items) => `<div class="wp-block-query">${items}${cart}</div>`;
    const classic = (items) => `<ul class="products"><li>${items}</li></ul>`;

    const url = 'http://localhost:3000/shop/?hof[brand][]=alder';
    const go = { assign: vi.fn(), reload: vi.fn() };

    /** The page shows `from`; the shopper picks a filter; the server answers with `to`. */
    async function filter(from, to) {
        document.body.innerHTML = page({ list: from });
        serve({ picked: ['alder'], list: to });
        await refresh(url);
        return document.body.innerHTML;
    }

    beforeEach(() => {
        navigate.mockReset();
        go.assign.mockReset();
        go.reload.mockReset();
        vi.stubGlobal('location', { href: 'http://localhost:3000/shop/', assign: go.assign, reload: go.reload });
        vi.stubGlobal('hofPublic', { onlyBlocks: true });
        sessionStorage.clear();
    });
    afterEach(() => vi.unstubAllGlobals());

    it('is replaced where nothing in it needs a script', async () => {
        expect(await filter(plain('12 products'), plain('4 products'))).toContain('4 products');
        expect(await filter('<div class="hof-results">12 products</div>', '<div class="hof-results">4 products</div>')).toContain('4 products');
        expect(go.assign).not.toHaveBeenCalled();
    });

    it('goes through WordPress where that keeps its buttons working', async () => {
        await filter(routed('12 products'), routed('4 products'));

        expect(navigate).toHaveBeenCalledOnce();
        const [to, options] = navigate.mock.calls[0];
        expect(to).toBe(url);
        expect(options).toMatchObject({ replace: true, force: true });
        expect(options.html).toContain('4 products');
        expect(brand('alder').checked).toBe(true);
        expect(go.assign).not.toHaveBeenCalled();
    });

    it.each([
        ['a list with buttons WordPress cannot update', interactive('12 products'), interactive('4 products')],
        ['a classic theme', classic('12 products'), classic('4 products')],
        ['a list that is not on the filtered page', plain('12 products'), ''],
    ])('comes with a page load for %s, and never stays old', async (_, from, to) => {
        const html = await filter(from, to);

        expect(go.assign).toHaveBeenCalledExactlyOnceWith(url);
        expect(html).toContain('12 products');
        expect(brand('alder').checked).toBe(false);
    });

    it('comes with a page load when WordPress cannot do it after all', async () => {
        navigate.mockRejectedValue(new Error('no such module'));

        await filter(routed('12 products'), routed('4 products'));

        expect(go.assign).toHaveBeenCalledExactlyOnceWith(url);
    });

    // One block in a list that WordPress can't update switches its router off, such as a shortcode in the description
    // of a product. Asked to show the filtered page, the router then loads it itself, a second time and from its top.
    it('comes with a page load, at the same place, where WordPress has switched its router off', async () => {
        const says = (config) => `<script type="application/json" id="wp-script-module-data-@wordpress/interactivity">${JSON.stringify({ config })}</script>`;
        const [on, off] = [says({}), says({ 'core/router': { clientNavigationDisabled: true } })];

        document.body.innerHTML = routed('12 products') + on;
        expect(canUpdateInPlace()).toBe(true);
        document.body.innerHTML = routed('12 products') + off;
        expect(canUpdateInPlace(), 'so nothing is fetched first').toBe(false);
        document.body.innerHTML = plain('12 products') + off;
        expect(canUpdateInPlace(), 'this list never needed the router').toBe(true);

        await filter(routed('12 products') + on, routed('4 products') + off);
        expect(navigate).not.toHaveBeenCalled();
        expect(go.assign).toHaveBeenCalledExactlyOnceWith(url);
        expect(sessionStorage.getItem('hof:return'), 'the place to come back to').toContain(url);
    });

    it('is every region the site marked, and every block next to those', async () => {
        vi.stubGlobal('hofPublic', { onlyBlocks: false }); // Because of what is in the region.
        const marked = (items) => `<div class="hof-results">${classic(items)}</div>`;
        const html = await filter(marked('12 boots') + plain('30 more'), marked('4 boots') + plain('9 more'));

        expect(html).toContain('4 boots');
        expect(html, 'the second list follows the filters too').toContain('9 more');
        expect(go.assign).not.toHaveBeenCalled();

        document.body.innerHTML = marked('12 boots') + interactive('30 more');
        expect(canUpdateInPlace(), 'WordPress cannot update that block').toBe(false);

        document.body.innerHTML = '<p>No list at all</p>';
        expect(canUpdateInPlace()).toBe(false);
    });

    it('comes with a page load where a product shortcode was left out of the marked region', async () => {
        const shortcode = (items) => `<div class="woocommerce columns-4" data-hof-follows>${classic(items)}</div>`;
        const region = (items) => `<div class="hof-results">${items}</div>`;

        await filter(region(shortcode('12 boots')), region(shortcode('4 boots')));
        expect(go.assign).not.toHaveBeenCalled();

        const html = await filter(region(shortcode('12 boots')) + shortcode('30 more'), region(shortcode('4 boots')) + shortcode('9 more'));
        expect(go.assign).toHaveBeenCalledExactlyOnceWith(url);
        expect(html, 'nothing new above old products').toContain('12 boots');
    });

    it('is not touched before the server has said that only blocks follow the filters', () => {
        document.body.innerHTML = plain('12 products');
        expect(canUpdateInPlace()).toBe(true);

        for (const config of [{ onlyBlocks: false }, {}, undefined]) {
            vi.stubGlobal('hofPublic', config);
            expect(canUpdateInPlace()).toBe(false);
        }
    });

    it('puts the shopper back in the same place after a page load', () => {
        document.body.innerHTML = page({});
        brand('kestrel').focus();
        vi.stubGlobal('scrollY', 640);
        vi.stubGlobal('scrollTo', vi.fn());
        loadPage(url);

        document.body.innerHTML = page({ picked: ['alder'] });
        restorePlace();
        expect(window.scrollTo, 'this is another page').not.toHaveBeenCalled();

        brand('kestrel').focus();
        loadPage(url);
        document.body.innerHTML = page({ picked: ['alder'] });
        window.location.href = url;
        restorePlace();

        expect(window.scrollTo).toHaveBeenCalledWith(0, 640);
        expect(document.activeElement).toBe(brand('kestrel'));
    });

    it('starts at the top when another page opens', () => {
        document.body.innerHTML = page({});
        brand('kestrel').focus();
        vi.stubGlobal('scrollTo', vi.fn());
        loadPage(url, { samePlace: false });
        window.location.href = url;
        restorePlace();
        expect(go.assign).toHaveBeenCalledExactlyOnceWith(url);
        expect(window.scrollTo).not.toHaveBeenCalled();
    });

    /** Leave the page with the focus where it is, and find it on the filtered one. */
    function arrive(html) {
        vi.stubGlobal('scrollTo', vi.fn());
        loadPage(url);
        document.body.innerHTML = html;
        window.location.href = url;
        restorePlace();
        return document.activeElement;
    }

    it('lets the shopper go on typing after a page load', () => {
        document.body.innerHTML = page({ search: 'red' });
        search().focus();

        expect(arrive(page({ search: 'red' }))).toBe(search());
        expect([search().selectionStart, search().selectionEnd]).toEqual([3, 3]);
    });

    it('keeps the focus near a filter that was taken off with a page load', () => {
        const chip = (value) => `<span data-hof-active-chip data-hof-active-facet="brand" data-hof-active-value="${value}"><a href="/shop/">${value}</a></span>`;
        const bar = (...values) => `<div data-hof-active-filters ${values.length ? '' : 'hidden'}>${values.map(chip).join('')}${values.length ? '<span data-hof-reset><a href="/shop/">Clear all</a></span>' : ''}</div>`;
        const leave = (selector, html) => {
            document.body.innerHTML = html;
            document.querySelector(`${selector} a`).focus();
        };

        leave('[data-hof-active-value="alder"]', bar('alder', 'kestrel') + page({ picked: ['alder', 'kestrel'], list: classic('1 product') }));
        expect(arrive(bar('kestrel') + page({ picked: ['kestrel'], list: classic('4 products') })).textContent).toBe('kestrel');

        leave('[data-hof-active-value="kestrel"]', bar('kestrel') + page({ picked: ['kestrel'], list: classic('4 products') }));
        expect(arrive(bar() + page({ list: classic('12 products') }))).toBe(brand('kestrel'));

        leave('[data-hof-reset]', bar('kestrel') + page({ picked: ['kestrel'], list: classic('4 products') }));
        expect(arrive(bar() + page({ list: classic('12 products') })), 'no list to point at').toBe(document.querySelector('[data-hof-facet="brand"]'));
    });

    it('shows the filters of the page the shopper went Back to', () => {
        const type = vi.spyOn(performance, 'getEntriesByType');
        const comeBack = (navigation) => {
            document.body.innerHTML = page({ picked: ['alder'], search: 'boot' });
            // As the browser restores them: picked and typed just before leaving.
            brand('kestrel').checked = true;
            search().value = 'boots';
            type.mockReturnValue([{ type: navigation }]);
            onPageShow({ persisted: false });
            return [brand('alder').checked, brand('kestrel').checked, search().value];
        };

        expect(comeBack('back_forward')).toEqual([true, false, 'boot']);
        expect(comeBack('navigate'), 'a shopper may be quicker than a slow page').toEqual([true, true, 'boots']);
        type.mockRestore();
    });

    it('starts over when the browser kept the page in memory as it was left', async () => {
        vi.resetModules();
        const visit = await import('../../public/src/results.js');
        visit.onPageShow({ persisted: true });
        expect(go.reload, 'left some other way').not.toHaveBeenCalled();

        visit.loadPage(url);
        visit.onPageShow({ persisted: true });
        expect(go.reload).toHaveBeenCalledOnce();
    });

    it('says how many match, for those who cannot see it change', async () => {
        const bar = (text) => `<div data-hof-active-filters><p class="hof-active-filters-count">${text}</p></div>`;
        document.body.innerHTML = page({}) + bar('');
        serve({ list: `<div class="hof-results"></div>${bar('4 of 12 products match.')}` });

        await refresh(url);

        expect(document.querySelector('[role="status"]').textContent).toBe('4 of 12 products match.');
    });
});
