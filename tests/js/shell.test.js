import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';
import Shell from '../../admin/src/components/Shell.jsx';
import { SECTION_ORDER, VIEWS, availableViews } from '../../admin/src/lib/views.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

let root;
let host;

const pro = { proActive: true, displays: ['checkbox', 'swiper'] };
const free = { proActive: false, displays: ['checkbox'] };

const stats = (over = {}) => ({
    totals: { rows: 40, objects: 12, products: 12 },
    facets: { brand: { status: 'indexed' } },
    stale: false,
    background: { running: false },
    ...over,
});

const shell = (props = {}, screen = createElement('p', { className: 'screen' }, 'screen body')) => createElement(Shell, {
    views: availableViews(pro), view: 'facets', onNavigate: vi.fn(), version: '1.1.1', proActive: true,
    stats: stats(), avgMs: 4.2, ...props,
}, screen);

function mount(props = {}) {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    const onNavigate = vi.fn();
    act(() => root.render(shell({ onNavigate, ...props })));
    return onNavigate;
}

afterEach(() => {
    act(() => root?.unmount());
    host?.remove();
});

const rail = () => host.querySelector('.hof-rail');
const items = () => [...host.querySelectorAll('.hof-rail-item')];

describe('the nine screens', () => {
    it('are all defined in plain language, none merged', () => {
        expect(VIEWS.map((v) => v.label)).toEqual([
            'Dashboard', 'Facets', 'Query loops', 'Indexer', 'Playground', 'Styles', 'SEO', 'License', 'Settings',
        ]);
    });

    it('keep their stable ids under the new labels', () => {
        expect(VIEWS.map((v) => v.id)).toEqual([
            'dashboard', 'facets', 'queryloops', 'indexer', 'blueprint', 'tokens', 'seo', 'license', 'settings',
        ]);
    });

    it('sit in three groups: Build, Design, Setup', () => {
        expect(SECTION_ORDER).toEqual(['Build', 'Design', 'Setup']);
        const bySection = (s) => VIEWS.filter((v) => v.section === s).map((v) => v.label);

        expect(bySection('Build')).toEqual(['Dashboard', 'Facets', 'Query loops', 'Indexer']);
        expect(bySection('Design')).toEqual(['Playground', 'Styles']);
        expect(bySection('Setup')).toEqual(['SEO', 'License', 'Settings']);
    });

    it('keeps License behind Pro', () => {
        expect(availableViews(pro)).toHaveLength(9);
        expect(availableViews({ ...pro, proActive: false }).map((v) => v.id)).not.toContain('license');
    });

    it('lists the Playground only on a site that has Swipe decks to tune', () => {
        expect(availableViews({ ...pro, displays: ['checkbox'] }).map((v) => v.id)).not.toContain('blueprint');
        expect(availableViews(free).map((v) => v.id)).toEqual([
            'dashboard', 'facets', 'queryloops', 'indexer', 'tokens', 'seo', 'settings',
        ]);
    });
});

describe('Shell rail', () => {
    it('renders every screen in its group with a line icon', () => {
        mount();
        const groups = [...host.querySelectorAll('.hof-rail-group')];

        expect(groups.map((g) => g.getAttribute('aria-label'))).toEqual(['Build', 'Design', 'Setup']);
        expect(groups[0].querySelectorAll('.hof-rail-item')).toHaveLength(4);
        expect(groups[1].querySelectorAll('.hof-rail-item')).toHaveLength(2);
        expect(groups[2].querySelectorAll('.hof-rail-item')).toHaveLength(3);
        items().forEach((b) => expect(b.querySelector('svg'), b.textContent).toBeTruthy());
    });

    it('is one labelled nav', () => {
        mount();

        expect(rail().tagName).toBe('NAV');
        expect(rail().getAttribute('aria-label')).toBe('hooked on facets');
    });

    it('marks only the current screen with aria-current', () => {
        mount({ view: 'blueprint' });
        const current = items().filter((b) => b.getAttribute('aria-current') === 'page');

        expect(current.map((b) => b.textContent)).toEqual(['Playground']);
    });

    it('navigates on click', () => {
        const onNavigate = mount();
        const tokens = items().find((b) => b.textContent === 'Styles');

        act(() => tokens.click());

        expect(onNavigate).toHaveBeenCalledWith('tokens');
    });

    it('shows only the screens it is given, and no empty group', () => {
        mount({ views: availableViews(free).filter((v) => v.section !== 'Design'), proActive: false });

        expect(items().map((b) => b.textContent)).toEqual(['Dashboard', 'Facets', 'Query loops', 'Indexer', 'SEO', 'Settings']);
        expect([...host.querySelectorAll('.hof-rail-group')].map((g) => g.getAttribute('aria-label'))).toEqual(['Build', 'Setup']);
    });

    it('is a rail beside the content, which fills the rest of the frame', () => {
        mount();

        expect(host.querySelector('.hof-shell > .hof-rail')).toBeTruthy();
        expect(host.querySelector('.hof-shell > .hof-view .screen').textContent).toBe('screen body');
    });
});

