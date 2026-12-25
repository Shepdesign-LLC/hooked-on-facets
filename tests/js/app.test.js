import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';

// Styles and the Playground hand their unsaved edits to App. These two stand-ins
// use exactly the props App promises those screens, so the tests cover App's
// half of the contract whatever the screens look like.
vi.mock('../../admin/src/components/DesignTokens.jsx', async () => {
    const { createElement: h } = await import('react');
    return {
        default: function Styles({ saved, draft, onDraft, onSaved, facets }) {
            const edit = (patch) => onDraft({
                tokens: { ...saved.tokens }, customCss: saved.custom_css, scope: 'site', facet: '', ...draft, ...patch,
            });
            const save = async () => {
                const res = await fetch('/wp-json/hof/v1/tokens', {
                    method: 'PUT',
                    body: JSON.stringify({ tokens: draft.tokens, custom_css: draft.customCss }),
                });
                onSaved(await res.json());
                onDraft(null);
            };
            return h('div', null,
                h('output', { className: 'styles-primary' }, (draft || saved).tokens['--hof-primary']),
                h('output', { className: 'styles-css' }, draft ? draft.customCss : saved.custom_css),
                h('output', { className: 'styles-facets' }, facets.map((f) => f.name).join(',')),
                h('button', { onClick: () => edit({ tokens: { ...(draft || saved).tokens, '--hof-primary': '#ff0000' } }) }, 'Make it red'),
                h('button', { onClick: () => edit({ customCss: '.hof-facet { gap: 4px; }' }) }, 'Type CSS'),
                h('button', { onClick: save }, 'Save styles'));
        },
    };
});

vi.mock('../../admin/src/components/Blueprint.jsx', async () => {
    const { createElement: h } = await import('react');
    return {
        default: function Playground({ facets, drafts, onDrafts, onSaveSettings, onBack }) {
            return h('div', null,
                h('output', { className: 'deck-names' }, facets.map((f) => f.name).join(',')),
                h('output', { className: 'deck-drafts' }, JSON.stringify(drafts)),
                h('button', { onClick: onBack }, 'Leave the playground'),
                h('button', { onClick: () => onDrafts({ deck: { cardSize: 'Large' } }) }, 'Pick Large'),
                h('button', {
                    onClick: () => onSaveSettings({ deck: { cardSize: 'Large' } })
                        .then((site) => onDrafts((now) => (site.some((f) => f.settings.cardSize === 'Large') ? {} : now))),
                }, 'Save to facet'));
        },
    };
});

import App from '../../admin/src/App.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

let root;
let host;
let server;

const facet = (name, over = {}) => ({
    name,
    label: name[0].toUpperCase() + name.slice(1),
    source: `pa_${name}`,
    kind: 'taxonomy',
    display: 'checkbox',
    settings: { match: 'any' },
    post_type: 'product',
    ...over,
});

/**
 * A server that keeps facets the way the plugin does. Set `answer[route]` to change one answer, and
 * `session` to the only nonce WordPress takes from now on, '' when nobody is logged in.
 */
function fakeServer(facets) {
    const on = {
        facets,
        session: null,
        revision: 'r1',
        tokens: { tokens: { '--hof-primary': '#534AB7' }, custom_css: '', scope: 'site', facet: '' },
        seo: {
            settings: { manage_canonical: true, noindex_combos: true, noindex_threshold: 2, title_suffix: true },
            pretty_urls: { enabled: false, base: 'filter', available: true, warning: null },
        },
        stats: {
            post_types: [{ slug: 'product', label: 'Products', items: 12, custom: false }],
            registered_post_types: 3,
            totals: { rows: 40, objects: 12, products: 12 },
            stale: false,
            background: { running: false, percent: 0, done_posts: 0, total_posts: 0, started_at: null, finished_at: null },
        },
        requests: [],
        answer: {},
    };
    const routes = {
        'GET indexer/stats': () => [200, {
            ...on.stats,
            facets: Object.fromEntries(on.facets.map((f) => [f.name, {
                values: 3, rows: 12, objects: 12, post_type: 'product',
                status: on.stats.background.running ? 'indexing' : 'indexed',
            }])),
        }],
        'PUT facets': (sent) => {
            if (sent.revision !== on.revision) {
                return [409, { code: 'hof_facets_changed', message: 'These facets were changed in another tab.' }];
            }
            on.facets = sent.facets.filter((f) => f.name);
            on.revision += '+';
            return [200, { facets: on.facets, saved: true, reindex: 'none', revision: on.revision }];
        },
        'PUT tokens': (sent) => {
            on.tokens = { ...on.tokens, ...sent };
            return [200, { ...on.tokens, rejected: [], css_changed: false }];
        },
        'GET seo-settings': () => [200, on.seo],
        'POST seo-settings': (sent) => {
            on.seo = { ...on.seo, settings: { ...on.seo.settings, ...sent.settings } };
            return [200, on.seo];
        },
        'POST reindex': () => {
            on.stats = { ...on.stats, background: { ...on.stats.background, running: true, percent: 5 } };
            return [202, { mode: 'background', job: { job_id: 'j' } }];
        },
        'GET integrations/woocommerce/suggest': () => [200, { available: true, facets: [facet('size'), facet('rating')] }],
        'GET sources': () => [200, { sources: [] }],
        'POST facets/preview': () => [200, { post_type: { slug: 'product', label: 'products' }, values: [], bounds: null, total: 0, count: 0, sampled: false, items: [], ms: 1.2 }],
        'POST filter': () => [200, { ids: null, total: null, counts: {}, page: 1, per_page: 1, unfiltered: true }],
        'GET /wp-admin/admin-ajax.php': () => (on.session ? [200, on.session] : [400, '0']),
    };
    const refused = () => [403, { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }];
    globalThis.fetch = vi.fn(async (url, { method = 'GET', body, headers = {} } = {}) => {
        const route = `${method} ${String(url).replace(/^.*\/hof\/v1\//, '').replace(/\?.*$/, '')}`;
        const sent = body ? JSON.parse(body) : null;
        on.requests.push({ route, sent });
        const known = on.session === null || headers['X-WP-Nonce'] === on.session || route.includes('admin-ajax');
        const answer = known ? on.answer[route] || routes[route] || (() => [200, {}]) : refused;
        const [status, out] = await answer(sent);
        return {
            ok: status < 400,
            status,
            statusText: '',
            json: async () => out,
            text: async () => (typeof out === 'string' ? out : JSON.stringify(out)),
        };
    });
    on.sent = (route) => on.requests.filter((r) => r.route === route).map((r) => r.sent);
    return on;
}

