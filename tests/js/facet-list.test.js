import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';

vi.mock('../../admin/src/api.js', () => ({ saveFacets: vi.fn() }));

import { saveFacets } from '../../admin/src/api.js';
import useFacetList, { blankFacet, isBlank, twin } from '../../admin/src/lib/useFacetList.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const brand = { name: 'brand', label: 'Brand', source: 'pa_brand', kind: 'taxonomy', display: 'checkbox', settings: [] };
const deck = { name: 'deck', label: 'Deck', source: 'pa_size', kind: 'taxonomy', display: 'swiper', settings: { match: 'all', cardSize: 'Small' } };

let root;
let list;

// Renders nothing; `list` is what a component would get from the hook.
function Probe({ facets }) {
    list = useFacetList({ facets, facetsRevision: 'r1' });
    return null;
}
const start = (facets = [brand, deck]) => {
    root = createRoot(document.createElement('div'));
    act(() => root.render(createElement(Probe, { facets })));
};
const run = (fn) => act(async () => { await fn(); });
const edit = (name, patch) => run(() => list.change((all) => all.map((f) => (f.name === name ? { ...f, ...patch } : f))));
const labels = () => list.facets.map((f) => f.label);
const facetNamed = (name) => list.facets.find((f) => f.name === name);

/** What the nth save put on the wire: api.js sends JSON. */
const wire = (facets) => JSON.parse(JSON.stringify(facets));
const sent = (nth) => wire(saveFacets.mock.calls[nth][0]);

/** Answers like PUT /facets: settings always an object, keys in the server's order, a new revision each time. */
let saves;
const server = async (facets) => ({
    facets: wire(facets).map(({ settings, ...f }) => ({ settings: { ...settings }, ...f })),
    saved: true,
    reindex: 'none',
    revision: `r${++saves + 1}`,
});

/** Hold back the answer to the next save until the returned function is called. */
const holdSave = () => {
    let answer;
    saveFacets.mockImplementationOnce((facets) => new Promise((r) => { answer = () => r(server(facets)); }));
    return () => answer();
};

beforeEach(() => {
    saves = 0;
    saveFacets.mockReset().mockImplementation(server);
});
afterEach(() => act(() => root.unmount()));

describe('what counts as unsaved', () => {
    it('is whatever differs from the list on the site, however you got there', async () => {
        start();
        expect(list.unsaved).toBe(false);

        await edit('brand', { label: 'Maker' });
        expect(list.unsaved).toBe(true);

        await edit('brand', { label: 'Brand' });
        expect(list.unsaved).toBe(false);
    });

    it('is not the order of the keys, or PHP sending an empty object as a list', async () => {
        start();
        await run(() => list.change(([b, d]) => [
            { settings: {}, display: b.display, kind: b.kind, source: b.source, label: b.label, name: b.name },
            { ...d, settings: { cardSize: 'Small', match: 'all' } },
        ]));

        expect(list.unsaved).toBe(false);
    });

    it('is the order of the facets', async () => {
        start();
        await run(() => list.change((all) => [...all].reverse()));

        expect(list.unsaved).toBe(true);
    });

    it('is not a new facet nobody filled in, and that one is never sent', async () => {
        start();
        await run(() => list.change((all) => [...all, blankFacet('product')]));
        expect(list.unsaved).toBe(false);

        await edit('brand', { label: 'Maker' });
        await run(() => list.save());
        expect(sent(0).map((f) => f.name)).toEqual(['brand', 'deck']);
        expect(list.facets).toHaveLength(3);
    });
});

describe('a blank facet', () => {
    it('stays blank when only its post type was picked', () => {
        expect(isBlank(blankFacet())).toBe(true);
        expect(isBlank({ ...blankFacet('product'), post_type: 'guide', settings: {} })).toBe(true);
    });

    it('is a real one as soon as it has a name, a source or a type of its own', () => {
        for (const patch of [{ label: 'Size' }, { source: 'pa_size' }, { display: 'pagination', kind: 'view' }]) {
            expect(isBlank({ ...blankFacet('product'), ...patch })).toBe(false);
        }
    });
});