describe('rail footer', () => {
    it('shows version, plan and index state', () => {
        mount();
        const foot = host.querySelector('.hof-rail-foot').textContent;

        expect(foot).toContain('v1.1.1');
        expect(foot).toContain('Pro');
        expect(foot).toContain('Index up to date · 4.2 ms');
    });

    it('says Free without the add-on', () => {
        mount({ proActive: false });

        expect(host.querySelector('.hof-rail-foot').textContent).toContain('Free');
    });

    it('omits the timing when there is no sample yet, or when the index is not up to date', () => {
        mount({ avgMs: undefined });
        expect(host.querySelector('.hof-rail-foot').textContent).toContain('Index up to date');
        expect(host.querySelector('.hof-rail-foot').textContent).not.toContain(' ms');

        act(() => root.render(shell({ stats: stats({ stale: true }) })));
        expect(host.querySelector('.hof-rail-foot').textContent).toContain('Needs a reindex');
        expect(host.querySelector('.hof-rail-foot').textContent).not.toContain(' ms');
    });
});

describe('the menu on a phone, a strip that scrolls', () => {
    // jsdom has no layout: the strip is as wide as `wide`, and every entry is 100.
    let wide;
    const at = (left, width) => ({ left, right: left + width, width });
    beforeEach(() => {
        wide = 300;
        vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function rect() {
            if (this.classList.contains('hof-rail')) return at(0, wide);
            const i = items().indexOf(this);
            return i < 0 ? at(0, 0) : at(i * 100 - rail().scrollLeft, 100);
        });
    });
    afterEach(() => vi.restoreAllMocks());

    it('shows the screen you are on, also when you did not get there through the menu', () => {
        mount({ view: 'seo' });
        const seo = items().findIndex((b) => b.textContent === 'SEO');

        expect(rail().scrollLeft).toBe(seo * 100 - 16);
    });

    it('stays put as long as that one is in view', () => {
        mount({ view: 'facets' });

        expect(rail().scrollLeft).toBe(0);
    });

    it('goes with you to another screen, to the right and back to the left', () => {
        mount({ view: 'dashboard' });
        act(() => root.render(shell({ view: 'seo' })));
        const seo = items().findIndex((b) => b.textContent === 'SEO');
        expect(rail().scrollLeft).toBe(seo * 100 - 16);

        act(() => root.render(shell({ view: 'facets' })));
        expect(rail().scrollLeft).toBe(100 - 16);
    });

    it('shows it again when the phone is turned, until the app goes away', () => {
        wide = 800;
        mount({ view: 'seo' });
        expect(rail().scrollLeft).toBe(0);

        wide = 300;
        window.dispatchEvent(new Event('resize'));
        const seo = items().findIndex((b) => b.textContent === 'SEO');
        expect(rail().scrollLeft).toBe(seo * 100 - 16);

        const error = vi.fn((e) => e.preventDefault());
        window.addEventListener('error', error);
        act(() => root.unmount());
        window.dispatchEvent(new Event('resize'));
        window.removeEventListener('error', error);
        expect(error).not.toHaveBeenCalled();
    });
});

