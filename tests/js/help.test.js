import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import HelpDrawer from '../../admin/src/components/HelpDrawer.jsx';
import App from '../../admin/src/App.jsx';
import {
    DOC_PAGES,
    DOC_SECTIONS,
    DOCS_INDEX,
    HELP_CONTEXT,
    countLinks,
    docUrl,
    filterDocs,
    helpContext,
} from '../../admin/src/lib/help.js';
import { TYPES } from '../../admin/src/lib/sources.js';
import { VIEWS } from '../../admin/src/lib/views.js';
import brand from '../../src/Design/brand-tokens.json';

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

describe('links into the wiki', () => {
    // sync-wiki.yml makes the wiki from docs/ and three files next to it: facet-types.md becomes Facet-Types,
    // faq.md becomes FAQ. This names the pages the way its shell script does, with its own lists.
    const repo = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
    const read = (path) => readFileSync(resolve(repo, path), 'utf8');
    const workflow = read('.github/workflows/sync-wiki.yml');
    const acronyms = workflow.match(/ACRONYMS="([^"]+)"/)[1].split(' ').map((pair) => pair.split(':'));
    const skipped = [...workflow.matchAll(/case "\$base" in (\S+)\) continue/g)].map((m) => m[1].replace('*', '.*')).join('|');
    const titlecase = (name) => acronyms.reduce(
        (page, [from, to]) => page.replace(new RegExp(`(^|-)${from}(?=-|$)`, 'g'), `$1${to}`),
        name.replace(/(^|-)([a-z])/g, (_, dash, letter) => dash + letter.toUpperCase()),
    );
    const pages = new Map([
        ...[...workflow.matchAll(/cp (\S+\.md)\s+wiki\/(\S+)\.md/g)].map(([, file, page]) => [page, file]),
        ...readdirSync(resolve(repo, 'docs')).filter((file) => file.endsWith('.md')).map((file) => file.slice(0, -3))
            .filter((name) => !new RegExp(`^(${skipped})$`).test(name)).map((name) => [titlecase(name), `docs/${name}.md`]),
    ]);

    const text = (file) => read(file).replace(/```[\s\S]*?```/g, '');
    // GitHub makes the anchor of a heading.
    const anchors = (file) => [...text(file).matchAll(/^#{1,6} (.+)$/gm)]
        .map((m) => m[1].trim().toLowerCase().replace(/[^\p{L}\p{N}\s-]/gu, '').replace(/\s/g, '-'));
    // Whether `target`, written in `file`, leads to a page and a heading.
    const leads = (target, file) => {
        const [page, heading] = target.split('#');
        const to = page ? pages.get(page) : file;
        return Boolean(to) && (heading === undefined || anchors(to).includes(heading));
    };

    it('names the pages as the workflow does', () => {
        expect([...pages.keys()]).toEqual(expect.arrayContaining(['Home', 'Changelog', 'FAQ', 'Facet-Type-Visual-DNA', 'Pretty-Urls', 'Licensing-And-Updates']));
        expect([...pages.values()]).not.toContain('docs/launch-checklist.md');
    });

    it('lead to a page and a heading from the Help drawer, and from next to a field', () => {
        const admin = resolve(repo, 'admin/src');
        const source = readdirSync(admin, { recursive: true }).filter((f) => /\.jsx?$/.test(f)).map((f) => readFileSync(resolve(admin, f), 'utf8')).join('\n');
        const named = [...source.matchAll(/docUrl\('([^']*)'\)/g)].map((m) => m[1]);
        const topics = new Set([...Object.keys(DOC_PAGES), ...DOC_SECTIONS.flatMap((s) => s.links.map((l) => l.slug)), ...named]);

        expect(named).toEqual(expect.arrayContaining(['post-types', 'sources', 'facet-types', 'page-builders', 'design-tokens']));
        expect([...topics].filter((topic) => !leads(DOC_PAGES[topic] ?? ''))).toEqual([]);
        expect(docUrl('getting-started')).toBe('https://github.com/Shepdesign-LLC/hooked-on-facets/wiki/Getting-Started');
    });

    it('lead to the page of every facet type and to every part of the page about page builders', () => {
        const linked = DOC_SECTIONS.flatMap((s) => s.links.map((l) => DOC_PAGES[l.slug]));
        const builders = [...text('docs/page-builders.md').matchAll(/^## (.+)$/gm)].length;

        expect([...pages.keys()].filter((page) => page.startsWith('Facet-Type-'))).toHaveLength(TYPES.length);
        expect([...pages.keys()].filter((page) => page.startsWith('Facet-Type-') && !linked.some((to) => to.split('#')[0] === page))).toEqual([]);
        expect(linked.filter((to) => to.startsWith('Page-Builders#'))).toHaveLength(builders);
    });

    it('lead from "WP-CLI commands" to all of them', () => {
        const commands = [...read('src/Cli/Commands.php').matchAll(/public function (\w+)/g)].map((m) => `wp hof ${m[1]}`);
        const section = read('docs/developer-guide.md').split('\n## ').find((part) => part.startsWith('wp-cli commands\n'));

        expect(commands).toHaveLength(3);
        for (const command of commands) expect(section).toContain(command);
    });

    it('lead to a page and a heading from one page to another', () => {
        // Two pages are for the people who sell the plugin, not for the wiki's readers.
        const internal = /^(creem-setup|launch-checklist)\.md$/;
        const lost = [...pages.values(), 'docs/_Sidebar.md', 'docs/_Footer.md']
            .filter((file) => file.startsWith('docs/') && !internal.test(file.slice(5)))
            .flatMap((file) => [...text(file).matchAll(/\]\(([^)\s]+)\)|\[\[(?:[^\]|]*\|)?([^\]|]+)\]\]/g)]
                .map((m) => m[1] ?? m[2].replaceAll(' ', '-'))
                .filter((target) => !/^(https?|mailto):/.test(target) && !internal.test(target) && !leads(target, file))
                .map((target) => `${file}: ${target}`));

        expect(lost).toEqual([]);
    });
});