/** An answer that waits until `open()` is called. */
function gate(answer) {
    let open;
    const wait = new Promise((r) => { open = r; });
    return { answer: async (sent) => { await wait; return answer(sent); }, open };
}

const load = async (over = {}) => {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => {
        root.render(createElement(App, {
            bootstrap: {
                facets: server.facets,
                facetsRevision: server.revision,
                designTokens: server.tokens,
                productsIndexed: 12,
                telemetry: {},
                version: '2.0.0',
                proActive: true,
                availableDisplays: ['checkbox', 'swiper'],
                woocommerceActive: true,
                ...over,
            },
        }));
    });
};
const unload = async () => {
    await act(async () => root?.unmount());
    host?.remove();
    root = null;
};

const $ = (selector) => host.querySelector(selector);
const $$ = (selector) => [...host.querySelectorAll(selector)];
const button = (text) => $$('button').find((b) => b.textContent.trim() === text);
const click = (el) => act(async () => { el.click(); });
const isOff = (el) => el.getAttribute('aria-disabled') === 'true';
const rail = (label) => click($$('.hof-rail-item').find((b) => b.textContent === label));
const rows = () => $$('.hof-table-row').map((r) => r.querySelector('.hof-row-slug').textContent);
const row = (slug) => $$('.hof-table-row').find((r) => r.querySelector('.hof-row-slug').textContent === slug);
const openFacet = (slug) => click(row(slug).querySelector('.hof-row-open'));
const press = (verb, slug) => click([...row(slug).querySelectorAll('button')].find((b) => b.getAttribute('aria-label')?.startsWith(verb)));
const closeFacet = () => click($('.hof-view-header .hof-btn-ghost'));
const name = () => $('.hof-ed-name');
const slug = () => $('.hof-ed .hof-field input[placeholder="brand"]');
const slugWarning = () => slug().closest('.hof-field').querySelector('.hof-field-warn').textContent;
const type = (el, value) => act(async () => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, value);
    el.dispatchEvent(new Event('input', { bubbles: true }));
});
const goBack = () => act(async () => {
    const moved = new Promise((r) => { window.addEventListener('hashchange', r, { once: true }); });
    window.history.back();
    await moved;
});
const state = () => $('.hof-view-actions .hof-pill')?.textContent; // where the facets stand
// All the status line of the Facets screen gets to say from now on, also what is gone a moment later.
const listen = () => {
    const heard = [];
    new MutationObserver((changes) => changes.forEach((c) => c.addedNodes.forEach((n) => heard.push(n.textContent))))
        .observe($('.hof-view-facets > [role="status"]'), { childList: true });
    return heard;
};
const leavePage = () => {
    const e = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    return e.defaultPrevented;
};

beforeEach(() => {
    window.history.replaceState(null, '', '#');
    window.scrollTo = vi.fn();
    window.ajaxurl = '/wp-admin/admin-ajax.php';
    server = fakeServer([facet('brand'), facet('color')]);
});

afterEach(async () => {
    await unload();
    vi.restoreAllMocks();
    vi.useRealTimers();
});

