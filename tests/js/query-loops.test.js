import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';

vi.mock('../../admin/src/api.js', () => ({ getTelemetry: vi.fn(), resetTelemetry: vi.fn() }));

import { getTelemetry, resetTelemetry } from '../../admin/src/api.js';
import QueryLoops from '../../admin/src/components/QueryLoops.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

// What GET /telemetry sends before anybody has filtered.
const NOTHING = { loops: { count: 0, total_hits: 0, signatures: [] }, resolver: { avg_ms: null } };

const hoursAgo = (h) => Math.floor(Date.now() / 1000) - h * 3600;
const row = (type, postType, count = 1, last = hoursAgo(2)) =>
    ({ signature: `${type}:${postType}`, type, post_type: postType, count, first: 1, last });
const withRows = (...signatures) => ({
    loops: { count: signatures.length, total_hits: signatures.reduce((n, s) => n + s.count, 0), signatures },
    resolver: { avg_ms: 3.84 },
});

let root;
let host;
let onTelemetry; // App's: the Dashboard and the rail show some of the same numbers
const mount = async () => {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => root.render(createElement(QueryLoops, { onTelemetry })));
};
const $ = (sel) => host.querySelector(sel);
const $$ = (sel) => [...host.querySelectorAll(sel)];
const button = (text) => $$('button').find((b) => b.textContent.trim() === text);
const click = (el) => act(async () => { el.click(); });
const stats = () => $$('.hof-stat').map((s) => [...s.children].map((c) => c.textContent).join(': '));
const cells = (n = 0) => [...$$('tbody tr')[n].children].map((td) => td.textContent);

beforeEach(() => {
    onTelemetry = vi.fn();
    getTelemetry.mockReset();
    resetTelemetry.mockReset();
    getTelemetry.mockResolvedValue(NOTHING);
});

afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
    vi.restoreAllMocks();
});

