import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';

vi.mock('../../admin/src/api.js', () => ({ request: vi.fn(), SESSION_EXPIRED: 'rest_cookie_invalid_nonce' }));

import { request } from '../../admin/src/api.js';
import SeoSettings from '../../admin/src/components/SeoSettings.jsx';
import useSeoSettings from '../../admin/src/lib/useSeoSettings.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

// A small stand-in for /seo-settings: it merges what it is sent, like the
// server, and answers with everything it has.
let server;
const seo = async (path, options = {}) => {
    server.calls.push(options.body ? JSON.parse(options.body) : null);
    if (server.wait) await server.wait;
    if (server.fail) throw server.fail;
    const { settings = {}, pretty_urls: pretty } = options.body ? JSON.parse(options.body) : {};
    Object.assign(server.settings, settings);
    if (pretty) Object.assign(server.pretty, pretty, { base: pretty.base.toLowerCase().replace(/\s+/g, '-') });
    return JSON.parse(JSON.stringify({ available: true, settings: server.settings, pretty_urls: server.pretty }));
};
const posts = () => server.calls.filter(Boolean);

// App keeps the settings; the screen shows them.
const Seo = () => createElement(SeoSettings, { seo: useSeoSettings(true) });

let root;
let host;
const mount = async () => {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => root.render(createElement(Seo)));
    await act(async () => {});
};

const $ = (sel) => host.querySelector(sel);
const alert = () => $('[role="alert"]');
const status = () => $('[role="status"]');
const toggle = (n) => host.querySelectorAll('[role="switch"]')[n]; // canonical, noindex, title, pretty
const isOn = (n) => toggle(n).getAttribute('aria-checked') === 'true';
const threshold = () => $('input[type="number"]');
const base = () => $('input[type="text"]');
const button = (text) => [...host.querySelectorAll('button')].find((b) => b.textContent === text);
const click = (el) => act(async () => { el.click(); });
const type = (el, value) => act(async () => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, value);
    el.dispatchEvent(new Event('input', { bubbles: true }));
});
const leave = (el) => act(async () => { el.blur(); });
const enter = (el) => act(async () => { el.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })); });
const asks = () => {
    const e = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    return e.defaultPrevented;
};

beforeEach(() => {
    server = {
        calls: [],
        settings: { manage_canonical: true, noindex_combos: true, noindex_threshold: 2, title_suffix: true },
        pretty: { enabled: false, base: 'filter', available: true, warning: null },
    };
    request.mockReset();
    request.mockImplementation(seo);
});

afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
});

describe('SEO: loading', () => {
    it.each([
        ['the session has expired', new Error('Your WordPress session has expired.'), 'Your WordPress session has expired.'],
        ['the site cannot be reached', new TypeError('Failed to fetch'), 'Failed to fetch'],
    ])('shows the reason and no form when %s', async (_, error, text) => {
        server.fail = error;
        await mount();

        expect(alert().textContent).toContain(text);
        expect(host.querySelectorAll('input, [role="switch"]')).toHaveLength(0);
        expect(host.textContent).not.toContain('Loading…');
    });

    it('Try again loads the form and keeps the focus on the screen', async () => {
        server.fail = new Error('500 nope');
        await mount();
        server.fail = null;
        button('Try again').focus();
        await click(button('Try again'));

        expect(alert()).toBeNull();
        expect([0, 1, 2].map((n) => isOn(n))).toEqual([true, true, true]);
        expect(threshold().value).toBe('2');
        expect(host.contains(document.activeElement)).toBe(true);
    });

    it('has the same header as the other screens', async () => {
        await mount();

        expect($('.hof-view-title').textContent).toBe('SEO');
        expect($('.hof-lede')).toBeTruthy();
    });
});

describe('SEO: the number of filters', () => {
    beforeEach(mount);

    it('is typed freely and saved once, when you leave the field', async () => {
        const el = threshold();
        el.focus();
        await type(el, '1');
        expect(el.disabled).toBe(false);
        await type(el, '10');
        expect(posts()).toEqual([]);
        await leave(el);

        expect(posts()).toEqual([{ settings: { noindex_threshold: 10 } }]);
        expect(threshold().value).toBe('10');
        expect(status().textContent).toBe('Saved.');
    });

    it('is saved by Enter, and not again on leaving', async () => {
        const el = threshold();
        el.focus();
        await type(el, '3');
        await enter(el);
        expect(document.activeElement).toBe(el);
        await leave(el);

        expect(posts()).toEqual([{ settings: { noindex_threshold: 3 } }]);
    });

    it('can be emptied to type a new one', async () => {
        const el = threshold();
        el.focus();
        await type(el, '');
        await type(el, '3');
        await leave(el);

        expect(posts()).toEqual([{ settings: { noindex_threshold: 3 } }]);
    });

    it.each(['', '0', '-4'])('goes back to the saved number when left at %j', async (text) => {
        const el = threshold();
        el.focus();
        await type(el, text);
        await leave(el);

        expect(posts()).toEqual([]);
        expect(threshold().value).toBe('2');
    });

    it('goes back to the saved number when the server refuses the new one, and says why', async () => {
        server.fail = new Error('500 nope');
        const el = threshold();
        el.focus();
        await type(el, '5');
        await leave(el);

        expect(threshold().value).toBe('2');
        expect(alert().textContent).toBe('Could not save: 500 nope');
    });

    it('is explained in plain words', () => {
        expect(host.textContent).toContain('Pages with this many filters or more are kept out of Google.');
    });

    it('says how filters are counted, the way the server counts them', () => {
        const tip = $('label[for="hof-seo-threshold"] + [data-tip]').dataset.tip;

        expect(tip).toContain('Several choices in one facet count once');
        expect(tip).not.toContain('broader'); // more filters make a page narrower
    });
});