describe('unsaved facets', () => {
    it('Discard after a save goes back to what was saved, and the next save keeps it', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        await click(button('Save changes'));
        expect(state()).toBe('Saved');

        await type(name(), 'Maker x');
        await click(button('Discard'));
        expect(name().value).toBe('Maker');
        expect(state()).toBe('No changes');

        await closeFacet();
        await openFacet('color');
        await type(name(), 'Colour');
        await click(button('Save changes'));
        expect(server.facets.map((f) => f.label)).toEqual(['Maker', 'Colour']);
    });

    it('says that it saved, to the eye and to a screen reader, until you edit or move on', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        const said = () => $('.hof-view-facets > [role="status"]').textContent;
        expect([state(), said()]).toEqual(['No changes', '']);

        await type(name(), 'Maker');
        expect([state(), said()]).toEqual(['Unsaved changes', '']);
        await click(button('Save changes'));
        expect([state(), said()]).toEqual(['Saved', 'Saved.']);
        expect($('.hof-view-actions .hof-pill-good').textContent).toBe('Saved');
        await type(name(), 'Makers');
        expect([state(), said()]).toEqual(['Unsaved changes', '']);
        await click(button('Save changes'));

        await closeFacet();
        expect(said()).toBe('');
        expect($('.hof-view-actions .hof-pill')).toBeNull();
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await click($('[aria-label="Delete Color"]'));
        await click(button('Save changes'));
        expect([state(), said()]).toEqual(['Saved', 'Saved.']);
    });

    it('says it once for every save in the editor, not again when you undo an edit', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        const heard = listen();
        for (const label of ['Maker', 'Label']) {
            await type(name(), label);
            await click(button('Save changes'));
            expect(state()).toBe('Saved');
            await type(name(), `${label} x`);
            await type(name(), label);
            expect(state()).toBe('No changes');
        }

        expect(heard).toEqual(['Saved.', 'Saved.']);
    });

    it('says it once in the list too', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Facets');
        const heard = listen();
        await press('Delete', 'color');
        await click(button('Save changes'));
        expect(state()).toBe('Saved');

        await press('Duplicate', 'brand');
        await press('Delete', 'brand-copy');
        expect($('.hof-view-actions .hof-pill')).toBeNull();
        expect(button('Save changes')).toBeUndefined();
        expect(heard).toEqual(['Saved.']);
    });

    it('gives the copy of a facet with a long slug one that still saves', async () => {
        const long = 'field_'.repeat(10) + 'keys';
        server = fakeServer([facet(long)]);
        await load();
        await rail('Facets');
        await press('Duplicate', long);
        await press('Duplicate', long);

        expect(long).toHaveLength(64);
        expect(rows()).toEqual([long, `${long.slice(0, 57)}-copy-2`, `${long.slice(0, 59)}-copy`]);
        expect(isOff(button('Save changes'))).toBe(false);
    });

    it('does not say so after a save that failed', async () => {
        await load();
        server.answer['PUT facets'] = () => [500, { message: 'The database refused it.' }];
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        await click(button('Save changes'));

        expect(state()).toBe('Unsaved changes');
        expect($('.hof-view-facets > [role="status"]').textContent).toBe('');
    });

    it('Discard goes back to what is on the site, in the editor too, and leaves the facet open', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Facets');
        await press('Delete', 'brand');
        await openFacet('color');
        expect(isOff(button('Discard')), 'the deletion is unsaved').toBe(false);

        await type(name(), 'Colour');
        await click(button('Discard'));
        expect(name().value).toBe('Color');
        expect([state(), isOff(button('Discard'))]).toEqual(['No changes', true]);
        await closeFacet();
        expect(rows()).toEqual(['brand', 'color']);
        expect(button('Save changes')).toBeUndefined();
    });

    it('Discard works for an edit you made before you left the editor and came back', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        await closeFacet();
        await openFacet('brand');
        expect(state()).toBe('Unsaved changes');

        await click(button('Discard'));
        expect(name().value).toBe('Brand');
    });

    it('Discard asks before it takes more along than the open facet, because nothing brings that back', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await load();
        await rail('Facets');
        await openFacet('color');
        await type(name(), 'Colour');
        await click(button('Discard'));
        expect([name().value, ask.mock.calls], 'only this one').toEqual(['Color', []]);

        await type(name(), 'Colour');
        await closeFacet();
        await openFacet('brand');
        await click(button('Discard'));
        expect(ask.mock.calls).toEqual([["Discard all unsaved changes (1 facet changed)? You can't bring them back."]]);
        expect(state(), 'after a no').toBe('Unsaved: 1 facet changed');

        await closeFacet();
        ask.mockReturnValue(true);
        await click(button('Discard'));
        expect([ask.mock.calls.length, state()]).toEqual([2, undefined]);
    });

    it('Discard closes a facet that is not on the site yet', async () => {
        await load();
        await rail('Facets');
        await click($('.hof-suggest-items button'));
        expect(name().value).toBe('Size');

        await click(button('Discard'));
        expect(rows()).toEqual(['brand', 'color']);
        expect(document.activeElement).toBe(button('New facet'));
    });

    it('the list says what is unsaved, and has Discard too', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Facets');
        expect([state(), button('Discard')]).toEqual([undefined, undefined]);

        await press('Delete', 'brand');
        await press('Duplicate', 'color');
        expect(state()).toBe('Unsaved: 1 facet added, 1 deleted');

        await click(button('Discard'));
        expect(rows()).toEqual(['brand', 'color']);
        expect([state(), button('Discard')]).toEqual([undefined, undefined]);
        expect(document.activeElement, 'the button you pressed is gone').toBe(button('New facet'));
    });

    it('the editor names what goes live besides the open facet', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        server = fakeServer([facet('brand'), facet('color'), facet('price')]);
        await load();
        await rail('Facets');
        await openFacet('color');
        await type(name(), 'Colour');
        expect(state(), 'only this one').toBe('Unsaved changes');
        await closeFacet();
        expect(state()).toBe('Unsaved: 1 facet changed');

        await press('Delete', 'brand');
        await openFacet('price');
        expect(state(), 'nothing changed here').toBe('Unsaved: 1 facet changed, 1 deleted');
        await type(name(), 'Cost');
        expect(state()).toBe('Unsaved: 2 facets changed, 1 deleted');
    });

    it('keeps a new facet that was saved when the next edit is discarded', async () => {
        await load();
        await rail('Facets');
        await click($('.hof-suggest-items button'));
        await click(button('Save changes'));
        const saved = server.facets.map((f) => f.name);
        expect(saved).toEqual(['brand', 'color', 'size']);

        await type(name(), 'Size!');
        await click(button('Discard'));
        expect(name().value).toBe('Size');
        await closeFacet();
        expect(rows().sort()).toEqual([...saved].sort());
    });

    it('keeps what you type while a save runs, as an unsaved change', async () => {
        await load();
        await rail('Facets');
        await openFacet('color');
        await type(name(), 'Colour');
        const slow = gate((sent) => [200, { facets: sent.facets, saved: true, reindex: 'none', revision: 'r2' }]);
        server.answer['PUT facets'] = slow.answer;

        const heard = listen();
        await click(button('Save changes'));
        await type(name(), 'Colour family');
        await act(async () => slow.open());

        expect(name().value).toBe('Colour family');
        expect(host.textContent).toContain('Unsaved changes');
        expect(isOff(button('Save changes'))).toBe(false);

        await type(name(), 'Colour');
        expect(state()).toBe('No changes');
        expect(heard, 'when the save ended, not everything was saved').toEqual([]);
    });

    // A browser throws the focus away from a button that becomes `disabled`.
    it('turns Save and Discard off without disabling them, so the one you pressed keeps the focus', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        const slow = gate((sent) => [200, { facets: sent.facets, saved: true, reindex: 'none', revision: 'r2' }]);
        server.answer['PUT facets'] = slow.answer;
        const save = button('Save changes');
        save.focus();
        await click(save);
        expect([save.textContent, isOff(save), save.disabled]).toEqual(['Saving…', true, false]);

        await click(save);
        await act(async () => slow.open());
        await click(save);
        await click(button('Discard'));
        expect(server.sent('PUT facets'), 'pressing it while it is off does nothing').toHaveLength(1);
        expect([isOff(save), save.disabled, isOff(button('Discard')), button('Discard').disabled]).toEqual([true, false, true, false]);
        expect(document.activeElement).toBe(save);
    });

    it('sends the revision of the last answer with every save', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        for (const label of ['Maker', 'Label']) {
            await type(name(), label);
            await click(button('Save changes'));
        }

        expect(server.sent('PUT facets').map((s) => s.revision)).toEqual(['r1', 'r1+']);
    });

    it('says when somebody else changed the facets, offers a reload and keeps the edit', async () => {
        await load();
        server.revision = 'changed elsewhere';
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        await click(button('Save changes'));

        expect($('[role="alert"] span').textContent).toBe('These facets were changed in another tab.');
        expect($('[role="alert"] button').textContent).toBe('Reload');
        expect(name().value).toBe('Maker');
        expect(host.textContent).toContain('Unsaved changes');
    });

    it('keeps the edit when the session has expired, and saves it once you are logged in again', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        server.session = '';
        await click(button('Save changes'));

        expect($('[role="alert"]').textContent)
            .toBe('Could not save: Your WordPress session has expired. Log in again in another tab, then try again.');
        expect(name().value).toBe('Maker');
        expect(leavePage()).toBe(true);
        expect(server.facets[0].label).toBe('Brand');

        server.session = 'c0ffee1234';
        await click(button('Save changes'));
        expect($('[role="alert"]')).toBeNull();
        expect(server.facets[0].label).toBe('Maker');
        expect(leavePage()).toBe(false);
    });

    it('leaves nothing on the screen that still asks you to log in, once a save went through', async () => {
        await load();
        await rail('Facets');
        server.session = '';
        await openFacet('brand');
        await act(async () => { await new Promise((r) => setTimeout(r, 200)); }); // the preview waits a moment
        await type(name(), 'Maker');
        await click(button('Save changes'));
        expect($('.hof-ed').textContent.match(/session has expired/g).length, 'the source list and the preview').toBe(2);

        server.session = 'c0ffee1234';
        await click(button('Save changes'));
        await act(async () => { await new Promise((r) => setTimeout(r, 200)); });
        expect(document.body.textContent).not.toContain('session has expired');
    });

    it('drops the error of a failed save together with the edit it was about', async () => {
        await load();
        server.answer['PUT facets'] = () => [500, { message: 'The database refused it.' }];
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        await click(button('Save changes'));
        expect($('[role="alert"]').textContent).toBe('Could not save: The database refused it.');

        await click(button('Discard'));
        expect($('[role="alert"]')).toBeNull();
        expect(name().value).toBe('Brand');
    });

    it('Discard keeps the editor on the same facet when you deleted another one during a save', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Facets');
        await press('Duplicate', 'color');
        const slow = gate((sent) => [200, { facets: sent.facets, saved: true, reindex: 'none', revision: 'r2' }]);
        server.answer['PUT facets'] = slow.answer;
        await click(button('Save changes'));

        await press('Delete', 'brand');
        await openFacet('color');
        await type(name(), 'Colour');
        await act(async () => slow.open());
        await click(button('Discard'));
        expect(name().value).toBe('Color');

        await closeFacet();
        expect(rows(), 'what that save stored').toEqual(['brand', 'color', 'color-copy']);
        expect(button('Save changes')).toBeUndefined();
    });

    it('warns before you leave the page, but only while something is unsaved', async () => {
        await load();
        await rail('Facets');
        await openFacet('brand');
        expect(leavePage()).toBe(false);

        await type(name(), 'Maker');
        expect(leavePage()).toBe(true);

        await click(button('Save changes'));
        expect(leavePage()).toBe(false);
    });
});