describe('help content', () => {
    it('starts with a short list, and names no page twice', () => {
        const topics = DOC_SECTIONS.flatMap((s) => s.links.map((l) => l.slug));

        expect(filterDocs('').map((s) => [s.title, s.links.map((l) => l.slug)])).toEqual([
            ['Start here', ['getting-started', 'post-types', 'search', 'page-builders']],
            ['Reference', ['facet-types', 'sources', 'indexer', 'blueprint', 'design-tokens', 'seo', 'ask', 'wp-cli']],
        ]);
        expect(new Set(topics.map((topic) => DOC_PAGES[topic])).size).toBe(topics.length);
    });

    it('has copy for every screen plus the editor', () => {
        for (const v of VIEWS) expect(HELP_CONTEXT[v.id], v.id).toBeTruthy();
        expect(HELP_CONTEXT.editor).toBeTruthy();
    });

    it('says what is true, in words a store owner reads', () => {
        const all = Object.values(HELP_CONTEXT).join(' ');

        expect(all).not.toMatch(/HOF|Auto-Hook/);
        expect(HELP_CONTEXT.editor, 'the preview does not read the index').toContain('runs on your real content');
        expect(HELP_CONTEXT.indexer).toContain('Filters keep working while it runs.');
        expect(HELP_CONTEXT.blueprint, 'the only type it tunes').toContain('Swipe deck');
    });

    it('treats the Facets screen as the editor while one is open', () => {
        expect(helpContext('facets', 'list').title).toBe('Facets list');
        expect(helpContext('facets', 'editor').title).toBe('Facet editor');
        expect(helpContext('indexer', 'editor').title).toBe('Indexer');
    });

    it('returns nothing for an unknown screen', () => {
        expect(helpContext('nope')).toEqual({ title: '', text: '' });
    });
});