describe('Query loops: before anybody has filtered', () => {
    beforeEach(mount);

    it('says in one plain sentence what the screen is', () => {
        expect($('.hof-view-title').textContent).toBe('Query loops');
        expect($('.hof-lede').textContent).toBe('The lists on your site that react to filters, like your shop page, found as shoppers filter them.');
        expect($('.hof-view-header code')).toBeNull();
    });

    it('needs no knowledge of WordPress or the plugin internals', () => {
        const tips = $$('[data-tip]').map((t) => t.dataset.tip).join(' ');

        expect(host.textContent + tips).not.toMatch(/WP_Query|Auto-Hook|engine|intercept|bind|telemetry|signature|hof\[|\bHOF\b/i);
    });

    it('shows zeros, and says when there will be a speed, as the Dashboard does', () => {
        expect(stats()).toEqual(['Lists found: 0', 'Times filtered: 0', 'Filter speed: Shows up once shoppers use a filter.']);
    });

    it('says how to get a list on the screen, and what it means when none appears', () => {
        expect($('.hof-dash-empty').textContent).toContain('Open your shop, pick a filter, then come back here and press Reload.');
        expect($('.hof-dash-empty').textContent).toContain("isn't connected to your filters");
        expect($('table')).toBeNull();
    });
});

describe('Query loops: the table', () => {
    it('names the column of every value, for a phone, where a row is a card and the header is gone', async () => {
        getTelemetry.mockResolvedValue(withRows(row('archive', 'product')));
        await mount();
        const columns = $$('th').map((th) => th.textContent);

        expect(columns).toEqual(['List', 'Found through', 'Last filtered', 'Times filtered']);
        expect($$('tbody td').map((td) => td.dataset.label)).toEqual([undefined, ...columns.slice(1)]);
    });

    it('names the columns and the content in the words of a store owner', async () => {
        getTelemetry.mockResolvedValue(withRows(row('archive', 'product', 1904), row('bricks', 'guide', 402), row('home', 'post', 1, 0), row('tax', 'unknown')));
        await mount();

        expect($$('thead th').map((th) => th.textContent)).toEqual(['List', 'Found through', 'Last filtered', 'Times filtered']);
        expect(cells(0)[0]).toBe('Products');
        expect(cells(0).slice(2)).toEqual(['2h ago', '1,904']);
        expect(cells(1)[0]).toBe('guide');
        expect(cells(2)[0]).toBe('Posts');
        expect(cells(2)[2]).toBe('-');
        expect(cells(3)[0]).toBe('-');
        expect(stats()).toEqual(['Lists found: 4', 'Times filtered: 2,308', 'Filter speed: 3.8ms']);
    });

    it.each([
        ['archive', 'Shop or archive page', 'every item of this kind'],
        ['tax', 'Category page', 'one category, tag or attribute'],
        ['search', 'Search results', 'searching your site'],
        ['home', 'Blog page', 'your latest posts'],
        ['main', 'Page list', 'The main list of a page.'],
        ['opt_in', 'Block or code', 'turned filters on for this list'],
        ['bricks', 'Bricks', 'the CSS class hof.'],
        ['elementor', 'Elementor', 'the Query ID hof.'],
        ['breakdance', 'Breakdance', 'Array query'],
        ['divi', 'Divi', 'filter code'],
        ['something_new', 'Other', "a way this version doesn't know"],
    ])('says what "%s" means next to its label, without a tooltip', async (type, label, meaning) => {
        getTelemetry.mockResolvedValue(withRows(row(type, 'product')));
        await mount();

        expect($('tbody .hof-chip').textContent).toBe(label);
        expect(cells()[1]).toContain(meaning);
        expect($('table .hof-tip')).toBeNull();
    });
});

describe('Query loops: when loading fails', () => {
    beforeEach(async () => {
        getTelemetry.mockRejectedValueOnce(new Error('403 Cookie check failed'));
        await mount();
    });

    it('shows the reason and no numbers that could pass for real ones', () => {
        expect($('[role="alert"]').textContent).toContain('403 Cookie check failed');
        expect(stats()).toEqual([]);
        expect($('.hof-dash-empty')).toBeNull();
    });

    it('Try again loads the lists and keeps the focus on the screen', async () => {
        button('Try again').focus();
        await click(button('Try again'));

        expect($('[role="alert"]')).toBeNull();
        expect(stats()).toHaveLength(3);
        expect(host.contains(document.activeElement)).toBe(true);
    });
});

describe('Query loops: Reload and Reset counters', () => {
    const confirm = (answer) => vi.spyOn(window, 'confirm').mockReturnValue(answer);

    it('Reload keeps the focus and the rows while it loads, and sends one request', async () => {
        getTelemetry.mockResolvedValueOnce(withRows(row('archive', 'product')));
        await mount();
        let finish;
        getTelemetry.mockImplementationOnce(() => new Promise((r) => { finish = r; }));
        const reload = button('Reload');
        reload.focus();
        await click(reload);
        await click(reload);

        expect(reload.disabled).toBe(false);
        expect(document.activeElement).toBe(reload);
        expect($$('tbody tr')).toHaveLength(1);
        await act(async () => finish(withRows(row('archive', 'product'), row('tax', 'product'))));
        expect(getTelemetry).toHaveBeenCalledTimes(2);
        expect($$('tbody tr')).toHaveLength(2);
    });

    it('asks first, and says that the Dashboard loses its numbers too', async () => {
        getTelemetry.mockResolvedValue(withRows(row('archive', 'product')));
        await mount();
        const ask = confirm(false);
        await click(button('Reset counters'));

        expect(ask.mock.calls[0][0]).toContain('Dashboard');
        expect(resetTelemetry).not.toHaveBeenCalled();
    });

    it('empties the screen and keeps the focus on the button', async () => {
        getTelemetry.mockResolvedValue(withRows(row('archive', 'product')));
        resetTelemetry.mockResolvedValue(NOTHING);
        await mount();
        confirm(true);
        const reset = button('Reset counters');
        reset.focus();
        await click(reset);

        expect($('table')).toBeNull();
        expect(stats()[0]).toBe('Lists found: 0');
        expect(reset.disabled).toBe(false);
        expect(reset.getAttribute('aria-disabled')).toBe('true');
        expect(document.activeElement).toBe(reset);

        await click(reset);
        expect(resetTelemetry).toHaveBeenCalledTimes(1);
    });

    it('passes on every answer, and nothing when there is none', async () => {
        const full = withRows(row('archive', 'product'));
        getTelemetry.mockResolvedValue(full);
        resetTelemetry.mockRejectedValueOnce(new Error('500 nope')).mockResolvedValue(NOTHING);
        await mount();
        confirm(true);
        await click(button('Reset counters'));
        await click(button('Reset counters'));

        expect(onTelemetry.mock.calls).toEqual([[full], [NOTHING]]);
    });

    it('keeps the rows when resetting fails, and says why', async () => {
        getTelemetry.mockResolvedValue(withRows(row('archive', 'product')));
        resetTelemetry.mockRejectedValue(new Error('500 nope'));
        await mount();
        confirm(true);
        await click(button('Reset counters'));

        expect($('[role="alert"]').textContent).toBe('Could not reset the counters: 500 nope');
        expect($$('tbody tr')).toHaveLength(1);
    });
});
