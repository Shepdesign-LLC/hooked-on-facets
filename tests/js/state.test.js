import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { Store, buildUrl } from '../../public/src/state.js';

// Pretty config fixture: brand/color are taxonomy (slug map is identity
// pairs, per SlugMapper::client_map() shipping a real map for every
// path-eligible facet — no client-side identity fallback), material has a
// meta slug map. "sku" is absent from facets → always query tail, like
// over-cap facets server-side. facetOrder lists EVERY configured facet
// (path-eligible or not — price/search are tail-only) in hof_facets saved
// order, which the tail-ordering pass needs to reproduce the server's
// canonical order (AssetLoader ships this alongside `facets`).
const PRETTY = {
    base: 'filter',
    basePath: '/shop/',
    facets: ['brand', 'color', 'material'],
    facetOrder: ['brand', 'color', 'material', 'price', 'search'],
    slugMaps: {
        brand: { nike: 'nike', adidas: 'adidas' },
        color: { blue: 'blue', red: 'red' },
        material: { 'Solid Oak': 'solid-oak' },
    },
};

describe('query mode (pretty off)', () => {
    beforeEach(() => {
        window.hofPublic = {};
    });

    it('round-trips hof params through buildUrl/hydrateFromUrl', () => {
        const url = buildUrl(
            { brand: ['nike'], price: { min: '10' } },
            'https://shop.test/shop/?utm=x'
        );
        expect(url.pathname).toBe('/shop/');
        expect(url.searchParams.get('utm')).toBe('x');
        // Numeric index, matching PHP's http_build_query() canonical form —
        // not the legacy hof[brand][]= append form.
        expect(url.searchParams.get('hof[brand][0]')).toBe('nike');
        expect(url.searchParams.get('hof[price][min]')).toBe('10');

        const store = new Store();
        store.hydrateFromUrl(url.toString());
        expect(store.get()).toEqual({ brand: ['nike'], price: { min: '10' } });
    });
});

// WordPress stores the slug of 日本 as "%e6%97%a5%e6%9c%ac". An address says
// 日本. The server has the same pairs in tests/php/Routing/SlugTest.php.
describe('names in other scripts', () => {
    const NAMES = [
        ['%d0%be%d1%80%d1%91%d0%bb', 'орёл'],
        ['%d9%86%d8%b3%d8%b1', 'نسر'],
        ['%ce%b1%ce%b5%cf%84%cf%8c%cf%82', 'αετός'],
        ['%e6%97%a5%e6%9c%ac', '日本'],
        ['oak-%e6%97%a5-2', 'oak-日-2'],
    ];
    const hydrated = (url) => {
        const store = new Store();
        store.hydrateFromUrl(url);
        return store.get();
    };

    afterEach(() => { window.hofPublic = {}; });

    describe.each(NAMES)('%s', (stored, readable) => {
        const pretty = (base = 'filter') => ({ prettyUrls: { ...PRETTY, base, slugMaps: { ...PRETTY.slugMaps, brand: { [stored]: stored } } } });

        it('is written the way people read it', () => {
            window.hofPublic = pretty();
            const { pathname } = buildUrl({ brand: [stored] }, 'https://shop.test/shop/');
            expect(pathname).toBe(`/shop/filter/brand/${encodeURIComponent(readable)}/`);
        });

        it.each([
            ['encoded once', encodeURIComponent(readable)],
            ['encoded once, in lowercase', stored],
            ['encoded twice, as in version 2.0.0', encodeURIComponent(stored)],
        ])('is understood %s', (_, slug) => {
            window.hofPublic = pretty();
            expect(hydrated(`https://shop.test/shop/filter/brand/${slug}/`)).toEqual({ brand: [stored] });
        });

        it('comes back the way the shop stores it when somebody has typed it behind ?hof', () => {
            window.hofPublic = { state: { brand: [stored] } };
            expect(hydrated(`https://shop.test/shop/?hof[brand][]=${encodeURIComponent(readable)}`)).toEqual({ brand: [stored] });
            expect(hydrated(`https://shop.test/shop/?hof[brand][0]=${encodeURIComponent(stored)}`)).toEqual({ brand: [stored] });
        });
    });

    it('comes back the way the shop stores it when the index had to cut it off', () => {
        const name = 'автомобильные-запчасти-и-аксессуары';
        const cut = encodeURIComponent(name).toLowerCase().slice(0, 191);
        window.hofPublic = { state: { brand: [cut] } };
        expect(hydrated(`https://shop.test/shop/?hof[brand][]=${name}`)).toEqual({ brand: [cut] });
    });

    it('stays a text where the shop stores a text', () => {
        window.hofPublic = { state: { material: ['дуб'], search: 'дуб' } };
        expect(hydrated('https://shop.test/shop/?hof[material][]=дуб&hof[search]=дуб')).toEqual({ material: ['дуб'], search: 'дуб' });
    });

    it.each([
        ['cut off in the middle of a letter', '%d0%be%d1'],
        ['cut off in the middle of a sign', '%d0%be%d'],
        ['with a slash', 'a%2fb'],
    ])('that would not come back the same is encoded as it is: %s', (_, slug) => {
        window.hofPublic = { prettyUrls: { ...PRETTY, slugMaps: { brand: { [slug]: slug } } } };
        const url = buildUrl({ brand: [slug] }, 'https://shop.test/shop/');
        expect(url.pathname).toBe(`/shop/filter/brand/${encodeURIComponent(slug)}/`);
        expect(hydrated(url.href)).toEqual({ brand: [slug] });
    });

    it('go on working where the shop stores the letters', () => {
        window.hofPublic = { prettyUrls: { ...PRETTY, slugMaps: { brand: { 日本: '日本' } } } };
        const url = buildUrl({ brand: ['日本'] }, 'https://shop.test/shop/');
        expect(url.pathname).toBe('/shop/filter/brand/%E6%97%A5%E6%9C%AC/');
        expect(hydrated(url.href)).toEqual({ brand: ['日本'] });
    });

    it('can be the word for the filters itself', () => {
        const base = '%d1%84%d0%b8%d0%bb%d1%8c%d1%82%d1%80';
        window.hofPublic = { prettyUrls: { ...PRETTY, base } };
        const url = buildUrl({ brand: ['nike'] }, 'https://shop.test/shop/');
        expect(url.pathname).toBe(`/shop/${base}/brand/nike/`);
        expect(hydrated(url.href)).toEqual({ brand: ['nike'] });
        expect(hydrated('https://shop.test/shop/фильтр/brand/nike/')).toEqual({ brand: ['nike'] });
    });
});

