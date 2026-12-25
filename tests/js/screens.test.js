import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

vi.mock('../../admin/src/api.js', async (importOriginal) => ({
    ...(await importOriginal()),
    getTelemetry: vi.fn(),
    resetTelemetry: vi.fn(),
    reindex: vi.fn(),
    // What the server answers when nothing is filtered: no total, not zero.
    applyFilter: vi.fn(async () => ({ ids: null, total: null, counts: {}, page: 1, per_page: 1, unfiltered: true })),
}));

import { getTelemetry, reindex } from '../../admin/src/api.js';
import Dashboard from '../../admin/src/components/Dashboard.jsx';
import Indexer from '../../admin/src/components/Indexer.jsx';
import SeoSettings from '../../admin/src/components/SeoSettings.jsx';
import useSeoSettings from '../../admin/src/lib/useSeoSettings.js';
import { ago, duration, fmt, reindexed } from '../../admin/src/lib/format.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

let root;
let host;
const mount = async (el) => {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => { root.render(el); });
};

afterEach(async () => {
    await act(async () => root?.unmount());
    host?.remove();
    vi.restoreAllMocks();
});

const tips = () => [...host.querySelectorAll('.hof-tip')].map((t) => t.dataset.tip);
const css = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../admin/src/styles/admin.css'), 'utf8');

describe('formatters', () => {
    it('formats numbers with thousands separators', () => {
        expect(fmt(14206)).toBe('14,206');
        expect(fmt(undefined)).toBe('-');
        expect(fmt(NaN)).toBe('-');
    });

    it('says how long ago', () => {
        expect(ago(1000, 1002)).toBe('just now');
        expect(ago(1000, 1030)).toBe('30s ago');
        expect(ago(1000, 1000 + 5 * 60)).toBe('5m ago');
        expect(ago(1000, 1000 + 2 * 3600)).toBe('2h ago');
        expect(ago(1000, 1000 + 3 * 86400)).toBe('3d ago');
        expect(ago(1000, 1000 + 65 * 86400)).toBe('2mo ago');
    });

    it('formats a duration', () => {
        expect(duration(19.4)).toBe('19.4 s');
        expect(duration(125)).toBe('2 min 5 s');
        expect(duration(-1)).toBe('');
    });

    it('says what a reindex did', () => {
        expect(reindexed({ indexed: 1596, elapsed: 125 })).toBe('Reindexed 1,596 items in 2 min 5 s.');
        expect(reindexed({ indexed: 1, elapsed: 0.1 })).toBe('Reindexed 1 item in 0.1 s.');
    });
});