describe('SEO: an expired session', () => {
    const logOut = () => {
        server.fail = Object.assign(new Error('Your WordPress session has expired.'), { code: 'rest_cookie_invalid_nonce' });
    };
    const logIn = () => { server.fail = null; };
    const typeAndLeave = async (el, text) => {
        el.focus();
        await type(el, text);
        await leave(el);
    };
    beforeEach(mount);

    it('keeps what you typed, and Try again saves it once you are logged in', async () => {
        logOut();
        await typeAndLeave(threshold(), '5');
        expect(threshold().value).toBe('5');
        expect(alert().textContent).toBe('Could not save: Your WordPress session has expired.Try again');
        expect(asks()).toBe(true);

        await click(button('Try again'));
        expect(threshold().value, 'still logged out').toBe('5');

        logIn();
        button('Try again').focus();
        await click(button('Try again'));
        expect(server.settings.noindex_threshold).toBe(5);
        expect(status().textContent).toBe('Saved.');
        expect(alert()).toBeNull();
        expect(asks()).toBe(false);
        expect(document.activeElement, 'the button is gone').toBe(host.firstElementChild);
    });

    it('sends every change made in the meantime together', async () => {
        logOut();
        await typeAndLeave(threshold(), '5');
        await typeAndLeave(base(), 'shop');
        await click(toggle(2));
        logIn();
        await click(button('Try again'));

        expect(posts().at(-1)).toEqual({
            settings: { noindex_threshold: 5, title_suffix: false },
            pretty_urls: { enabled: false, base: 'shop' },
        });
        expect([threshold().value, base().value, isOn(2)]).toEqual(['5', 'shop', false]);
    });

    it('takes them along with the next change', async () => {
        logOut();
        await typeAndLeave(threshold(), '5');
        logIn();
        await typeAndLeave(base(), 'shop');

        expect(server.settings.noindex_threshold).toBe(5);
        expect(server.pretty.base).toBe('shop');
        expect(asks()).toBe(false);
    });

    it('lets them go when the server refuses them after all', async () => {
        logOut();
        await typeAndLeave(threshold(), '5');
        server.fail = new Error('500 nope');
        await click(button('Try again'));

        expect(threshold().value).toBe('2');
        expect(alert().textContent).toBe('Could not save: 500 nope');
        expect(asks()).toBe(false);
    });
});

describe('SEO: leaving the page', () => {
    beforeEach(mount);

    it('asks first while a number is typed or stepped but not saved', async () => {
        expect(asks()).toBe(false);
        threshold().focus();
        await type(threshold(), '3');
        expect(asks()).toBe(true);

        await leave(threshold());
        expect(asks()).toBe(false);
    });

    it('asks first while a word is typed but not saved, and not when it is the saved one again', async () => {
        base().focus();
        await type(base(), 'refine');
        expect(asks()).toBe(true);

        await type(base(), 'filter');
        expect(asks()).toBe(false);
    });

    it('does not ask about a number that would not be saved either', async () => {
        threshold().focus();
        await type(threshold(), '');
        expect(asks()).toBe(false);
    });

    it('asks until the server has answered, also when it refuses', async () => {
        let done;
        server.wait = new Promise((r) => { done = r; });
        server.fail = new Error('500 nope');
        threshold().focus();
        await type(threshold(), '3');
        await leave(threshold());
        expect(asks()).toBe(true);

        await act(async () => done());
        expect(asks()).toBe(false);
    });

    it('saves what you typed when the Back button takes you to another screen', async () => {
        threshold().focus();
        await type(threshold(), '3');
        await act(async () => root.unmount());

        expect(posts()).toEqual([{ settings: { noindex_threshold: 3 } }]);
    });
});