describe('top bar', () => {
    it('carries the lowercase name, the index pill and the plan pill', () => {
        mount();
        const bar = host.querySelector('.hof-topbar');

        expect(bar.querySelector('.hof-wordmark').textContent).toBe('hooked on facets');
        expect(bar.textContent).toContain('Index up to date');
        expect(bar.querySelector('.hof-pill-pro').textContent).toBe('Pro');
    });

    it('shows a neutral Free pill without the add-on', () => {
        mount({ proActive: false });
        const pills = [...host.querySelectorAll('.hof-topbar-right > .hof-pill')];

        expect(pills.find((p) => p.textContent === 'Free').classList.contains('hof-pill-pro')).toBe(false);
    });

    it('says the same about the index as the rail footer, and is green only when it is up to date', () => {
        mount();
        for (const [props, words, tone] of [
            [{}, 'Index up to date', 'good'],
            [{ stats: stats({ stale: true }) }, 'Needs a reindex', 'busy'],
            [{ stats: stats({ background: { running: true, percent: 41.6 } }) }, 'Indexing 42%', 'busy'],
            [{ stats: stats({ totals: { rows: 0 }, facets: {} }) }, 'Nothing indexed yet', ''],
            [{ stats: null }, 'Checking the index', ''],
            [{ stats: null, statsError: 'Cookie check failed' }, 'Could not load the index status', ''],
        ]) {
            act(() => root.render(shell(props)));
            const pill = host.querySelector('.hof-topbar .hof-pill');

            expect(pill.textContent).toBe(`${words}?`); // "?" explains what the index is
            expect(pill.className).toBe(tone ? `hof-pill hof-pill-${tone}` : 'hof-pill');
            expect(host.querySelector('.hof-rail-foot').textContent).toContain(words);
        }
    });

    it('opens the Indexer from the index status, where you can act on it', () => {
        const onNavigate = mount({ stats: stats({ stale: true }) });
        const status = () => host.querySelector('.hof-topbar .hof-pill-open');

        expect(status().textContent).toBe('Needs a reindex');
        act(() => status().click());
        expect(onNavigate).toHaveBeenCalledExactlyOnceWith('indexer');

        act(() => root.render(shell({ view: 'indexer', stats: stats({ stale: true }) })));
        expect(status(), 'it leads nowhere on the Indexer itself').toBeNull();
        expect(host.querySelector('.hof-topbar .hof-pill').textContent).toBe('Needs a reindex?');
    });

    it('explains the index status in a tooltip', () => {
        mount();
        const tip = host.querySelector('.hof-topbar .hof-tip');

        expect(tip.dataset.tip).toContain('fast lookup table');
        expect(tip.dataset.tip).toContain('Until then shoppers get the old results.');
        expect(tip.dataset.tip, 'the way to the button').toContain('on the Indexer screen');
        expect(tip.getAttribute('tabindex')).toBe('0');
    });

    it('has a slot for actions (the Help button lands here)', () => {
        mount({ actions: createElement('button', { className: 'hof-btn hof-btn-help' }, 'Help') });

        expect(host.querySelector('.hof-topbar-right .hof-btn-help').textContent).toBe('Help');
    });

    it('labels the brand mark with the lowercase name', () => {
        mount();

        expect(host.querySelector('.hof-mark').getAttribute('aria-label')).toBe('hooked on facets');
    });
});

describe('focus', () => {
    const screen = (label) => createElement('button', { key: label, type: 'button', className: 'screen' }, label);

    it('goes to the screen when the button that had it is gone', () => {
        mount();
        act(() => root.render(shell({}, screen('Reindex now'))));
        host.querySelector('.screen').focus();
        act(() => root.render(shell({}, screen('Something else'))));

        expect(document.activeElement).toBe(host.querySelector('main'));
    });

    it('stays where it is as long as that is still there', () => {
        mount();
        items()[0].focus();
        act(() => root.render(shell({}, screen('Something else'))));

        expect(document.activeElement).toBe(items()[0]);
    });

    it('is left alone when nothing here had it', () => {
        mount();
        act(() => root.render(shell({}, screen('One'))));
        act(() => root.render(shell({}, screen('Two'))));

        expect(document.activeElement).toBe(document.body);
    });
});
