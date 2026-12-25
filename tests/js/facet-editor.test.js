import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';

vi.mock('../../admin/src/api.js', () => ({
    getSources: vi.fn(),
    previewFacet: vi.fn(),
}));

import { getSources, previewFacet } from '../../admin/src/api.js';
import FacetEditor from '../../admin/src/components/FacetEditor.jsx';
import LivePreview from '../../admin/src/components/editor/LivePreview.jsx';
import StaticPreview from '../../admin/src/components/editor/StaticPreviews.jsx';
import { TYPES } from '../../admin/src/lib/sources.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const brand = {
    id: 'taxonomy:pa_brand', kind: 'taxonomy', source: 'pa_brand', group: 'attribute', shape: 'taxonomy',
    title: 'Brand', count: 8, empty_terms: ['Tundra'], hierarchical: false, nested: false, visual: false,
    template: { name: 'brand', label: 'Brand', kind: 'taxonomy', source: 'pa_brand', display: 'checkbox', settings: {} },
};
const price = {
    id: 'meta:_price', kind: 'meta', source: '_price', group: 'field', integration: 'WooCommerce', shape: 'numeric',
    title: 'Price', count: null,
    template: { name: 'price', label: 'Price', kind: 'meta', source: '_price', display: 'range', settings: {} },
};

const postTypes = [
    { slug: 'post', label: 'Posts', items: 312, custom: false },
    { slug: 'product', label: 'Products', items: 1200, custom: false },
    { slug: 'guide', label: 'Trail guides', items: 84, custom: true },
];

const answer = (over = {}) => ({
    post_type: { slug: 'product', label: 'products' },
    values: [
        { value: 'alder', label: 'Alder', count: 4, term_id: 1, parent_id: null, depth: 0 },
        { value: 'tundra', label: 'Tundra', count: 0, term_id: 2, parent_id: null, depth: 0 },
    ],
    bounds: { min: null, max: null },
    total: 1200, count: 15, sampled: false, ms: 4.2,
    items: [{ id: 1, title: 'Summit shell', image: '', meta: 'Alder' }],
    ...over,
});

const facet = (over = {}) => ({
    name: 'brand', label: 'Brand', kind: 'taxonomy', source: 'pa_brand', display: 'checkbox', post_type: 'product', settings: {}, ...over,
});

let root;
let host;

const render = async (el) => {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => { root.render(el); });
};

beforeEach(() => {
    getSources.mockReset();
    previewFacet.mockReset();
    getSources.mockResolvedValue({ sources: [brand, price] });
    previewFacet.mockResolvedValue(answer());
});

afterEach(async () => {
    vi.useRealTimers();
    await act(async () => root?.unmount());
    host?.remove();
});

const editor = (props = {}) =>
    createElement(FacetEditor, {
        facet: facet(), onChange: vi.fn(), onDelete: vi.fn(), allFacets: [facet()],
        availableDisplays: ['checkbox', 'radio', 'dropdown', 'range', 'search', 'swatch', 'toggle', 'hierarchy', 'date_range', 'pagination'],
        postTypes, stats: { post_types: postTypes, facets: {} }, ...props,
    });

// The editor the way App uses it: every change comes back as the next facet.
// `others` are the rest of the list; `show()` renders again with other props.
const openEditor = async (initial, { others = [], ...props } = {}) => {
    const app = { facet: initial, props };
    const element = () => editor({
        ...app.props,
        facet: app.facet,
        allFacets: [...others, app.facet],
        onChange: (patch) => { app.facet = { ...app.facet, ...patch }; root.render(element()); },
    });
    app.show = (more = {}) => act(async () => { app.props = { ...app.props, ...more }; root.render(element()); });
    await render(element());
    return app;
};

const typeButton = (label) =>
    [...host.querySelectorAll('.hof-type')].find((b) => b.querySelector('b').textContent === label);
const click = (el) => act(async () => el.click());
const typeInto = (input, text) => act(async () => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, text);
    input.dispatchEvent(new Event('input', { bubbles: true }));
});
const nameField = () => host.querySelector('input[aria-label="Facet name"]');
const field = (label) => [...host.querySelectorAll('.hof-field')]
    .find((f) => f.querySelector('.hof-field-label')?.textContent === label)?.querySelector('input, select');
const slugWarning = () => field('Slug').closest('.hof-field').querySelector('.hof-field-warn')?.textContent || '';
const appliesTo = (label) => [...host.querySelectorAll('[aria-label="Applies to"] button')].find((b) => b.textContent === label);

describe('FacetEditor', () => {
    it('orders the steps Applies to, Source, Type, Behavior, Display', async () => {
        await render(editor());
        const heads = [...host.querySelectorAll('.hof-step-head h2')].map((h) => h.textContent);

        expect(heads).toEqual(['Applies to', 'Source', 'Type', 'Behavior', 'Display']);
    });

    it('lists post types Products first, custom A to Z, Posts last', async () => {
        await render(editor());
        const labels = [...host.querySelectorAll('[aria-label="Applies to"] button')].map((b) => b.textContent);

        expect(labels).toEqual(['Products', 'Trail guides', 'Posts']);
        expect(host.querySelector('[aria-label="Applies to"] [aria-pressed="true"]').textContent).toBe('Products');
    });

    it('loads the catalog for the facet\'s post type and groups the source list', async () => {
        await render(editor());

        expect(getSources).toHaveBeenCalledWith('product');
        const groups = [...host.querySelectorAll('select[aria-label="Source"] optgroup')].map((g) => g.label);
        expect(groups).toEqual(['Attributes', 'Fields']);
    });

    it('writes the explainer from the selected source', async () => {
        await render(editor());
        const text = host.querySelector('.hof-explain').textContent;

        expect(text).toContain('8 values');
        expect(text).toContain('Tundra has no products yet.');
    });

    it('disables types that do not fit and says why', async () => {
        await render(editor());

        expect(typeButton('Range').disabled).toBe(true);
        expect(typeButton('Range').querySelector('small').textContent).toBe('Needs a number');
        expect(typeButton('Hierarchy').querySelector('small').textContent).toBe('Needs a nested taxonomy');
        expect(typeButton('Radio').disabled).toBe(false);
    });

    it('tags Pro types and marks them unavailable without the add-on', async () => {
        await render(editor());
        const swipe = typeButton('Swipe deck');

        expect(swipe.querySelector('.hof-tag').textContent).toBe('Pro');
        expect(swipe.disabled).toBe(true);
        expect(swipe.querySelector('small').textContent).toBe('Part of Pro');
    });

    it('changing the source resets the type to one that fits', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange }));
        const select = host.querySelector('select[aria-label="Source"]');

        await act(async () => {
            select.value = 'meta:_price';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });

        expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ kind: 'meta', source: '_price', display: 'range' }));
    });

    it('changing Applies to starts the source over', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange }));
        const guides = [...host.querySelectorAll('[aria-label="Applies to"] button')].find((b) => b.textContent === 'Trail guides');

        await act(async () => guides.click());

        expect(onChange).toHaveBeenCalledWith({ post_type: 'guide', kind: 'taxonomy', source: '', display: 'checkbox', settings: {} });
    });

    it('keeps the source, type and settings when you press the post type it has', async () => {
        const onChange = vi.fn();
        await render(editor({ facet: facet({ settings: { match: 'all' } }), onChange }));
        await click(appliesTo('Products'));

        expect(onChange).not.toHaveBeenCalled();
    });

    it('picking a type sets the display; a view type clears the source', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange }));

        await act(async () => typeButton('Radio').click());
        expect(onChange).toHaveBeenLastCalledWith({ display: 'radio', settings: {} });

        await act(async () => typeButton('Pagination').click());
        expect(onChange).toHaveBeenLastCalledWith({ display: 'pagination', kind: 'view', source: '', settings: {} });
    });

    it('keeps the slug of a new facet in step with its name until the slug is edited', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange, facet: facet({ name: 'brand', label: 'Brand' }) }));
        const name = host.querySelector('input[aria-label="Facet name"]');
        const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;

        await act(async () => {
            set.call(name, 'Trail brand');
            name.dispatchEvent(new Event('input', { bubbles: true }));
        });

        expect(onChange).toHaveBeenCalledWith({ label: 'Trail brand', name: 'trail_brand' });
    });

    it('does not rewrite a slug the user set by hand', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange, facet: facet({ name: 'custom_slug', label: 'Brand' }) }));
        const name = host.querySelector('input[aria-label="Facet name"]');
        const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;

        await act(async () => {
            set.call(name, 'Brands');
            name.dispatchEvent(new Event('input', { bubbles: true }));
        });

        expect(onChange).toHaveBeenCalledWith({ label: 'Brands' });
    });

    it('shows the Match control only for multi-value types, with its tooltip', async () => {
        await render(editor());
        const tip = [...host.querySelectorAll('.hof-tip')].find((t) => t.dataset.tip.startsWith('Any: show items'));

        expect(tip).toBeTruthy();
        expect(tip.getAttribute('tabindex')).toBe('0');

        await act(async () => root.unmount());
        host.remove();
        await render(editor({ facet: facet({ display: 'radio' }) }));
        expect([...host.querySelectorAll('.hof-tip')].some((t) => t.dataset.tip.startsWith('Any: show items'))).toBe(false);
    });

    it('gives Applies to, Source and Type a tooltip each', async () => {
        await render(editor());
        const tips = [...host.querySelectorAll('.hof-step-head .hof-tip')].map((t) => t.dataset.tip.slice(0, 24));

        expect(tips).toHaveLength(3);
    });

    it('shows the shortcode for the facet slug', async () => {
        await render(editor());

        expect(host.querySelector('.hof-place-card code').textContent).toBe('[hof_facet name="brand"]');
        expect(host.textContent).toContain('Hooked Facet');
    });

    it('keeps a saved source the catalog does not know reachable', async () => {
        await render(editor({ facet: facet({ source: 'legacy_tax' }) }));
        const opts = [...host.querySelectorAll('select[aria-label="Source"] option')].map((o) => o.textContent);

        expect(opts).toContain('Taxonomy: legacy_tax');
        // Not in the catalog, so nothing is disabled on a guess.
        expect(typeButton('Range').disabled).toBe(false);
    });

    it('keeps the settings the previous editor exposed', async () => {
        await render(editor({ facet: facet({ display: 'toggle', kind: 'meta', source: '_stock_status' }) }));

        expect(host.textContent).toContain('Value that means yes');
        expect(host.textContent).toContain('On label (optional)');
    });
});

