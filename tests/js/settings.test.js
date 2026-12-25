import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';

vi.mock('../../admin/src/api.js', () => ({
    getPostTypes: vi.fn(),
    savePostTypes: vi.fn(),
    request: vi.fn(), // the Ask tab: GET and POST /ai-settings
}));

import { getPostTypes, request, savePostTypes } from '../../admin/src/api.js';
import Settings from '../../admin/src/components/Settings.jsx';
import AiSettings, { PROVIDERS } from '../../admin/src/components/AiSettings.jsx';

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

const ROWS = [
    { slug: 'product', label: 'Products', items: 1200, indexed: true, custom: false, woocommerce: true },
    { slug: 'guide', label: 'Trail guides', items: 84, indexed: true, custom: true, woocommerce: false },
    { slug: 'post', label: 'Posts', items: 312, indexed: true, custom: false, woocommerce: false },
    { slug: 'page', label: 'Pages', items: 14, indexed: false, custom: false, woocommerce: false },
    { slug: 'dealer', label: 'Dealers', items: 0, indexed: false, custom: true, woocommerce: false },
];

const bootstrap = (over = {}) => ({
    proActive: true, restUrl: '/r/', nonce: 'x',
    woocommerceActive: true, acfActive: true, metaboxActive: false, podsActive: false, ...over,
});

const tab = (label) => [...host.querySelectorAll('[role="tab"]')].find((t) => t.textContent === label);
const panel = () => host.querySelector('[role="tabpanel"]');
const flush = () => act(async () => {});
const button = (text) => [...host.querySelectorAll('button')].find((b) => b.textContent === text);
const alert = () => host.querySelector('[role="alert"]');
const status = () => host.querySelector('[role="status"]');

beforeEach(() => {
    getPostTypes.mockReset();
    savePostTypes.mockReset();
    request.mockReset();
    getPostTypes.mockResolvedValue({ post_types: ROWS, managed_by_filter: false });
    request.mockResolvedValue({ configured: false, fingerprint: '', model: '' });
});

describe('Settings tabs', () => {
    it('has the title, lede and three tabs: Post types, Sources, Ask', async () => {
        await mount(createElement(Settings, { bootstrap: bootstrap() }));

        expect(host.querySelector('.hof-view-title').textContent).toBe('Settings');
        expect(host.querySelector('.hof-lede').textContent).toContain('Nothing here is needed to make your first facet.');
        expect([...host.querySelectorAll('[role="tab"]')].map((t) => t.textContent)).toEqual(['Post types', 'Sources', 'Ask']);
    });

    it('is a proper tablist with one selected, focusable tab', async () => {
        await mount(createElement(Settings, { bootstrap: bootstrap() }));
        const tabs = [...host.querySelectorAll('[role="tab"]')];

        expect(host.querySelector('[role="tablist"]').getAttribute('aria-label')).toBe('Settings');
        expect(tabs.map((t) => t.getAttribute('aria-selected'))).toEqual(['true', 'false', 'false']);
        expect(tabs.map((t) => t.tabIndex)).toEqual([0, -1, -1]);
        expect(panel().getAttribute('aria-labelledby')).toBe(tabs[0].id);
        expect(tabs[0].getAttribute('aria-controls')).toBe(panel().id);
    });

    it.each([true, false])('opens on Post types, not on Ask (Pro active: %s)', async (proActive) => {
        await mount(createElement(Settings, { bootstrap: bootstrap({ proActive }) }));

        expect(tab('Post types').getAttribute('aria-selected')).toBe('true');
        expect(panel().textContent).toContain('Products');
        expect(request).not.toHaveBeenCalled();
    });

    it('switches panels on click', async () => {
        await mount(createElement(Settings, { bootstrap: bootstrap() }));

        await act(async () => tab('Sources').click());
        expect(tab('Sources').getAttribute('aria-selected')).toBe('true');
        expect(panel().textContent).toContain('WooCommerce');

        await act(async () => tab('Ask').click());
        expect(panel().textContent).toContain('API key');
    });

    it('moves between tabs with the arrow keys, wrapping', async () => {
        await mount(createElement(Settings, { bootstrap: bootstrap() }));
        tab('Post types').focus();
        const key = (k) => act(async () => { document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true })); });

        await key('ArrowRight');
        expect(tab('Sources').getAttribute('aria-selected')).toBe('true');
        expect(document.activeElement).toBe(tab('Sources'));

        await key('End');
        expect(tab('Ask').getAttribute('aria-selected')).toBe('true');
        await key('ArrowRight');
        expect(tab('Post types').getAttribute('aria-selected')).toBe('true');
        await key('ArrowLeft');
        expect(tab('Ask').getAttribute('aria-selected')).toBe('true');
        await key('Home');
        expect(tab('Post types').getAttribute('aria-selected')).toBe('true');
    });

    it('marks Ask as Pro without the add-on, and says what it does and where to get it', async () => {
        await mount(createElement(Settings, { bootstrap: bootstrap({ proActive: false }) }));
        await act(async () => tab('Ask (Pro)').click());

        expect(panel().textContent).toContain('Ask is part of Pro.');
        expect(panel().textContent).toContain('shoppers type what they want');
        expect(panel().querySelector('a[href="https://hookedonfacets.com/#pricing"]').textContent).toBe('See Pro on hookedonfacets.com');
        expect(host.querySelector('#hof-ai-provider')).toBeNull();
        expect(request).not.toHaveBeenCalled();
    });
});

