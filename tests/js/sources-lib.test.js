import { describe, expect, it } from 'vitest';
import {
    TYPES,
    defaultType,
    explainer,
    explainerText,
    findSource,
    fitReason,
    sourceOptionLabel,
    sourcePatch,
    typeDef,
    typeState,
} from '../../admin/src/lib/sources.js';

const brand = {
    id: 'taxonomy:pa_brand', kind: 'taxonomy', source: 'pa_brand', group: 'attribute', shape: 'taxonomy',
    title: 'Brand', count: 8, empty_terms: ['Tundra'], hierarchical: false, nested: false, visual: false,
    template: { name: 'brand', label: 'Brand', kind: 'taxonomy', source: 'pa_brand', display: 'checkbox', settings: {} },
};
const category = {
    id: 'taxonomy:product_cat', kind: 'taxonomy', source: 'product_cat', group: 'taxonomy', shape: 'taxonomy',
    title: 'Category', count: 23, empty_terms: [], hierarchical: true, nested: true, visual: false,
    template: { name: 'category', label: 'Category', kind: 'taxonomy', source: 'product_cat', display: 'hierarchy', settings: {} },
};
const color = {
    id: 'taxonomy:pa_color', kind: 'taxonomy', source: 'pa_color', group: 'attribute', shape: 'taxonomy',
    title: 'Color', count: 8, empty_terms: [], hierarchical: false, nested: false, visual: true,
    template: { name: 'color', label: 'Color', kind: 'taxonomy', source: 'pa_color', display: 'swatch', settings: {} },
};
const price = {
    id: 'meta:_price', kind: 'meta', source: '_price', group: 'field', integration: 'WooCommerce', shape: 'numeric',
    title: 'Price', count: null,
    template: { name: 'price', label: 'Price', kind: 'meta', source: '_price', display: 'range', settings: {} },
};
const difficulty = {
    id: 'meta:difficulty', kind: 'meta', source: 'difficulty', group: 'field', integration: 'ACF', shape: 'options',
    title: 'Difficulty', count: 3,
    template: { name: 'difficulty', label: 'Difficulty', kind: 'meta', source: 'difficulty', display: 'radio', settings: {} },
};
const title = {
    id: 'field:post_title', kind: 'field', source: 'post_title', group: 'text', shape: 'text', title: 'Title', count: null,
    template: { name: 'search', label: 'Search', kind: 'field', source: 'post_title', display: 'search', settings: {} },
};

describe('sourceOptionLabel', () => {
    it('names a source the way the shop does, with the technical name after it', () => {
        expect(sourceOptionLabel(brand)).toBe('Brand (pa_brand), 8 values');
        expect(sourceOptionLabel(category)).toBe('Category (product_cat), 23 terms');
        expect(sourceOptionLabel(difficulty)).toBe('Difficulty (ACF: difficulty), 3 values');
        expect(sourceOptionLabel(price)).toBe('WooCommerce price');
        expect(sourceOptionLabel(title)).toBe('Post title');
    });

    it('says what a field holds when it has no list of values', () => {
        const field = (shape) => ({ ...difficulty, shape, count: null });

        expect(sourceOptionLabel(field('numeric'))).toBe('Difficulty (ACF: difficulty), number');
        expect(sourceOptionLabel(field('date'))).toBe('Difficulty (ACF: difficulty), date');
        expect(sourceOptionLabel(field('boolean'))).toBe('Difficulty (ACF: difficulty), yes/no');
        expect(sourceOptionLabel(field('text'))).toBe('Difficulty (ACF: difficulty)');
    });

    it('uses the technical name alone when there is no other', () => {
        expect(sourceOptionLabel({ ...category, title: 'product_cat' })).toBe('product_cat, 23 terms');
        expect(sourceOptionLabel({ ...difficulty, title: '' })).toBe('ACF: difficulty, 3 values');
    });

    it('singularises a count of one, and separates thousands', () => {
        expect(sourceOptionLabel({ ...brand, count: 1 })).toBe('Brand (pa_brand), 1 value');
        expect(sourceOptionLabel({ ...category, count: 1200 })).toBe('Category (product_cat), 1,200 terms');
    });
});

describe('fitReason', () => {
    it('lets list types read taxonomies and option fields', () => {
        for (const t of ['checkbox', 'radio', 'dropdown']) {
            expect(fitReason(t, brand)).toBeNull();
            expect(fitReason(t, difficulty)).toBeNull();
        }
    });

    it('explains why a type does not fit', () => {
        expect(fitReason('range', brand)).toBe('Needs a number');
        expect(fitReason('hierarchy', brand)).toBe('Needs a nested taxonomy');
        expect(fitReason('swatch', price)).toBe('Needs an attribute or taxonomy');
        expect(fitReason('swiper', price)).toBe('Needs an attribute or taxonomy');
        expect(fitReason('search', brand)).toBe('Needs text');
        expect(fitReason('checkbox', price)).toBe('Needs a list of values');
        expect(fitReason('toggle', brand)).toBe('Needs a yes/no field');
        expect(fitReason('date_range', price)).toBe('Needs a date');
    });

    it('fits the specialised types to the right sources', () => {
        expect(fitReason('hierarchy', category)).toBeNull();
        expect(fitReason('swatch', color)).toBeNull();
        expect(fitReason('swiper', color)).toBeNull();
        expect(fitReason('range', price)).toBeNull();
        expect(fitReason('search', title)).toBeNull();
    });

    it.each(['swatch', 'swiper'])('fits %s to any attribute or taxonomy, because the color fields only appear once such a facet is saved', (type) => {
        expect(fitReason(type, { ...color, visual: false })).toBeNull();
        expect(fitReason(type, category)).toBeNull();
        expect(fitReason(type, difficulty)).toBe('Needs an attribute or taxonomy');
    });

    it('never blocks view types, which read no source', () => {
        for (const t of ['ask', 'visual_dna', 'pagination', 'saved_bin']) {
            expect(fitReason(t, price)).toBeNull();
        }
    });
});

