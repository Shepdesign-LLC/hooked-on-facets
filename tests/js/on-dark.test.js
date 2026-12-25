import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { markOnDark, watchColors } from '../../public/src/on-dark.js';
import { mockPainter } from './painter.js';

// Facets on a dark page, for which their own colors are not made.

const INK = '#1C1B19'; // The text of a facet, as the plugin comes.
const facet = (id, style = '') => `<div id="${id}" class="hof-facet" style="color: ${INK}; ${style}">Color</div>`;
// It has a background of its own, and leaves its text color to what is in it. The stylesheet darkens it with the mark.
const bar = '<div id="bar" class="hof-active-filters">4 of 12 products match.</div>';
const marked = () => [...document.querySelectorAll('[data-hof-on-dark]')].map((el) => el.id);

const styles = document.createElement('style');

beforeEach(() => {
    mockPainter();
    styles.textContent = '.hof-active-filters { background-color: #F7F7F5 } .hof-active-filters[data-hof-on-dark] { background-color: #16151B }';
    document.head.append(styles);
});

afterEach(() => {
    vi.restoreAllMocks();
    styles.remove();
    document.body.removeAttribute('style');
    document.body.removeAttribute('class');
    document.body.innerHTML = '';
});

/** A page with this background, and what is on it. */
function page(background, html) {
    document.body.setAttribute('style', background);
    document.body.innerHTML = html;
    markOnDark();
    return marked();
}

describe('a facet', () => {
    it('is marked where its text would be lost on a dark page, and the filter bar goes along', () => {
        expect(page('background-color: #1B1B1B', facet('color') + bar)).toEqual(['color', 'bar']);
    });

    it('leaves the bar alone where that is light, or where the theme keeps the bar light', () => {
        const main = `<main style="background-color: #fff">${bar}</main>`;
        expect(page('background-color: #1B1B1B', facet('color') + main)).toEqual(['color']);

        styles.textContent += '#bar { background-color: #FFE08A }';
        expect(page('background-color: #1B1B1B', facet('color') + bar)).toEqual(['color']);
    });

    it('stays as it is on a light page, and where nothing is painted at all', () => {
        for (const background of ['background-color: #fff', 'background-color: #F6EDE3', 'background-color: #B5B5B5', '']) {
            expect(page(background, facet('color') + bar), background).toEqual([]);
        }
        expect(page('background-color: #fff', facet('color', 'color: #EDEDED')), 'light text on it is no reason for more of that').toEqual([]);
    });

    it('stays as it is where someone has picked colors that can be read', () => {
        const white = facet('white', 'color: #EDEDED');
        const card = facet('card', 'background-color: #fff');
        expect(page('background-color: #1B1B1B', white + card + bar)).toEqual([]);
    });

    it('is judged by its texts, which custom CSS may have colored one by one', () => {
        const colored = (title, name) => `<div id="brand" class="hof-facet" style="color: ${INK}">
            <span class="hof-facet-label" style="color: ${title}">Brand</span><span class="hof-facet-name" style="color: ${name}">Orin</span></div>`;
        expect(page('background-color: #1B1B1B', colored('#EDEDED', '#EDEDED'))).toEqual([]);
        expect(page('background-color: #1B1B1B', colored('#EDEDED', INK)), 'The names were forgotten.').toEqual(['brand']);
    });

    it('is looked at where it stands', () => {
        const footer = `<footer style="background-color: #111">${facet('footer')}</footer>`;
        expect(page('background-color: #fff', facet('sidebar') + bar + footer)).toEqual(['footer']);

        const drawer = `<aside style="background-color: #fff">${facet('drawer')}</aside>`;
        expect(page('background-color: #111', facet('sidebar') + drawer)).toEqual(['sidebar']);
    });

    it.each([
        ['a veil that hardly lightens it', 'background-color: rgba(255, 255, 255, 0.06)', true],
        ['a veil that covers it', 'background-color: rgba(255, 255, 255, 0.9)', false],
        ['a dark gradient', 'background-image: linear-gradient(rgb(20, 20, 20), rgb(60, 30, 90))', true],
        ['a light gradient', 'background-image: linear-gradient(rgb(255, 255, 255), rgb(230, 230, 240))', false],
        ['a light gradient in newer colors', 'background-image: linear-gradient(oklch(0.98 0.01 280), oklch(0.93 0.02 80))', false],
    ])('sees %s', (_, style, dark) => {
        expect(page('background-color: #222', `<main style="${style}">${facet('color')}</main>`)).toEqual(dark ? ['color'] : []);
    });

    it('is left to a page that says itself what it is', () => {
        for (const says of ['light', 'dark']) {
            expect(page('background-color: #111', `<main data-hof-theme="${says}">${facet('color')}${bar}</main>`)).toEqual([]);
        }
    });

    it('is as before where the browser lets no script see a canvas', async () => {
        vi.resetModules();
        HTMLCanvasElement.prototype.getContext.mockReturnValue(null);
        const { markOnDark: mark } = await import('../../public/src/on-dark.js');
        document.body.setAttribute('style', 'background-color: #111');
        document.body.innerHTML = facet('color');
        mark();
        expect(marked()).toEqual([]);
    });
});