describe('Sources tab', () => {
    it('shows each source as Connected or Off', async () => {
        await mount(createElement(Settings, { bootstrap: bootstrap() }));
        await act(async () => tab('Sources').click());
        const rows = [...host.querySelectorAll('.hof-setting-row')].map((r) => r.textContent);

        expect(rows).toEqual([
            'WooCommerceCategories, attributes, price, stockConnected',
            'ACFAdvanced Custom FieldsConnected',
            'Meta BoxNot installed or not activeOff',
            'PodsNot installed or not activeOff',
        ]);
        expect(host.querySelectorAll('.hof-pill-good')).toHaveLength(2);
    });
});

describe('Post types tab', () => {
    const open = async (props = {}) => {
        await mount(createElement(Settings, { bootstrap: bootstrap(), ...props }));
        await flush();
    };
    const row = (label) => [...host.querySelectorAll('.hof-setting-row')].find((r) => r.textContent.startsWith(label));
    const sw = (label) => row(label).querySelector('[role="switch"]');

    it('lists every post type with its count and description', async () => {
        await open();

        expect([...host.querySelectorAll('.hof-setting-row')].map((r) => r.querySelector('span').textContent)).toEqual([
            'Products1,200 items · WooCommerce',
            'Trail guides84 items · custom post type',
            'Posts312 items',
            'Pages14 items',
            'Dealers0 items · custom post type',
        ]);
    });

    it('shows the index toggle state for each', async () => {
        await open();

        expect(['Products', 'Trail guides', 'Posts', 'Pages', 'Dealers'].map((l) => sw(l).getAttribute('aria-checked')))
            .toEqual(['true', 'true', 'true', 'false', 'false']);
        expect(sw('Products').getAttribute('aria-label')).toBe('Index products');
    });

    it('turning one on sends the full list and says it is indexing in the background', async () => {
        savePostTypes.mockResolvedValue({
            post_types: ROWS.map((r) => (r.slug === 'dealer' ? { ...r, indexed: true } : r)), managed_by_filter: false, queued: 'background', added: ['dealer'], removed: [],
        });
        const onPostTypesChanged = vi.fn();
        await open({ onPostTypesChanged });

        await act(async () => sw('Dealers').click());

        expect(savePostTypes).toHaveBeenCalledWith(['product', 'guide', 'post', 'dealer']);
        expect(host.querySelector('[role="status"]').textContent).toContain('Indexing Dealers in the background.');
        expect(host.querySelector('[role="status"]').textContent).toContain('under Applies to');
        expect(sw('Dealers').getAttribute('aria-checked')).toBe('true');
        expect(onPostTypesChanged).toHaveBeenCalled();
    });

    it('turning one off sends the list without it', async () => {
        savePostTypes.mockResolvedValue({
            post_types: ROWS.map((r) => (r.slug === 'post' ? { ...r, indexed: false } : r)), managed_by_filter: false, queued: 'none', added: [], removed: ['post'],
        });
        await open();

        await act(async () => sw('Posts').click());

        expect(savePostTypes).toHaveBeenCalledWith(['product', 'guide']);
        expect(host.querySelector('[role="status"]').textContent).toContain('Posts is off and removed from the index.');
    });

    it('asks before it turns one off that facets on your site use, and does nothing after a no', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const saved = [
            { name: 'trail', display: 'checkbox', kind: 'taxonomy', source: 'trail', post_type: 'guide' },
            { name: 'level', display: 'radio', kind: 'meta', source: 'level' }, // an older facet: only the index knows its type
            { name: 'q', display: 'search', kind: 'field', source: 'post_title' },
            { name: 'pages', display: 'pagination', kind: 'view', source: '', post_type: 'guide' },
        ];
        const stats = { post_types: [], facets: { level: { post_type: 'guide' } } };
        await open({ saved, stats });
        await act(async () => sw('Trail guides').click());

        expect(ask).toHaveBeenLastCalledWith('Turn Trail guides off? 2 facets on your site stop working until you turn it on again.');
        expect(savePostTypes).not.toHaveBeenCalled();
        expect(sw('Trail guides').getAttribute('aria-checked')).toBe('true');
    });

    it('turns it off after a yes, and asks nothing when no facet is lost', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(true);
        savePostTypes.mockResolvedValue({ post_types: ROWS });
        await open({ saved: [{ name: 'trail', display: 'checkbox', kind: 'taxonomy', source: 'trail', post_type: 'guide' }] });

        await act(async () => sw('Trail guides').click());
        expect(ask).toHaveBeenLastCalledWith('Turn Trail guides off? 1 facet on your site stops working until you turn it on again.');
        expect(savePostTypes).toHaveBeenLastCalledWith(['product', 'post']);

        await act(async () => sw('Posts').click()); // no facet reads it
        await act(async () => sw('Pages').click()); // turning on takes nothing away
        expect(savePostTypes).toHaveBeenCalledTimes(3);
        expect(ask).toHaveBeenCalledTimes(1);
    });

    it('points at the Indexer when no scheduler is available', async () => {
        savePostTypes.mockResolvedValue({ post_types: ROWS, managed_by_filter: false, queued: 'manual', added: ['dealer'], removed: [] });
        await open();

        await act(async () => sw('Dealers').click());

        expect(host.querySelector('[role="status"]').textContent).toContain('run a reindex from the Indexer');
    });

    it('shows the reason and leaves the toggle alone when the server refuses', async () => {
        savePostTypes.mockRejectedValue(new Error('A rebuild is already running. Try again when it finishes.'));
        await open();

        await act(async () => sw('Dealers').click());

        expect(host.querySelector('[role="alert"]').textContent).toContain('A rebuild is already running');
        expect(sw('Dealers').getAttribute('aria-checked')).toBe('false');
    });

    it('keeps the focus on the switch while saving, says so, and saves one change at a time', async () => {
        let resolve;
        savePostTypes.mockImplementation(() => new Promise((r) => { resolve = r; }));
        await open();

        sw('Dealers').focus();
        await act(async () => sw('Dealers').click());
        await act(async () => sw('Pages').click());
        expect(savePostTypes).toHaveBeenCalledTimes(1);
        expect(status().textContent).toBe('Saving…');
        expect([...host.querySelectorAll('[role="switch"]')].some((s) => s.disabled)).toBe(false);
        expect(document.activeElement).toBe(sw('Dealers'));

        await act(async () => resolve({ post_types: ROWS, managed_by_filter: false, queued: 'none', added: [], removed: [] }));
        expect(status().textContent).not.toBe('Saving…');
        expect(document.activeElement).toBe(sw('Dealers'));
    });

    it('moves the switch at once, and back when the server refuses', async () => {
        let refuse;
        savePostTypes.mockImplementation(() => new Promise((_, reject) => { refuse = reject; }));
        await open();
        const on = () => [...host.querySelectorAll('[role="switch"]')].map((s) => s.getAttribute('aria-checked'));

        await act(async () => sw('Dealers').click());
        expect(on()).toEqual(['true', 'true', 'true', 'false', 'true']);

        await act(async () => refuse(new Error('A rebuild is already running.')));
        expect(on()).toEqual(['true', 'true', 'true', 'false', 'false']);
    });

    it('explains what turning one on does', async () => {
        await open();

        expect(host.textContent).toContain('Turning a post type on indexes it in the background and makes it available under Applies to in the facet editor.');
    });

    it('says when a developer filter is changing the list', async () => {
        getPostTypes.mockResolvedValue({ post_types: ROWS, managed_by_filter: true });
        await open();

        expect(host.querySelector('[role="note"]').textContent).toContain('hof_indexed_post_types');
    });

    it('shows why loading failed, and Try again loads the list without losing the focus', async () => {
        getPostTypes.mockRejectedValueOnce(new Error('500 nope'));
        await open();
        expect(alert().textContent).toContain('500 nope');
        expect(host.querySelector('[role="switch"]')).toBeNull();

        button('Try again').focus();
        await act(async () => button('Try again').click());
        expect(alert()).toBeNull();
        expect(host.querySelectorAll('[role="switch"]')).toHaveLength(5);
        expect(panel().contains(document.activeElement)).toBe(true);
    });
});