describe('filterDocs', () => {
    const found = (query) => filterDocs(query).flatMap((s) => s.links.map((l) => l.label));

    it('returns the short list for an empty query', () => {
        expect(countLinks(filterDocs(''))).toBe(12);
        expect(filterDocs('   ')).toEqual(filterDocs(''));
    });

    it('matches titles case-insensitively', () => {
        expect(found('BRICKS')).toEqual(['Bricks']);
    });

    it('needs every word to match', () => {
        expect(found('wp-cli commands')).toEqual(['WP-CLI commands']);
        expect(found('bricks banana')).toEqual([]);
    });

    it.each([
        ['color', 'Fluid swatches'], ['colors', 'Visual DNA'], ['swatch', 'Fluid swatches'], ['price', 'Range'], ['slider', 'Range'],
        ['index', 'Reindexing: when and how'], ['counts', 'Reindexing: when and how'], ['category', 'Hierarchy'], ['stock', 'Toggle'],
        ['elementor', 'Elementor'], ['gutenberg', 'Block editor and WooCommerce'], ['shortcode', 'Your first facet in 3 minutes'],
        ['font', 'Styles, design tokens and theme CSS'], ['google', 'SEO for faceted URLs'], ['compare', 'Saved bin'],
        ['acf', 'Sources: taxonomies, attributes, fields'], ['license', 'Pro license and updates'], ['mysql', 'What your site needs'],
    ])('finds pages by what they are about: %s', (word, page) => {
        expect(found(word)).toContain(page);
    });

    it('finds every facet type by the name it has in the editor', () => {
        const page = (type) => ({ swiper: 'blueprint' }[type] ?? type);
        for (const { value, label } of TYPES) {
            expect(filterDocs(label).flatMap((s) => s.links.map((l) => l.slug)), label).toContain(page(value));
        }
    });

    it('matches the kind tag and the slug', () => {
        expect(filterDocs('guide')[0].title).toBe('Start here');
        expect(countLinks(filterDocs('wp-cli'))).toBe(1);
    });

    it('drops sections with no matches', () => {
        expect(filterDocs('seo').map((s) => s.title)).toEqual(['Reference']);
    });
});