describe('a facet that has the mark', () => {
    // A color that fades is still the old one right after a change. A browser
    // says so, and jsdom doesn't fade: this looks at what it is asked for.
    it('is measured without it and without fading, and is as before when that is done', () => {
        page('background-color: #1B1B1B', facet('color') + bar);
        const asked = [];
        const measure = window.getComputedStyle;
        vi.spyOn(window, 'getComputedStyle').mockImplementation((el) => {
            if (el.id === 'color') asked.push([el.hasAttribute('data-hof-on-dark'), el.hasAttribute('data-hof-still')]);
            return measure(el);
        });
        markOnDark();

        expect(asked.length).toBeGreaterThan(0);
        expect(asked).toEqual(asked.map(() => [false, true]));
        expect(marked()).toEqual(['color', 'bar']);
        expect(document.querySelectorAll('[data-hof-still]')).toHaveLength(0);
    });
});

describe('a page that changes its colors', () => {
    const settled = (ms = 20) => new Promise((resolve) => { setTimeout(resolve, ms); });

    it('takes the facets with it at once', async () => {
        styles.textContent += 'body.night { background-color: #111 }';
        document.body.innerHTML = facet('color');
        watchColors();
        for (const [mode, expected] of [['night', ['color']], ['day', []]]) {
            document.body.className = mode; // The theme's own switch.
            await settled();
            expect(marked()).toEqual(expected);
        }
    });

    it('takes them with it also when it fades, or has to load its styles first', async () => {
        document.body.innerHTML = `<main>${facet('color')}</main>`;
        watchColors();
        document.querySelector('main').style.backgroundColor = '#111';
        expect(marked()).toEqual([]);
        await settled(600);
        expect(marked()).toEqual(['color']);
    });

    it.each([
        ['everything has loaded', () => window.dispatchEvent(new Event('load'))],
        ['the device goes dark', (device) => device.dispatchEvent(new Event('change'))],
    ])('is looked at again when %s', (_, happens) => {
        const device = new EventTarget();
        vi.stubGlobal('matchMedia', () => device);
        document.body.innerHTML = `<main>${facet('color')}</main>`;
        watchColors();
        document.querySelector('main').style.backgroundColor = '#111';
        happens(device);
        expect(marked()).toEqual(['color']);
        vi.unstubAllGlobals();
    });

    // A header that shrinks says in every frame that the page is scrolled.
    it('is not measured while the shopper scrolls, but once after it', async () => {
        document.body.innerHTML = facet('color');
        document.body.className = 'scrolled';
        watchColors();
        await settled(600);
        const measure = vi.spyOn(window, 'getComputedStyle');
        for (let y = 0; y < 100; y += 10) {
            document.body.classList.add('scrolled');
            document.documentElement.style.setProperty('--scroll', `${y}px`);
            await settled(5);
        }
        expect(measure).not.toHaveBeenCalled();

        await settled(600);
        expect(measure).toHaveBeenCalled();
        document.documentElement.removeAttribute('style');
    });
});
