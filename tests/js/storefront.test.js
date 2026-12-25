import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import swatches from '../fixtures/swatches.json';
import { mockPainter } from './painter.js';

// The whole storefront script on a page, with the events a browser fires.

const [loadPage, navigate] = vi.hoisted(() => [vi.fn(), vi.fn()]);
vi.mock('../../public/src/results.js', async (original) => ({ ...(await original()), loadPage }));
vi.mock('@wordpress/interactivity-router', () => ({ actions: { navigate } }));

const listeners = [];
let answer;

beforeEach(() => {
    loadPage.mockReset();
    answer = () => document.body.innerHTML;
    vi.stubGlobal('fetch', vi.fn(async (url) => ({ ok: true, text: async () => `<body>${answer(url)}</body>` })));
    Element.prototype.scrollIntoView = () => {};
    // Every test is a page of its own, so the script of the last one has to go.
    for (const target of [document, window]) {
        const add = target.addEventListener;
        vi.spyOn(target, 'addEventListener').mockImplementation(function (...args) {
            listeners.push([target, args]);
            return add.apply(target, args);
        });
    }
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    listeners.splice(0).forEach(([target, args]) => target.removeEventListener(...args));
});

/** Open a page. */
async function open(html, address = '/shop/') {
    document.body.innerHTML = html;
    history.replaceState(null, '', address);
    vi.resetModules();
    await import('../../public/src/main.js');
}

/** Until everything a click or a key set off is done. */
const settled = (ms = 20) => new Promise((resolve) => { setTimeout(resolve, ms); });

const here = () => decodeURIComponent(location.pathname + location.search + location.hash);
const fetched = () => fetch.mock.calls.map(([url]) => decodeURIComponent(new URL(url, location.href).pathname + new URL(url, location.href).search));
const $ = (selector) => document.querySelector(selector);

const colors = (picked = []) => `
    <div class="hof-facet" data-hof-facet="color" data-hof-display="checkbox"><ul>
        ${['hook', 'moss', 'rust'].map((c) => `<li><label><input type="checkbox" name="hof[color][]" value="${c}" ${picked.includes(c) ? 'checked' : ''}></label></li>`).join('')}
    </ul></div>`;
const list = '<div class="hof-results">Products</div>';

/** The filter bar: hidden, or a chip for each color and "Clear all". */
const bar = (on = []) => `
    <div class="hof-active-filters" data-hof-active-filters ${on.length ? '' : 'hidden'}>
        ${on.map((c) => `<span data-hof-active-chip data-hof-active-facet="color" data-hof-active-value="${c}"><a href="/shop/?without=${c}">${c} ×</a></span>`).join('')}
        ${on.length ? '<span data-hof-reset><a href="/shop/">Clear all</a></span>' : ''}
    </div>`;

/** The colors in an address. */
const picked = (url) => [...new URL(url, location.href).searchParams].filter(([key]) => key.startsWith('hof[color]')).map(([, value]) => value);

/** What the server says in the footer when every list that follows the filters is a block. */
const onlyBlocks = () => vi.stubGlobal('hofPublic', { onlyBlocks: true });