describe('a facet with a new slug that is not saved yet', () => {
    const rename = async () => {
        await rail('Facets');
        await openFacet('brand');
        await type(slug(), 'brand_x');
    };
    const warning = 'Pages, blocks and links that use the old slug brand stop finding this facet once you save.';

    it('goes on saying what the new slug breaks, also after another screen and after reopening', async () => {
        await load();
        await rename();
        expect(slugWarning()).toBe(warning);

        await rail('Styles');
        await rail('Facets');
        expect(slugWarning()).toBe(warning);

        await closeFacet();
        await openFacet('brand_x');
        expect(slugWarning()).toBe(warning);

        await click(button('Save changes'));
        expect(slugWarning()).toBe('');
    });

    it('is still live, so deleting it says that it leaves the pages it is on', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await load();
        await rename();
        await closeFacet();
        await press('Delete', 'brand_x');

        expect(confirm.mock.calls[0][0]).toBe('Delete "Brand"? It leaves the pages it is on once you save.');
    });

    it('is one facet on the Dashboard, and has its name in what shoppers used', async () => {
        await load({ telemetry: { facets: { usage: [{ facet: 'brand', count: 3 }], top_values: {}, zero_results: [{ signature: 'brand=acme', count: 2, filters: [{ facet: 'brand', values: ['Acme'] }] }], total: 3 } } });
        await rename();
        await rail('Dashboard');

        expect($$('.hof-stat').map((s) => s.textContent)).toContain('Saved facets2');
        expect($('.hof-analytics-bar-label').textContent).toBe('Brand');
        expect($('.hof-analytics-sig').textContent).toBe('Brand: Acme');
        expect($('.hof-analytics-dead').textContent).toContain('1 facet not used yet: Color.');
    });

    it('keeps that slug when the name changes, also when the two match', async () => {
        await load();
        await rename();
        await type(name(), 'Maker');
        await type(slug(), 'maker');
        await rail('Styles');
        await rail('Facets');
        await type(name(), 'Maker of it');

        expect(slug().value).toBe('maker');
    });
});

describe('Playground', () => {
    beforeEach(() => {
        // The name doesn't match the slug, so typing a new one leaves the slug alone.
        server = fakeServer([facet('brand'), facet('deck', { label: 'Swipe these', display: 'swiper', settings: { match: 'all', cardSize: 'Small' } })]);
    });

    it('is given the Swipe deck facets that are on the site, and nothing else', async () => {
        await load();
        await rail('Facets');
        await press('Duplicate', 'deck'); // Duplicate, not saved
        await rail('Playground');

        expect($('.deck-names').textContent).toBe('deck');
    });

    it('saves on top of the site, so unsaved edits and deletions stay unsaved', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Facets');
        await press('Delete', 'brand');
        await openFacet('deck');
        await type(name(), 'My deck');
        await rail('Playground');
        const asked = server.sent('GET indexer/stats').length;
        await click(button('Save to facet'));

        expect(server.facets.map((f) => [f.name, f.label])).toEqual([['brand', 'Brand'], ['deck', 'Swipe these']]);
        expect(server.facets[1].settings).toEqual({ match: 'all', cardSize: 'Large' });
        expect(server.sent('GET indexer/stats').length, 'only the server knows whether the index is behind now').toBe(asked + 1);

        // The two edits are still waiting, on top of what the Playground saved.
        await rail('Facets');
        await click(button('Save changes'));
        expect(server.facets).toEqual([facet('deck', { label: 'My deck', display: 'swiper', settings: { match: 'all', cardSize: 'Large' } })]);
    });

    it('keeps its drafts when you open another screen, and warns before you leave the page', async () => {
        await load();
        await rail('Playground');
        await click(button('Pick Large'));
        await rail('Facets');
        expect(leavePage()).toBe(true);

        await rail('Playground');
        expect($('.deck-drafts').textContent).toBe('{"deck":{"cardSize":"Large"}}');

        await click(button('Save to facet'));
        expect(leavePage()).toBe(false);
    });

    it('saves to a facet whose new slug is not saved yet, and the settings stay when it is', async () => {
        await load();
        await rail('Facets');
        await openFacet('deck');
        await type(slug(), 'deck2');
        await rail('Playground');
        await click(button('Save to facet'));
        expect(server.facets[1]).toMatchObject({ name: 'deck', settings: { match: 'all', cardSize: 'Large' } });

        await rail('Facets');
        await click(button('Save changes'));
        expect(server.facets[1]).toMatchObject({ name: 'deck2', settings: { match: 'all', cardSize: 'Large' } });
    });

    it('takes a draft along when its facet gets a new slug, and still warns before you leave the page', async () => {
        await load();
        await rail('Playground');
        await click(button('Pick Large'));
        await rail('Facets');
        await openFacet('deck');
        await type(slug(), 'deck2');
        await click(button('Save changes'));
        expect(leavePage()).toBe(true);

        await rail('Playground');
        expect($('.deck-names').textContent).toBe('deck2');
        expect($('.deck-drafts').textContent).toBe('{"deck2":{"cardSize":"Large"}}');
    });

    it('stops warning about a draft once its facet is gone from the site', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Playground');
        await click(button('Pick Large'));
        await rail('Facets');
        await press('Delete', 'deck');
        await click(button('Save changes'));

        expect(server.facets.map((f) => f.name)).toEqual(['brand']);
        expect(leavePage()).toBe(false);
        await rail('Playground');
        expect($('.deck-drafts').textContent).toBe('{}');
    });
});

