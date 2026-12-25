import { afterEach, describe, expect, it, vi } from 'vitest';
import { createElement, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';
import FacetsList from '../../admin/src/components/FacetsList.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const stats = {
    post_types: [
        { slug: 'product', label: 'Products', items: 1200, custom: false },
        { slug: 'guide', label: 'Trail guides', items: 84, custom: true },
    ],
    facets: {
        brand: { values: 8, post_type: 'product', status: 'indexed' },
        color: { values: 8, post_type: 'product', status: 'indexing' },
        region: { values: 5, post_type: 'guide', status: 'indexed' },
        fresh: { values: 0, post_type: 'product', status: 'pending' },
    },
};

const facets = [
    { name: 'brand', label: 'Brand', display: 'checkbox', kind: 'taxonomy', source: 'pa_brand' },
    { name: 'color', label: 'Color', display: 'swatch', kind: 'taxonomy', source: 'pa_color' },
    { name: 'region', label: 'Region', display: 'checkbox', kind: 'taxonomy', source: 'region' },
    { name: 'q', label: 'Site search', display: 'search', kind: 'field', source: 'post_title' },
];

let root;
let host;

function mount(props = {}) {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    const handlers = {
        onOpen: vi.fn(), onAdd: vi.fn(), onAddSuggestion: vi.fn(),
        onDuplicate: vi.fn(), onDelete: vi.fn(), onMove: vi.fn(),
    };
    act(() => {
        root.render(createElement(FacetsList, { facets, stats, suggestions: [], ...handlers, ...props }));
    });
    return handlers;
}

// The list as App uses it: moving a facet hands back a reordered array.
// Returns a function that hands over the same facets as a new array.
function mountMovable(initial = facets) {
    let refresh;
    function Movable() {
        const [list, setList] = useState(initial);
        refresh = () => setList([...list]);
        const onMove = (from, to) => {
            const next = [...list];
            next.splice(to, 0, next.splice(from, 1)[0]);
            setList(next);
        };
        return createElement(FacetsList, {
            facets: list, stats, suggestions: [], onMove,
            onOpen: vi.fn(), onAdd: vi.fn(), onAddSuggestion: vi.fn(), onDuplicate: vi.fn(), onDelete: vi.fn(),
        });
    }
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    act(() => { root.render(createElement(Movable)); });
    return () => act(() => refresh());
}

const row = (label) => [...host.querySelectorAll('.hof-table-row')]
    .find((r) => r.querySelector('.hof-row-name').textContent === label);
const button = (name) => host.querySelector(`button[aria-label="${name}"]`);
const press = (name) => act(() => { button(name).focus(); button(name).click(); });
const rowNames = () => [...host.querySelectorAll('.hof-row-name')].map((n) => n.textContent);

afterEach(() => {
    act(() => root?.unmount());
    host?.remove();
});