// Page 3 of all products is a 404, or an empty list, once few products match.
describe.each([['query mode', {}], ['pretty mode', { prettyUrls: PRETTY }]])('a change of filters in %s', (_, config) => {
    beforeEach(() => { window.hofPublic = config; });
    afterEach(() => { window.hofPublic = {}; });

    const path = (from) => { const { pathname, search } = buildUrl({ price: { min: '10' } }, `https://shop.test${from}`); return decodeURIComponent(pathname + search); };

    it.each([
        '/shop/page/3/',
        '/shop/page/3',
        '/shop/?paged=3',
        '/shop/?query-21-page=2&query-4-page=5',
        '/shop/?query-page=2',
        '/shop/?product-page=2',
        '/shop/?e-page-1a2b3c4=2',
    ])('starts at the first page again from %s', (from) => {
        expect(path(from)).toMatch(/^\/shop\/?\?hof\[price\]\[min\]=10$/);
    });

    // A translation can have its own word. The browser writes letters it has no sign for as %D1 and so on.
    it.each([
        ['seite', '/shop/seite/3/'],
        ['страница', '/shop/страница/3/'],
        ['страница', '/shop/%d1%81%d1%82%d1%80%d0%b0%d0%bd%d0%b8%d1%86%d0%b0/3/'],
    ])('starts at the first page again where the address says "%s": %s', (pageBase, from) => {
        window.hofPublic = { ...config, pageBase };
        expect(path(from)).toBe('/shop/?hof[price][min]=10');
    });

    // WooCommerce does it again each time such an address is asked for.
    it.each([
        '/shop/?add-to-cart=10',
        '/shop/?add-to-cart=10&quantity=2',
        '/shop/?add-to-cart=44&variation_id=45&attribute_pa_color=rust&quantity=1',
        '/shop/?add-to-cart=60&quantity[61]=1&quantity[62]=2',
    ])('puts no product into the cart from %s', (from) => {
        expect(path(from)).toBe('/shop/?hof[price][min]=10');
    });

    // The cart links to its products this way.
    it('keeps the variation that an address chooses', () => {
        expect(path('/shop/?attribute_pa_color=rust&quantity=2')).toBe('/shop/?attribute_pa_color=rust&quantity=2&hof[price][min]=10');
    });

    it('keeps the order, the search and what belongs to others', () => {
        expect(path('/shop/page/2/?s=boot&orderby=price&utm_page=2&product-page=2')).toBe('/shop/?s=boot&orderby=price&utm_page=2&hof[price][min]=10');
        expect(path('/shop/?quantity_shown=3&my_attribute_x=1')).toBe('/shop/?quantity_shown=3&my_attribute_x=1&hof[price][min]=10');
    });
});