describe('Styles', () => {
    it('opens with what was saved last, so the next save keeps it', async () => {
        await load();
        await rail('Styles');
        await click(button('Make it red'));
        await click(button('Save styles'));
        await rail('Facets');
        await rail('Styles');
        expect($('.styles-primary').textContent).toBe('#ff0000');

        await click(button('Type CSS'));
        await click(button('Save styles'));
        expect(server.sent('PUT tokens')[1]).toEqual({ tokens: { '--hof-primary': '#ff0000' }, custom_css: '.hof-facet { gap: 4px; }' });
    });

    it('offers the facets on the site, because the CSS works by slug', async () => {
        await load();
        await rail('Facets');
        await press('Duplicate', 'color'); // not saved
        await openFacet('brand');
        await type(slug(), 'brand_x'); // not saved
        await rail('Styles');

        expect($('.styles-facets').textContent).toBe('brand,color');
    });

    it('keeps its draft when you open another screen, and warns before you leave the page', async () => {
        await load();
        await rail('Styles');
        await click(button('Type CSS'));
        await rail('Facets');
        expect(leavePage()).toBe(true);

        await rail('Styles');
        expect($('.styles-css').textContent).toBe('.hof-facet { gap: 4px; }');
    });
});

describe('SEO', () => {
    const threshold = () => $('#hof-seo-threshold');
    const typeThreshold = async (text) => {
        await rail('SEO');
        threshold().focus();
        await type(threshold(), text);
    };
    const saveAgain = async () => {
        server.session = 'c0ffee1234';
        await click(button('Try again'));
    };

    it('keeps a change it could not save when you open another screen, and warns before you leave the page', async () => {
        await load();
        await typeThreshold('5');
        server.session = '';
        await act(async () => threshold().blur());
        expect(button('Try again')).toBeTruthy();

        await rail('Facets');
        expect(leavePage()).toBe(true);
        await rail('SEO');
        expect(threshold().value).toBe('5');

        await saveAgain();
        expect(server.seo.settings.noindex_threshold).toBe(5);
        expect(leavePage()).toBe(false);
    });

    it('keeps what you typed when the Back button takes you away and it cannot be saved', async () => {
        await load();
        await typeThreshold('5');
        server.session = '';
        await goBack();
        expect($('.hof-dash')).not.toBeNull();
        expect(leavePage()).toBe(true);

        await rail('SEO');
        expect(threshold().value).toBe('5');
        expect($('[role="alert"]').textContent).toContain('Your WordPress session has expired.');
        await saveAgain();
        expect(server.seo.settings.noindex_threshold).toBe(5);
    });

    it('says that a change was refused, also when you had left the screen by then', async () => {
        await load();
        await typeThreshold('5');
        server.answer['POST seo-settings'] = () => [500, { message: 'The database refused it.' }];
        await goBack();
        await rail('SEO');

        expect($('[role="alert"]').textContent).toBe('Could not save: The database refused it.');
        expect(threshold().value).toBe('2');
    });

    it('starts over when it opens again and everything is saved', async () => {
        await load();
        await typeThreshold('5');
        await act(async () => threshold().blur());
        expect($('.hof-notice').textContent).toBe('Saved.');

        server.seo = { ...server.seo, settings: { ...server.seo.settings, noindex_threshold: 3 } }; // in another tab
        await rail('Facets');
        await rail('SEO');
        expect($('.hof-notice')).toBeNull();
        expect(threshold().value).toBe('3');
    });
});