describe('HelpDrawer', () => {
    const drawer = (props = {}) =>
        createElement(HelpDrawer, { open: true, onClose: vi.fn(), view: 'facets', facetsScreen: 'list', proActive: true, ...props });
    const el = () => host.querySelector('.hof-drawer');
    const search = () => host.querySelector('input[type="search"]');
    const links = () => [...host.querySelectorAll('a.hof-drawer-doc')];

    it('is a labelled modal dialog', async () => {
        await mount(drawer());

        expect(el().getAttribute('role')).toBe('dialog');
        expect(el().getAttribute('aria-modal')).toBe('true');
        expect(el().getAttribute('aria-labelledby')).toBe(el().querySelector('h2').id);
        expect(el().querySelector('h2').textContent).toBe('Help');
    });

    it('opens with the search box focused', async () => {
        await mount(drawer());

        expect(document.activeElement).toBe(search());
    });

    it('lists the contents top to bottom: search, this screen, Start here, Reference, support', async () => {
        await mount(drawer());
        const order = [...el().children].map((c) =>
            c.matches('input') ? 'search'
                : c.classList.contains('hof-drawer-ctx') ? 'ctx'
                    : c.tagName === 'SECTION' ? c.getAttribute('aria-label')
                        : c.classList.contains('hof-drawer-ask') ? 'support' : null
        ).filter(Boolean);

        expect(order).toEqual(['search', 'ctx', 'Start here', 'Reference', 'support']);
    });

    it('describes the current screen', async () => {
        await mount(drawer({ view: 'indexer' }));

        expect(host.querySelector('.hof-drawer-ctx').textContent).toContain('On this screen');
        expect(host.querySelector('.hof-drawer-ctx').textContent).toContain('Reindex here if counts look wrong after a bulk import.');
    });

    it('changes the card when the screen changes', async () => {
        await mount(drawer({ view: 'seo' }));
        expect(host.querySelector('.hof-drawer-ctx').textContent).toContain('Canonical, noindex and title rules');

        await act(async () => { root.render(drawer({ view: 'tokens' })); });
        expect(host.querySelector('.hof-drawer-ctx').textContent).toContain('Change one, restyle everything.');
    });

    it('opens every link in a new tab without leaking the opener', async () => {
        await mount(drawer());

        expect(links()).toHaveLength(12);
        for (const a of host.querySelectorAll('.hof-drawer a')) {
            expect(a.getAttribute('target')).toBe('_blank');
            expect(a.getAttribute('rel')).toContain('noopener');
        }
        expect(links()[0].getAttribute('href')).toBe(docUrl('getting-started'));
    });

    it('filters the link list as you type and hides empty sections', async () => {
        await mount(drawer());
        const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;

        await act(async () => {
            set.call(search(), 'bricks');
            search().dispatchEvent(new Event('input', { bubbles: true }));
        });

        expect(links().map((a) => a.textContent)).toEqual(['BricksPage builder']);
        expect(host.querySelectorAll('section')).toHaveLength(1);
        expect(host.querySelector('[role="status"]').textContent).toBe('1 result');
    });

    it('says so, and links to the docs, when nothing matches', async () => {
        await mount(drawer());
        const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;

        await act(async () => {
            set.call(search(), 'zzz');
            search().dispatchEvent(new Event('input', { bubbles: true }));
        });

        expect(links()).toHaveLength(0);
        expect(host.querySelector('.hof-drawer-none').textContent).toContain('Nothing matches "zzz"');
        expect(host.querySelector('.hof-drawer-none a').getAttribute('href')).toBe(DOCS_INDEX);
    });

    it('closes on Escape', async () => {
        const onClose = vi.fn();
        await mount(drawer({ onClose }));

        await act(async () => { document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); });

        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('closes from the close button and the scrim', async () => {
        const onClose = vi.fn();
        await mount(drawer({ onClose }));

        await act(async () => [...el().querySelectorAll('button')].find((b) => b.textContent === 'Close').click());
        await act(async () => host.querySelector('.hof-scrim').click());

        expect(onClose).toHaveBeenCalledTimes(2);
    });

    it('ignores Escape while closed', async () => {
        const onClose = vi.fn();
        await mount(drawer({ open: false, onClose }));

        await act(async () => { document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); });

        expect(onClose).not.toHaveBeenCalled();
    });

    it('is hidden from assistive tech until opened', async () => {
        await mount(drawer({ open: false }));

        expect(el().getAttribute('aria-hidden')).toBe('true');
        expect(el().classList.contains('is-open')).toBe(false);
        expect(host.querySelector('.hof-scrim').classList.contains('is-open')).toBe(false);

        await act(async () => { root.render(drawer({ open: true })); });
        expect(el().getAttribute('aria-hidden')).toBeNull();
        expect(el().classList.contains('is-open')).toBe(true);
    });

    it('keeps Tab inside the drawer', async () => {
        await mount(drawer());
        const focusables = [...el().querySelectorAll('a[href], button, input')];
        const last = focusables[focusables.length - 1];
        last.focus();

        const e = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
        await act(async () => { document.dispatchEvent(e); });

        expect(e.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(focusables[0]);
    });

    it('wraps Shift+Tab from the first control to the last', async () => {
        await mount(drawer());
        const focusables = [...el().querySelectorAll('a[href], button, input')];
        focusables[0].focus();

        const e = new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true });
        await act(async () => { document.dispatchEvent(e); });

        expect(document.activeElement).toBe(focusables[focusables.length - 1]);
    });

    it('returns focus to what opened it when it closes', async () => {
        const trigger = document.createElement('button');
        document.body.appendChild(trigger);
        trigger.focus();
        await mount(drawer({ open: false }));

        await act(async () => { root.render(drawer({ open: true })); });
        expect(document.activeElement).toBe(search());
        await act(async () => { root.render(drawer({ open: false })); });

        expect(document.activeElement).toBe(trigger);
        trigger.remove();
    });

    it('mentions Pro support only when Pro is active, and no screen that cannot give it', async () => {
        await mount(drawer({ proActive: true }));
        expect(host.querySelector('.hof-drawer-ask').textContent)
            .toBe('Stuck? Reply to any email from us or open a GitHub issue. Pro customers get priority email support.');

        await act(async () => { root.render(drawer({ proActive: false })); });
        expect(host.querySelector('.hof-drawer-ask').textContent).not.toContain('Pro customers');
        expect(host.querySelector('.hof-drawer-ask a').getAttribute('href')).toBe('https://github.com/Shepdesign-LLC/hooked-on-facets/issues');
    });
});