// GET answers with `config`; POST merges what it is sent, unless `refuse` says no.
const loadAsk = async (config, refuse = null) => {
    let saved = config;
    request.mockImplementation(async (path, options) => {
        if (options?.method !== 'POST') return saved;
        if (refuse) return refuse;
        const { api_key: key, ...rest } = JSON.parse(options.body);
        saved = { ...saved, ...rest, ...(key === undefined ? {} : { configured: key !== '' }) };
        return saved;
    });
    await mount(createElement(AiSettings));
    await flush();
};
const askPosts = () => request.mock.calls.filter(([, o]) => o?.method === 'POST').map(([, o]) => JSON.parse(o.body));
const providerSelect = () => host.querySelector('#hof-ai-provider');
const keyInput = () => host.querySelector('#hof-ai-key');
const pickProvider = (id) => act(async () => {
    providerSelect().value = id;
    providerSelect().dispatchEvent(new Event('change', { bubbles: true }));
});
const typeKey = (value) => act(async () => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(keyInput(), value);
    keyInput().dispatchEvent(new Event('input', { bubbles: true }));
});

describe('Ask provider', () => {
    it('offers Anthropic (recommended), OpenAI, Google and OpenRouter', async () => {
        await loadAsk({ configured: false });

        expect([...providerSelect().options].map((o) => o.textContent.split(' · ')[0])).toEqual(['Anthropic (recommended)', 'OpenAI', 'Google', 'OpenRouter']);
        expect(PROVIDERS.map((p) => p.id)).toEqual(['anthropic', 'openai', 'google', 'openrouter']);
        expect(providerSelect().value).toBe('anthropic');
    });

    it('only lets you pick providers the installed version supports', async () => {
        await loadAsk({ configured: false });

        expect([...providerSelect().options].map((o) => o.disabled)).toEqual([false, true, true, true]);
        expect(providerSelect().options[1].textContent).toContain('not available in this version');
    });

    it('enables the providers the server reports', async () => {
        await loadAsk({ configured: false, providers: ['anthropic', 'openai'] });

        expect([...providerSelect().options].map((o) => o.disabled)).toEqual([false, false, true, true]);
    });

    it('explains the provider choice in a tooltip', async () => {
        await loadAsk({ configured: false });
        const label = host.querySelector('label[for="hof-ai-provider"]');
        const tip = label.parentElement.querySelector('.hof-tip');

        // Beside the label: inside it, the whole explanation is read out as the field's name.
        expect(label.textContent).toBe('Provider');

        expect(tip.dataset.tip).toContain('Anthropic is the default because prompt caching keeps each turn cheap');
        expect(tip.dataset.tip).not.toContain('HOF');
    });

    it('saves a provider change on its own, without touching the key', async () => {
        await loadAsk({ configured: true, fingerprint: 'sk-ant…', providers: ['anthropic', 'openai'], provider: 'anthropic' });
        await pickProvider('openai');

        expect(askPosts()).toEqual([{ provider: 'openai' }]);
        expect(providerSelect().value).toBe('openai');
        expect(status().textContent).toBe('Provider saved.');
        expect(host.textContent).toContain('sent to OpenAI'); // the privacy text follows the choice
        expect(host.textContent).not.toContain('sent to Anthropic');
    });

    it('goes back to the saved provider when saving fails, and says why', async () => {
        await loadAsk(
            { configured: true, fingerprint: 'x', providers: ['anthropic', 'openai'], provider: 'anthropic' },
            { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed', data: { status: 403 }, httpStatus: 403 },
        );
        await pickProvider('openai');

        expect(providerSelect().value).toBe('anthropic');
        expect(alert().textContent).toBe('Could not save: Cookie check failed');
    });
});

describe('Ask key', () => {
    it('sends the key with Save key, and clears it with an empty one once you agree', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await loadAsk({ configured: true, fingerprint: 'x', provider: 'anthropic' });
        await typeKey('sk-new');
        await act(async () => button('Save key').click());
        await act(async () => button('Clear key').click());
        expect(ask.mock.calls[0][0]).toContain('Ask stops answering shoppers');
        expect(askPosts()).toEqual([{ api_key: 'sk-new' }]);

        ask.mockReturnValue(true);
        let finish;
        request.mockImplementationOnce(() => new Promise((r) => { finish = r; }));
        await act(async () => button('Clear key').click());
        expect(button('Clearing…')).toBeTruthy();
        await act(async () => finish({ configured: false }));
        expect(askPosts()).toEqual([{ api_key: 'sk-new' }, { api_key: '' }]);
    });

    it('saves with Enter in the field, like the license key', async () => {
        await loadAsk({ configured: false });
        await typeKey('sk-new');
        let submit;
        host.addEventListener('submit', (e) => { submit = e; });
        await act(async () => keyInput().form.requestSubmit());

        expect(askPosts()).toEqual([{ api_key: 'sk-new' }]);
        expect(submit.defaultPrevented, 'or the browser loads the page again').toBe(true);
    });

    it('keeps the focus: on Save key while saving, on the field after Clear key', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await loadAsk({ configured: true, fingerprint: 'x', provider: 'anthropic' });
        await typeKey('sk-new');
        const save = button('Save key');
        save.focus();
        await act(async () => save.click());
        expect(document.activeElement).toBe(save);
        expect(keyInput().value).toBe('');
        expect(status().textContent).toBe('Key saved.');

        button('Clear key').focus();
        await act(async () => button('Clear key').click());
        expect(button('Clear key')).toBeUndefined();
        expect(document.activeElement).toBe(keyInput());
        expect(status().textContent).toBe('Key cleared.');
    });

    it('sends nothing for an empty key and one request for a double click', async () => {
        await loadAsk({ configured: false });
        await act(async () => button('Save key').click());
        expect(askPosts()).toEqual([]);

        await typeKey('sk-new');
        let finish;
        request.mockImplementationOnce(() => new Promise((r) => { finish = r; }));
        await act(async () => button('Save key').click());
        await act(async () => button('Saving…').click());
        await act(async () => finish({ configured: true, fingerprint: 'x' }));
        expect(askPosts()).toEqual([{ api_key: 'sk-new' }]);
    });

    it('does not ask about Clear key while a new one is being saved', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(true);
        await loadAsk({ configured: true, fingerprint: 'x', provider: 'anthropic' });
        await typeKey('sk-new');
        let finish;
        request.mockImplementationOnce(() => new Promise((r) => { finish = r; }));
        await act(async () => button('Save key').click());
        await act(async () => button('Clear key').click());
        expect(ask).not.toHaveBeenCalled();

        await act(async () => finish({ configured: true, fingerprint: 'y' }));
        expect(askPosts()).toEqual([{ api_key: 'sk-new' }]);
    });

    it('keeps the typed key when saving fails, and shows the reason Pro gives', async () => {
        await loadAsk({ configured: false }, { ok: false, error: 'That key was refused.', httpStatus: 400 });
        await typeKey('sk-new');
        await act(async () => button('Save key').click());

        expect(alert().textContent).toBe('Could not save: That key was refused.');
        expect(alert().parentElement.className, 'where it has the room every notice in a card has').toBe('hof-ai-settings-section');
        expect(keyInput().value).toBe('sk-new');
    });

    it('says what a missing key means for shoppers, without error codes', async () => {
        await loadAsk({ configured: false });

        expect(host.textContent).toContain('No key saved yet.');
        expect(host.textContent).not.toContain('no_api_key');
    });
});

