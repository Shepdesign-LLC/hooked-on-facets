import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Store } from '../../public/src/state.js';
import { initVisualDna } from '../../public/src/visual-dna.js';

// As HOF Pro prints it, without its texts.
const FACET = `
    <div class="hof-facet hof-facet-visual-dna" data-hof-facet="dna" data-hof-display="visual_dna"
         data-hof-target-facet="color" data-hof-color-map='[{"slug":"rust","label":"Rust","hex":"#b7410e"}]'>
        <div data-hof-visual-drop role="button" tabindex="0"></div>
        <input type="url" data-hof-visual-url>
        <button type="button" data-hof-visual-eyedrop hidden></button>
        <div data-hof-visual-result hidden>
            <span data-hof-visual-swatch></span><span data-hof-visual-hex></span>
            <span class="hof-visual-dna-match-caption">Closest match:</span><span data-hof-visual-match></span>
            <button type="button" data-hof-visual-clear></button>
        </div>
        <div data-hof-visual-palette hidden></div>
        <p data-hof-visual-status hidden></p>
    </div>`;

const results = () => [...document.querySelectorAll('[data-hof-visual-result]')];
const result = () => results()[0];
const refreshed = () => document.dispatchEvent(new CustomEvent('hof:refresh', { detail: { phase: 'end' } }));

let store;

/** The shopper picks a color from the screen, and the server knows two products like it. */
async function pick(ids = [49, 29], copy = 0) {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ ok: true, indexed_count: 40, returned_count: ids.length, ids }))));
    document.querySelectorAll('[data-hof-visual-eyedrop]')[copy].click();
    await vi.waitFor(() => expect(store.get()._visual_ids).toEqual(ids));
}

beforeEach(() => {
    vi.stubGlobal('EyeDropper', class {
        open = async () => ({ sRGBHex: '#b7410e' });
    });
    window.hofPublic = { restUrl: 'http://localhost/wp-json/hof/v1/' };
    document.body.innerHTML = FACET;
    store = new Store();
    initVisualDna(store);
});

afterEach(() => {
    delete window.hofPublic;
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('a picked color', () => {
    it('lists what comes closest, and says so without technical terms', async () => {
        await pick();

        expect(store.get()).toEqual({ _visual_ids: [49, 29] });
        expect(result().hidden).toBe(false);
        expect(result().textContent.replace(/\s+/g, ' ').trim()).toBe('#b7410e Closest first:Rust');
    });

    it('stays in view while other filters change, and the next one works too', async () => {
        await pick();
        store.set('brand', ['alder']);
        refreshed();
        expect(result().hidden).toBe(false);

        await pick([7]);
        expect(store.get()).toEqual({ _visual_ids: [7], brand: ['alder'] });
    });

    it('goes when it is taken off elsewhere: with its chip, "Clear all" or the Back button', async () => {
        await pick();
        store.clear();
        refreshed();

        expect(result().hidden).toBe(true);
    });

    it('goes with its chip, too, while a term of the same color facet is ticked', async () => {
        await pick();
        store.set('color', ['moss']);
        refreshed();
        expect(result().hidden).toBe(false);

        store.set('_visual_ids', null);
        refreshed();
        expect(result().hidden).toBe(true);
    });

    it('is back in view when the shopper goes back to it', async () => {
        await pick();
        store.clear();
        refreshed();

        store.hydrateFromUrl('http://localhost/shop/?hof[_visual_ids][0]=49&hof[_visual_ids][1]=29');
        refreshed();
        expect(result().hidden).toBe(false);
    });

    it('is only in view where it was picked last, on a page with the facet twice', async () => {
        document.body.innerHTML = FACET + FACET;
        refreshed();

        await pick([49, 29], 0);
        refreshed();
        await pick([29, 49], 1);
        refreshed();
        expect(results().map((box) => box.hidden)).toEqual([true, false]);
    });

    it('leaves the keyboard in the facet when it is cleared there', async () => {
        await pick();
        const clear = document.querySelector('[data-hof-visual-clear]');
        clear.focus();
        clear.click();

        expect(store.get()).toEqual({});
        expect(document.activeElement).toBe(document.querySelector('[data-hof-visual-drop]'));
    });

    it('is named after the closest term as long as no image is indexed, while that is ticked', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ ok: true, indexed_count: 0, ids: [] }))));
        document.querySelector('[data-hof-visual-eyedrop]').click();
        await vi.waitFor(() => expect(store.get()).toEqual({ color: ['rust'] }));
        store.set('color', ['rust', 'moss']);
        refreshed();
        expect(result().hidden).toBe(false);

        store.set('color', ['moss']);
        refreshed();
        expect(result().hidden).toBe(true);
    });
});

describe('a picture', () => {
    const BEIGE = [245, 244, 240];
    const PURPLE = [83, 74, 183];
    const RED = [200, 82, 32];
    const inMiddle = (size, x, y) => Math.max(Math.abs(x - 47.5), Math.abs(y - 47.5)) < size / 2;

    /** The colors the server is asked for, when a canvas shows `at(x, y)` for the picture. */
    async function colorsOf(at) {
        const data = new Uint8ClampedArray(96 * 96 * 4);
        for (let i = 0; i < 96 * 96; i++) data.set([...at(i % 96, Math.floor(i / 96)), 255], i * 4);
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage() {}, getImageData: () => ({ data }) });
        vi.stubGlobal('Image', class {
            set src(url) { queueMicrotask(() => this.onload(url)); }
        });
        vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ ok: true, indexed_count: 40, ids: [49] }))));

        result().hidden = true; // Until this picture has an answer.
        const field = document.querySelector('[data-hof-visual-url]');
        field.value = 'https://shop.test/boot.jpg';
        field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        await vi.waitFor(() => expect(result().hidden).toBe(false));
        return JSON.parse(fetch.mock.calls[0][1].body).hexes;
    }

    it('counts for what it shows, and not for a backdrop that all products of a shop may share', async () => {
        expect(await colorsOf((x, y) => (inMiddle(60, x, y) ? PURPLE : BEIGE))).toEqual(['#534ab7']);
        expect(result().textContent).toContain('#534ab7');

        const inUnevenLight = (x) => BEIGE.map((c) => c - x / 5);
        expect(await colorsOf((x, y) => (inMiddle(60, x, y) ? PURPLE : inUnevenLight(x)))).toEqual(['#534ab7']);
    });

    it('keeps the color that is all over it, or on one side', async () => {
        expect(await colorsOf(() => BEIGE)).toEqual(['#f5f4f0']);
        expect(await colorsOf((x, y) => (inMiddle(30, x, y) ? RED : PURPLE)), 'a shirt from close up, with a logo').toEqual(['#534ab7', '#c85220']);
        expect(await colorsOf((x) => (x < 60 ? PURPLE : RED))).toEqual(['#534ab7', '#c85220']);
    });
});