describe('index status', () => {
    const status = () => $('.hof-topbar .hof-pill').textContent.replace(/\?$/, '');

    it('asks for a reindex because the server says so, also after a reload', async () => {
        server.stats.stale = true;
        await load();
        await rail('Facets');

        expect($('.hof-banner').textContent).toContain('Reindex now');
        expect(status()).toBe('Needs a reindex');
        expect($('.hof-rail-foot').textContent).toContain('Needs a reindex');
        expect($('.hof-topbar .hof-pill-good')).toBeNull();
    });

    it('leaves you alone after Later, until the next save', async () => {
        server.stats.stale = true;
        await load();
        await rail('Facets');
        await click(button('Later'));
        expect($('.hof-banner')).toBeNull();
        await rail('Dashboard');
        await rail('Facets');
        expect($('.hof-banner')).toBeNull();

        await openFacet('brand');
        await type(name(), 'Maker');
        await click(button('Save changes'));
        expect($('.hof-banner')).not.toBeNull();
    });

    it('asks again whenever a screen that shows the numbers opens', async () => {
        await load();
        for (const screen of ['Facets', 'Indexer', 'Dashboard']) {
            const asked = server.sent('GET indexer/stats').length;
            await rail(screen);
            expect(server.sent('GET indexer/stats').length, screen).toBe(asked + 1);
        }
    });

    it('lists what the site has on the Indexer, not what you are working on', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Facets');
        await press('Delete', 'brand');
        await rail('Indexer');

        expect($$('.hof-indexer tbody tr').map((r) => r.firstChild.textContent)).toEqual(['Brand', 'Color']);
    });

    it('drops the banner once a rebuild runs', async () => {
        server.stats.stale = true;
        await load();
        await rail('Facets');
        await click(button('Reindex now'));

        expect(server.sent('POST reindex')).toHaveLength(1);
        expect($('.hof-banner')).toBeNull();
        expect($('.hof-notice')).toBeNull(); // nothing is done yet
        expect(status()).toBe('Indexing 5%');
    });

    it('shows that a reindex runs while you wait, and says what it did like the Indexer', async () => {
        server.stats.stale = true;
        await load();
        await rail('Facets');
        const slow = gate(() => {
            server.stats.stale = false;
            return [200, { mode: 'sync', indexed: 12, elapsed: 0.1 }];
        });
        server.answer['POST reindex'] = slow.answer;
        const reindex = button('Reindex now');
        const turns = () => reindex.querySelector('svg').classList.contains('hof-spin');
        expect(turns()).toBe(false);
        await click(reindex);
        expect([reindex.textContent, isOff(reindex), turns()]).toEqual(['Reindexing…', true, true]);

        await act(async () => slow.open());
        expect($('.hof-banner')).toBeNull();
        expect($('.hof-notice[role="status"]').textContent).toBe('Reindexed 12 items in 0.1 s.');
    });

    it('leaves the reason of a failed save on the screen when a reindex is done', async () => {
        server.stats.stale = true;
        await load();
        await rail('Facets');
        const slow = gate(() => [200, { mode: 'sync', indexed: 12, elapsed: 0.1 }]);
        server.answer['POST reindex'] = slow.answer;
        await click(button('Reindex now'));
        await openFacet('brand');
        await type(name(), 'Maker');
        server.answer['PUT facets'] = () => [500, { message: 'The database refused it.' }];
        await click(button('Save changes'));
        await act(async () => slow.open());

        expect($('.hof-notice').textContent).toBe('Could not save: The database refused it.');
    });

    it('says why a reindex could not start, and lets you press again', async () => {
        server.stats.stale = true;
        server.answer['POST reindex'] = () => [500, { message: 'The database refused it.' }];
        await load();
        await rail('Facets');
        await click(button('Reindex now'));

        expect($('[role="alert"]').textContent).toBe('Could not start the reindex: The database refused it.');
        expect(isOff(button('Reindex now'))).toBe(false);
    });

    it('asks again after one failed answer while a rebuild runs', async () => {
        vi.useFakeTimers();
        server.stats.background = { running: true, percent: 40 };
        await load();
        const tick = () => act(async () => { await vi.advanceTimersByTimeAsync(4000); });
        const asked = () => server.sent('GET indexer/stats').length;

        server.answer['GET indexer/stats'] = () => [502, { message: 'Bad gateway' }];
        await tick();
        const failed = asked();
        delete server.answer['GET indexer/stats'];
        server.stats.background = { running: false, percent: 100 };
        await tick();

        expect(asked()).toBeGreaterThan(failed);
        expect(status()).toBe('Index up to date');
    });

    it('says that the status could not be loaded, and lets you try again', async () => {
        server.session = '';
        await load();
        await rail('Facets');

        expect(status()).toBe('Could not load the index status');
        expect($('[role="alert"]').textContent)
            .toContain('Could not load the index status: Your WordPress session has expired. Log in again in another tab');

        server.session = 'c0ffee1234';
        await click(button('Try again'));
        expect($('[role="alert"]')).toBeNull();
        expect(status()).toBe('Index up to date');
    });

    it('offers that on every screen with numbers from the index, because it stops asking by itself', async () => {
        server.session = '';
        await load();
        for (const screen of ['Dashboard', 'Facets', 'Indexer']) {
            await rail(screen);
            const asked = server.sent('GET indexer/stats').length;
            await click(button('Try again'));
            expect(server.sent('GET indexer/stats').length, screen).toBe(asked + 1);
            expect($$('[role="alert"]'), screen).toHaveLength(1);
        }
    });
});

describe('a post type that is switched off', () => {
    const open = (over = {}) => load({
        postTypes: { product: 'Products', post: 'Posts', page: 'Pages' },
        availableDisplays: ['checkbox', 'search'],
        ...over,
    });
    const BANNER = 'Products is off in Settings, so 2 facets have no values.';
    const banner = () => $('.hof-banner > span')?.textContent;
    const switchOff = () => {
        server.answer['GET indexer/stats'] = () => [200, {
            ...server.stats,
            post_types: [{ slug: 'post', label: 'Posts', items: 4, custom: false }],
            facets: Object.fromEntries(server.facets.map((f) => [f.name, f.display === 'search'
                ? { values: 4, rows: 4, objects: 4, post_type: '', status: 'indexed' }
                : { values: 0, rows: 0, objects: 0, post_type: 'product', status: 'empty' }])),
        }];
    };

    beforeEach(() => {
        server = fakeServer([
            facet('brand'),
            facet('color'),
            facet('q', { display: 'search', kind: 'field', source: 'post_title', post_type: undefined }),
        ]);
    });

    it('is why its facets have no values, on every screen that lists them, with the way to the switch', async () => {
        switchOff();
        await open();
        const pills = (list) => $$(`${list} .hof-pill`).map((p) => p.textContent);

        expect(banner()).toBe(BANNER);
        expect(pills('.hof-dash-facets')).toEqual(['Post type off', 'Post type off', 'Indexed']);

        await rail('Indexer');
        expect(banner()).toBe(BANNER);
        expect(pills('.hof-indexer tbody')).toEqual(['Post type off', 'Post type off', 'Indexed']);
        expect($$('.hof-indexer tbody tr').map((r) => r.children[1].textContent)).toEqual(['Products', 'Products', 'All']);

        await rail('Facets');
        expect(banner()).toBe(BANNER);
        expect(pills('.hof-facets-list tbody')).toEqual(['Indexed', 'Post type off', 'Post type off']);
        expect($$('.hof-table-group-name').map((g) => g.textContent)).toEqual(['Everywhere', 'Products']);

        await click(button('Open Settings'));
        expect($('.hof-view-title').textContent).toBe('Settings');
    });

    it('leaves nothing to preview in the editor', async () => {
        switchOff();
        await open();
        await rail('Facets');
        await openFacet('brand');

        expect(banner()).toBe('Products is off in Settings, so this facet has no values.');
        expect($('.hof-lp').textContent).toBe('PreviewProducts is off, so shoppers see no values here.');
        expect(server.sent('POST facets/preview')).toEqual([]);
        expect([...$('.hof-seg').children].map((b) => b.textContent)).toEqual(['Products', 'Posts']);
    });

    it('is not live on the Dashboard while nothing else has values', async () => {
        const telemetry = { loops: { count: 1, total_hits: 9 }, facets: { usage: [{ facet: 'q', count: 9 }], zero_results: [] } };
        switchOff();
        await open({ telemetry });
        expect($('.hof-eyebrow').textContent).toBe('Live'); // the search still works
        expect($('.hof-analytics-dead')).toBeNull(); // and the others can't be used
        await unload();

        server.facets.pop();
        await open({ telemetry });
        expect($('.hof-dash-headline').textContent).toBe('Your facets have nothing to show.');
    });

    it('leaves a search nothing to find either, once every type is off', async () => {
        const telemetry = { loops: { count: 1, total_hits: 9 } };
        server.facets.splice(0, 2);
        await open({ telemetry });
        expect($('.hof-eyebrow').textContent).toBe('Live');
        await unload();

        server.answer['GET indexer/stats'] = () => [200, { ...server.stats, post_types: [] }];
        await open({ telemetry });
        expect($('.hof-dash-headline').textContent).toBe('Your facets have nothing to show.');
    });

    it('is not blamed when the type itself is gone, because Settings has no switch for it', async () => {
        switchOff();
        await open({ postTypes: { post: 'Posts' } });

        expect(banner()).toBeUndefined();
        expect($$('.hof-dash-facets .hof-pill').map((p) => p.textContent)).toEqual(['No values', 'No values', 'Indexed']);
    });

    it('says how many facets stop working before it is switched off', async () => {
        server.answer['GET post-types'] = () => [200, { post_types: [{ slug: 'product', label: 'Products', items: 12, indexed: true }] }];
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await open();
        await rail('Settings');
        await click($('[aria-label="Index products"]'));

        // No other type is on, so the search has nothing left to find either.
        expect(ask).toHaveBeenCalledWith('Turn Products off? 3 facets on your site stop working until you turn it on again.');
        expect(server.requests.filter((r) => r.route.endsWith('post-types'))).toHaveLength(1);
    });
});