describe('Ask: loading', () => {
    it.each([
        ['the session has expired', new Error('403 Cookie check failed')],
        ['the site cannot be reached', new TypeError('Failed to fetch')],
    ])('shows the reason instead of "no key" when %s', async (_, error) => {
        request.mockRejectedValue(error);
        await mount(createElement(AiSettings));

        expect(alert().textContent).toContain(error.message);
        expect(host.textContent).not.toMatch(/No key|Loading/);
        expect(keyInput()).toBeNull();
    });

    it('says what Ask is all the time, also while loading and when that fails', async () => {
        const lede = () => host.querySelector('.hof-lede')?.textContent;
        let answer;
        request.mockImplementationOnce(() => new Promise((_, reject) => { answer = reject; }));
        await mount(createElement(AiSettings));
        expect(host.textContent).toContain('Loading…');
        expect(lede()).toContain('The Ask facet lets shoppers type what they want');

        await act(async () => answer(new Error('503')));
        expect(alert()).toBeTruthy();
        expect(lede()).toContain('The Ask facet lets shoppers type what they want');
    });

    it('Try again loads the form and keeps the focus on the screen', async () => {
        request.mockRejectedValueOnce(new Error('403 Cookie check failed'));
        await mount(createElement(AiSettings));
        button('Try again').focus();
        await act(async () => button('Try again').click());

        expect(alert()).toBeNull();
        expect(keyInput()).toBeTruthy();
        expect(host.contains(document.activeElement)).toBe(true);
    });
});

describe('Settings copy', () => {
    it.each([true, false])('never shows the internal shorthand for the plugin (Pro active: %s)', async (proActive) => {
        await mount(createElement(Settings, { bootstrap: bootstrap({ proActive }) }));
        const seen = [];
        for (const label of ['Post types', 'Sources', proActive ? 'Ask' : 'Ask (Pro)']) {
            await act(async () => tab(label).click());
            await flush();
            seen.push(host.textContent, ...[...host.querySelectorAll('[data-tip]')].map((t) => t.dataset.tip));
        }

        expect(seen.join(' ')).not.toMatch(/\bHOF\b/);
    });
});
