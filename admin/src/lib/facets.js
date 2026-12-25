// Pure helpers for presenting facets: labels, post-type resolution and the
// grouping the Facets list renders. Kept free of React so they unit-test.

import { VIEW_DISPLAYS } from '../validation.js';
import { isAvailable, typeDef } from './sources.js';

// Short names for the Type chip. Slugs are the stored `display` values.
export const DISPLAY_LABELS = {
    checkbox: 'Checkbox',
    radio: 'Radio',
    dropdown: 'Dropdown',
    hierarchy: 'Hierarchy',
    range: 'Range',
    date_range: 'Date range',
    toggle: 'Toggle',
    search: 'Search',
    swatch: 'Fluid swatches',
    swiper: 'Swipe deck',
    spin_the_wheel: 'Spin the wheel',
    matrix: 'Intersection matrix',
    pagination: 'Pagination',
    saved_bin: 'Saved bin',
    ask: 'Ask',
    visual_dna: 'Visual DNA',
};

export const displayLabel = (display) => DISPLAY_LABELS[display] || display || '';

// Displays that span every indexed post type rather than one.
const EVERYWHERE_DISPLAYS = new Set(['search', 'ask']);

// Displays whose "values" aren't a discrete list, so a count means nothing.
const VALUELESS_DISPLAYS = new Set([
    'range', 'date_range', 'search', 'ask', 'pagination', 'visual_dna', 'saved_bin',
]);

export const isEverywhere = (facet) => EVERYWHERE_DISPLAYS.has(facet?.display);

export const hasValueCount = (facet) => !VALUELESS_DISPLAYS.has(facet?.display);

// "Attribute: pa_brand", "Taxonomy: product_cat", "WooCommerce price" …
export function sourceLabel(facet) {
    if (!facet) return '';
    switch (facet.display) {
        case 'ask':        return 'All indexed fields';
        case 'visual_dna': return facet.settings?.target_facet
            ? `Color facet: ${facet.settings.target_facet}`
            : 'Color match';
        case 'pagination': return 'Results region';
        case 'saved_bin':  return 'Saved items';
        default: break;
    }
    const source = facet.source || '';
    if (!source) return '';
    if (facet.kind === 'taxonomy') {
        return source.startsWith('pa_') ? `Attribute: ${source}` : `Taxonomy: ${source}`;
    }
    if (facet.kind === 'meta') {
        return source === '_price' ? 'WooCommerce price' : `Field: ${source}`;
    }
    if (facet.kind === 'field') {
        return source === 'post_title' ? 'Post title' : `Post field: ${source}`;
    }
    return source;
}

// The post type a facet belongs to: an explicit choice, else what the index
// says (the server resolves this), else nothing.
export function postTypeOf(facet, stats) {
    return facet?.post_type || stats?.facets?.[facet?.name]?.post_type || '';
}

// What a post type is called. The index names the ones it covers, the page the
// others, which are switched off.
export const postTypeLabel = (slug, stats) =>
    stats?.post_types?.find((p) => p.slug === slug)?.label || stats?.type_names?.[slug] || '';

// The post type that all values of a facet come from, '' when it has no values
// or finds them in every type.
const readsFrom = (facet, stats) =>
    (isEverywhere(facet) || VIEW_DISPLAYS.has(facet?.display) ? '' : postTypeOf(facet, stats));

/**
 * The post type that is switched off in Settings and leaves this facet without
 * values, else ''. One whose plugin is gone has no switch there.
 */
export function switchedOff(facet, stats) {
    const slug = readsFrom(facet, stats);
    const off = stats?.type_names?.[slug]
        && !stats.post_types.some((p) => p.slug === slug)
        && !stats.facets?.[facet.name]?.rows;
    return off ? slug : '';
}

/**
 * The facets that stop working once this post type is off. `last`: no other
 * type stays on, so a search has nothing left to find either.
 */
export const lostWithout = (slug, facets, stats, last) =>
    facets.filter((f) => (isEverywhere(f) ? last : readsFrom(f, stats) === slug));

const titleCase = (slug) =>
    String(slug || '')
        .replace(/[_-]+/g, ' ')
        .replace(/^./, (c) => c.toUpperCase());

// Products first, custom post types A→Z, Posts last. Anything without a slug
// (unresolved) sorts after everything else.
export function postTypeRank(slug, label = slug) {
    if (slug === 'product') return [0, ''];
    if (slug === 'post') return [2, ''];
    if (!slug) return [3, ''];
    return [1, String(label).toLowerCase()];
}

export function orderPostTypes(types) {
    return [...(types || [])].sort((a, b) => {
        const [ra, la] = postTypeRank(a.slug, a.label);
        const [rb, lb] = postTypeRank(b.slug, b.label);
        return ra - rb || la.localeCompare(lb);
    });
}