describe('saving', () => {
    it('sends the revision it last heard, starting with the one the page was opened with', async () => {
        start();
        await edit('brand', { label: 'Maker' });
        await run(() => list.save());
        await edit('brand', { label: 'Label' });
        await run(() => list.save());

        expect(saveFacets.mock.calls.map((c) => c[1])).toEqual(['r1', 'r2']);
        expect(list.unsaved).toBe(false);
        expect(list.saved[0].label).toBe('Label');
    });

    it('is what Discard returns to from then on', async () => {
        start();
        await edit('brand', { label: 'Maker' });
        await run(() => list.save());

        await edit('brand', { label: 'Maker x' });
        await run(() => list.discard());
        expect(labels()).toEqual(['Maker', 'Deck']);
        expect(list.unsaved).toBe(false);
    });

    it('keeps everything done while it runs, and leaves it unsaved', async () => {
        start([brand, deck, { ...brand, name: 'color', label: 'Color' }]);
        await edit('brand', { label: 'Maker' });
        const answer = holdSave();

        let saving;
        await run(() => { saving = list.save(); });
        expect(list.saving).toBe(true);
        await edit('brand', { label: 'Maker and model' });
        await run(() => list.change((all) => all.filter((f) => f.name !== 'color')));
        await run(() => list.change((all) => [...all, { ...brand, name: 'size', label: 'Size' }]));
        await run(async () => { answer(); await saving; });

        expect(labels()).toEqual(['Maker and model', 'Deck', 'Size']);
        expect(list.saved.map((f) => f.label)).toEqual(['Maker', 'Deck', 'Color']);
        expect(list.saving).toBe(false);
        expect(list.unsaved).toBe(true);

        await run(() => list.discard());
        expect(labels()).toEqual(['Maker', 'Deck', 'Color']);
    });

    it('keeps a facet the server dropped, still unsaved, instead of losing it', async () => {
        start();
        saveFacets.mockImplementationOnce((facets) => server(facets.filter((f) => f.name !== 'size')));
        await run(() => list.change((all) => [...all, { ...brand, name: 'size', label: 'Size' }]));
        await run(() => list.save());

        expect(labels()).toEqual(['Brand', 'Deck', 'Size']);
        expect(list.unsaved).toBe(true);
    });

    it('changes nothing when it fails, and passes the reason on', async () => {
        start();
        await edit('brand', { label: 'Maker' });
        const changed = Object.assign(new Error('Somebody else changed these.'), { code: 'hof_facets_changed' });
        saveFacets.mockRejectedValueOnce(changed);

        await run(() => expect(list.save()).rejects.toBe(changed));
        expect(labels()).toEqual(['Maker', 'Deck']);
        expect(list.saved[0].label).toBe('Brand');
        expect(list.saving).toBe(false);

        await run(() => list.save());
        expect(saveFacets.mock.calls[1][1]).toBe('r1');
    });
});

describe('the slug a facet has on the site', () => {
    const slugs = () => list.facets.map((f) => list.siteSlug(f));

    it('is remembered while a new one waits to be saved, and is the new one after that', async () => {
        start();
        await edit('brand', { name: 'maker' });
        expect(slugs()).toEqual(['brand', 'deck']);

        await run(() => list.discard());
        await edit('brand', { name: 'maker' });
        await run(() => list.save());
        expect(slugs()).toEqual(['maker', 'deck']);
    });

    it('is the one that was sent for a facet you go on editing while it is saved', async () => {
        start();
        await edit('brand', { name: 'maker' });
        const answer = holdSave();
        let saving;
        await run(() => { saving = list.save(); });
        await edit('maker', { name: 'make' });
        await run(async () => { answer(); await saving; });

        expect(list.siteSlug(facetNamed('make'))).toBe('maker');
        expect(list.unsaved).toBe(true);
    });

    it('is empty for a new facet and for a copy, until they are saved', async () => {
        start();
        await run(() => list.change((all) => [
            ...all, { ...structuredClone(all[0]), name: 'brand-copy' }, { ...brand, name: 'size', label: 'Size' }, blankFacet(),
        ]));
        expect(slugs()).toEqual(['brand', 'deck', '', '', '']);

        await run(() => list.save());
        expect(slugs()).toEqual(['brand', 'deck', 'brand-copy', 'size', '']);
    });

    it('goes to a facet by which one it is, also when two of them swap slugs', async () => {
        start();
        await run(() => list.change(([b, d]) => [{ ...b, name: 'deck' }, { ...d, name: 'brand' }]));

        expect(slugs()).toEqual(['brand', 'deck']);
        await run(async () => expect(await list.save()).toEqual({ brand: 'deck', deck: 'brand' }));
        expect(slugs()).toEqual(['deck', 'brand']);
    });

    it('is told by save(), old to new, for every facet the site still has', async () => {
        start();
        await run(() => list.change(([, d]) => [{ ...d, name: 'deck2' }, { ...brand, name: 'size' }]));

        await run(async () => expect(await list.save()).toEqual({ deck: 'deck2' }));
    });
});

describe('Discard', () => {
    it('returns to what is saved on the site, whatever you changed, deleted, added or moved', async () => {
        start([brand, deck, { ...brand, name: 'color', label: 'Color' }]);
        await run(() => list.change(([b, , c]) => [c, { ...b, label: 'Maker' }, { ...brand, name: 'size', label: 'Size' }]));
        expect(list.unsaved).toBe(true);

        await run(() => list.discard());
        expect(labels()).toEqual(['Brand', 'Deck', 'Color']);
        expect(list.unsaved).toBe(false);
    });

    it('returns to what a save stored that was still running when you went on', async () => {
        start([brand, deck, { ...brand, name: 'color', label: 'Color' }]);
        await edit('deck', { label: 'My deck' });
        const answer = holdSave();
        let saving;
        await run(() => { saving = list.save(); });
        await run(() => list.change(([, d, c]) => [{ ...c, label: 'Colour' }, d])); // brand deleted, color moved up
        await run(async () => { answer(); await saving; });

        await run(() => list.discard());
        expect(labels()).toEqual(['Brand', 'My deck', 'Color']);
        expect(list.unsaved).toBe(false);
    });

    it('leaves the facets the same ones, so the editor finds its own again', async () => {
        start();
        await edit('deck', { name: 'deck2', label: 'My deck' });
        const open = facetNamed('deck2');

        await run(() => list.discard());
        expect(twin(open, list.facets)).toBe(facetNamed('deck'));
    });
});