describe('every control filters the list', () => {
    const facet = (name, display, html) => `<div class="hof-facet" data-hof-facet="${name}" data-hof-display="${display}">${html}</div>`;
    const brand = facet('brand', 'dropdown', '<select data-hof-select><option value="">Any</option><option value="orin">Orin</option></select>');
    const price = facet('price', 'range', '<input type="number" data-hof-input="min"><input type="number" data-hof-input="max">');
    const find = facet('find', 'search', '<input type="search">');
    const makers = facet('maker', 'checkbox', ['alder', 'orin'].map((m) => `<button type="button" class="hof-btn" data-value="${m}" aria-pressed="false">${m}</button>`).join(''));
    const row = (value, below = '') => `<li class="hof-hierarchy-row"><label><input type="checkbox" value="${value}"></label>
        <a class="hof-facet-link" href="/shop/filter/category/${value}/">${value}</a>${below}</li>`;
    const options = (display, type) => facet('maker', display, ['alder', 'orin'].map((m) => `<label><input type="${type}" name="maker" value="${m}"></label>`).join(''));
    const stock = facet('stock', 'toggle', '<input type="checkbox" data-hof-toggle>').replace('<div', '<div data-hof-true-value="instock"');
    const tree = facet('category', 'hierarchy', `<ul>${row('outdoor', `<ul class="hof-hierarchy-children">${row('boots')}</ul>`)}</ul>`);

    /** The browser says that a field has another value now. */
    const reports = (type, selector, value) => {
        $(selector).value = value;
        $(selector).dispatchEvent(new Event(type, { bubbles: true }));
    };

    /** One new address, one request for it, and a list that is no longer dimmed. */
    const shows = (query) => {
        expect([here(), ...fetched()]).toEqual([`/shop/?${query}`, `/shop/?${query}`]);
        expect($('.hof-results').hasAttribute('data-hof-loading')).toBe(false);
    };

    it.each([
        ['a dropdown', brand, () => reports('change', 'select', 'orin'), 'hof[brand][0]=orin'],
        ['a price', price, () => {
            reports('change', '[data-hof-input=min]', '19.99');
            reports('change', '[data-hof-input=max]', '50');
        }, 'hof[price][min]=19.99&hof[price][max]=50'],
        ['a search', find, () => reports('change', 'input', 'boots'), 'hof[find]=boots'],
        ['buttons', makers, () => ['alder', 'orin'].forEach((maker) => $(`[data-value=${maker}]`).click()), 'hof[maker][0]=alder&hof[maker][1]=orin'],
        ['a branch of a tree, instead of the one it is in', tree, () => ['outdoor', 'boots'].forEach((category) => $(`[value=${category}]`).click()), 'hof[category][0]=boots'],
        ['the name of a choice, a link for search engines', tree, () => $('[href*=boots]').click(), 'hof[category][0]=boots'],
        ['a switch, with the value it stands for', stock, () => $('[data-hof-toggle]').click(), 'hof[stock][0]=instock'],
        ['a wheel', options('spin_the_wheel', 'radio'), () => ['alder', 'orin'].forEach((maker) => $(`[value=${maker}]`).click()), 'hof[maker][0]=orin'],
        ...['swiper', 'matrix'].map((display) => [`a ${display}`, options(display, 'checkbox'), () => ['alder', 'orin'].forEach((maker) => $(`[value=${maker}]`).click()), 'hof[maker][0]=alder&hof[maker][1]=orin']),
    ])('%s', async (_, html, use, query) => {
        await open(html + list);
        use();
        await settled();
        shows(query);
    });

    it.each([
        ['swatch', 'data-hof-swatch-value="moss"'],
        ['matrix', 'class="hof-matrix-cell"'],
    ])('a %s shows at once what is picked', async (display, mark) => {
        await open(facet('color', display, `<label ${mark}><input type="checkbox" value="moss"></label>`) + list);
        for (const on of [true, false]) {
            $('input').click();
            expect($('label').hasAttribute('data-hof-selected')).toBe(on);
        }
        await settled();
    });

    it('the links next to a dropdown, for search engines, are not shown', async () => {
        await open(facet('brand', 'dropdown', '<ul class="hof-facet-seo-links"><li><a href="/shop/filter/brand/orin/">Orin</a></li></ul>'));
        expect($('.hof-facet-seo-links').hidden).toBe(true);
    });

    it.each([
        ['a search', find, 'input', ['b', 'bo', 'boots'], 'hof[find]=boots'],
        ['a price', price, '[data-hof-input=min]', ['1', '19'], 'hof[price][min]=19'],
    ])('%s does so while it is typed, once, as soon as the shopper pauses', async (_, html, field, keys, query) => {
        await open(html + list);
        for (const typed of keys) {
            reports('input', field, typed);
            await settled();
        }
        expect(fetch).not.toHaveBeenCalled();

        await settled(300);
        shows(query);

        reports('change', field, keys.at(-1)); // What the browser says once more when the field is left.
        await settled();
        shows(query);
    });
});