describe('FacetEditor: the slug', () => {
    it('stays when a facet that is on the site is renamed', async () => {
        const app = await openEditor(facet(), { savedSlug: 'brand' });

        await typeInto(nameField(), 'Brand name');

        expect(app.facet).toMatchObject({ label: 'Brand name', name: 'brand' });
        expect(slugWarning()).toBe('');
    });

    it('follows the name of a new facet, also past a slug that is taken', async () => {
        const blank = { name: '', label: '', kind: 'taxonomy', source: '', display: 'checkbox', post_type: 'product' };
        const app = await openEditor(blank, { others: [facet()] });

        await typeInto(nameField(), 'Brand');
        expect(app.facet.name).toBe('brand');
        await typeInto(nameField(), 'Brand new');

        expect(app.facet.name).toBe('brand_new');
        expect(slugWarning()).toBe('');
    });

    it('follows a long name with the 64 characters the index has room for', async () => {
        const blank = { name: '', label: '', kind: 'taxonomy', source: '', display: 'checkbox', post_type: 'product' };
        const app = await openEditor(blank);

        await typeInto(nameField(), 'Suitable for outdoor activities such as hiking and climbing in the high Alps');
        expect(app.facet.name).toBe('suitable_for_outdoor_activities_such_as_hiking_and_climbing_in_t');
        expect(field('Slug').getAttribute('aria-invalid')).toBe('false');

        await typeInto(nameField(), `${'x'.repeat(63)} and more`);
        expect(app.facet.name, 'without the underscore that stands at the cut').toBe('x'.repeat(63));

        await typeInto(nameField(), 'Hiking');
        expect(app.facet.name, 'still the one it suggested').toBe('hiking');
    });

    it('stays once a new facet has been saved', async () => {
        const app = await openEditor(facet({ name: 'material', label: 'Material' }));

        await app.show({ savedSlug: 'material' });
        await typeInto(nameField(), 'Fabric');

        expect(app.facet).toMatchObject({ label: 'Fabric', name: 'material' });
    });

    it('warns when it is edited by hand on a facet that is on the site', async () => {
        await openEditor(facet(), { savedSlug: 'brand' });
        expect(slugWarning()).toBe('');

        await typeInto(field('Slug'), 'maker');
        expect(slugWarning()).toBe('Pages, blocks and links that use the old slug brand stop finding this facet once you save.');

        // One message at a time: without a slug there is nothing to save yet.
        await typeInto(field('Slug'), '');
        expect(slugWarning()).toBe('');
        expect(field('Slug').closest('.hof-field').textContent).toContain('Slug required.');

        await typeInto(field('Slug'), 'brand');
        expect(slugWarning()).toBe('');
    });

    it('does not warn on a new facet, or once the new slug is on the site', async () => {
        const app = await openEditor(facet(), { savedSlug: 'brand' });
        await typeInto(field('Slug'), 'maker');

        await app.show({ savedSlug: 'maker' });
        expect(slugWarning()).toBe('');

        await act(async () => root.unmount());
        host.remove();
        await openEditor(facet({ name: 'material' }));
        await typeInto(field('Slug'), 'fabric');
        expect(slugWarning()).toBe('');
    });
});

describe('FacetEditor: what is wrong with a field', () => {
    // What a screen reader adds after the name of the field.
    const told = (el) => (el.getAttribute('aria-describedby') || '').split(' ').filter(Boolean)
        .map((id) => (document.getElementById(id) || { textContent: `[nothing has the ID ${id}]` }).textContent.trim())
        .join(' ').trim();
    const sourceList = () => host.querySelector('select[aria-label="Source"]');
    const dna = { display: 'visual_dna', kind: 'view', source: '', settings: {} };

    it.each([
        ['the name', { label: '' }, nameField, 'Name required.'],
        ['the source', { source: '' }, sourceList, 'Source required.'],
        ['the slug', { name: '' }, () => field('Slug'), 'Slug required.'],
        ['a slug that is too long', { name: 'a'.repeat(65) }, () => field('Slug'), 'Slug is too long. It can have up to 64 characters.'],
        ['the color facet', dna, () => field('Target color facet'), 'Pick a target color facet.'],
        ['a color facet without colors', { ...dna, settings: { target_facet: 'price' } }, () => field('Target color facet'), 'Pick a facet that shows colors.'],
    ])('is said with %s', async (_, over, el, error) => {
        await render(editor({ facet: facet(over), allFacets: [facet(over), facet({ name: 'price', display: 'range' })], availableDisplays: null }));

        expect(el().getAttribute('aria-invalid')).toBe('true');
        expect(told(el())).toContain(error);
    });

    it('is said at the type when the facet still has a source its type does not read, and choosing it again repairs it', async () => {
        await openEditor(facet({ display: 'pagination' }), { availableDisplays: null });
        expect(typeButton('Pagination').getAttribute('aria-invalid')).toBe('true');
        expect(told(typeButton('Pagination'))).toBe('This type reads no source. Choose it again under Type.');

        await click(typeButton('Pagination'));
        expect(host.querySelector('.hof-field-error, [aria-invalid="true"]')).toBeNull();
    });

    it('is said once: the error is not part of the name of the field as well', async () => {
        await render(editor({ facet: facet({ ...dna, name: '' }), availableDisplays: null }));

        expect([field('Slug'), field('Target color facet')].map((el) => el.getAttribute('aria-label'))).toEqual(['Slug', 'Target color facet']);
    });

    it('is said with a source typed by hand too', async () => {
        await render(editor({ facet: facet({ source: '' }) }));

        expect(told(host.querySelector('.hof-adv input'))).toBe('Source required.');
    });

    it('goes away with the problem, and the help stays', async () => {
        await render(editor({ savedSlug: 'maker' }));

        for (const el of [nameField(), sourceList(), field('Slug')]) expect(el.getAttribute('aria-invalid')).toBe('false');
        expect([told(nameField()), told(sourceList()), told(host.querySelector('.hof-adv input'))]).toEqual(['', '', '']);
        expect(told(field('Slug'))).toContain("The facet's name in shortcodes");
        expect(told(field('Slug'))).toContain('stop finding this facet once you save');
    });
});