describe('what a save changes on the site', () => {
    const names = () => Object.fromEntries(
        Object.entries(list.changes).map(([k, v]) => [k, Array.isArray(v) ? v.map((f) => f.name) : v]),
    );

    it('is told by which facet it is, so a new slug is a change and not a deletion', async () => {
        start([brand, deck, { ...brand, name: 'color', label: 'Color' }]);
        expect(names()).toEqual({ edited: [], added: [], deleted: [], moved: false });

        await run(() => list.change(([b, , c]) => [
            { ...b, name: 'maker' }, { ...structuredClone(b), name: 'brand-copy' }, c, blankFacet(),
        ]));
        expect(names()).toEqual({ edited: ['maker'], added: ['brand-copy'], deleted: ['deck'], moved: false });

        await run(() => list.save());
        expect(names()).toEqual({ edited: [], added: [], deleted: [], moved: false });
    });

    it('is another order only when facets that stay change places', async () => {
        start([brand, deck, { ...brand, name: 'color', label: 'Color' }]);
        await run(() => list.change((all) => all.slice(1)));
        expect(list.changes.moved).toBe(false);

        await run(() => list.change((all) => [...all].reverse()));
        expect(list.changes.moved).toBe(true);
    });
});

describe('saving settings from the Playground', () => {
    it('goes on top of the list on the site, and leaves unsaved edits, deletions and half-made facets alone', async () => {
        start();
        await run(() => list.change((all) => all.filter((f) => f.name !== 'brand')));
        await edit('deck', { label: 'My deck', settings: { match: 'any', cardSize: 'Small' } });
        await run(() => list.change((all) => [...all, { ...blankFacet(), label: 'Half made' }]));

        await run(() => list.saveSettings({ deck: { cardSize: 'Large' } }));

        expect(sent(0)).toEqual([brand, { ...deck, settings: { match: 'all', cardSize: 'Large' } }]);
        expect(saveFacets.mock.calls[0][1]).toBe('r1');
        expect(list.saved.map((f) => f.label)).toEqual(['Brand', 'Deck']);
        expect(labels()).toEqual(['My deck', 'Half made']);
        expect(list.facets[0].settings).toEqual({ match: 'any', cardSize: 'Large' });
        expect(list.unsaved).toBe(true);
    });

    it('survives the next Discard', async () => {
        start();
        await edit('deck', { label: 'My deck' });
        await run(() => list.saveSettings({ deck: { cardSize: 'Large' } }));
        await run(() => list.discard());

        expect(list.facets[1].settings.cardSize).toBe('Large');
        expect(list.unsaved).toBe(false);
    });

    it('reaches a facet whose new slug is not saved yet, and stays when that slug is', async () => {
        start();
        await edit('deck', { name: 'deck2' });

        await run(() => list.saveSettings({ deck: { cardSize: 'Large' } }));
        expect(sent(0)[1]).toEqual({ ...deck, settings: { match: 'all', cardSize: 'Large' } });
        expect(facetNamed('deck2').settings.cardSize).toBe('Large');

        await run(() => list.save());
        expect(sent(1)[1]).toEqual({ ...deck, name: 'deck2', settings: { match: 'all', cardSize: 'Large' } });
    });

    it('reaches a facet that gets a new slug from a save still running', async () => {
        start();
        await edit('deck', { name: 'deck2' });
        const answer = holdSave();
        let both;
        await run(() => { both = [list.save(), list.saveSettings({ deck: { cardSize: 'Large' } })]; });
        await run(async () => { answer(); await Promise.all(both); });

        expect(sent(1)[1]).toEqual({ ...deck, name: 'deck2', settings: { match: 'all', cardSize: 'Large' } });
        expect(facetNamed('deck2').settings.cardSize).toBe('Large');
        expect(list.unsaved).toBe(false);
        const site = await both[1];
        expect(site.map((f) => f.name), 'the Playground only knows it as deck').toEqual(['brand', 'deck2']);
    });

    it('waits for a save that is still running, so neither undoes the other', async () => {
        start();
        await edit('brand', { label: 'Maker' });
        const answer = holdSave();
        let both;
        await run(() => { both = [list.save(), list.saveSettings({ deck: { cardSize: 'Large' } })]; });
        expect(saveFacets).toHaveBeenCalledTimes(1);

        await run(async () => { answer(); await Promise.all(both); });
        const [facets, revision] = saveFacets.mock.calls[1];
        expect(revision).toBe('r2');
        expect([facets[0].label, facets[1].settings.cardSize]).toEqual(['Maker', 'Large']);
        expect(list.unsaved).toBe(false);
    });
});