describe('SEO: the switches', () => {
    beforeEach(mount);

    it('says at the word for addresses what stops working when you change it', () => {
        const help = document.getElementById(base().getAttribute('aria-describedby')).textContent;
        expect(help).toContain('Addresses with the old word stop working');
    });

    it.each([[0, 'as the original'], [1, 'Google'], [2, 'browser tab'], [3, 'keep working']])('switch %i is pressed by its label too, and described by the text below it', async (n, help) => {
        const { id } = toggle(n);
        const before = isOn(n);

        await click($(`label[for="${id}"]`));
        expect(isOn(n)).toBe(!before);
        expect(document.getElementById(toggle(n).getAttribute('aria-describedby')).textContent).toContain(help);
    });

    it('explain what pointing Google to the unfiltered page does', () => {
        expect($('#hof-seo-canonical-help').textContent).toContain('names the page without filters as the original');
        expect(host.querySelector('[data-tip]').dataset.tip).toContain('A canonical tag tells Google which URL is the real one.');
    });

    it('send only what changed', async () => {
        await click(toggle(2));

        expect(request).toHaveBeenLastCalledWith('seo-settings', expect.objectContaining({ method: 'POST' }));
        expect(posts()).toEqual([{ settings: { title_suffix: false } }]);
        expect(isOn(2)).toBe(false);
        expect(status().textContent).toBe('Saved.');
    });

    it('go back when the server refuses, and say why', async () => {
        server.fail = new Error('500 nope');
        await click(toggle(1));

        expect(isOn(1)).toBe(true);
        expect(alert().textContent).toBe('Could not save: 500 nope');
    });

    it('stay usable and focused while a save runs', async () => {
        let done;
        server.wait = new Promise((r) => { done = r; });
        toggle(0).focus();
        await click(toggle(0));

        expect([...host.querySelectorAll('input, [role="switch"]')].some((i) => i.disabled)).toBe(false);
        expect(document.activeElement).toBe(toggle(0));
        await act(async () => done());
    });

    it('wait for each other, so two quick changes both arrive', async () => {
        let done;
        server.wait = new Promise((r) => { done = r; });
        await click(toggle(0));
        await click(toggle(1));
        expect(posts()).toHaveLength(1);
        await act(async () => done());

        expect(posts()).toEqual([{ settings: { manage_canonical: false } }, { settings: { noindex_combos: false } }]);
        expect([0, 1].map((n) => isOn(n))).toEqual([false, false]);
    });

    it('keep an earlier failure in view when a later save works', async () => {
        let done;
        server.wait = new Promise((r) => { done = r; });
        server.fail = new Error('500 nope');
        await click(toggle(0));
        await click(toggle(1));
        request.mockImplementationOnce(async (path, options) => { server.fail = null; return seo(path, options); });
        await act(async () => done());

        expect([0, 1].map((n) => isOn(n))).toEqual([true, false]);
        expect(alert().textContent).toBe('Could not save: 500 nope');
        expect(status()).toBeNull();
    });

    it('do not touch a number that is being typed when their save comes back', async () => {
        let done;
        server.wait = new Promise((r) => { done = r; });
        await click(toggle(0));
        threshold().focus();
        await type(threshold(), '7');
        await act(async () => done());

        expect(threshold().value).toBe('7');
    });

    it('do not swallow a number typed just before the click', async () => {
        const el = threshold();
        el.focus();
        await type(el, '4');
        await leave(el);
        await click(toggle(2));

        expect(server.settings).toMatchObject({ noindex_threshold: 4, title_suffix: false });
    });
});

describe('SEO: pretty URLs', () => {
    beforeEach(mount);

    it('saves the word in the address only when it changed', async () => {
        base().focus();
        await leave(base());
        expect(posts()).toEqual([]);

        base().focus();
        await type(base(), 'My Refine');
        expect(posts()).toEqual([]);
        await leave(base());

        expect(posts()).toEqual([{ pretty_urls: { enabled: false, base: 'My Refine' } }]);
        expect(base().value).toBe('my-refine'); // as the server stored it
        expect(status().textContent).toContain('Saved.');
    });

    it('falls back to filter when the word is emptied', async () => {
        server.pretty.base = 'refine';
        await act(async () => root.unmount());
        host.remove();
        await mount();
        base().focus();
        await type(base(), ' ');
        await leave(base());

        expect(posts()).toEqual([{ pretty_urls: { enabled: false, base: 'filter' } }]);
    });

    it('puts the switch and the word back when the server refuses them', async () => {
        server.fail = new Error('500 nope');
        await click(toggle(3));
        expect(isOn(3)).toBe(false);

        base().focus();
        await type(base(), 'refine');
        await leave(base());
        expect(base().value).toBe('filter');
        expect(alert().textContent).toContain('500 nope');
    });

    it('raises the warning about a colliding shop term', async () => {
        server.pretty.warning = 'A category or tag of your site already uses the word "refine".';
        base().focus();
        await type(base(), 'refine');
        await leave(base());

        expect(alert().textContent).toContain('A category or tag of your site already uses the word "refine".');
    });

    it('says why the switch is off when permalinks are plain', async () => {
        server.pretty.available = false;
        await act(async () => root.unmount());
        host.remove();
        await mount();

        expect(toggle(3).disabled).toBe(true);
        expect($('[role="note"]').textContent).toContain('Settings → Permalinks');
    });
});