/**
 * Group facets for the list.
 *
 * Order: Everywhere (search / ask), Products, custom post types A→Z, Posts,
 * then anything unresolved. Empty groups are dropped. Each entry keeps the
 * facet's index in the flat array so row actions edit the right one.
 *
 * @returns {{key:string,label:string,slug:string,items:(number|null),entries:{facet:object,index:number}[]}[]}
 */
export function groupFacets(facets, stats) {
    const types = new Map((stats?.post_types || []).map((p) => [p.slug, p]));
    const everywhere = [];
    const byType = new Map();

    (facets || []).forEach((facet, index) => {
        const entry = { facet, index };
        if (isEverywhere(facet)) {
            everywhere.push(entry);
            return;
        }
        const slug = postTypeOf(facet, stats);
        if (!byType.has(slug)) byType.set(slug, []);
        byType.get(slug).push(entry);
    });

    const labelFor = (slug) => postTypeLabel(slug, stats) || (slug ? titleCase(slug) : 'Other');

    const slugs = [...byType.keys()];
    const middle = slugs
        .filter((s) => s && s !== 'product' && s !== 'post')
        .sort((a, b) => labelFor(a).localeCompare(labelFor(b)));
    const ordered = [
        ...(slugs.includes('product') ? ['product'] : []),
        ...middle,
        ...(slugs.includes('post') ? ['post'] : []),
        ...(slugs.includes('') ? [''] : []),
    ];

    const groups = [];
    if (everywhere.length) {
        groups.push({
            key: 'everywhere',
            label: 'Everywhere',
            slug: 'all post types',
            items: null,
            entries: everywhere,
        });
    }
    ordered.forEach((slug) => {
        groups.push({
            key: `pt:${slug}`,
            label: labelFor(slug),
            slug,
            items: types.has(slug) ? types.get(slug).items : null,
            entries: byType.get(slug),
        });
    });
    return groups;
}

// Row status for the pill. A type this site can't show comes first: such a facet
// is on no page, whatever the index holds. The index only knows saved facets
// with a source, so the others are told apart here, and it doesn't say that a
// post type is switched off. `savedNames`: the slugs on the site; leave it out
// where every facet shown is one of them.
export function facetStatus(facet, stats, savedNames = null, available = null) {
    if (!isAvailable(facet?.display, available)) return typeDef(facet?.display)?.pro ? 'pro' : 'unavailable';
    if (!facet?.name || (!VIEW_DISPLAYS.has(facet.display) && !facet.source)) return 'draft';
    if (savedNames && !savedNames.includes(facet.name)) return 'unsaved';
    if (VIEW_DISPLAYS.has(facet.display)) return 'ready';
    if (switchedOff(facet, stats)) return 'off';
    return stats?.facets?.[facet.name]?.status || 'pending';
}

// Distinct-value count, or null when the number isn't meaningful.
export function facetValues(facet, stats) {
    if (!hasValueCount(facet)) return null;
    const row = stats?.facets?.[facet?.name];
    return row ? row.values : null;
}

/**
 * Suggestions the list doesn't cover yet. A facet that reads the same source
 * covers one, whatever it is called; so does a facet that has its slug.
 */
export function netNewSuggestions(suggestions, facets) {
    const reads = (f) => (f.source ? `${f.kind || 'taxonomy'}:${f.source}` : '');
    const names = new Set((facets || []).map((f) => f.name));
    const sources = new Set((facets || []).map(reads).filter(Boolean));
    return (suggestions || []).filter((f) => {
        if (!f?.name || names.has(f.name) || sources.has(reads(f))) return false;
        names.add(f.name);
        if (reads(f)) sources.add(reads(f));
        return true;
    });
}

/**
 * At most `limit` entries for the "Found in your content" strip. None for a post
 * type that is switched off, because such a facet would have no values.
 */
export function pickSuggestions(suggestions, facets, stats, limit = 3) {
    const working = netNewSuggestions(suggestions, facets).filter((f) => !switchedOff(f, stats));
    return working.slice(0, limit).map((facet) => ({
        facet,
        prefix: facet.post_type ? postTypeLabel(facet.post_type, stats) || titleCase(facet.post_type) : '',
        label: facet.label || facet.name,
        display: displayLabel(facet.display),
    }));
}

/**
 * What a save changes on the site, in words: "2 facets changed, 1 deleted".
 *
 * @param {{ edited: object[], added: object[], deleted: object[], moved: boolean }} changes
 */
export function describeChanges({ edited, added, deleted, moved }) {
    const counts = [[edited, 'changed'], [added, 'added'], [deleted, 'deleted']].filter(([list]) => list.length > 0);
    const noun = counts[0]?.[0].length === 1 ? 'facet ' : 'facets ';
    return [
        ...counts.map(([list, what], i) => `${list.length} ${i === 0 ? noun : ''}${what}`),
        ...(moved ? ['new order'] : []),
    ].join(', ');
}