describe('Facets screen', () => {
    it('drops a new facet nobody filled in, however you leave it', async () => {
        await load();
        await rail('Facets');
        for (const leave of [closeFacet, () => rail('Styles'), goBack]) {
            await click(button('New facet'));
            expect(name().value).toBe('');
            expect(leavePage(), 'nothing to lose yet').toBe(false);
            await leave();
            await rail('Facets');
            expect(rows()).toEqual(['brand', 'color']);
        }
    });

    it('drops a notice when you move on, but keeps one that came while you were away', async () => {
        await load();
        await rail('Facets');
        await click(button('WooCommerce facets'));
        await openFacet('brand');
        expect($('.hof-notice')).toBeNull();

        await type(name(), 'Maker');
        const slow = gate(() => [500, { message: 'The database refused it.' }]);
        server.answer['PUT facets'] = slow.answer;
        await click(button('Save changes'));
        await rail('Styles');
        await act(async () => slow.open());
        await rail('Facets');
        expect($('[role="alert"]').textContent).toBe('Could not save: The database refused it.');
    });

    it('adds each suggestion once, however often you press the button', async () => {
        await load();
        await rail('Facets');
        await click(button('WooCommerce facets'));
        expect($('.hof-notice[role="status"]').textContent).toContain('Added 2 WooCommerce facets');

        await click(button('WooCommerce facets'));
        expect(rows().sort()).toEqual(['brand', 'color', 'rating', 'size']);
        expect($('.hof-notice[role="status"]').textContent).toContain('Nothing new to add');
    });

    it('says that it is adding, and asks the server once for two quick presses', async () => {
        const suggested = { facets: [{ name: 'size', label: 'Size', kind: 'taxonomy', source: 'pa_size', display: 'checkbox', settings: {} }], available: true };
        await load();
        const slow = gate(() => [200, suggested]);
        server.answer['GET integrations/woocommerce/suggest'] = slow.answer;
        await rail('Facets');
        const asked = server.sent('GET integrations/woocommerce/suggest').length;
        const add = button('WooCommerce facets');
        await click(add);
        expect(add.textContent).toBe('Adding…');
        expect(add.getAttribute('aria-disabled')).toBe('true');
        await click(add);
        await act(async () => slow.open());

        expect(server.sent('GET integrations/woocommerce/suggest').length).toBe(asked + 1);
        expect(add.textContent).toBe('WooCommerce facets');
        expect(rows().sort()).toEqual(['brand', 'color', 'size']);
    });

    it('shows the real reason when suggestions cannot be loaded', async () => {
        const alert = vi.fn();
        vi.stubGlobal('alert', alert);
        await load();
        server.answer['GET integrations/woocommerce/suggest'] = () => [403, { message: 'Sorry, you are not allowed to do that.' }];
        await rail('Facets');
        await click(button('WooCommerce facets'));

        const says = () => $('[role="alert"]').textContent;
        expect(says()).toBe('Could not get suggestions from WooCommerce: Sorry, you are not allowed to do that.');

        server.answer['GET integrations/woocommerce/suggest'] = () => [200, { available: false, reason: 'It is not active.', facets: [] }];
        await click(button('WooCommerce facets'));
        expect(says()).toBe('Could not get suggestions from WooCommerce: It is not active.');
        expect(alert).not.toHaveBeenCalled();
        vi.unstubAllGlobals();
    });

    it('Fix issues opens the first facet with a problem', async () => {
        server = fakeServer([facet('brand'), facet('color', { source: '' })]);
        await load();
        await rail('Facets');
        await openFacet('brand');
        await type(name(), 'Maker');
        await click(button('Fix 1 issue'));

        expect(name().value).toBe('Color');
        expect(document.activeElement.getAttribute('aria-invalid')).toBe('true');
    });

    it('says what deleting does before it does it', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await load();
        await rail('Facets');
        await press('Delete', 'brand');

        expect(confirm.mock.calls[0][0]).toBe('Delete "Brand"? It leaves the pages it is on once you save.');
        expect(rows()).toEqual(['brand', 'color']);

        await press('Duplicate', 'brand'); // Duplicate, not saved
        await press('Delete', 'brand-copy');
        expect(confirm.mock.calls[1][0]).toBe('Delete "Brand (copy)"? It isn\'t on your site yet.');
    });

    it('moves focus to the name on opening, and back to the row on closing', async () => {
        server = fakeServer([facet('note', { post_type: 'post' }), facet('brand'), facet('color')]);
        await load();
        await rail('Facets');
        expect(rows()).toEqual(['brand', 'color', 'note']); // shown by post type, not in list order

        await openFacet('color');
        expect(document.activeElement).toBe(name());

        await closeFacet();
        expect(document.activeElement).toBe(row('color').querySelector('.hof-row-open'));

        await click(button('New facet'));
        expect(document.activeElement).toBe(name());
        await closeFacet();
        expect(document.activeElement).toBe(button('New facet'));
    });

    it('keeps focus in the list after a delete', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load();
        await rail('Facets');
        await press('Delete', 'brand');
        expect(document.activeElement).toBe(row('color').querySelector('.hof-row-open'));

        await press('Delete', 'color');
        expect(document.activeElement).toBe(button('New facet'));
    });

    it('goes on with the row that follows on the screen after a delete, not in the saved order', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        server = fakeServer([facet('note', { post_type: 'post' }), facet('brand'), facet('find', { display: 'search', source: 'post_title', kind: 'field' }), facet('color')]);
        await load();
        await rail('Facets');
        expect(rows()).toEqual(['find', 'brand', 'color', 'note']);

        const focused = () => document.activeElement.querySelector('.hof-row-slug')?.textContent;
        await press('Delete', 'find');
        expect(focused()).toBe('brand');
        await press('Delete', 'note');
        expect(focused(), 'the last row: the one above it').toBe('color');

        await openFacet('brand');
        await click(button('Delete facet'));
        expect(focused(), 'also when it is deleted in the editor').toBe('color');
    });
});