describe('Help in the app', () => {
    // What the server answers each screen on opening.
    const answers = {
        'indexer/stats': {
            post_types: [{ slug: 'product', label: 'Products', items: 12, custom: false }],
            registered_post_types: 3,
            totals: { rows: 40, objects: 12, products: 12 },
            facets: { brand: { values: 3, rows: 12, objects: 12, post_type: 'product', status: 'indexed' } },
            stale: false,
            background: { running: false, percent: 0, done_posts: 0, total_posts: 0, started_at: null, finished_at: null },
        },
        telemetry: {
            resolver: { avg_ms: null, p50_ms: null, p95_ms: null, p99_ms: null, sample_size: 0, total_calls: 0 },
            loops: { count: 0, total_hits: 0, top: [], signatures: [] },
            facets: { usage: [], top_values: {}, zero_results: [], total: 0 },
        },
        'seo-settings': {
            available: true,
            settings: { manage_canonical: true, noindex_combos: true, noindex_threshold: 2, title_suffix: true },
            pretty_urls: { enabled: false, base: 'filter', available: true, warning: null },
        },
        'post-types': {
            post_types: [{ slug: 'product', label: 'Products', items: 12, indexed: true, custom: false, woocommerce: true }],
            managed_by_filter: false,
        },
        'ai-settings': { configured: false, fingerprint: '', model: '' },
        license: { provider: 'creem', status: 'not_activated', expires: null, key_hint: '', activations: 0, activation_limit: 0, urls: { buy: '' } },
        filter: { ids: null, total: null, counts: {}, page: 1, per_page: 1, unfiltered: true },
        sources: { sources: [] },
        'facets/preview': { post_type: { slug: 'product', label: 'products' }, values: [], bounds: null, total: 0, count: 0, sampled: false, items: [], ms: 1.2 },
    };

    beforeEach(() => {
        window.history.replaceState(null, '', '#');
        window.scrollTo = vi.fn();
        globalThis.fetch = vi.fn(async (url) => {
            const route = String(url).replace(/^.*\/hof\/v1\//, '').replace(/\?.*$/, '');
            if (!answers[route]) throw new Error(`No answer for ${route}`);
            return { ok: true, status: 200, json: async () => answers[route] };
        });
    });

    const bootstrap = {
        proActive: true, version: '1.1.1', restUrl: '/wp-json/hof/v1/', nonce: 'x',
        facets: [{ name: 'brand', label: 'Brand', kind: 'taxonomy', source: 'pa_brand', display: 'checkbox', post_type: 'product', settings: {} }],
        facetsRevision: 'r1', telemetry: {}, tokens: {}, availableDisplays: ['checkbox', 'swiper'],
        designTokens: { tokens: brand, brand, custom_css: '', scope: 'site', facet: '' },
    };
    const rail = (label) => [...host.querySelectorAll('.hof-rail-item')].find((b) => b.textContent === label);
    const helpButton = () => host.querySelector('.hof-topbar .hof-btn-help');
    const isOpen = () => host.ownerDocument.querySelector('.hof-drawer.is-open') !== null;
    const esc = () => act(async () => { document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); });

    it('has a coral-outlined Help button in the top right', async () => {
        await mount(createElement(App, { bootstrap }));

        expect(helpButton().textContent).toBe('Help');
        expect(helpButton().className).toContain('hof-btn-help');
        expect(host.querySelector('.hof-topbar-right').contains(helpButton())).toBe(true);
        expect(helpButton().getAttribute('aria-haspopup')).toBe('dialog');
    });

    it('mounts the drawer once', async () => {
        await mount(createElement(App, { bootstrap }));

        expect(host.querySelectorAll('.hof-drawer')).toHaveLength(1);
    });

    for (const view of VIEWS) {
        it(`opens on ${view.label} with the right text and Escape closes it`, async () => {
            await mount(createElement(App, { bootstrap }));
            await act(async () => rail(view.label).click());

            await act(async () => helpButton().click());
            expect(isOpen(), 'open').toBe(true);
            expect(host.querySelector('.hof-drawer-ctx').textContent).toContain(HELP_CONTEXT[view.id]);
            expect(document.activeElement.getAttribute('type')).toBe('search');
            expect(helpButton().getAttribute('aria-expanded')).toBe('true');

            await esc();
            expect(isOpen(), 'closed').toBe(false);
            expect(document.activeElement).toBe(helpButton());
        });
    }

    it('describes the facet editor when one is open', async () => {
        await mount(createElement(App, { bootstrap }));
        await act(async () => rail('Facets').click());
        await act(async () => host.querySelector('.hof-table-row').click());

        await act(async () => helpButton().click());

        expect(host.querySelector('.hof-drawer-ctx').textContent).toContain('Facet editor.');
        expect(host.querySelector('.hof-drawer-ctx').textContent).toContain('Source first, then type.');
    });

    it('closes from the scrim and the close button', async () => {
        await mount(createElement(App, { bootstrap }));

        await act(async () => helpButton().click());
        await act(async () => host.querySelector('.hof-scrim').click());
        expect(isOpen()).toBe(false);

        await act(async () => helpButton().click());
        await act(async () => [...host.querySelectorAll('.hof-drawer button')].find((b) => b.textContent === 'Close').click());
        expect(isOpen()).toBe(false);
    });
});