describe('typeState', () => {
    const ctx = (over = {}) => ({ facet: { source: 'pa_brand' }, source: brand, available: null, current: 'checkbox', ...over });

    it('disables unfit types and puts the reason in the subtitle', () => {
        expect(typeState(typeDef('range'), ctx())).toEqual({ disabled: true, subtitle: 'Needs a number' });
    });

    it('enables fitting types with their hint', () => {
        expect(typeState(typeDef('radio'), ctx())).toEqual({ disabled: false, subtitle: 'Pick one' });
    });

    it('never disables the facet\'s stored type, even when stricter rules would', () => {
        const state = typeState(typeDef('swiper'), ctx({ current: 'swiper' }));

        expect(state.disabled).toBe(false);
    });

    it('marks Pro types unavailable when the add-on is inactive', () => {
        const state = typeState(typeDef('swiper'), ctx({ source: color, available: ['checkbox', 'swatch'] }));

        expect(state).toEqual({ disabled: true, subtitle: 'Part of Pro' });
    });

    it('says of the stored type too that this site cannot show it, instead of how to set it up', () => {
        const available = ['checkbox', 'swatch'];

        expect(typeState(typeDef('swiper'), ctx({ available, current: 'swiper' }))).toEqual({ disabled: false, subtitle: 'Part of Pro' });
        expect(typeState(typeDef('ask'), ctx({ available, current: 'ask' }))).toEqual({ disabled: false, subtitle: 'Part of Pro' });
        expect(typeState(typeDef('radio'), ctx({ available, current: 'radio' }))).toEqual({ disabled: false, subtitle: 'Not available' });
    });

    it('says to add the colors when no term has one yet', () => {
        const bare = { ...color, visual: false };

        expect(typeState(typeDef('swatch'), ctx({ source: bare }))).toEqual({ disabled: false, subtitle: 'Add colors after saving' });
        expect(typeState(typeDef('swatch'), ctx({ source: bare, current: 'swatch' })).subtitle).toBe('Add colors after saving');
        expect(typeState(typeDef('swatch'), ctx({ source: color })).subtitle).toBe('Color or image tiles');
    });

    it('opens every type again from one that reads no source', () => {
        for (const current of ['pagination', 'ask', 'visual_dna', 'saved_bin']) {
            const state = typeState(typeDef('checkbox'), ctx({ facet: { source: '' }, source: null, current }));
            expect(state, current).toEqual({ disabled: false, subtitle: 'Pick several' });
        }
    });

    it('still marks a Pro type unavailable from one that reads no source', () => {
        const state = typeState(typeDef('matrix'), ctx({ facet: {}, source: null, available: ['checkbox', 'pagination'], current: 'pagination' }));

        expect(state).toEqual({ disabled: true, subtitle: 'Part of Pro' });
    });

    it('asks for a source first when none is chosen', () => {
        expect(typeState(typeDef('checkbox'), ctx({ facet: {}, source: null, current: '' })))
            .toEqual({ disabled: true, subtitle: 'Pick a source first' });
    });

    it('does not judge a source that is not in the catalog', () => {
        expect(typeState(typeDef('range'), ctx({ source: null, facet: { source: 'legacy' } })).disabled).toBe(false);
    });
});

describe('defaultType', () => {
    it('uses the integration suggestion when it fits', () => {
        expect(defaultType(category)).toBe('hierarchy');
        expect(defaultType(color)).toBe('swatch');
        expect(defaultType(price)).toBe('range');
        expect(defaultType(title)).toBe('search');
    });

    it('falls back to the first type that fits', () => {
        expect(defaultType({ ...brand, template: { display: 'range' } })).toBe('checkbox');
    });

    it('skips types the install cannot render', () => {
        expect(defaultType(color, ['checkbox'])).toBe('checkbox');
    });
});