describe('addresses', () => {
    it('names the screen and the open facet', async () => {
        await load();
        expect(window.location.hash).toBe('#dashboard');
        await rail('Facets');
        expect(window.location.hash).toBe('#facets');
        await openFacet('color');
        expect(window.location.hash).toBe('#facets/color');
        await closeFacet();
        expect(window.location.hash).toBe('#facets');
    });

    it('stays on the same screen after a refresh', async () => {
        await load();
        await rail('Indexer');
        await unload();
        await load();

        expect($('.hof-indexer')).not.toBeNull();
    });

    // Opens the editor before the index status is in, so with postTypes={null}.
    it('stays on the same facet after a refresh', async () => {
        await load();
        await rail('Facets');
        await openFacet('color');
        await unload();
        await load();

        expect(name().value).toBe('Color');
    });

    it("leaves WordPress's own links on this page alone", async () => {
        await load();
        await rail('Facets');
        await openFacet('color');
        await act(async () => {
            const moved = new Promise((r) => { window.addEventListener('hashchange', r, { once: true }); });
            window.location.hash = '#wpbody-content'; // "Skip to main content"
            await moved;
        });

        expect(name().value).toBe('Color');
        expect(window.location.hash, 'so a refresh still stays put').toBe('#facets/color');
    });

    it("lets the browser's Back button close the facet, then leave the screen", async () => {
        await load();
        await rail('Facets');
        await openFacet('color');
        await goBack();
        expect(name()).toBeNull();
        expect(rows()).toEqual(['brand', 'color']);
        expect(document.activeElement).toBe(row('color').querySelector('.hof-row-open'));

        await goBack();
        expect($('.hof-dash')).not.toBeNull();
    });

    it('opens the Dashboard for an address it does not know, or a screen this site does not have', async () => {
        for (const [hash, over] of [['#nope', {}], ['#license', { proActive: false }], ['#blueprint', { availableDisplays: ['checkbox'] }], ['#%', {}]]) {
            window.history.replaceState(null, '', hash);
            await load(over);
            expect($('.hof-dash'), hash).not.toBeNull();
            await unload();
        }
    });

    it('opens the list for a facet it does not know', async () => {
        window.history.replaceState(null, '', '#facets/gone');
        await load();

        expect(rows()).toEqual(['brand', 'color']);
        expect(window.location.hash).toBe('#facets');
    });

    it('follows the slug while you type, without filling the history', async () => {
        await load();
        await rail('Facets');
        await click(button('New facet'));
        const steps = window.history.length;
        await type(name(), 'Size');
        await type(name(), 'Sizes');

        expect(window.location.hash).toBe('#facets/sizes');
        expect(window.history.length).toBe(steps);
    });

    it('scrolls to the top when the screen changes, not when it loads', async () => {
        await load();
        expect(window.scrollTo).not.toHaveBeenCalled();

        await rail('Facets');
        expect(window.scrollTo).toHaveBeenLastCalledWith(0, 0);
        await openFacet('brand');
        expect(window.scrollTo).toHaveBeenCalledTimes(2);
    });

    it('never drops focus on the page body when the button you pressed is gone', async () => {
        await load();
        button('Manage').focus();
        await click(button('Manage'));

        expect(document.activeElement).toBe($('.hof-view'));
    });

    it('comes back to the facet you left open, and to the list on the second press', async () => {
        await load();
        await rail('Facets');
        await openFacet('color');
        await rail('Styles');
        await rail('Facets');
        expect(name().value).toBe('Color');

        await rail('Facets');
        expect(name()).toBeNull();
    });
});

describe('Dashboard', () => {
    it('counts from the server and shows where each facet stands', async () => {
        server.stats.totals.products = 14;
        await load();
        const stat = (label) => $$('.hof-stat').find((s) => s.textContent.startsWith(label)).textContent;

        expect(stat('Products indexed')).toBe('Products indexed14');
        expect($$('.hof-dash-facet .hof-pill').map((p) => p.textContent)).toEqual(['Indexed', 'Indexed']);
    });

    it('shows the numbers of now after Reset counters, not those of the page load', async () => {
        const busy = { resolver: { avg_ms: 12.5 }, loops: { count: 1, total_hits: 7, signatures: [{ signature: 'archive:product', type: 'archive', post_type: 'product', count: 7, last: 1 }] } };
        const none = { resolver: { avg_ms: null }, loops: { count: 0, total_hits: 0, signatures: [] } };
        server.answer['GET telemetry'] = () => [200, busy];
        server.answer['DELETE telemetry'] = () => [200, none];
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await load({ telemetry: busy });
        expect($('.hof-dash').textContent).toContain('12.5');
        expect($('.hof-rail-foot').textContent).toContain('12.5');

        await rail('Query loops');
        await click(button('Reset counters'));
        await rail('Dashboard');
        expect($('.hof-dash').textContent).not.toContain('12.5');
        expect($('.hof-rail-foot').textContent).not.toContain('12.5');
    });

    it('calls your own post type the same on Query loops as everywhere else', async () => {
        server.stats.post_types.push({ slug: 'guide', label: 'Trail guides', items: 4, custom: true });
        server.answer['GET telemetry'] = () => [200, { loops: { count: 1, total_hits: 2, signatures: [{ signature: 'archive:guide', type: 'archive', post_type: 'guide', count: 2, last: 1 }] } }];
        await load();
        await rail('Query loops');

        expect($('.hof-loops .hof-row-name').textContent).toBe('Trail guides');
    });

    it('says on every list of facets that a Swipe deck needs Pro while Pro is off', async () => {
        server = fakeServer([facet('brand'), facet('deck', { display: 'swiper' })]);
        await load({ proActive: false, availableDisplays: ['checkbox'] });
        const pills = (list) => $$(`${list} .hof-pill`).map((p) => p.textContent);

        expect(pills('.hof-dash-facets')).toEqual(['Indexed', 'Needs Pro']);
        await rail('Facets');
        expect(pills('.hof-facets-list tbody')).toEqual(['Indexed', 'Needs Pro']);
        await rail('Indexer');
        expect(pills('.hof-indexer tbody')).toEqual(['Indexed', 'Needs Pro']);
    });

    it('offers the Playground only on a site that has that screen', async () => {
        await load();
        expect(button('Open Playground')).toBeTruthy();
        await unload();

        await load({ availableDisplays: ['checkbox'] });
        expect(button('Open Playground')).toBeUndefined();
        expect($$('.hof-rail-item').map((b) => b.textContent)).not.toContain('Playground');
    });
});