describe('FacetEditor: a facet without a post type', () => {
    const old = facet({ post_type: undefined, display: 'dropdown', settings: { style: 'list' } });

    it('gets one without losing its source, type and settings', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange, facet: old }));

        await click(appliesTo('Products'));

        expect(onChange).toHaveBeenCalledWith({ post_type: 'product' });
    });

    it('keeps the one the index knew when its slug changes', async () => {
        const stats = { post_types: postTypes, facets: { brand: { post_type: 'product', status: 'indexed' } } };
        const app = await openEditor(old, { stats, savedSlug: 'brand' });

        await typeInto(field('Slug'), 'maker');

        expect(app.facet).toMatchObject({ name: 'maker', post_type: 'product', source: 'pa_brand' });
        expect(appliesTo('Products').getAttribute('aria-pressed')).toBe('true');
    });
});

describe('FacetEditor: types that read no source', () => {
    const brandFacet = facet({ settings: { style: 'buttons' } });

    it('leave every other type open', async () => {
        await openEditor(facet({ display: 'pagination', kind: 'view', source: '', settings: {} }));

        for (const label of ['Checkbox', 'Radio', 'Dropdown', 'Range', 'Search', 'Fluid swatches']) {
            expect(typeButton(label).disabled, label).toBe(false);
        }
        expect(host.textContent).toContain('Pagination doesn\'t read a source. Pick another type below to choose one.');
    });

    it('say that the number per page changes no list', async () => {
        await openEditor(facet({ display: 'pagination', kind: 'view', source: '', settings: {} }));

        expect(host.textContent).toContain("This doesn't change how many items a list shows.");
    });

    it('give the earlier source and settings back', async () => {
        const app = await openEditor(brandFacet);

        await click(typeButton('Pagination'));
        expect(app.facet).toMatchObject({ display: 'pagination', kind: 'view', source: '' });
        await typeInto(field('Per page (optional)'), '24');
        await click(typeButton('Radio'));

        expect(app.facet).toMatchObject({ display: 'radio', kind: 'taxonomy', source: 'pa_brand' });
        expect(app.facet.settings).toEqual({ style: 'buttons' });
        expect(host.querySelector('select[aria-label="Source"]').value).toBe('taxonomy:pa_brand');
    });

    it('ask for a source when the type chosen next cannot read the earlier one, which stays remembered', async () => {
        const app = await openEditor(brandFacet);

        await click(typeButton('Pagination'));
        await click(typeButton('Range'));
        expect(app.facet).toMatchObject({ display: 'range', kind: 'taxonomy', source: '' });
        expect(host.querySelector('select[aria-label="Source"]')).toBeTruthy();

        await click(typeButton('Pagination'));
        await click(typeButton('Checkbox'));
        expect(app.facet).toMatchObject({ display: 'checkbox', source: 'pa_brand', settings: { style: 'buttons' } });
    });

    it('do not bring a source back to another post type', async () => {
        const app = await openEditor(brandFacet);

        await click(typeButton('Pagination'));
        await click(appliesTo('Trail guides'));
        await click(typeButton('Pagination'));
        await click(typeButton('Checkbox'));

        expect(app.facet).toMatchObject({ post_type: 'guide', display: 'checkbox', source: '' });
    });

    it("do not bring one facet's source back to another", async () => {
        const pages = facet({ name: 'pages', label: 'Pages', display: 'pagination', kind: 'view', source: '', settings: {} });
        const app = await openEditor(brandFacet, { others: [pages] });
        await click(typeButton('Pagination'));
        const onChange = vi.fn();

        await act(async () => { root.render(editor({ facet: pages, allFacets: [pages, app.facet], onChange })); });
        await click(typeButton('Checkbox'));

        expect(onChange).toHaveBeenCalledWith({ display: 'checkbox', kind: 'taxonomy', settings: {} });
    });

    it('open a facet that was saved without a source', async () => {
        const app = await openEditor(facet({ display: 'pagination', kind: 'view', source: '', settings: {} }));

        await click(typeButton('Checkbox'));

        expect(app.facet).toMatchObject({ display: 'checkbox', kind: 'taxonomy', source: '' });
        expect(host.querySelector('select[aria-label="Source"]').disabled).toBe(false);
    });
});