describe('query mode on other pages', () => {
    it.each([
        ['/page/2/?s=boot', '/?s=boot&hof[price][min]=10'],
        ['/product-category/page/', '/product-category/page/?hof[price][min]=10'],
        ['/page/2024-catalog/', '/page/2024-catalog/?hof[price][min]=10'],
        ['/catalog/2024/', '/catalog/2024/?hof[price][min]=10'],
    ])('%s becomes %s', (from, to) => {
        window.hofPublic = {};
        const { pathname, search } = buildUrl({ price: { min: '10' } }, `https://shop.test${from}`);
        expect(decodeURIComponent(pathname + search)).toBe(to);
    });
});

describe('pretty mode', () => {
    beforeEach(() => {
        window.hofPublic = { prettyUrls: PRETTY };
    });
    afterEach(() => {
        window.hofPublic = {};
    });

    it('encodes discrete facets into the path, canonical order', () => {
        const url = buildUrl(
            { color: ['red', 'blue'], brand: ['nike'] },
            'https://shop.test/shop/'
        );
        expect(url.pathname).toBe('/shop/filter/brand/nike/color/blue/color/red/');
        expect([...url.searchParams.keys()]).toEqual([]);
    });

    it('uses slug maps for meta values and keeps ranges on the tail', () => {
        const url = buildUrl(
            { material: ['Solid Oak'], price: { min: '10' } },
            'https://shop.test/shop/'
        );
        expect(url.pathname).toBe('/shop/filter/material/solid-oak/');
        expect(url.searchParams.get('hof[price][min]')).toBe('10');
    });

    it('unknown facets fall back to the query tail', () => {
        const url = buildUrl({ sku: ['A100'] }, 'https://shop.test/shop/');
        expect(url.pathname).toBe('/shop/');
        expect(url.searchParams.get('hof[sku][0]')).toBe('A100');
    });

    it('resets to basePath when state is empty, preserving other params', () => {
        const url = buildUrl(
            {},
            'https://shop.test/shop/filter/brand/nike/?utm=x'
        );
        expect(url.pathname).toBe('/shop/');
        expect(url.searchParams.get('utm')).toBe('x');
    });

    it('drops the /page/N/ segment when filters change', () => {
        const url = buildUrl(
            { brand: ['nike'] },
            'https://shop.test/shop/page/3/'
        );
        expect(url.pathname).toBe('/shop/filter/brand/nike/');
    });

    it('hydrates state from a pretty path plus query tail', () => {
        const store = new Store();
        store.hydrateFromUrl(
            'https://shop.test/shop/filter/brand/nike/material/solid-oak/?hof[price][min]=10'
        );
        expect(store.get()).toEqual({
            brand: ['nike'],
            material: ['Solid Oak'],
            price: { min: '10' },
        });
    });

    it('pretty path wins over a stale query key', () => {
        const store = new Store();
        store.hydrateFromUrl(
            'https://shop.test/shop/filter/brand/nike/?hof[brand][]=stale'
        );
        expect(store.get()).toEqual({ brand: ['nike'] });
    });

    // ── Byte-for-byte server/client canonical equivalence ───────────────

    it('serializes an array-valued tail with numeric indices, matching the server canonical form', () => {
        const url = buildUrl(
            { brand: ['nike'], _bin_ids: ['12', '34'] },
            'https://shop.test/shop/'
        );
        expect(url.pathname).toBe('/shop/filter/brand/nike/');
        expect(url.searchParams.get('hof[_bin_ids][0]')).toBe('12');
        expect(url.searchParams.get('hof[_bin_ids][1]')).toBe('34');
    });

    it('hydrate folds a numeric-indexed tail group back into a real array', () => {
        const store = new Store();
        store.hydrateFromUrl(
            'https://shop.test/shop/?hof[_bin_ids][0]=12&hof[_bin_ids][1]=34'
        );
        const state = store.get();
        expect(Array.isArray(state._bin_ids)).toBe(true);
        expect(state._bin_ids).toEqual(['12', '34']);
    });

    it('orders tail params by configured facet order, then lexicographically', () => {
        const url = buildUrl(
            { search: 'oak', brand: ['nike'], price: { min: '10' } },
            'https://shop.test/shop/'
        );
        // facetOrder: brand, color, material, price, search — brand paths;
        // price and search are tail-only and land in that relative order.
        expect([...url.searchParams.keys()]).toEqual(['hof[price][min]', 'hof[search]']);
    });

    it('bails a whole path-eligible facet to the tail when a value is missing from its slug map', () => {
        // 'ghost' isn't in the brand map — no identity fallback, so the
        // entire brand facet (including 'nike', which IS mappable) bails to
        // the tail, mirroring UrlCodec::encode()'s all-or-nothing rule.
        const url = buildUrl(
            { brand: ['nike', 'ghost'] },
            'https://shop.test/shop/'
        );
        expect(url.pathname).toBe('/shop/');
        expect(url.searchParams.get('hof[brand][0]')).toBe('nike');
        expect(url.searchParams.get('hof[brand][1]')).toBe('ghost');
    });
});