describe('on a product or the cart, where no list follows the filters', () => {
    const related = '<div class="wp-block-woocommerce-product-collection">Related products</div>';
    const find = '<div class="hof-facet" data-hof-facet="find" data-hof-display="search"><input type="search"></div>';
    const loads = () => loadPage.mock.calls.map(([url, options]) => [decodeURIComponent(url.replace(location.origin, '')), options]);
    beforeEach(() => vi.stubGlobal('hofPublic', { onlyBlocks: true, shop: `${location.origin}/?post_type=product` }));

    it('a pick opens the shop with that filter, at its top', async () => {
        await open(colors() + related, '/boots/?utm_source=news');
        $('input[value=moss]').click();
        await settled();

        expect(loads()).toEqual([['/?post_type=product&hof[color][0]=moss', { samePlace: false }]]);
        expect(here(), 'nothing changes here').toBe('/boots/?utm_source=news');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('nobody is carried away in the middle of a word', async () => {
        await open(find + related, '/boots/');
        const field = $('input');
        field.value = 'wel';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await settled(300);
        expect(loadPage).not.toHaveBeenCalled();

        field.dispatchEvent(new Event('change', { bubbles: true })); // Enter
        await settled();
        expect(loads()).toEqual([['/?post_type=product&hof[find]=wel', { samePlace: false }]]);
    });

    it('taking the last filter off an old address leads nowhere else', async () => {
        await open(bar(['moss']) + colors(['moss']) + related, '/boots/?hof[color][0]=moss');
        $('[data-hof-reset] a').click();
        await settled();
        expect(loads()).toEqual([['/boots/', { samePlace: true }]]);
    });
});

describe('the address', () => {
    /** A click on a link to a place on the page: a new entry, and popstate. */
    async function jump(hash) {
        history.pushState(null, '', hash);
        window.dispatchEvent(new PopStateEvent('popstate'));
        await settled();
    }

    it.each([
        ['without facets', '<a href="#main">Skip to content</a>'],
        ['with facets', colors() + list],
        ['of a classic theme', `${colors()}<ul class="products"></ul>`],
    ])('of a place on a page %s is not a new page', async (_, html) => {
        await open(html, '/shop/?hof[color][0]=moss');
        await jump('#reviews');
        await jump('#');

        expect(fetch).not.toHaveBeenCalled();
        expect(loadPage).not.toHaveBeenCalled();
    });

    // Taking out a tracking code, or writing the page number for endless scrolling.
    it.each([
        ['/shop/?utm_source=news', '/shop/'],
        ['/shop/', '/shop/page/2/'],
    ])('may be changed by another script, from %s to %s, before a link to a place is used', async (opened, changed) => {
        await open(`${colors()}<ul class="products"></ul><a href="#">Back to top</a>`, opened);
        history.replaceState(null, '', changed);
        $('a').click();
        await settled();

        expect(here() + location.href.slice(-1)).toBe(`${changed}#`);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('may get entries of another script, such as a lightbox, that show the same list', async () => {
        await open(`${colors()}<ul class="products"></ul><div id="lightbox">Photo</div>`);
        history.pushState(null, '', '/shop/?photo=1');
        $('#lightbox').click();
        for (const steps of [-1, 1]) {
            history.go(steps);
            await settled(60);
        }

        expect(here()).toBe('/shop/?photo=1');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('brings back the list from before a filter, whatever another script had made of the address', async () => {
        answer = (url) => colors(picked(url)) + list;
        await open(colors() + list);
        history.replaceState(null, '', '/shop/?ref=mail');
        $('[value=moss]').click();
        await settled();
        fetch.mockClear();

        history.go(-1);
        await settled(60);
        expect(fetched()).toEqual(['/shop/?ref=mail']);
        expect($('[value=moss]').checked).toBe(false);
    });

    it('is none of our business where there is nothing to filter', async () => {
        await open('<main>About us</main>', '/about/');
        await jump('/about/?tab=team');

        expect(fetch).not.toHaveBeenCalled();
    });

    it('brings its filters back, with Back and with Forward', async () => {
        answer = (url) => colors([new URL(url).searchParams.get('hof[color][0]')]) + list;
        await open(colors() + list);
        $('[value=moss]').click();
        await settled();
        await jump('#reviews');
        fetch.mockClear();

        history.go(-2);
        await settled(60);
        expect([here(), $('[value=moss]').checked]).toEqual(['/shop/', false]);

        history.go(1);
        await settled(60);
        expect([here(), $('[value=moss]').checked]).toEqual(['/shop/?hof[color][0]=moss', true]);
        expect(fetched()).toEqual(['/shop/', '/shop/?hof[color][0]=moss']);
    });

    it('brings the first page back after a page number', async () => {
        const pages = '<nav data-hof-facet="pages" data-hof-display="pagination"><a href="/shop/page/2/" data-hof-page="2">2</a></nav>';
        await open(colors() + list + pages);
        $('[data-hof-page]').click();
        await settled();
        await jump('#reviews');
        expect(fetched()).toEqual(['/shop/page/2/']);

        history.go(-2);
        await settled(60);
        expect(fetched()).toEqual(['/shop/page/2/', '/shop/']);
    });
});

// A newsletter has them, and so has a shop that adds to the cart without a script.
describe('a link that puts a product into the cart', () => {
    it('does so once: neither a filter nor Back asks for it again', async () => {
        answer = (url) => colors(picked(url)) + list;
        await open(colors() + list, '/shop/?add-to-cart=10&quantity=2&orderby=price');
        expect(here()).toBe('/shop/?orderby=price');

        $('[value=moss]').click();
        await settled();
        history.go(-1);
        await settled(60);
        expect(fetched()).toEqual(['/shop/?orderby=price&hof[color][0]=moss', '/shop/?orderby=price']);
    });

    it('is not one that only chooses a variation: that can still be reloaded and shared', async () => {
        await open(colors() + list, '/boots/?attribute_pa_color=rust&quantity=2');
        expect(here()).toBe('/boots/?attribute_pa_color=rust&quantity=2');
    });

    it('is none of our business where there is nothing to filter', async () => {
        await open('<main>About us</main>', '/about/?add-to-cart=10');
        expect(here()).toBe('/about/?add-to-cart=10');
    });
});

describe('while the new list is on its way', () => {
    const signs = () => [...document.querySelectorAll('[data-hof-loading], [aria-busy]')].map((el) => [el.id, el.hasAttribute('data-hof-loading'), el.getAttribute('aria-busy')]);

    it.each([
        ['a region the site has marked', 'hof-results'],
        ['a Query Loop', 'wp-block-query'],
        ['a Product Collection', 'wp-block-woocommerce-product-collection'],
    ])('%s is dimmed and says that it is busy, until the list is there', async (_, name) => {
        const products = (what) => `<div id="products" class="${name}">${what}</div>`;
        onlyBlocks();
        answer = () => colors(['moss']) + products('4 products');
        await open(colors() + products('12 products'));
        let arrive;
        const reply = fetch.getMockImplementation();
        fetch.mockImplementation(async (url) => { await new Promise((yes) => { arrive = yes; }); return reply(url); });

        $('[value=moss]').click();
        await settled();
        expect(signs()).toEqual([['products', true, 'true']]);

        arrive();
        await settled();
        expect([signs(), $('#products').textContent]).toEqual([[], '4 products']);
    });
});

describe('a screen reader', () => {
    const says = () => $('#hof-status')?.textContent;
    const shop = (url) => {
        const on = picked(url).length > 0;
        return `<div data-hof-active-filters data-hof-all-off="All filters are off." ${on ? '' : 'hidden'}>${on ? '<p class="hof-active-filters-count">4 of 12 products match.</p><span data-hof-reset><a href="/shop/">Clear all</a></span>' : ''}</div>
            ${colors(picked(url))}${list}<nav data-hof-facet="pages" data-hof-display="pagination"><a href="/shop/page/2/" data-hof-page="2">2</a></nav>`;
    };
    beforeEach(() => { answer = shop; });

    it('hears how many match, and that the last filter is off', async () => {
        await open(shop('/shop/'));
        $('[value=moss]').click();
        await settled();
        expect(says()).toBe('4 of 12 products match.');

        $('[value=moss]').click();
        await settled();
        expect(says()).toBe('All filters are off.');
    });

    it('hears it too when the page was opened with a filter', async () => {
        await open(shop('/shop/?hof[color][0]=moss'), '/shop/?hof[color][0]=moss');
        $('[data-hof-reset] a').click();
        await settled();
        expect(says()).toBe('All filters are off.');
    });

    it('hears nothing of filters where there were none', async () => {
        await open(shop('/shop/'));
        $('[data-hof-page]').click();
        await settled();
        expect(fetched()).toEqual(['/shop/page/2/']);
        expect(says()).toBe('');
    });
});

describe('a date, where filtering loads the page', () => {
    const dates = `<div data-hof-facet="released" data-hof-display="date_range">
        <input type="date" data-hof-input="min" min="2023-01-01" max="2026-12-31">
        <input type="date" data-hof-input="max" min="2023-01-01" max="2026-12-31">
    </div>`;
    const field = () => $('[data-hof-input="min"]');
    const press = (key, options = {}) => field().dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, ...options }));
    const loaded = () => loadPage.mock.calls.map(([url]) => decodeURIComponent(new URL(url).search));

    /** Chrome reports a date with every digit that leaves a whole one. */
    async function becomes(value) {
        field().value = value;
        for (const type of ['input', 'change']) field().dispatchEvent(new Event(type, { bubbles: true }));
        await settled();
    }

    async function type(...values) {
        for (const value of values) {
            press('2');
            await becomes(value);
        }
    }

    it('waits for the whole year, and then for Enter', async () => {
        await open(dates);
        field().focus();
        await type('0002-03-15', '0020-03-15', '0202-03-15', '2024-03-15');
        expect(loaded(), 'the shopper may not be done').toEqual([]);

        press('Enter');
        await settled();
        expect(loaded()).toEqual(['?hof[released][min]=1710460800']);
    });

    // A whole date is valid after every digit: 12/25 over 03/15 starts as 01/15.
    it('waits for leaving the field, also when a date is changed into another', async () => {
        await open(dates);
        field().focus();
        await type('2024-01-15', '2024-12-15', '2024-12-02', '2024-12-25');
        expect(loaded()).toEqual([]);

        $('[data-hof-input="max"]').focus();
        await settled();
        expect(loaded()).toEqual(['?hof[released][min]=1735084800']);
    });

    it('applies at once when it was picked in the calendar', async () => {
        await open(dates);
        field().focus();
        press('Tab');
        field().dispatchEvent(new Event('pointerdown', { bubbles: true }));
        await becomes('2024-03-15');
        expect(loaded()).toHaveLength(1);

        press('Tab');
        press(' '); // Opens the calendar.
        await becomes('2024-03-16');
        expect(loaded()).toHaveLength(2);
    });

    it('takes in all of the last day', async () => {
        await open(dates);
        const last = $('[data-hof-input="max"]');
        last.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        last.value = '2024-03-15';
        last.dispatchEvent(new Event('change', { bubbles: true }));
        await settled();
        expect(loaded()).toEqual(['?hof[released][max]=1710547199']);
    });

    it('is taken off the filters when it is cleared', async () => {
        await open(dates.replace('min="2023-01-01"', 'min="2023-01-01" value="2024-03-15"'), '/shop/?hof[released][min]=1710460800');
        field().focus();
        await type('');
        field().blur();
        await settled();
        expect(loaded()).toEqual(['']);
    });

    describe('or in place', () => {
        let entries;
        beforeEach(async () => {
            await open(dates + list);
            entries = history.length;
            field().focus();
        });

        it('counts once, with the last digit of its year', async () => {
            await type('0002-03-15', '0020-03-15', '0202-03-15');
            await settled(300); // Nothing comes with a delay, either.
            expect([here(), fetched()], 'the shopper is not done').toEqual(['/shop/', []]);

            await type('2024-03-15');
            await settled(300);
            expect([here(), history.length - entries, fetched().length]).toEqual(['/shop/?hof[released][min]=1710460800', 1, 1]);
            expect(loaded()).toEqual([]);
        });

        it.each([
            ['with Enter', () => press('Enter')],
            ['when the field is left', () => field().blur()],
        ])('counts as it is %s', async (_, done) => {
            await type('0202-03-15');
            done();
            await settled();
            expect([here(), history.length - entries]).toEqual(['/shop/?hof[released][min]=-55786406400', 1]);
        });

        it('is not taken off the filters while a part of it is typed anew', async () => {
            await type('2024-03-15');
            await settled(300);
            fetch.mockClear();
            Object.defineProperty(field(), 'validity', { value: { badInput: true } }); // The day is gone, the rest stands.
            await type('');
            await settled(300);
            expect([here(), fetched()]).toEqual(['/shop/?hof[released][min]=1710460800', []]);
        });
    });
});

describe('when the filtered page cannot be fetched', () => {
    const loaded = () => loadPage.mock.calls.map(([url]) => picked(url));
    beforeEach(() => { vi.spyOn(console, 'error').mockImplementation(() => {}); });

    it.each([
        ['the server fails', async () => ({ ok: false, status: 500 })],
        ['the connection is gone', () => Promise.reject(new TypeError('Failed to fetch'))],
    ])('because %s, the page is loaded instead, with everything picked until then', async (_, reply) => {
        await open(colors() + list);
        fetch.mockImplementation(async () => { await settled(); return reply(); });
        $('[value=moss]').click();
        await settled(5);
        $('[value=rust]').click();
        await settled(60);

        expect(loaded()).toEqual([['moss', 'rust']]);
    });

    it('because the shopper has left, nothing is', async () => {
        await open(colors() + list);
        fetch.mockImplementation((_, { signal }) => new Promise((yes, no) => { signal.addEventListener('abort', () => no(new DOMException('', 'AbortError'))); }));
        $('[value=moss]').click();
        await settled();
        window.dispatchEvent(new Event('pagehide'));
        await settled();

        expect(loaded()).toEqual([]);
    });

    it('because the shopper has left, it is loaded when they come Back and the browser shows it as it was', async () => {
        await open(colors() + list);
        fetch.mockImplementation((_, { signal }) => new Promise((yes, no) => { signal.addEventListener('abort', () => no(new DOMException('', 'AbortError'))); }));
        $('[value=moss]').click();
        await settled();
        window.dispatchEvent(new Event('pagehide'));
        await settled();
        const reload = vi.fn();
        vi.stubGlobal('location', { href: location.href, reload });
        window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));

        expect(reload, 'its list is still the one from before').toHaveBeenCalledOnce();
    });
});

describe('a list that is not a block, next to one that is', () => {
    const news = (items) => `<div class="wp-block-query">${items}</div>`;
    const grid = (items) => `<ul class="products">${items}</ul>`;
    const pick = async () => { $('[value=moss]').click(); await settled(); };

    it('comes with a page load: the news change nothing for the products', async () => {
        answer = () => colors(['moss']) + grid('4 products') + news('Latest news');
        await open(colors() + grid('12 products') + news('Latest news'));
        await pick();

        expect(loadPage.mock.calls.map(([url]) => decodeURIComponent(url))).toEqual(['http://localhost:3000/shop/?hof[color][0]=moss']);
        expect(here(), 'the address goes with the page').toBe('/shop/');
    });

    it('comes with a page load when the shopper goes Back to it, too', async () => {
        await open(colors(['moss']) + grid('4 products') + news('Latest news'), '/shop/?hof[color][0]=moss');
        history.pushState(null, '', '/shop/');
        window.dispatchEvent(new PopStateEvent('popstate'));
        await settled();

        expect(loadPage).toHaveBeenCalledOnce();
    });

    it('may stay as it is where only the block follows the filters', async () => {
        onlyBlocks();
        answer = () => colors(['moss']) + news('4 products') + news('Latest news');
        await open(colors() + news('12 products') + news('Latest news'));
        await pick();

        expect(loadPage).not.toHaveBeenCalled();
        expect($('.wp-block-query').textContent).toBe('4 products');
    });

    it('does not matter where the site marked the part to change', async () => {
        answer = () => `${colors(['moss'])}<div class="hof-results">${grid('4 products')}</div>${news('Latest news')}`;
        await open(`${colors()}<div class="hof-results">${grid('12 products')}</div>${news('Latest news')}`);
        await pick();

        expect(loadPage).not.toHaveBeenCalled();
        expect($('.products').textContent).toBe('4 products');
    });
});

describe('a color picked while WordPress is still showing the list for the last one', () => {
    const shop = (url) => {
        const doc = new DOMParser().parseFromString(swatches.all.html, 'text/html');
        doc.querySelectorAll('input').forEach((input) => input.toggleAttribute('checked', picked(url).includes(input.value)));
        return `${doc.body.innerHTML}<div class="wp-block-query" data-wp-interactive="core/query" data-wp-router-region="query-1">Products</div>`;
    };
    let shows;

    // The address has the pick a moment later, and the list can be ready before that.
    describe.each([['at that very moment', 0], ['a little earlier', 20]])('%s', (_, wait) => {
        beforeEach(async () => {
            onlyBlocks();
            answer = shop;
            navigate.mockImplementation(() => new Promise((yes, no) => { shows = { yes, no }; }));
            await open(shop('/shop/'));
            $('[value=hook]').click();
            await settled();
            $('[value=moss]').click();
            if (wait) await settled(wait);
        });

        it('stays picked, and the next one comes on top', async () => {
            shows.yes();
            await settled();
            $('[value=rust]').click();
            if (wait) await settled(wait);
            shows.yes();
            await settled();
            shows.yes();
            await settled();

            expect(here()).toBe('/shop/?hof[color][0]=hook&hof[color][1]=moss&hof[color][2]=rust');
            expect([...document.querySelectorAll('input')].map((input) => input.checked)).toEqual([true, true, true]);
        });

        it('is there after a page load, when WordPress cannot show the list', async () => {
            shows.no(new Error());
            await settled();

            expect(loadPage.mock.calls.map(([url]) => picked(url))).toEqual([['hook', 'moss']]);
        });
    });
});

describe('a facet that is on the page twice', () => {
    // In a sidebar and in a drawer, each with a filter bar.
    const shop = (url) => (bar(picked(url)) + colors(picked(url))).repeat(2) + list;
    const boxes = (color) => [...document.querySelectorAll(`input[value=${color}]`)];

    it('is the same in both places, so the next choice adds to the last one', async () => {
        answer = shop;
        await open(shop('/shop/'));
        boxes('moss')[0].click();
        await settled();
        expect(boxes('moss').map((box) => box.checked)).toEqual([true, true]);
        expect([...document.querySelectorAll('[data-hof-active-filters]')].map((el) => [el.hidden, el.querySelectorAll('[data-hof-active-chip]').length])).toEqual([[false, 1], [false, 1]]);

        boxes('rust')[1].click();
        await settled();
        expect(here()).toBe('/shop/?hof[color][0]=moss&hof[color][1]=rust');
        expect(boxes('rust').map((box) => box.checked)).toEqual([true, true]);
    });

    it('is only left alone where the shopper is typing', async () => {
        const search = (text) => `<div data-hof-facet="q" data-hof-display="search"><input type="search" value="${text}"></div>`;
        answer = () => search('boo').repeat(2) + list;
        await open(search('').repeat(2) + list);
        const [first, second] = document.querySelectorAll('input');
        first.focus();
        first.value = 'boo';
        first.dispatchEvent(new Event('change', { bubbles: true }));
        first.value = 'boots';
        await settled();

        expect(document.activeElement).toBe(first);
        expect(first.value).toBe('boots');
        expect(second.isConnected).toBe(false);
        expect(document.querySelectorAll('input')[1].value).toBe('boo');
    });

    it('takes the one copy the server has now for both', async () => {
        await open(colors().repeat(2) + list);
        answer = () => colors(['moss']) + list;
        boxes('moss')[0].click();
        await settled();
        expect(boxes('moss').map((box) => box.checked)).toEqual([true, true]);
    });

    it('keeps the focus in the copy where it was', async () => {
        answer = shop;
        await open(shop('/shop/'));
        boxes('moss')[1].focus();
        boxes('moss')[1].click();
        await settled();
        history.back();
        await settled(60);

        expect(here()).toBe('/shop/');
        expect(document.activeElement).toBe(boxes('moss')[1]);
    });
});

// Radio buttons of one name are one question to the browser, with one dot.
describe('radio buttons that a theme has on the page twice', () => {
    // A browser moves the dot to a button that is put on the page with one. jsdom has two then.
    beforeEach(() => {
        const { set } = Object.getOwnPropertyDescriptor(Element.prototype, 'innerHTML');
        vi.spyOn(Element.prototype, 'innerHTML', 'set').mockImplementation(function (html) {
            set.call(this, html);
            const on = document.contains(this) ? [...this.querySelectorAll('[type=radio]:checked')] : [];
            on.forEach((button) => { button.checked = false; button.checked = true; });
        });
    });

    const makers = (url, name) => `<div class="hof-facet" data-hof-facet="maker" data-hof-display="radio">
        ${['', 'alder', 'kestrel'].map((maker) => `<label><input type="radio" name="${name}" value="${maker}"
            ${maker === (new URL(url, location.href).searchParams.get('hof[maker][0]') ?? '') ? 'checked' : ''}></label>`).join('')}
    </div>`;
    const copies = () => [...document.querySelectorAll('[data-hof-facet=maker]')];
    const dots = () => copies().map((copy) => copy.querySelector(':checked')?.value);

    it.each([
        ['copied into a drawer by its script', (url) => makers(url, 'hof[maker]'), () => document.body.append(copies()[0].cloneNode(true))],
        ['put into another order by its script', (url) => makers(url, 'hof[maker]') + makers(url, 'hof[maker][2]'), () => copies()[0].before(copies()[1])],
    ])('have a dot in both places when they were %s', async (_, facets, script) => {
        answer = (url) => facets(url) + list;
        await open(facets('/shop/') + list);
        script();
        for (const [copy, maker] of [[1, 'kestrel'], [1, 'alder'], [0, 'kestrel'], [1, ''], [0, 'alder']]) {
            const button = copies()[copy].querySelector(`[value="${maker}"]`);
            button.focus();
            button.click();
            await settled();
            expect(dots()).toEqual([maker, maker]);
        }
    });
});

describe('page numbers', () => {
    /** Three pages, or one: there but hidden. */
    const pager = (url, pages = 3) => {
        const current = Number(url.match(/page\/(\d)/)?.[1] ?? 1);
        const query = new URL(url, location.href).search;
        const numbers = Array.from({ length: pages }, (_, i) => i + 1).map((n) => (n === current
            ? `<li><span class="hof-pagination-btn" aria-current="page">${n}</span></li>`
            : `<li><a class="hof-pagination-btn" data-hof-page="${n}" href="/shop/page/${n}/${query}">${n}</a></li>`));
        const next = `<li><a class="hof-pagination-btn" data-hof-page="${current + 1}" href="/shop/page/${current + 1}/${query}">›</a></li>`;
        return `<nav class="hof-facet" data-hof-facet="pages" data-hof-display="pagination" data-hof-current="${current}" ${pages < 2 ? 'hidden' : ''}>${
            pages < 2 ? '' : `<ol>${numbers.join('')}${current < pages ? next : ''}</ol>`}</nav>`;
    };
    // Moss fits on one page.
    const shop = (url) => colors(picked(url)) + list + pager(url, picked(url).includes('moss') ? 1 : 3);
    const nav = () => $('[data-hof-facet="pages"]');
    const links = () => [...nav().querySelectorAll('a')].map((a) => decodeURIComponent(a.getAttribute('href')));

    beforeEach(() => { answer = shop; });

    it('go when the list fits on one page, and come back when it does not', async () => {
        await open(shop('/shop/'));
        $('input[value=moss]').click();
        await settled();
        expect([nav().hidden, links()]).toEqual([true, []]);

        $('input[value=moss]').click();
        await settled();
        expect(nav().hidden).toBe(false);
        expect(links()).toEqual(['/shop/page/2/', '/shop/page/3/', '/shop/page/2/']);
    });

    it('come up on a page that was opened without them', async () => {
        const address = '/shop/?hof[color][0]=moss';
        await open(shop(address), address);
        $('input[value=moss]').click();
        await settled();
        expect([nav().hidden, links().length]).toEqual([false, 3]);
    });

    it('lead to pages of the filtered list', async () => {
        await open(shop('/shop/'));
        $('input[value=rust]').click();
        await settled();
        expect(links()).toEqual(['/shop/page/2/?hof[color][0]=rust', '/shop/page/3/?hof[color][0]=rust', '/shop/page/2/?hof[color][0]=rust']);
    });

    it('say which page is shown, and keep the focus on what was pressed', async () => {
        await open(shop('/shop/'));
        const press = async (text) => {
            const link = [...nav().querySelectorAll('a')].find((a) => a.textContent === text);
            link.focus();
            link.click();
            await settled();
            return [nav().getAttribute('data-hof-current'), nav().querySelector('[aria-current]').textContent, document.activeElement.textContent];
        };
        expect(await press('›')).toEqual(['2', '2', '›']);
        expect(await press('3')).toEqual(['3', '3', '3']);
    });

    it('show the next products from the first one on, wherever the numbers are', async () => {
        onlyBlocks();
        const page = (url) => `<div class="wp-block-query">Latest news</div><div class="wp-block-query" id="products">Products of ${url}</div>${pager(url)}`;
        answer = page;
        await open(page('/shop/'));
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = function () { scrolled(this.id); };
        nav().querySelector('a').click();
        await settled();
        expect(scrolled).toHaveBeenCalledExactlyOnceWith('products');
    });
});

describe('the focus, when a filter is taken off in the bar', () => {
    const shop = (url) => `${bar(picked(url))}${colors(picked(url))}
        <div class="wp-block-query" id="news">Latest news</div>
        <div class="wp-block-query" id="products">Products: ${picked(url)}</div>`;
    beforeEach(() => { onlyBlocks(); });
    const chips = () => [...document.querySelectorAll('[data-hof-active-filters] a')];

    /** Follow a link in the bar, as with Enter. */
    async function press(filters, i) {
        const address = `/shop/?${filters.map((c, n) => `hof[color][${n}]=${c}`).join('&')}`;
        answer = shop;
        await open(shop(address), address);
        chips()[i].focus();
        chips()[i].click();
        await settled();
        return document.activeElement;
    }

    it('is not needed for a new tab: the browser opens that', async () => {
        await open(shop('/shop/?hof[color][0]=moss'), '/shop/?hof[color][0]=moss');
        const taken = [];
        document.addEventListener('click', (e) => { taken.push(e.defaultPrevented); e.preventDefault(); });
        for (const link of chips()) {
            for (const key of ['ctrlKey', 'metaKey', 'shiftKey']) link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, [key]: true }));
        }
        await settled();
        expect(taken).toEqual(Array(6).fill(false));
        expect(here()).toBe('/shop/?hof[color][0]=moss');
    });

    it('stays on this page: the browser does not follow the link', async () => {
        await open(shop('/shop/?hof[color][0]=moss'), '/shop/?hof[color][0]=moss');
        const followed = chips().map((link) => link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
        await settled();
        expect(followed, 'a chip, and "Clear all"').toEqual([false, false]);
    });

    it('goes to the next filter, and after the last one to "Clear all"', async () => {
        expect((await press(['hook', 'moss', 'rust'], 1)).textContent).toBe('rust ×');
        expect((await press(['hook', 'moss'], 1)).textContent).toBe('Clear all');
    });

    it('goes to the option itself when that was the only filter', async () => {
        expect(await press(['moss'], 0)).toBe($('input[value=moss]'));
    });

    it('stays next to the bar that was used, where bar and facets are there twice', async () => {
        const twice = (url) => (bar(picked(url)) + colors(picked(url))).repeat(2) + list;
        const address = '/shop/?hof[color][0]=moss';
        answer = twice;
        await open(twice(address), address);
        const second = chips()[2];
        second.focus();
        second.click();
        await settled();
        expect(document.activeElement).toBe(document.querySelectorAll('input[value=moss]')[1]);
    });

    it('goes to the list that changed after "Clear all"', async () => {
        expect((await press(['hook', 'moss'], 2)).id).toBe('products');
    });

    it('does not open the keyboard of a phone: a field to type in is not taken', async () => {
        const price = (max) => `<div class="hof-facet" data-hof-facet="price" data-hof-display="range"><input type="number" data-hof-input="max" value="${max}"></div>`;
        const chip = '<div data-hof-active-filters><span data-hof-active-chip data-hof-active-facet="price" data-hof-active-value=""><a href="/shop/">≤50 ×</a></span></div>';
        answer = () => bar() + price('') + list;
        await open(chip + price('50') + list, '/shop/?hof[price][max]=50');
        chips()[0].focus();
        chips()[0].click();
        await settled();
        expect(here()).toBe('/shop/');
        expect(document.activeElement).toBe($('[data-hof-facet="price"]'));
    });

    it('stays where the shopper has gone in the meantime', async () => {
        const address = '/shop/?hof[color][0]=moss';
        answer = shop;
        await open(`${shop(address)}<button id="menu">Menu</button>`, address);
        chips()[0].focus();
        chips()[0].click();
        $('#menu').focus();
        await settled();
        expect(document.activeElement.id).toBe('menu');
    });
});