describe('Dashboard', () => {
    const telemetry = {
        loops: { count: 3, total_hits: 2418 },
        resolver: { avg_ms: 4.2, sample_size: 200 },
        facets: { usage: [{ facet: 'category', count: 2140 }], top_values: {}, zero_results: [{ signature: 'category=hats', count: 41, filters: [{ facet: 'category', values: ['Hats'] }] }], total: 1 },
    };
    const brand = { name: 'brand', label: 'Brand', kind: 'taxonomy', source: 'pa_brand', display: 'checkbox' };
    const category = { ...brand, name: 'category', label: 'Category', source: 'product_cat' };
    const stats = {
        totals: { rows: 14206, objects: 1596, products: 1200 },
        facets: { brand: { status: 'indexed' }, category: { status: 'indexed' } },
        stale: false,
        background: { running: false },
    };
    const props = {
        facets: [], saved: [], siteSlug: (f) => f.name, stats, productsIndexed: 1100, woocommerceActive: true, telemetry,
        onCreateFacet: vi.fn(), onOpenBlueprint: vi.fn(),
    };
    const stat = (label) => [...host.querySelectorAll('.hof-stat')].find((s) => s.textContent.startsWith(label));
    const render = (over) => act(async () => { root.render(createElement(Dashboard, { ...props, ...over })); });

    it('explains Filter speed', async () => {
        await mount(createElement(Dashboard, props));

        expect(stat('Filter speed').querySelector('.hof-tip').dataset.tip).toContain('Under 50 ms means a filter change feels instant.');
    });

    it('explains Filters that find nothing', async () => {
        await mount(createElement(Dashboard, { ...props, facets: [category], saved: [category] }));
        const card = [...host.querySelectorAll('.hof-analytics-card')].find((c) => c.textContent.includes('Filters that find nothing'));

        expect(card.querySelector('.hof-tip').dataset.tip).toContain('Combinations shoppers tried that returned zero results');
    });

    it('names facets the way the shop does, not by their slug', async () => {
        const activity = {
            ...telemetry,
            facets: {
                usage: [{ facet: 'brand', count: 2140 }, { facet: 'price', count: 1 }],
                top_values: {},
                zero_results: [
                    { signature: 'brand=acme,brio&price=10-50', count: 2, filters: [{ facet: 'brand', values: ['Acme', 'Brio & Sons'] }, { facet: 'price', values: ['10–50'] }] },
                    { signature: 'sale=1&stock=instock', count: 1, filters: [{ facet: 'sale', values: [] }, { facet: 'stock', values: [] }] },
                ],
                total: 4,
            },
        };
        const all = [
            brand,
            { ...brand, name: 'price', label: 'Price', display: 'range' },
            { ...brand, name: 'sale', label: 'On sale', display: 'toggle', settings: {} },
            { ...brand, name: 'stock', label: 'Stock', display: 'toggle', settings: { on_label: 'In stock only' } },
        ];
        await mount(createElement(Dashboard, { ...props, telemetry: activity, facets: all, saved: all }));

        expect([...host.querySelectorAll('.hof-analytics-bar-label')].map((e) => e.textContent)).toEqual(['Brand', 'Price']);
        expect([...host.querySelectorAll('.hof-analytics-bar-count')].map((e) => e.textContent)).toEqual(['2,140', '1']);
        expect([...host.querySelectorAll('.hof-analytics-sig')].map((e) => e.textContent)).toEqual(['Brand: Acme, Brio & Sons + Price: 10–50', 'On sale + In stock only']);
    });

    it('leaves a facet out of the activity as soon as it is deleted on the site', async () => {
        const activity = {
            ...telemetry,
            facets: {
                usage: [{ facet: 'brand', count: 18 }, { facet: 'color', count: 3 }],
                top_values: {},
                zero_results: [
                    { signature: 'brand=acme&color=red', count: 4, filters: [{ facet: 'brand', values: ['Acme'] }, { facet: 'color', values: ['Red'] }] },
                    { signature: 'color=blue', count: 1, filters: [{ facet: 'color', values: ['Blue'] }] },
                ],
                total: 21,
            },
        };
        const color = { ...brand, name: 'color', label: 'Color' };
        await mount(createElement(Dashboard, { ...props, telemetry: activity, facets: [brand, color], saved: [brand, color] }));
        const shown = () => [...host.querySelectorAll('.hof-analytics-bar-label, .hof-analytics-sig')].map((e) => e.textContent);
        expect(shown()).toEqual(['Brand', 'Color', 'Brand: Acme + Color: Red', 'Color: Blue']);

        await render({ telemetry: activity, facets: [color], saved: [color] });
        expect(shown()).toEqual(['Color', 'Color: Blue']);
        expect(host.querySelector('.hof-analytics-bar-fill').style.width, 'measured against what is left').toBe('100%');
    });

    it('makes the tips keyboard-reachable', async () => {
        await mount(createElement(Dashboard, props));

        for (const t of host.querySelectorAll('.hof-tip')) expect(t.getAttribute('tabindex')).toBe('0');
    });

    it('leads with the next step: add a facet, save it, place it', async () => {
        await mount(createElement(Dashboard, { ...props, telemetry: {} }));
        const headline = () => host.querySelector('.hof-dash-headline').textContent;
        const hero = () => host.querySelector('.hof-dash-hero').textContent;
        expect(headline()).toBe('Add a facet, then place it on your shop page.');
        expect(hero()).toContain('Use a block, a shortcode or your page builder.');

        await render({ telemetry: {}, facets: [brand] });
        expect(headline()).toBe('Save your facets, then place them on your shop page.');

        await render({ telemetry: {}, facets: [brand], saved: [brand] });
        expect(headline()).toBe('Place your facets on your shop page.');

        await render({ facets: [brand], saved: [brand] });
        expect(headline()).toBe('Your facets filter 3 lists on your site.');
        expect(hero()).toContain('Filtered 2,418 times so far.');
        expect(host.querySelector('.hof-dash-hero .hof-btn-primary').textContent).toBe('New facet');
    });

    it('never says a facet shows up by itself, or that it is live when none is saved', async () => {
        await mount(createElement(Dashboard, props)); // filters ran once, but every facet is gone
        expect(host.querySelector('.hof-dash-headline').textContent).toBe('Add a facet, then place it on your shop page.');
        expect(host.querySelector('.hof-live-dot-muted')).toBeTruthy();

        for (const over of [{}, { telemetry: {} }, { facets: [brand] }, { facets: [brand], saved: [brand] }]) {
            await render(over);
            expect(host.textContent).not.toMatch(/on (its|their) own|automatically|and it (shows up|appears)|Auto-Hook/);
        }
    });

    it('says when Filter speed will have a number, instead of showing a dash', async () => {
        await mount(createElement(Dashboard, { ...props, telemetry: {} }));
        expect(stat('Filter speed').textContent).toContain('Shows up once shoppers use a filter.');

        await render({});
        expect(stat('Filter speed').textContent).toContain('4.2ms');
    });

    it('counts products once the index has answered, and items on a site without WooCommerce', async () => {
        await mount(createElement(Dashboard, { ...props, stats: null }));
        expect(stat('Products indexed').textContent).toBe('Products indexed1,100');

        await render({});
        expect(stat('Products indexed').textContent).toBe('Products indexed1,200');

        await render({ woocommerceActive: false });
        expect(stat('Products indexed')).toBeUndefined();
        expect(stat('Items indexed').textContent).toBe('Items indexed1,596');
    });

    it('counts the facets on the site, and the unsaved ones apart', async () => {
        const gone = { ...brand, name: 'gone' };
        const siteSlug = (f) => (f === brand ? 'brand' : '');
        await mount(createElement(Dashboard, { ...props, facets: [brand, { ...brand, name: 'size' }], saved: [brand, gone], siteSlug }));

        expect(stat('Saved facets').textContent).toBe('Saved facets2+ 1 unsaved');
    });

    it('hides latency percentiles it has no numbers for', async () => {
        await mount(createElement(Dashboard, { ...props, telemetry: { resolver: { p95_ms: 12.5 } } }));
        const labels = [...host.querySelectorAll('.hof-stat .hof-eyebrow')].map((e) => e.textContent);

        expect(labels).toContain('Slow (p95)');
        expect(labels).not.toContain('Typical (p50)');
        expect(labels).not.toContain('Slowest (p99)');
    });

    it('flags unused facets only once shoppers have used something, and only facets that are on the site', async () => {
        const facets = [brand, category, { ...brand, name: 'size', label: 'Size' }];
        await mount(createElement(Dashboard, { ...props, facets, saved: [brand, category], telemetry: {} }));
        expect(host.querySelector('.hof-analytics-dead')).toBeNull();

        await render({ facets, saved: [brand, category] });
        expect(host.querySelector('.hof-analytics-dead').textContent).toContain('1 facet not used yet: Brand.');
    });

    it('says in words where each facet stands', async () => {
        const facet = (name, over = {}) => ({ ...brand, name, label: name, source: `pa_${name}`, ...over });
        const facets = [
            facet('ready', { display: 'pagination', kind: 'view', source: '' }),
            facet('indexed'),
            facet('changed'),
            facet('fresh'),
            facet('nothing'),
            facet('new'),
            facet('sourceless', { source: '' }),
        ];
        await mount(createElement(Dashboard, {
            ...props,
            facets,
            saved: facets.filter((f) => f.name !== 'new'),
            stats: {
                ...stats,
                facets: { ready: { status: 'indexed' }, indexed: { status: 'indexed' }, changed: { status: 'stale' }, fresh: { status: 'pending' }, nothing: { status: 'empty' }, sourceless: { status: 'pending' } },
            },
        }));
        const pills = [...host.querySelectorAll('.hof-dash-facet')].map((f) => [
            f.querySelector('.hof-dash-facet-name').textContent,
            f.querySelector('.hof-pill').textContent,
        ]);

        expect(pills).toEqual([
            ['ready', 'Ready'],
            ['indexed', 'Indexed'],
            ['changed', 'Needs a reindex'],
            ['fresh', 'Not indexed yet'],
            ['nothing', 'No values'],
            ['new', 'Unsaved'],
            ['sourceless', 'Draft'],
        ]);
    });

    it('does not guess a status before the index has answered', async () => {
        await mount(createElement(Dashboard, { ...props, facets: [brand], saved: [brand], stats: null }));

        expect(host.querySelector('.hof-dash-facet .hof-pill')).toBeNull();
    });

    it('does not count a facet that needs Pro as one that works', async () => {
        const deck = { ...brand, name: 'deck', label: 'Deck', display: 'swiper' };
        const free = ['checkbox', 'range'];
        const headline = () => host.querySelector('.hof-dash-headline').textContent;
        const pills = () => [...host.querySelectorAll('.hof-dash-facet .hof-pill')].map((p) => p.textContent);
        const all = [brand, deck, category];
        await mount(createElement(Dashboard, { ...props, facets: all, saved: all, availableDisplays: free }));
        expect(headline()).toBe('Your facets filter 3 lists on your site.');
        expect(pills()).toEqual(['Indexed', 'Needs Pro', 'Indexed']);
        expect(host.querySelector('.hof-analytics-dead').textContent, 'placing the deck would not help')
            .toContain('1 facet not used yet: Brand.');

        // It filtered lists while Pro was on. Now it shows nothing.
        await render({ facets: [deck], saved: [deck], availableDisplays: free });
        expect(headline()).toBe('Your facets need the Pro add-on.');
        expect(host.querySelector('.hof-live-dot-muted')).toBeTruthy();

        const other = { ...deck, display: 'checkbox' };
        await render({ facets: [other], saved: [deck], availableDisplays: free });
        expect(headline()).toBe('Save your facets, then place them on your shop page.');
    });

    it('sets numbers in tabular figures', () => {
        expect(css).toMatch(/\.hof-dash,[\s\S]*?\{[^}]*font-variant-numeric: tabular-nums/);
        expect(css).toMatch(/\.hof-stat-value \{[^}]*font-variant-numeric: tabular-nums/);
    });

    it('lets three stat cards fill the row, without an empty column beside them', () => {
        expect(css).toMatch(/\n\.hof-dash-stats \{[^}]*repeat\(auto-fit,/);
    });
});

describe('Indexer', () => {
    const facets = [
        { name: 'brand', label: 'Brand', display: 'checkbox', kind: 'taxonomy', source: 'pa_brand' },
        { name: 'color', label: 'Color', display: 'swatch', kind: 'taxonomy', source: 'pa_color' },
        { name: 'q', label: 'Site search', display: 'search', kind: 'field', source: 'post_title' },
    ];
    const stats = (over = {}) => ({
        post_types: [{ slug: 'product', label: 'Products', items: 1200 }, { slug: 'guide', label: 'Trail guides', items: 84 }, { slug: 'post', label: 'Posts', items: 312 }],
        registered_post_types: 5,
        totals: { rows: 14206, objects: 1596, products: 1200 },
        stale: false,
        facets: {
            brand: { values: 8, rows: 1200, objects: 1200, post_type: 'product', status: 'indexed' },
            color: { values: 8, rows: 2840, objects: 1160, post_type: 'product', status: 'indexed' },
            q: { values: 0, rows: 5188, objects: 1596, post_type: '', status: 'indexed' },
        },
        background: { running: false, finished_at: Math.floor(Date.now() / 1000) - 7200, started_at: Math.floor(Date.now() / 1000) - 7200 - 19.4 },
        ...over,
    });
    const props = (over = {}) => ({ facets, stats: stats(), onRefresh: vi.fn(), ...over });
    const header = () => [...host.querySelectorAll('.hof-view-actions .hof-pill')].map((p) => p.textContent);
    const button = (text) => [...host.querySelectorAll('button')].find((b) => b.textContent === text);

    it('shows index totals and the post types stat as "3 of 5"', async () => {
        await mount(createElement(Indexer, props()));
        const stat = (label) => [...host.querySelectorAll('.hof-stat')].find((s) => s.textContent.startsWith(label)).textContent;

        expect(stat('Index rows')).toContain('14,206');
        expect(stat('Items indexed')).toContain('1,596');
        expect(stat('Facets in index')).toContain('3');
        expect(stat('Post types')).toBe('Post types3 of 5');
    });

    it('lists each facet with post type, rows, items and its status', async () => {
        await mount(createElement(Indexer, props()));
        const rows = [...host.querySelectorAll('tbody tr')].map((r) => [...r.children].map((c) => c.textContent));

        expect(rows[0]).toEqual(['Brand', 'Products', '1,200', '1,200', 'Indexed']);
        expect(rows[1]).toEqual(['Color', 'Products', '2,840', '1,160', 'Indexed']);
        expect(rows[2][1]).toBe('All');
        expect(host.querySelector('tbody .hof-pill-good').textContent).toBe('Indexed');
    });

    it('calls a facet that has nothing to index Ready, as the Dashboard does', async () => {
        const pages = { name: 'pages', label: 'Page numbers', display: 'pagination', kind: 'view', source: '' };
        await mount(createElement(Indexer, props({
            facets: [pages],
            stats: stats({ facets: { pages: { values: 0, rows: 0, objects: 0, post_type: '', status: 'indexed' } } }),
        })));

        expect([...host.querySelectorAll('tbody td')].map((c) => c.textContent)).toEqual(['Page numbers', '-', '-', '-', 'Ready']);
    });

    it('says needs Pro for a facet that has rows, but a type this site cannot show', async () => {
        const deck = { name: 'brand', label: 'Deck', display: 'swiper', kind: 'taxonomy', source: 'pa_brand' };
        await mount(createElement(Indexer, props({ facets: [deck], availableDisplays: ['checkbox'] })));

        expect([...host.querySelectorAll('tbody td')].map((c) => c.textContent)).toEqual(['Deck', 'Products', '1,200', '1,200', 'Needs Pro']);
    });

    it('shows Indexing N% on every facet while a rebuild runs', async () => {
        await mount(createElement(Indexer, props({
            stats: stats({
                background: { running: true, percent: 96 },
                facets: {
                    brand: { values: 8, rows: 1200, objects: 1200, post_type: 'product', status: 'indexing' },
                    color: { values: 8, rows: 2840, objects: 1160, post_type: 'product', status: 'indexing' },
                },
            }),
        })));
        const pills = [...host.querySelectorAll('tbody .hof-pill')].map((p) => p.textContent);

        expect(pills).toEqual(['Indexing 96%', 'Indexing 96%']);
        expect(host.querySelector('tbody .hof-pill-busy')).toBeTruthy();
    });

    it('says Not indexed yet for a facet with no rows yet', async () => {
        await mount(createElement(Indexer, props({
            stats: stats({ facets: { brand: { values: 0, rows: 0, objects: 0, post_type: 'product', status: 'pending' } } }),
        })));

        expect(host.querySelector('tbody .hof-pill').textContent).toBe('Not indexed yet');
        expect(host.querySelector('tbody .hof-num').textContent).toBe('-');
    });

    it('names the column of every value, for a phone, where a row is a card and the header is gone', async () => {
        await mount(createElement(Indexer, props()));
        const columns = [...host.querySelectorAll('th')].map((th) => th.textContent);

        expect(columns).toEqual(['Facet', 'Post type', 'Rows', 'Items', 'Status']);
        expect([...host.querySelector('tbody tr').querySelectorAll('td')].map((td) => td.dataset.label)).toEqual([undefined, ...columns.slice(1)]);
    });

    it('puts the WP-CLI hint under the table', async () => {
        await mount(createElement(Indexer, props()));
        const note = host.querySelector('.hof-note');

        expect(note.textContent).toBe('WP-CLI: wp hof reindex for everything, wp hof reindex --post=123 for one item.');
        expect(host.querySelector('.hof-table-wrap').nextElementSibling).toBe(note);
    });

    it('says in the header how the index stands, and when the last run finished', async () => {
        await mount(createElement(Indexer, props()));
        expect(header()).toEqual(['Index up to date', 'Last run 2h ago · 19.4 s']);

        await act(async () => { root.render(createElement(Indexer, props({ stats: stats({ stale: true }) }))); });
        expect(header()[0]).toBe('Needs a reindex');
        expect(host.querySelector('.hof-view-actions .hof-pill-good')).toBeNull();
    });

    it('shows progress in the header while it runs, says filters keep working, and turns the button off', async () => {
        await mount(createElement(Indexer, props({ stats: stats({ background: { running: true, percent: 40 } }) })));

        expect(header()).toEqual(['Indexing 40%']);
        expect(host.querySelector('[role="status"]').textContent).toContain('your filters keep working');
        expect(button('Reindexing…').getAttribute('aria-disabled')).toBe('true');
        expect(button('Reindexing…').disabled, 'that would throw away the focus of whoever pressed it').toBe(false);

        reindex.mockClear();
        await act(async () => button('Reindexing…').click());
        expect(reindex).not.toHaveBeenCalled();
    });

    it('starts a job in the background, and drops the note once that job is done', async () => {
        reindex.mockResolvedValue({ mode: 'background', job: { job_id: 'x' } });
        const running = props({ stats: stats({ background: { running: true, percent: 0 } }) });
        const onRefresh = vi.fn(async () => { root.render(createElement(Indexer, running)); });
        await mount(createElement(Indexer, props({ onRefresh })));

        await act(async () => button('Reindex now').click());
        expect(onRefresh).toHaveBeenCalledTimes(1);
        expect(host.querySelector('[role="status"]').textContent).toContain('Reindexing in the background.');

        await act(async () => { root.render(createElement(Indexer, props())); });
        expect(host.querySelector('[role="status"]')).toBeNull();
        expect(button('Reindex now').getAttribute('aria-disabled')).toBe('false');
    });

    it('reports a rebuild that ran while you waited', async () => {
        reindex.mockResolvedValue({ mode: 'sync', indexed: 1596, elapsed: 19.4 });
        await mount(createElement(Indexer, props()));

        await act(async () => button('Reindex now').click());

        expect(host.querySelector('[role="status"]').textContent).toBe('Reindexed 1,596 items in 19.4 s.');
    });

    it('shows the error when the request fails', async () => {
        reindex.mockRejectedValue(new Error('500 nope'));
        await mount(createElement(Indexer, props()));

        await act(async () => button('Reindex now').click());

        expect(host.querySelector('[role="alert"]').textContent).toBe('Could not start the reindex: 500 nope');
    });

    const died = { running: false, percent: 40, started_at: 1000, finished_at: 1019, error: 'The last reindex stopped before it was done: Allowed memory size exhausted' };

    it('says that the last job died, and runs it again', async () => {
        reindex.mockResolvedValue({ mode: 'background', job: { job_id: 'x' } });
        await mount(createElement(Indexer, props({ stats: stats({ background: died }) })));

        expect(host.querySelector('[role="alert"]').textContent)
            .toBe('The last reindex stopped before it was done: Allowed memory size exhaustedTry again');
        expect(header(), 'no "Last run" for a run that died').toEqual(['Needs a reindex']);

        reindex.mockClear();
        await act(async () => button('Try again').click());
        expect(reindex).toHaveBeenCalledTimes(1);
    });

    it('leaves the pressed button and the focus where they are, also when it could not start', async () => {
        let fail;
        reindex.mockImplementationOnce(() => new Promise((_, reject) => { fail = () => reject(new Error('500 nope')); }));
        await mount(createElement(Indexer, props({ stats: stats({ background: died }) })));
        const again = button('Try again');
        again.focus();
        await act(async () => again.click());
        expect([again.textContent, again.getAttribute('aria-disabled'), again.disabled]).toEqual(['Reindexing…', 'true', false]);

        await act(async () => fail());
        expect(host.textContent).toContain('Could not start the reindex: 500 nope');
        expect([again.textContent, again.getAttribute('aria-disabled')]).toEqual(['Try again', 'false']);
        expect(document.activeElement).toBe(again);
    });

    it('says why the status is missing and lets you try again, instead of loading forever', async () => {
        const onRefresh = vi.fn();
        await mount(createElement(Indexer, props({ stats: null, error: 'Cookie check failed', onRefresh })));

        expect(host.querySelector('[role="alert"]').textContent).toContain('Could not load the index status: Cookie check failed');
        expect(host.textContent).not.toContain('Checking the index');
        await act(async () => button('Try again').click());
        expect(onRefresh).toHaveBeenCalledTimes(1);
    });

    it('says so while the first answer is on its way', async () => {
        await mount(createElement(Indexer, props({ stats: null })));

        expect(host.querySelector('.hof-dash-empty').textContent).toBe('Checking the index…');
    });
});

describe('SEO', () => {
    beforeEach(() => {
        globalThis.fetch = vi.fn(async () => ({
            ok: true,
            json: async () => ({ settings: { manage_canonical: true, noindex_combos: true, noindex_threshold: 2, title_suffix: true }, pretty_urls: null }),
        }));
    });

    it('explains Canonical and the Noindex threshold, and nothing else', async () => {
        await mount(createElement(() => createElement(SeoSettings, { seo: useSeoSettings(true) })));
        await act(async () => {});
        const texts = tips();

        expect(texts).toHaveLength(2);
        expect(texts[0]).toContain('A canonical tag tells Google which URL is the real one.');
        expect(texts[1]).toContain('How many facets have to be active before the page is marked noindex.');
    });
});