describe('sourcePatch', () => {
    it('sets kind, source and the default display', () => {
        expect(sourcePatch(price, {})).toMatchObject({ kind: 'meta', source: '_price', display: 'range' });
    });

    it('fills name and label only when the facet has none', () => {
        expect(sourcePatch(brand, {})).toMatchObject({ name: 'brand', label: 'Brand' });

        const patch = sourcePatch(brand, { name: 'maker', label: 'Maker' });
        expect(patch).not.toHaveProperty('name');
        expect(patch).not.toHaveProperty('label');
    });

    it('carries the integration\'s settings and clears stale ones', () => {
        const toggle = { ...price, template: { ...price.template, display: 'toggle', settings: { true_value: 'instock' } }, shape: 'boolean' };

        expect(sourcePatch(toggle, {}).settings).toEqual({ true_value: 'instock' });
        expect(sourcePatch(brand, { settings: { true_value: 'x' } }).settings).toEqual({});
    });

    it('fills in a slug no other facet has', () => {
        expect(sourcePatch(price, {}, null, ['brand', 'price']).name).toBe('price-2');
        expect(sourcePatch(price, {}, null, ['price', 'price-2']).name).toBe('price-3');
        expect(sourcePatch(price, {}, null, ['brand']).name).toBe('price');
    });

    it('never fills in a slug that blocks saving', () => {
        const named = (name) => ({ ...brand, template: { ...brand.template, name } });

        // An attribute named in Cyrillic has no slug letters left; one named "3D ready" starts with a digit.
        expect(sourcePatch(named(''), {}).name).toBe('facet');
        expect(sourcePatch(named(''), {}, null, ['facet']).name).toBe('facet-2');
        expect(sourcePatch(named('3d-ready'), {}).name).toBe('facet-3d-ready');
        // The index has room for 64 characters, the number at the end included.
        const long = 'field_'.repeat(20);
        expect(sourcePatch(named(long), {}).name).toBe(long.slice(0, 64));
        expect(sourcePatch(named(long), {}, null, [long.slice(0, 64)]).name).toBe(`${long.slice(0, 62)}-2`);
    });
});

describe('explainer', () => {
    it('is generated from the catalog numbers, not hardcoded', () => {
        const a = explainerText(explainer(brand, { noun: 'products' }));
        const b = explainerText(explainer({ ...brand, count: 12, empty_terms: [] }, { noun: 'products' }));

        expect(a).toContain('8 values');
        expect(a).toContain('Tundra has no products yet.');
        expect(b).toContain('12 values');
        expect(b).not.toContain('Tundra');
    });

    it('writes names as the shop does, not as WordPress stores them', () => {
        const text = explainerText(explainer({ ...brand, empty_terms: ['Hats &amp; Gloves', 'D&#039;Orsay'] }, { noun: 'products' }));

        expect(text).toContain("Hats & Gloves, D'Orsay have no products yet.");
    });

    it('explains an attribute', () => {
        expect(explainerText(explainer(brand))).toContain('pa_brand is its internal name (pa stands for product attribute).');
    });

    it('explains a nested taxonomy', () => {
        const text = explainerText(explainer(category));

        expect(text).toContain('23 terms');
        expect(text).toContain('some are nested, so Hierarchy is available');
    });

    it('mentions swatches for a visual attribute, without claiming every value has a color', () => {
        const text = explainerText(explainer(color));

        expect(text).toContain('so Fluid swatches and Swipe deck can show them');
        expect(text).not.toContain('Each value');
    });

    it('explains the price, an integration field and title search', () => {
        expect(explainerText(explainer(price))).toContain('read from WooCommerce directly');
        expect(explainerText(explainer(difficulty, { noun: 'guides' }))).toContain('has 3 distinct values across your guides');
        expect(explainerText(explainer(title, { noun: 'products' }))).toContain('against the product title');
    });

    it('describes a number as two boxes, which is what shoppers get, not a slider', () => {
        const distance = { ...difficulty, source: 'distance', shape: 'numeric', count: null };

        expect(explainerText(explainer(price))).toContain('shoppers set a minimum and a maximum');
        expect(explainerText(explainer(distance))).toContain('shoppers set a minimum and a maximum');
        expect(typeDef('range').hint).toBe('Between two numbers');
    });

    it('never says slider, or HOF, in anything the admin reads', () => {
        const shapes = ['numeric', 'date', 'boolean', 'options'].map((shape) => ({ ...difficulty, shape }));
        const said = [
            ...TYPES.flatMap((t) => [t.label, t.hint, t.needs]),
            ...[brand, category, color, price, title, null, ...shapes].map((src) => explainerText(explainer(src))),
            typeState(typeDef('swiper'), { facet: {}, source: null, available: [], current: 'checkbox' }).subtitle,
        ].join(' ');

        expect(said).not.toMatch(/slider/i);
        expect(said).not.toMatch(/\bHOF\b/);
    });

    it('bolds the key terms', () => {
        const bold = explainer(brand).filter((p) => p.b).map((p) => p.t);

        expect(bold).toEqual(['Attribute', 'pa_brand', '8 values']);
    });

    it('prompts for a source when none is picked', () => {
        expect(explainerText(explainer(null))).toContain('Pick where the values come from');
    });
});

describe('findSource', () => {
    it('matches on kind and source', () => {
        expect(findSource([brand, price], { kind: 'meta', source: '_price' })).toBe(price);
        expect(findSource([brand], { kind: 'taxonomy', source: 'nope' })).toBeNull();
    });
});