describe('what goes with a list that is replaced', () => {
    it('is a facet in it: the new one can be read on a dark page too, and its names are no stops for the Tab key', async () => {
        const region = `<div class="hof-results"><div class="hof-facet" data-hof-facet="color" data-hof-display="checkbox" style="color: #1C1B19">
            <ul><li><label><input type="checkbox" value="moss"></label><a class="hof-facet-link" href="/shop/filter/color/moss/">Moss</a></li></ul></div></div>`;
        const ready = () => [$('.hof-facet').hasAttribute('data-hof-on-dark'), $('.hof-facet-link').tabIndex];
        mockPainter();
        document.body.style.backgroundColor = '#111';
        answer = () => region;
        await open(region);
        const first = $('.hof-facet');
        expect(ready()).toEqual([true, -1]);

        $('input').click();
        await settled();
        expect($('.hof-facet')).not.toBe(first);
        expect(ready()).toEqual([true, -1]);
        document.body.removeAttribute('style');
    });

    it('is the text of a switch the shopper has just used', async () => {
        const toggle = (on) => `<div class="hof-facet" data-hof-facet="in_stock" data-hof-display="toggle" data-hof-true-value="instock"><label>
            <input type="checkbox" data-hof-toggle value="instock" ${on ? 'checked' : ''}><span class="hof-toggle-text-state">${on ? 'In stock only' : 'All products'}</span></label></div>`;
        answer = (url) => toggle(new URL(url).search !== '') + list;
        await open(toggle(false) + list);
        const box = $('[data-hof-toggle]');
        const flip = async () => { box.click(); await settled(); return [$('.hof-toggle-text-state').textContent, document.activeElement === box]; };

        box.focus();
        expect(await flip()).toEqual(['In stock only', true]);
        expect(await flip()).toEqual(['All products', true]);
    });

    it('is the title of the page, which names the filters', async () => {
        document.title = 'All facets · Color: Moss';
        answer = () => `<title>All facets</title>${colors()}${list}`;
        await open(colors(['moss']) + list, '/shop/?hof[color][0]=moss');
        $('input[value=moss]').click();
        await settled();
        expect(document.title).toBe('All facets');
    });

    it('is not the title while the page still has to load', async () => {
        document.title = 'Shop';
        answer = () => `<title>Shop · Color: Moss</title>${colors(['moss'])}`;
        await open(colors() + list);
        $('input[value=moss]').click();
        await settled();
        expect(loadPage).toHaveBeenCalledOnce();
        expect(document.title).toBe('Shop');
    });
});