describe('FacetsList', () => {
    it('renders group headers with slug and indexed item count', () => {
        mount();
        const headers = [...host.querySelectorAll('.hof-table-group')].map((r) => r.textContent.replace(/\s+/g, ' ').trim());

        expect(headers).toEqual([
            'Everywhere · all post types',
            'Products · product · 1,200 items',
            'Trail guides · guide · 84 items',
        ]);
    });

    it('counts one item as one item', () => {
        mount({ stats: { ...stats, post_types: stats.post_types.map((p) => (p.slug === 'guide' ? { ...p, items: 1 } : p)) } });

        expect([...host.querySelectorAll('.hof-table-group')].at(-1).textContent).toMatch(/· 1 item$/);
    });

    it('says how far the index has got, as the Dashboard and the Indexer do', () => {
        mount({ stats: { ...stats, background: { running: true, percent: 40 } } });

        expect(row('Color').querySelector('.hof-pill').textContent).toBe('Indexing 40%');
    });

    it('shows Values and a Status pill per row', () => {
        mount();
        const rows = [...host.querySelectorAll('.hof-table-row')];
        const color = rows.find((r) => r.textContent.includes('Color'));
        const brand = rows.find((r) => r.textContent.includes('Brand'));

        expect(brand.querySelector('.hof-num').textContent).toBe('8');
        expect(brand.querySelector('.hof-pill-good').textContent).toBe('Indexed');
        expect(color.querySelector('.hof-pill-busy').textContent).toBe('Indexing');
    });

    it('names the column of every value, for a phone, where a row is a card and the header is gone', () => {
        mount();
        const columns = [...host.querySelectorAll('th')].map((th) => th.textContent);

        expect(columns).toEqual(['Facet', 'Type', 'Source', 'Values', 'Status', 'Actions']);
        // Neither the name nor the buttons need one.
        expect([...row('Brand').querySelectorAll('td')].map((td) => td.dataset.label)).toEqual([undefined, ...columns.slice(1, -1), undefined]);
    });

    it('opens the editor with the row\'s flat index', () => {
        const { onOpen } = mount();
        const region = [...host.querySelectorAll('.hof-table-row')].find((r) => r.textContent.includes('Region'));

        act(() => region.click());

        expect(onOpen).toHaveBeenCalledWith(2);
    });

    it('names the facet in every row action', () => {
        mount();
        const actions = [...row('Color').querySelectorAll('.hof-row-actions button')];

        expect(actions.map((b) => b.getAttribute('aria-label'))).toEqual(['Move Color up', 'Move Color down', 'Duplicate Color', 'Delete Color']);
        expect(actions.map((b) => b.title)).toEqual(['Move Color up', 'Move Color down', 'Duplicate Color', 'Delete Color']);
    });

    it('falls back to the slug, then to words, for a facet without a name', () => {
        mount({ facets: [{ ...facets[0], label: '' }, { ...facets[1], name: '', label: '', source: '' }] });

        expect(button('Delete brand')).toBeTruthy();
        expect(button('Delete untitled facet')).toBeTruthy();

        const cells = [...[...host.querySelectorAll('.hof-table-row')].at(-1).querySelectorAll('td')].map((td) => td.textContent);
        expect([cells[0], cells[2], cells[4]]).toEqual(['Untitled', '-', 'Draft']);
    });

    it('row actions do not also open the editor', () => {
        const { onOpen, onDelete } = mount();

        act(() => button('Delete Brand').click());

        expect(onDelete).toHaveBeenCalledWith(0);
        expect(onOpen).not.toHaveBeenCalled();
    });

    it('moves a facet within its own group only', () => {
        const { onMove } = mount();

        act(() => button('Move Color up').click());

        expect(onMove).toHaveBeenCalledWith(1, 0);
    });

    it('disables move up on the first row of a group and move down on the last', () => {
        mount();

        expect(button('Move Brand up').disabled).toBe(true);
        expect(button('Move Color down').disabled).toBe(true);
    });

    it('keeps the keyboard on the same button of the facet that moved', () => {
        const size = { name: 'size', label: 'Size', display: 'radio', kind: 'taxonomy', source: 'pa_size', post_type: 'product' };
        const price = { name: 'price', label: 'Price', display: 'range', kind: 'meta', source: '_price', post_type: 'product' };
        mountMovable([...facets.slice(0, 2), size, price]);

        press('Move Brand down');
        expect(rowNames()).toEqual(['Color', 'Brand', 'Size', 'Price']);
        expect(document.activeElement).toBe(button('Move Brand down'));

        press('Move Brand down');
        expect(rowNames()).toEqual(['Color', 'Size', 'Brand', 'Price']);
        expect(document.activeElement).toBe(button('Move Brand down'));

        press('Move Brand up');
        expect(document.activeElement).toBe(button('Move Brand up'));
    });

    it('moves the keyboard to the other arrow when the facet reaches the end of its group', () => {
        mountMovable();

        press('Move Brand down');
        expect(button('Move Brand down').disabled).toBe(true);
        expect(document.activeElement).toBe(button('Move Brand up'));

        press('Move Brand up');
        expect(button('Move Brand up').disabled).toBe(true);
        expect(document.activeElement).toBe(button('Move Brand down'));
    });

    it('follows the facet that moved when two share a slug', () => {
        const twin = { ...facets[0], label: 'Brand copy', post_type: 'product' };
        mountMovable([facets[0], twin, facets[1]]);

        press('Move Brand down');

        expect(rowNames()).toEqual(['Brand copy', 'Brand', 'Color']);
        expect(document.activeElement).toBe(button('Move Brand down'));
    });

    it('leaves the keyboard alone when the list changes for another reason', () => {
        const refresh = mountMovable();
        press('Move Brand down');
        const opener = row('Region').querySelector('.hof-row-open');

        act(() => opener.focus());
        refresh();

        expect(document.activeElement).toBe(opener);
    });

    it('renders the Found in your content strip and opens a suggestion', () => {
        const suggestion = { name: 'season', label: 'Season', display: 'checkbox', kind: 'taxonomy', source: 'season' };
        const { onAddSuggestion } = mount({
            suggestions: [{ facet: suggestion, prefix: 'Trail guides', label: 'Season', display: 'Checkbox' }],
        });
        const strip = host.querySelector('.hof-suggest');

        expect(strip.textContent).toContain('Found in your content');
        const button = strip.querySelector('button');
        expect(button.textContent.replace(/\s+/g, ' ')).toBe('Trail guides: Season → checkbox');

        act(() => button.click());
        expect(onAddSuggestion).toHaveBeenCalledWith(suggestion);
    });

    it('omits the strip when there is nothing to suggest', () => {
        mount();

        expect(host.querySelector('.hof-suggest')).toBeNull();
    });

    it('shows a hyphen for facets without a value count', () => {
        mount();

        expect(row('Site search').querySelector('.hof-num').textContent).toBe('-');
    });

    it('says not indexed yet for a saved facet the index has not seen', () => {
        mount({
            facets: [...facets, { name: 'new', label: 'New', display: 'checkbox', kind: 'taxonomy', source: 'x', post_type: 'product' }],
            savedNames: ['brand', 'color', 'region', 'q', 'new'],
        });

        expect(row('New').querySelector('.hof-pill').textContent).toBe('Not indexed yet');
    });

    it('says unsaved for a facet that is not on the site yet', () => {
        mount({
            facets: [...facets, { name: 'new', label: 'New', display: 'checkbox', kind: 'taxonomy', source: 'x', post_type: 'product' }],
            savedNames: ['brand', 'color', 'region', 'q'],
        });

        expect(row('New').querySelector('.hof-pill').textContent).toBe('Unsaved');
        expect(row('Brand').querySelector('.hof-pill').textContent).toBe('Indexed');
    });

    it('says ready for a saved facet that has nothing to index', () => {
        mount({
            facets: [{ name: 'pages', label: 'Pages', display: 'pagination', kind: 'view', source: '' }],
            savedNames: ['pages'],
        });

        expect(row('Pages').querySelector('.hof-pill').textContent).toBe('Ready');
    });

    it('says needs Pro for a facet that shoppers do not see without it', () => {
        const deck = { name: 'brand', label: 'Deck', display: 'swiper', kind: 'taxonomy', source: 'pa_brand' };
        mount({ facets: [deck], savedNames: ['brand'], availableDisplays: ['checkbox'] });

        expect(row('Deck').querySelector('.hof-pill').textContent).toBe('Needs Pro');
        expect(row('Deck').querySelector('.hof-pill-good')).toBeNull();
    });

    it('claims nothing about the index before its stats have loaded', () => {
        mount({
            facets: [facets[0], { name: 'new', label: 'New', display: 'checkbox', kind: 'taxonomy', source: 'x' }],
            stats: null,
            savedNames: ['brand'],
        });

        expect(row('Brand').textContent).not.toContain('Not indexed yet');
        expect(row('Brand').querySelector('.hof-pill')).toBeNull();
        expect(row('New').querySelector('.hof-pill').textContent).toBe('Unsaved');
    });

    it('tells a screen reader what is wrong with an invalid facet', () => {
        mount({ facets: [{ ...facets[0], source: '' }] });

        expect(host.querySelector('.hof-row-invalid[role="img"]').getAttribute('aria-label')).toBe('Invalid: Source required.');
    });

    it('says how to repair a stored facet whose type reads no source', () => {
        mount({ facets: [{ name: 'pages', label: 'Pages', display: 'pagination', kind: 'taxonomy', source: 'pa_brand' }] });

        expect(host.querySelector('.hof-row-invalid').title).toBe('This type reads no source. Choose it again under Type.');
    });

    it('explains the order in one sentence, and only when there is a table to explain', () => {
        mount();
        const note = host.querySelector('.hof-note').textContent;

        expect(note).toBe('Facets are grouped by the post type they filter, with Search and Ask first because they cover every type.');

        act(() => root.unmount());
        host.remove();
        mount({ facets: [] });
        expect(host.querySelector('.hof-note')).toBeNull();
    });
});
