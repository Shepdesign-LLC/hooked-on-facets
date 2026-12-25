import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { keepBranchesOpen, settleBranch } from '../../public/src/hierarchy.js';

// Outdoor > Boots > Winter boots, Outdoor > Packs, Apparel. Same shape as
// Renderer::render_hierarchy().
const leaf = (value) => `
    <li class="hof-hierarchy-row"><label class="hof-hierarchy-label"><input type="checkbox" value="${value}"></label></li>`;
const branch = (value, kids, open = false) => `
    <li class="hof-hierarchy-row hof-hierarchy-has-children">
        <details${open ? ' open' : ''}>
            <summary><label class="hof-hierarchy-label"><input type="checkbox" value="${value}"></label></summary>
            <ul class="hof-hierarchy-children">${kids}</ul>
        </details>
    </li>`;
const tree = (open = {}) => `<ul class="hof-hierarchy-tree">
    ${branch('outdoor', branch('boots', leaf('winter-boots'), open.boots) + leaf('packs'), open.outdoor)}
    ${leaf('apparel')}
</ul>`;

let facet;
const box = (value) => facet.querySelector(`input[value="${value}"]`);
const ticked = () => [...facet.querySelectorAll('input:checked')].map((b) => b.value);
const tick = (value) => { box(value).checked = true; settleBranch(box(value)); };

beforeEach(() => {
    document.body.innerHTML = `<div data-hof-facet="category">${tree()}</div>`;
    facet = document.querySelector('[data-hof-facet]');

    // A browser holds the whole selector against the page and keeps what is
    // inside the element: "boxes in .hof-hierarchy-children", asked of a row in
    // such a list, includes the row's own box. jsdom starts at the row, and
    // hid that no child category could be picked.
    const inside = Element.prototype.querySelectorAll;
    vi.spyOn(Element.prototype, 'querySelectorAll').mockImplementation(function (selector) {
        return selector.includes(':scope')
            ? inside.call(this, selector)
            : [...document.querySelectorAll(selector)].filter((el) => el !== this && this.contains(el));
    });
});
afterEach(() => vi.restoreAllMocks());

describe('ticking inside a branch', () => {
    it('a child takes over from every parent above it', () => {
        tick('outdoor');
        tick('winter-boots');
        expect(ticked()).toEqual(['winter-boots']);
    });

    it('a parent takes over from everything below it', () => {
        tick('winter-boots');
        tick('packs');
        tick('outdoor');
        expect(ticked()).toEqual(['outdoor']);
    });

    it('leaves siblings and other branches alone', () => {
        tick('apparel');
        tick('boots');
        tick('packs');
        expect(ticked()).toEqual(['boots', 'packs', 'apparel']);
    });

    it('unticking changes nothing else', () => {
        tick('boots');
        tick('packs');
        box('packs').checked = false;
        settleBranch(box('packs'));
        expect(ticked()).toEqual(['boots']);
    });
});

describe('keepBranchesOpen', () => {
    it('reopens what was open, and keeps what the server opened', () => {
        facet.innerHTML = tree({ outdoor: true });
        keepBranchesOpen(facet, () => { facet.innerHTML = tree({ boots: true }); });

        const open = [...facet.querySelectorAll('details')].map((d) => d.open);
        expect(open).toEqual([true, true]);
    });

    it('leaves other facets as the swap made them', () => {
        facet.innerHTML = '<ul><li>old</li></ul>';
        keepBranchesOpen(facet, () => { facet.innerHTML = '<ul><li>new</li></ul>'; });
        expect(facet.textContent).toBe('new');
    });
});