// The filters read Match for every type, so a type without the choice must not hide one.
describe('FacetEditor: Match', () => {
    const category = {
        ...brand, id: 'taxonomy:product_cat', source: 'product_cat', title: 'Category', group: 'taxonomy', hierarchical: true, nested: true,
        template: { ...brand.template, name: 'category', label: 'Category', source: 'product_cat', display: 'hierarchy' },
    };
    const open = (settings, props, display = 'checkbox') =>
        openEditor(facet({ name: 'category', label: 'Category', source: 'product_cat', display, settings }), props);

    beforeEach(() => getSources.mockResolvedValue({ sources: [brand, category] }));

    it('goes with a type that has no such choice, and comes back with one that has', async () => {
        const app = await open({ match: 'all', style: 'buttons' });

        for (const label of ['Hierarchy', 'Pagination', 'Radio']) {
            await click(typeButton(label));
            expect(app.facet.settings, label).toEqual({ style: 'buttons' });
        }
        await click(typeButton('Fluid swatches'));
        expect(app.facet.settings).toEqual({ style: 'buttons', match: 'all' });
    });

    it('does not reach a matrix, which matches all of its own accord', async () => {
        const app = await open({ match: 'any' }, { availableDisplays: null });
        await click(typeButton('Intersection matrix'));

        expect(app.facet.display).toBe('matrix');
        expect(app.facet.settings).toEqual({});
    });

    it('comes back to a matrix as well, whose "any" has no control in here', async () => {
        const app = await open({ match: 'any' }, { availableDisplays: null }, 'matrix');
        for (const label of ['Checkbox', 'Radio', 'Pagination']) {
            await click(typeButton(label));
            await click(typeButton('Intersection matrix'));
            expect(app.facet, label).toMatchObject({ display: 'matrix', settings: { match: 'any' } });
        }

        await act(async () => {
            const select = host.querySelector('select[aria-label="Source"]');
            select.value = 'taxonomy:pa_brand';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await click(typeButton('Intersection matrix'));
        expect(app.facet).toMatchObject({ source: 'pa_brand', display: 'matrix' });
        expect(app.facet.settings, 'another source starts over').toEqual({});

        app.facet = { ...app.facet, settings: { match: 'any' } };
        await app.show();
        await click(typeButton('Pagination'));
        await click(appliesTo('Trail guides'));
        await click(typeButton('Pagination')); // from here every type can be chosen before the source
        await click(typeButton('Intersection matrix'));
        expect(app.facet).toMatchObject({ post_type: 'guide', display: 'matrix' });
        expect(app.facet.settings, 'so does another post type').toEqual({});
    });

    it('does not come back for another source or post type', async () => {
        const app = await open({ match: 'all' });
        await click(typeButton('Hierarchy'));
        await act(async () => {
            const select = host.querySelector('select[aria-label="Source"]');
            select.value = 'taxonomy:pa_brand';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await click(typeButton('Radio'));
        await click(typeButton('Checkbox'));
        expect(app.facet).toMatchObject({ source: 'pa_brand', display: 'checkbox' });
        expect(app.facet.settings).toEqual({});

        app.facet = { ...app.facet, display: 'checkbox', settings: { match: 'all' } };
        await app.show();
        await click(typeButton('Pagination'));
        await click(appliesTo('Trail guides'));
        await click(typeButton('Pagination'));
        await click(typeButton('Checkbox'));
        expect(app.facet).toMatchObject({ post_type: 'guide', display: 'checkbox' });
        expect(app.facet.settings).toEqual({});
    });

    it('is the one the facet had when you left the type, not one you discarded before', async () => {
        const app = await open({ match: 'all' });
        await click(typeButton('Hierarchy'));
        app.facet = { ...app.facet, display: 'checkbox', settings: {} }; // Discard
        await app.show();
        await click(typeButton('Hierarchy'));
        await click(typeButton('Checkbox'));

        expect(app.facet.settings).toEqual({});
    });
});

// `resolve` turns the IDs a relationship field stores into names. Anywhere else it empties the facet.
describe('FacetEditor: a source entered by hand', () => {
    const guides = {
        id: 'meta:related_guides', kind: 'meta', source: 'related_guides', group: 'field', integration: 'ACF', shape: 'options',
        title: 'Related guides', count: 3,
        template: { name: 'related_guides', label: 'Related guides', kind: 'meta', source: 'related_guides', display: 'checkbox', settings: { resolve: 'post' } },
    };
    const open = (source, settings) => openEditor(facet({ name: 'related', label: 'Related', kind: 'meta', source, settings }));
    const chooseKind = (kind) => act(async () => {
        field('Source kind').value = kind;
        field('Source kind').dispatchEvent(new Event('change', { bubbles: true }));
    });

    it('leaves behind how the one before turned IDs into names', async () => {
        getSources.mockResolvedValue({ sources: [guides] });
        const app = await open('related_guides', { match: 'all', resolve: 'post' });
        await typeInto(field('Source'), 'material');
        expect(app.facet).toMatchObject({ kind: 'meta', source: 'material' });
        expect(app.facet.settings).toEqual({ match: 'all' });

        await typeInto(field('Source'), 'related_guides');
        expect(app.facet.settings).toEqual({ match: 'all', resolve: 'post' });
        await chooseKind('taxonomy');
        expect(app.facet).toMatchObject({ kind: 'taxonomy', source: 'related_guides' });
        expect(app.facet.settings).toEqual({ match: 'all' });
    });

    it('brings it along when the list of sources says that this one needs it', async () => {
        getSources.mockResolvedValue({ sources: [guides] });
        const app = await open('material', {});
        await typeInto(field('Source'), 'related_guides');

        expect(app.facet.settings).toEqual({ resolve: 'post' });
    });

    it('gets it back when you undo the change, also when the list does not have this source', async () => {
        getSources.mockResolvedValue({ sources: [] });
        const app = await open('related_guides', { resolve: 'post' });
        await typeInto(field('Source'), 'related_guides2');
        expect(app.facet.settings).toEqual({});
        await typeInto(field('Source'), 'related_guides');

        expect(app.facet.settings).toEqual({ resolve: 'post' });
    });
});

describe('FacetEditor: before the index has answered', () => {
    it('says it is loading instead of asking for something', async () => {
        await render(editor({ postTypes: null, stats: null, facet: facet({ post_type: undefined }) }));

        expect(host.textContent).toContain('Loading post types…');
        expect(host.textContent).not.toContain('No post types are indexed yet');
        expect(host.textContent).not.toContain('Pick what this facet applies to');
    });

    it('does not make the preview wait for the list of sources', async () => {
        getSources.mockReturnValue(new Promise(() => {}));
        await render(editor({ facet: facet({ source: '', post_type: 'lesson' }) }));

        expect(host.querySelector('select[aria-label="Source"]').selectedOptions[0].textContent).toBe('Loading sources…');
        expect(host.querySelector('.hof-lp').textContent).toContain('Pick a source');
    });

    it('says nothing is indexed only when that is the answer', async () => {
        await render(editor({ postTypes: [], stats: { post_types: [], facets: {} }, facet: facet({ post_type: undefined }) }));

        expect(host.textContent).toContain('No post types are indexed yet.');
        expect(host.textContent).not.toContain('Loading post types…');
    });
});

describe('FacetEditor: Fluid swatches', () => {
    const color = {
        ...brand, id: 'taxonomy:pa_color', source: 'pa_color', title: 'Color', empty_terms: [],
        template: { ...brand.template, name: 'color', label: 'Color', source: 'pa_color' },
    };
    const category = {
        ...brand, id: 'taxonomy:product_cat', source: 'product_cat', title: 'Category', group: 'taxonomy', empty_terms: [],
        template: { ...brand.template, name: 'category', label: 'Category', source: 'product_cat' },
    };
    const swatches = (source) => facet({ name: 'swatches', source, display: 'swatch' });
    const help = () => [...host.querySelectorAll('.hof-field-help')].map((p) => p.textContent).find((t) => t.includes('color or image'));

    it('can be chosen for an attribute without colors, and say when to add them', async () => {
        getSources.mockResolvedValue({ sources: [color] });
        const app = await openEditor(facet({ name: 'color', label: 'Color', source: 'pa_color' }));

        expect(typeButton('Fluid swatches').querySelector('small').textContent).toBe('Add colors after saving');
        await click(typeButton('Fluid swatches'));

        expect(app.facet.display).toBe('swatch');
    });

    it('say where the colors of an attribute go', async () => {
        getSources.mockResolvedValue({ sources: [color] });
        await render(editor({ facet: swatches('pa_color') }));

        expect(help()).toBe(
            'No term has a color or image yet, so shoppers see first letters. Set the color or image on each term, ' +
            'under Products → Attributes → Color. The fields appear once this facet is saved.'
        );
    });

    it('say where the colors of another taxonomy go', async () => {
        getSources.mockResolvedValue({ sources: [{ ...category, visual: true }] });
        await render(editor({ facet: swatches('product_cat') }));

        expect(help()).toBe(
            'Set the color or image on each term: open Category in the Products menu and edit one. ' +
            'The fields appear once this facet is saved.'
        );
    });

    it('do not name a term meta key, which was the wrong one, on Visual DNA', async () => {
        await render(editor({ facet: facet({ display: 'visual_dna', kind: 'view', source: '' }) }));

        expect(host.textContent).not.toContain('swatch_color');
        expect(host.textContent).toContain('the color set on each term');
    });
});

describe('FacetEditor: words', () => {
    it('names a type in the list of color facets the way every other screen does', async () => {
        const color = facet({ name: 'color', label: 'Color', display: 'swatch' });
        await openEditor(facet({ name: 'dna', display: 'visual_dna', kind: 'view', source: '' }), { others: [color] });

        expect([...field('Target color facet').options].map((o) => o.textContent)).toEqual(['Pick a color facet', 'Color (Fluid swatches)']);
    });

    it.each([['with Pro', { availableDisplays: null }], ['without', {}]])('says neither slider nor HOF nor what only developers know, whatever the type, %s', async (_, props) => {
        const app = await openEditor(facet({ name: 'price', kind: 'meta', source: '_price', display: 'range' }), props);

        for (const { value } of TYPES) {
            app.facet = { ...app.facet, display: value };
            await app.show();
            expect(host.textContent, value).not.toMatch(/slider/i);
            expect(host.textContent, value).not.toMatch(/\bHOF\b/);
            expect(host.textContent, value).not.toMatch(/facet_value|boolean|timestamp|meta field|gamified/i);
        }
    });

    it('does not promise live products in the Playground, which shows sample cards of saved facets', async () => {
        await render(editor({ facet: facet({ display: 'swiper' }), availableDisplays: ['checkbox', 'swiper'] }));

        expect(host.textContent).not.toContain('live products');
        expect(host.textContent).toContain('Save this facet, then set its variant, card size, deck depth and animation in the Playground.');
    });

    it('does not send you to the Playground on a site that has none, because Pro is off', async () => {
        await render(editor({ facet: facet({ display: 'swiper' }), availableDisplays: ['checkbox'] }));

        expect(typeButton('Swipe deck').getAttribute('aria-pressed')).toBe('true');
        expect(host.textContent).not.toContain('Playground');
    });

    it('names the source in the preview the way the shop does', async () => {
        vi.useFakeTimers();
        await render(editor());
        await act(async () => { vi.advanceTimersByTime(150); });

        expect(host.querySelector('.hof-lp-stats').textContent).toBe('1,200 products · Brand · 4.2 ms');
    });

    it('names it when it has no values too', async () => {
        vi.useFakeTimers();
        previewFacet.mockResolvedValue(answer({ values: [] }));
        await render(editor());
        await act(async () => { vi.advanceTimersByTime(150); });

        expect(host.querySelector('.hof-pv-facet .hof-empty-state').textContent)
            .toBe('No values yet. Tag some products with a Brand and they appear here.');
    });

    it('gives the source picker the same names', async () => {
        await render(editor());
        const opts = [...host.querySelectorAll('select[aria-label="Source"] option')].map((o) => o.textContent);

        expect(opts).toContain('Brand (pa_brand), 8 values');
        expect(opts).toContain('WooCommerce price');
    });
});

describe('FacetEditor: Place it', () => {
    const cards = () => [...host.querySelectorAll('.hof-place-card')];

    it('has the heading that every section outside a card has', async () => {
        await render(editor());

        expect(host.querySelector('h2.hof-dash-section-label').textContent).toBe('Place it');
    });

    it('copies the shortcode, and says what to do when the browser does not allow it', async () => {
        vi.useFakeTimers();
        const no = new Error('no');
        const writeText = vi.fn().mockRejectedValueOnce(no).mockRejectedValueOnce(no).mockResolvedValue();
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
        await openEditor(facet());
        const copy = cards()[0].querySelector('button');
        const alert = () => cards()[0].querySelector('[role="alert"]');
        const said = () => cards()[0].querySelector('[role="status"]').textContent;
        const later = () => act(async () => { vi.advanceTimersByTime(2000); });

        await click(copy);
        const first = alert();
        expect(first.textContent).toBe('Could not copy. Select the shortcode and copy it by hand.');
        expect(copy.textContent).toBe('Copy');
        await later();
        expect(alert(), 'stays until the next try').toBe(first);

        await click(copy);
        expect(alert().textContent).toBe(first.textContent);
        expect(alert(), 'a new one, so it is read out again').not.toBe(first);

        await click(copy);
        expect(writeText).toHaveBeenLastCalledWith('[hof_facet name="brand"]');
        expect(alert()).toBeNull();
        expect([copy.textContent, said()]).toEqual(['Copied', 'Copied']);
        await later();
        expect([copy.textContent, said()]).toEqual(['Copy', '']);
    });
    const card = (name) => cards().find((c) => c.querySelector('b').textContent === name).textContent;

    it('covers every way to place a facet, and says which slug to enter', async () => {
        await render(editor({ facet: facet({ name: 'shop-brand' }) }));

        expect(cards().map((c) => c.querySelector('b').textContent))
            .toEqual(['Shortcode', 'Block editor', 'Bricks', 'Elementor', 'Divi', 'Breakdance']);
        expect(card('Block editor')).toContain('Add the Hooked Facet block and enter shop-brand as the facet slug.');
        expect(card('Bricks')).toContain('Add the Hooked Facet element and enter shop-brand as the facet slug.');
        expect(card('Elementor')).toContain('Add the Hooked Facet widget and enter shop-brand as the facet slug.');
        expect(card('Divi')).toContain('Add the Hooked Facet module and enter shop-brand as the facet slug.');
        expect(card('Breakdance')).toContain('Put the shortcode in a Shortcode element.');
    });

    it('says how the list of results learns about the filters', async () => {
        await render(editor({ facet: facet({ post_type: 'guide' }) }));

        expect(card('Bricks')).toContain('add hof under Style → CSS classes');
        expect(card('Elementor')).toContain('set Query ID to hof');
        expect(card('Breakdance')).toContain("return hof_breakdance_query_args( [ 'post_type' => 'guide' ] );");
    });
});

describe('FacetEditor: a list of sources that does not load', () => {
    const alert = () => host.querySelector('.hof-step [role="alert"]');
    const says = () => alert().querySelector('span').textContent;

    it('says why, and can be tried again', async () => {
        getSources.mockRejectedValueOnce(new Error('502')).mockRejectedValueOnce(new Error('503'));
        await openEditor(facet());
        const again = () => alert().querySelector('button');
        expect(says()).toBe('Could not load the list of sources: 502');

        again().focus();
        await click(again());
        expect(says(), 'still no answer').toBe('Could not load the list of sources: 503');

        again().focus();
        await click(again());
        expect(alert()).toBeNull();
        expect(getSources).toHaveBeenCalledTimes(3);
        expect(document.activeElement.textContent, 'the button is gone, the keyboard is still here').toBe('Source');
    });

    it('loads by itself after the next save', async () => {
        getSources.mockRejectedValueOnce(new Error('Your WordPress session has expired.'));
        const app = await openEditor(facet());
        expect(says()).toBe('Could not load the list of sources: Your WordPress session has expired.');

        await app.show({ saved: [] });
        expect(alert()).toBeNull();
        expect(getSources).toHaveBeenCalledTimes(2);

        await app.show({ saved: [] });
        expect(getSources, 'a list that is there is left alone').toHaveBeenCalledTimes(2);
    });
});

describe('FacetEditor: choosing a source', () => {
    it('fills in a slug that is still free', async () => {
        const blank = { name: '', label: '', kind: 'taxonomy', source: '', display: 'checkbox', post_type: 'product' };
        const app = await openEditor(blank, { others: [facet()] });
        const select = host.querySelector('select[aria-label="Source"]');

        await act(async () => {
            select.value = 'taxonomy:pa_brand';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });

        expect(app.facet).toMatchObject({ name: 'brand-2', label: 'Brand', source: 'pa_brand' });
    });
});

describe('LivePreview', () => {
    it('waits 150 ms before querying', async () => {
        vi.useFakeTimers();
        await render(createElement(LivePreview, { facet: facet(), postType: 'product' }));

        expect(previewFacet).not.toHaveBeenCalled();
        await act(async () => { vi.advanceTimersByTime(149); });
        expect(previewFacet).not.toHaveBeenCalled();
        await act(async () => { vi.advanceTimersByTime(1); });
        expect(previewFacet).toHaveBeenCalledTimes(1);
    });

    it('sends the unsaved config and renders real values and results', async () => {
        vi.useFakeTimers();
        await render(createElement(LivePreview, { facet: facet({ name: '' }), postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(150); });

        const [sent] = previewFacet.mock.calls[0];
        expect(sent).toMatchObject({ name: 'preview', kind: 'taxonomy', source: 'pa_brand', display: 'checkbox', post_type: 'product' });
        expect(host.querySelector('.hof-lp-count').textContent).toBe('15 of 1,200 products');
        expect(host.querySelectorAll('.hof-pv-row')).toHaveLength(2);
        expect(host.querySelector('.hof-lp-card b').textContent).toBe('Summit shell');
        expect(host.querySelector('.hof-lp-stats').textContent).toContain('4.2 ms');
    });

    it('re-queries when the preview facet is used, once per burst', async () => {
        vi.useFakeTimers();
        await render(createElement(LivePreview, { facet: facet(), postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(150); });
        previewFacet.mockClear();
        previewFacet.mockResolvedValue(answer({ count: 4 }));

        const alder = [...host.querySelectorAll('.hof-pv-row')].find((r) => r.textContent.includes('Alder')).querySelector('input');
        await act(async () => alder.click());
        await act(async () => { vi.advanceTimersByTime(100); });
        const tundra = [...host.querySelectorAll('.hof-pv-row')].find((r) => r.textContent.includes('Tundra')).querySelector('input');
        await act(async () => tundra.click());
        await act(async () => { vi.advanceTimersByTime(150); });

        expect(previewFacet).toHaveBeenCalledTimes(1);
        expect(previewFacet.mock.calls[0][1]).toMatchObject({ values: ['alder', 'tundra'], match: 'any' });
    });

    it('passes the facet\'s match mode with the selection', async () => {
        vi.useFakeTimers();
        await render(createElement(LivePreview, { facet: facet({ settings: { match: 'all' } }), postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(150); });

        expect(previewFacet.mock.calls[0][1].match).toBe('all');
    });

    it('drops a stale response that arrives after a newer request', async () => {
        vi.useFakeTimers();
        let resolveFirst;
        previewFacet.mockImplementationOnce(() => new Promise((r) => { resolveFirst = r; }));
        previewFacet.mockResolvedValueOnce(answer({ count: 2 }));
        await render(createElement(LivePreview, { facet: facet(), postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(150); });

        const alder = [...host.querySelectorAll('.hof-pv-row')];
        expect(alder).toHaveLength(0); // first response still pending

        // A change while the first is in flight (re-render with a new source).
        await act(async () => {
            root.render(createElement(LivePreview, { facet: facet({ source: 'pa_color' }), postType: 'product' }));
        });
        await act(async () => { vi.advanceTimersByTime(150); });
        expect(host.querySelector('.hof-lp-count').textContent).toBe('2 of 1,200 products');

        await act(async () => resolveFirst(answer({ count: 999 })));
        expect(host.querySelector('.hof-lp-count').textContent).toBe('2 of 1,200 products');
    });

    it('shows the empty state when the facet has no values yet', async () => {
        vi.useFakeTimers();
        previewFacet.mockResolvedValue(answer({ values: [], count: 84, total: 84, post_type: { slug: 'guide', label: 'trail guides' } }));
        await render(createElement(LivePreview, { facet: facet({ source: 'season' }), postType: 'guide' }));
        await act(async () => { vi.advanceTimersByTime(150); });

        expect(host.querySelector('.hof-pv-facet .hof-empty-state').textContent)
            .toBe('No values yet. Tag some trail guides with a season and they appear here.');
    });

    it('asks for a source instead of querying when none is chosen', async () => {
        vi.useFakeTimers();
        await render(createElement(LivePreview, { facet: facet({ source: '' }), postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(500); });

        expect(previewFacet).not.toHaveBeenCalled();
        expect(host.textContent).toContain('Pick a source');
    });

    it('does not promise a type that shoppers get nothing of, because Pro is off', async () => {
        const note = async (display, availableDisplays) => {
            await openEditor(facet({ display }), { availableDisplays });
            return [...host.querySelectorAll('.hof-lp > .hof-preview-note')].at(-1).textContent;
        };

        expect(await note('swiper', ['checkbox'])).toBe("Shoppers don't see this facet without the Pro add-on.");
        expect(await note('pagination', ['checkbox'])).toBe("Shoppers don't see this facet. Its type isn't available on your site.");
        expect(await note('swiper', ['checkbox', 'swiper'])).toBe('This type has no live preview. On your site it runs against your content.');
    });

    it.each([
        [{}, 'Pick a target color facet first.'],
        [{ target_facet: 'color' }, 'Shoppers pick a color or drop a photo and see the products whose images come closest. ' +
            'Until the images are indexed, the color facet filters by its closest color.'],
    ])('says what Visual DNA does with the settings %o', async (settings, note) => {
        await render(createElement(LivePreview, { facet: facet({ display: 'visual_dna', kind: 'view', source: '', settings }), postType: 'product' }));

        expect(host.querySelector('.hof-preview .hof-preview-note').textContent).toBe(note);
    });

    it('makes up no values for a type that another plugin adds', async () => {
        await render(createElement(LivePreview, { facet: facet({ display: 'compass' }), postType: 'product', available: ['compass'] }));

        expect(host.textContent).toBe('PreviewThis type has no live preview. On your site it runs against your content.');
    });

    it('does not query for types it can only illustrate', async () => {
        vi.useFakeTimers();
        await render(createElement(LivePreview, { facet: facet({ display: 'pagination', kind: 'view', source: '' }), postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(500); });

        expect(previewFacet).not.toHaveBeenCalled();
        expect(host.querySelector('.hof-preview')).toBeTruthy();
    });

    it('starts the selection over when the source changes', async () => {
        vi.useFakeTimers();
        await render(createElement(LivePreview, { facet: facet(), postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(150); });
        const alder = [...host.querySelectorAll('.hof-pv-row')].find((r) => r.textContent.includes('Alder')).querySelector('input');
        await act(async () => alder.click());
        await act(async () => { vi.advanceTimersByTime(150); });
        previewFacet.mockClear();

        await act(async () => {
            root.render(createElement(LivePreview, { facet: facet({ source: 'pa_color' }), postType: 'product' }));
        });
        await act(async () => { vi.advanceTimersByTime(150); });

        expect(previewFacet.mock.calls[0][1].values).toEqual([]);
    });
});

describe('StaticPreview', () => {
    it.each([
        ['swiper', 2], ['visual_dna', 2], ['ask', 2], ['spin_the_wheel', 0], ['matrix', 0], ['saved_bin', 0], ['pagination', 0],
    ])('%s: draws its icons, because a character looks different on every system', async (display, icons) => {
        await render(createElement(StaticPreview, { facet: facet({ display }) }));

        expect(host.textContent.replace('Settings → Ask', '')).not.toMatch(/[\u2190-\u21ff\u25a0-\u27bf\u2b00-\u2bff]|\p{Extended_Pictographic}/u);
        expect([...host.querySelectorAll('svg')].map((svg) => svg.getAttribute('aria-hidden'))).toEqual(Array(icons).fill('true'));
    });
});

describe('LivePreview: a request that fails', () => {
    const settle = () => act(async () => { vi.advanceTimersByTime(150); });
    const show = (over = {}) => createElement(LivePreview, { facet: facet(over), postType: 'product' });
    const alert = () => host.querySelector('[role="alert"]');
    const pill = () => host.querySelector('.hof-lp-head .hof-pill');
    const count = () => host.querySelector('.hof-lp-count');
    beforeEach(() => { vi.useFakeTimers(); });

    it('is neither loading nor live, and can be tried again', async () => {
        previewFacet.mockRejectedValueOnce(new Error('502'));
        await render(show());
        expect(host.querySelector('.hof-lp-stats').textContent).toBe('Loading…');
        await settle();
        expect(alert().textContent).toContain('Could not update the preview: 502');
        expect([pill().textContent, pill().className.trim()]).toEqual(['Not updated', 'hof-pill']);
        expect(host.textContent).not.toContain('Loading');

        const again = [...alert().querySelectorAll('button')].find((b) => b.textContent === 'Try again');
        again.focus();
        await click(again);
        expect(pill().textContent).toBe('Updating');
        await settle();
        expect(alert()).toBeNull();
        expect(pill().textContent).toBe('Live');
        expect(count().textContent).toBe('15 of 1,200 products');
        expect(host.contains(document.activeElement), 'the button is gone, the keyboard is still here').toBe(true);
    });

    it('tries again by itself after a save, because then the server answers again', async () => {
        const afterSave = () => act(async () => { root.render(createElement(LivePreview, { facet: facet(), postType: 'product', saved: [] })); });
        previewFacet.mockRejectedValueOnce(new Error('Your WordPress session has expired.'));
        await render(show());
        await settle();
        expect(pill().textContent).toBe('Not updated');

        await afterSave();
        await settle();
        expect(alert()).toBeNull();
        expect(pill().textContent).toBe('Live');

        previewFacet.mockClear();
        await afterSave();
        await settle();
        expect(previewFacet, 'a preview that is fine is left alone').not.toHaveBeenCalled();
    });

    it('leaves the last good results in view, and says that they are not up to date', async () => {
        await render(show());
        await settle();
        previewFacet.mockRejectedValueOnce(new Error('502'));
        await act(async () => { root.render(show({ settings: { match: 'all' } })); });
        await settle();

        expect(count().textContent).toBe('15 of 1,200 products');
        expect(pill().textContent).toBe('Not updated');
    });

    it('does not pass off the results of one source as those of another', async () => {
        await render(show());
        await settle();
        previewFacet.mockRejectedValueOnce(new Error('502'));
        await act(async () => { root.render(show({ label: 'Color', source: 'pa_color' })); });
        await settle();

        expect(alert()).toBeTruthy();
        expect(host.textContent).not.toContain('Alder');
        expect(count()).toBeNull();
    });
});

describe('LivePreview: works like the facet in the shop', () => {
    const shoes = [
        { value: 'shoes', label: 'Shoes', count: 9, term_id: 1, parent_id: null },
        { value: 'boots', label: 'Boots', count: 5, term_id: 2, parent_id: 1 },
        { value: 'winter', label: 'Winter boots', count: 2, term_id: 3, parent_id: 2 },
        { value: 'sandals', label: 'Sandals', count: 4, term_id: 4, parent_id: 1 },
        { value: 'hats', label: 'Hats', count: 3, term_id: 5, parent_id: null },
    ];
    const settle = () => act(async () => { vi.advanceTimersByTime(150); });
    const open = async (over, data) => {
        vi.useFakeTimers();
        previewFacet.mockResolvedValue(answer(data));
        await render(createElement(LivePreview, { facet: facet(over), postType: 'product' }));
        await settle();
    };
    const box = (label) => [...host.querySelectorAll('.hof-pv-row')].find((r) => r.textContent.startsWith(label)).querySelector('input');
    const tick = async (...labels) => { for (const label of labels) await click(box(label)); };
    const ticked = () => shoes.filter((v) => box(v.label).checked).map((v) => v.label);
    const input = (label) => host.querySelector(`input[aria-label="${label}"]`);
    const selection = () => previewFacet.mock.calls.at(-1)[1];
    const countLine = () => host.querySelector('.hof-lp-count').textContent;

    it('hierarchy: ticking a parent unticks everything below it and nothing else', async () => {
        await open({ display: 'hierarchy' }, { values: shoes });
        await tick('Winter boots', 'Sandals', 'Hats');
        expect(ticked()).toEqual(['Winter boots', 'Sandals', 'Hats']);

        await tick('Shoes');
        await settle();

        expect(ticked()).toEqual(['Shoes', 'Hats']);
        expect(selection().values).toEqual(['hats', 'shoes']);
    });

    it('hierarchy: ticking a child unticks every parent above it', async () => {
        await open({ display: 'hierarchy' }, { values: shoes });
        await tick('Shoes', 'Hats', 'Winter boots');
        expect(ticked()).toEqual(['Winter boots', 'Hats']);

        await tick('Sandals');
        expect(ticked()).toEqual(['Winter boots', 'Sandals', 'Hats']);

        await tick('Winter boots');
        expect(ticked()).toEqual(['Sandals', 'Hats']);
    });

    it('hierarchy: stands in the order of the shop, most products first, and children below their parent', async () => {
        await open({ display: 'hierarchy' }, { values: shoes });

        expect([...host.querySelectorAll('.hof-pv-row')].map((r) => r.textContent)).toEqual(['Shoes9', 'Boots5', 'Winter boots2', 'Sandals4', 'Hats3']);
    });

    it('hierarchy: values that are not terms are picked one by one', async () => {
        const plain = [{ value: 'a', label: 'Alpha', count: 1, term_id: null, parent_id: null }, { value: 'b', label: 'Beta', count: 1, term_id: null, parent_id: null }];
        await open({ display: 'hierarchy', kind: 'meta', source: 'model' }, { values: plain });
        await tick('Alpha', 'Beta');
        await settle();

        expect(selection().values).toEqual(['a', 'b']);
    });

    it('radio: starts with Any, which is picked until a value is and clears it again', async () => {
        await open({ display: 'radio' }, { values: shoes.slice(0, 2) });
        const picked = () => [...host.querySelectorAll('.hof-pv-row')].filter((r) => r.querySelector('input').checked).map((r) => r.textContent);
        expect([...host.querySelectorAll('.hof-pv-row')].map((r) => r.textContent)).toEqual(['Any', 'Shoes9', 'Boots5']);
        expect(picked()).toEqual(['Any']);

        await tick('Boots');
        await settle();
        expect([picked(), selection().values]).toEqual([['Boots5'], ['boots']]);

        await tick('Boots');
        expect(picked(), 'a second click changes nothing').toEqual(['Boots5']);

        await tick('Any');
        await settle();
        expect([picked(), selection().values]).toEqual([['Any'], []]);
    });

    it('checkbox: has no Any', async () => {
        await open({ display: 'checkbox' }, { values: shoes.slice(0, 1) });

        expect([...host.querySelectorAll('.hof-pv-row')].map((r) => r.textContent)).toEqual(['Shoes9']);
    });

    it('checkbox: a parent and its child can be picked together', async () => {
        await open({ display: 'checkbox' }, { values: shoes });
        await tick('Shoes', 'Boots');

        expect(ticked()).toEqual(['Shoes', 'Boots']);
    });

    it('range: has two number boxes with the lowest and highest value as hints', async () => {
        await open({ label: 'Price', kind: 'meta', source: '_price', display: 'range' }, { values: [], bounds: { min: 12, max: 1400 } });

        expect([...host.querySelectorAll('.hof-pv-facet input')].map((i) => [i.type, i.placeholder, i.getAttribute('aria-label'), i.className])).toEqual([
            ['number', '12', 'Price, minimum', 'hof-input'],
            ['number', '1400', 'Price, maximum', 'hof-input'],
        ]);
        expect(host.querySelector('.hof-pv-facet').textContent).toContain('Range: 12 \u2013 1400');
    });

    it('range: filters by either box and says so in words', async () => {
        await open({ label: 'Price', kind: 'meta', source: '_price', display: 'range' }, { values: [], bounds: { min: 12, max: 1400 } });

        await typeInto(input('Price, minimum'), '20');
        await settle();
        expect(selection()).toMatchObject({ min: 20, max: null });
        expect(countLine()).toBe('15 of 1,200 products · from 20');

        await typeInto(input('Price, maximum'), '1000');
        await settle();
        expect(selection()).toMatchObject({ min: 20, max: 1000 });
        expect(countLine()).toBe('15 of 1,200 products · from 20 to 1,000');

        await typeInto(input('Price, minimum'), '');
        await settle();
        expect(selection()).toMatchObject({ min: null, max: 1000 });
        expect(countLine()).toBe('15 of 1,200 products · up to 1,000');
    });

    it('date range: says dates, not seconds', async () => {
        await open({ label: 'Released', kind: 'meta', source: 'released', display: 'date_range' }, { values: [], bounds: { min: 1767225600, max: 1798675200 } });

        await typeInto(input('Released from'), '2026-03-01');
        await settle();

        expect(selection().min).toBe(1772323200);
        expect(countLine()).toBe('15 of 1,200 products · from 2026-03-01');
    });

    it('date range: the last day counts in full', async () => {
        await open({ label: 'Released', kind: 'meta', source: 'released', display: 'date_range' }, { values: [], bounds: { min: 1767225600, max: 1798675200 } });

        await typeInto(input('Released to'), '2026-03-01');
        await settle();

        expect(new Date(selection().max * 1000).toISOString()).toBe('2026-03-01T23:59:59.000Z');
        expect(input('Released to').value).toBe('2026-03-01');
        expect(countLine()).toBe('15 of 1,200 products · up to 2026-03-01');
    });

    it('date range: a year with one digit too many filters nothing, and breaks nothing', async () => {
        await open({ label: 'Released', kind: 'meta', source: 'released', display: 'date_range' }, { values: [], bounds: { min: 1767225600, max: 1798675200 } });

        for (const label of ['Released from', 'Released to']) {
            await typeInto(input(label), '20255-12-24');
            await settle();
            expect(selection(), label).toMatchObject({ min: null, max: null });
            expect(countLine(), label).toBe('15 of 1,200 products');
        }
    });

    const tiles = () => [...host.querySelectorAll('.hof-pv-tile')];

    it('swatches: are tiles with their name and number, larger the more products they have', async () => {
        await open({ display: 'swatch' }, { values: [
            { value: 'red', label: 'Red', count: 1600, color: '#c00' }, { value: 'ecru', label: 'ecru', count: 100 }, { value: 'tan', label: 'Tan', count: 400, color: 'tan' },
        ] });

        // The first letter stands in for a color, as in the shop.
        expect(tiles().map((t) => [...t.children].map((part) => part.textContent))).toEqual([['', 'Red', '1,600'], ['E', 'ecru', '100'], ['', 'Tan', '400']]);
        expect(tiles().map((t) => Number(t.style.getPropertyValue('--weight')))).toEqual([1, 0, 1 / 3]);
    });

    it('swatches: with the same number each, all are of full size', async () => {
        await open({ display: 'swatch' }, { values: [{ value: 'red', label: 'Red', count: 4 }, { value: 'tan', label: 'Tan', count: 4 }] });

        expect(tiles().map((t) => t.style.getPropertyValue('--weight'))).toEqual(['1', '1']);
    });

    it('dropdown: writes its counts like the rest of the screen', async () => {
        await open({ display: 'dropdown' }, { values: [{ value: 'red', label: 'Red', count: 1200 }] });

        expect([...host.querySelector('.hof-pv-select').options].map((o) => o.textContent)).toEqual(['Any', 'Red (1,200)']);
    });

    it('writes the total and the time like the rest of the screen', async () => {
        await open({}, { ms: 4 });

        expect(host.querySelector('.hof-lp-stats').textContent).toBe('1,200 products · pa_brand · 4.0 ms');
    });

    it.each([['with values', {}], ['without', { values: [] }]])('calls a facet that has no name yet Untitled facet, %s', async (_, data) => {
        await open({ name: '', label: '' }, data);

        expect(host.querySelector('.hof-pv-title').textContent).toBe('Untitled facet');
    });

    it('swatches: an image wins over a color', async () => {
        await open({ display: 'swatch' }, { values: [{ value: 'tweed', label: 'Tweed', count: 2, color: '#c00', image: 'https://shop.test/tweed.jpg' }] });
        const swatch = host.querySelector('.hof-pv-swatch');

        expect(swatch.style.background).toContain('https://shop.test/tweed.jpg');
        expect(swatch.textContent).toBe('');
    });

    it('toggle: is a switch with the name of the facet and its state', async () => {
        await open({ label: 'Featured', display: 'toggle', settings: { true_value: 'featured', on_label: 'Featured only', off_label: 'All products' } });
        const button = () => host.querySelector('.hof-pv-toggle [role="switch"]');
        const state = () => host.querySelector('.hof-pv-state').textContent;

        expect([button().getAttribute('aria-label'), button().getAttribute('aria-checked'), state()]).toEqual(['Featured', 'false', 'All products']);

        await click(button());

        expect([button().getAttribute('aria-checked'), state()]).toEqual(['true', 'Featured only']);
    });

    it('does not say there are no values while the answer for another source is on its way', async () => {
        await open();
        previewFacet.mockResolvedValue(answer({ values: [], bounds: { min: null, max: null } }));

        const next = facet({ label: 'Price', kind: 'meta', source: '_price', display: 'range' });
        await act(async () => { root.render(createElement(LivePreview, { facet: next, postType: 'product' })); });
        expect(host.textContent).not.toContain('No values yet');

        await settle();
        expect(host.textContent).toContain('No values yet');
    });

    it('stays in view while the form scrolls on wide screens, and scrolls inside itself when it is taller', () => {
        const here = dirname(fileURLToPath(import.meta.url));
        const css = readFileSync(resolve(here, '../../admin/src/styles/admin.css'), 'utf8');
        const rule = css.match(/@container facets-content \(min-width: 821px\) \{\s*\.hof-ed-grid > \.hof-preview-panel \{([^}]*)\}/)?.[1];

        expect(rule).toMatch(/position: sticky;\s*top: 52px;/);
        expect(rule).toMatch(/max-height: calc\(100vh - 72px\);\s*overflow-y: auto;/);
    });
});

describe('FacetEditor — button style', () => {
    const row = (label) => [...host.querySelectorAll('.hof-row')].find((r) => r.querySelector('span').textContent.startsWith(label));
    const seg = (label, text) => [...row(label).querySelectorAll('.hof-seg button')].find((b) => b.textContent === text);

    it('offers Style (List / Buttons) for checkbox and radio only', async () => {
        await render(editor());
        expect(row('Style')).toBeTruthy();
        expect([...row('Style').querySelectorAll('button')].map((b) => b.textContent)).toEqual(['List', 'Buttons']);
        expect(seg('Style', 'List').getAttribute('aria-pressed')).toBe('true');

        await act(async () => root.unmount());
        host.remove();
        await render(editor({ facet: facet({ display: 'radio' }) }));
        expect(row('Style')).toBeTruthy();

        await act(async () => root.unmount());
        host.remove();
        await render(editor({ facet: facet({ display: 'dropdown' }) }));
        expect(row('Style')).toBeUndefined();
    });

    it('hides Shape, Fill, Count and Show empty until Style is Buttons', async () => {
        await render(editor());

        for (const label of ['Shape', 'Fill', 'Count on the button', 'Show values with no results']) {
            expect(row(label), label).toBeUndefined();
        }
        expect(host.textContent).not.toContain('hof-facet--brand');
    });

    it('shows them with the stored defaults when Style is Buttons', async () => {
        await render(editor({ facet: facet({ settings: { style: 'buttons' } }) }));

        expect(seg('Shape', 'Pill').getAttribute('aria-pressed')).toBe('true');
        expect(seg('Fill', 'Outline').getAttribute('aria-pressed')).toBe('true');
        expect(row('Count on the button').querySelector('[role="switch"]').getAttribute('aria-checked')).toBe('true');
        expect(row('Show values with no results').querySelector('[role="switch"]').getAttribute('aria-checked')).toBe('true');
    });

    it('writes each option to settings under the documented keys', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange, facet: facet({ settings: { style: 'buttons' } }) }));

        await act(async () => seg('Shape', 'Square').click());
        expect(onChange).toHaveBeenLastCalledWith({ settings: { style: 'buttons', button_shape: 'square' } });

        await act(async () => seg('Fill', 'Tinted').click());
        expect(onChange).toHaveBeenLastCalledWith({ settings: { style: 'buttons', button_fill: 'tinted' } });

        await act(async () => row('Count on the button').querySelector('[role="switch"]').click());
        expect(onChange).toHaveBeenLastCalledWith({ settings: { style: 'buttons', button_count: false } });

        await act(async () => row('Show values with no results').querySelector('[role="switch"]').click());
        expect(onChange).toHaveBeenLastCalledWith({ settings: { style: 'buttons', show_empty: false } });

        await act(async () => seg('Style', 'List').click());
        expect(onChange).toHaveBeenLastCalledWith({ settings: { style: 'list' } });
    });

    it('keeps other settings when the style changes', async () => {
        const onChange = vi.fn();
        await render(editor({ onChange, facet: facet({ settings: { match: 'all' } }) }));

        await act(async () => seg('Style', 'Buttons').click());

        expect(onChange).toHaveBeenLastCalledWith({ settings: { match: 'all', style: 'buttons' } });
    });

    it('explains where the colors come from and names the per-facet class', async () => {
        const onOpenTokens = vi.fn();
        await render(editor({ onOpenTokens, facet: facet({ settings: { style: 'buttons' } }) }));
        const note = host.querySelector('.hof-btn-note');

        expect(note.textContent).toContain('Colors, radius and font come from Styles');
        expect(note.querySelector('code').textContent).toBe('hof-facet--brand');

        await act(async () => note.querySelector('button').click());
        expect(onOpenTokens).toHaveBeenCalled();
    });

    it('has a tooltip on Style and on Show values with no results', async () => {
        await render(editor({ facet: facet({ settings: { style: 'buttons' } }) }));
        const tips = [...host.querySelectorAll('.hof-row .hof-tip')].map((t) => t.dataset.tip);

        expect(tips.some((t) => t.startsWith('List is the classic checkbox or radio column'))).toBe(true);
        expect(tips.some((t) => t.startsWith('On: a value with zero matches still renders'))).toBe(true);
    });
});

describe('LivePreview — button style', () => {
    const buttonsFacet = (settings = {}) => facet({ settings: { style: 'buttons', ...settings } });
    const run = async (f, ans = answer()) => {
        vi.useFakeTimers();
        previewFacet.mockResolvedValue(ans);
        await render(createElement(LivePreview, { facet: f, postType: 'product' }));
        await act(async () => { vi.advanceTimersByTime(150); });
    };
    const buttons = () => [...host.querySelectorAll('.hof-pv-btn')];

    it('renders the values as buttons with counts, not a list', async () => {
        await run(buttonsFacet());

        expect(host.querySelector('.hof-pv-list')).toBeNull();
        expect(buttons().map((b) => b.textContent)).toEqual(['Alder4', 'Tundra0']);
        expect(buttons()[0].className).toContain('hof-pv-btn--pill hof-pv-btn--outline');
    });

    it('dims a value with no results when Show empty is on (Tundra)', async () => {
        await run(buttonsFacet({ show_empty: true }));
        const tundra = buttons().find((b) => b.textContent.startsWith('Tundra'));

        expect(tundra.disabled).toBe(true);
        expect(tundra.classList.contains('is-empty')).toBe(true);
    });

    it('omits it when Show empty is off', async () => {
        await run(buttonsFacet({ show_empty: false }));

        expect(buttons().map((b) => b.textContent)).toEqual(['Alder4']);
    });

    it('drops the counts when Count on the button is off', async () => {
        await run(buttonsFacet({ button_count: false }));

        expect(host.querySelector('.hof-pv-btn-count')).toBeNull();
        expect(buttons()[0].textContent).toBe('Alder');
    });

    it('applies shape and fill', async () => {
        await run(buttonsFacet({ button_shape: 'square', button_fill: 'tinted' }));

        expect(buttons()[0].className).toContain('hof-pv-btn--square hof-pv-btn--tinted');
    });

    it('toggles a value and re-queries, like the public facet', async () => {
        await run(buttonsFacet());
        previewFacet.mockClear();

        await act(async () => buttons()[0].click());
        await act(async () => { vi.advanceTimersByTime(150); });

        expect(buttons()[0].getAttribute('aria-pressed')).toBe('true');
        expect(previewFacet.mock.calls[0][1].values).toEqual(['alder']);
    });

    it('radio: pressing the selected button clears it', async () => {
        await run(facet({ display: 'radio', settings: { style: 'buttons' } }));

        await act(async () => buttons()[0].click());
        expect(buttons()[0].getAttribute('aria-pressed')).toBe('true');
        await act(async () => buttons()[0].click());

        expect(buttons()[0].getAttribute('aria-pressed')).toBe('false');
    });

    it('radio: only one button is pressed at a time', async () => {
        const ans = answer({ values: [
            { value: 'alder', label: 'Alder', count: 4, term_id: 1, parent_id: null, depth: 0 },
            { value: 'orin', label: 'Orin', count: 2, term_id: 2, parent_id: null, depth: 0 },
        ] });
        await run(facet({ display: 'radio', settings: { style: 'buttons' } }), ans);

        await act(async () => buttons()[0].click());
        await act(async () => buttons()[1].click());

        expect(buttons().map((b) => b.getAttribute('aria-pressed'))).toEqual(['false', 'true']);
    });
});
