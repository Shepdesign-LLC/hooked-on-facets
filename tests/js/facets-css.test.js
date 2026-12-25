import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

// The public runtime (and the Pro renderers styled by this same sheet) use
// the HTML `hidden` attribute as the one visibility mechanism. In a real
// browser ANY author rule that sets `display` on such an element beats the
// UA's `[hidden] { display: none }` — the element renders even though the
// markup says it shouldn't. The only safe states are "no author display
// rule at all" or "a display: none !important guard also matches".
//
// jsdom can't reproduce the failure via getComputedStyle — it resolves
// [hidden] to display:none regardless of author rules — so the hidden-state
// assertions model the cascade directly from the parsed stylesheet: collect
// every author `display` declaration matching the hidden element and check
// a guard wins. The visible-state assertions use getComputedStyle, which
// jsdom does handle for non-hidden elements.

const cssPath = resolve(
    dirname(fileURLToPath(import.meta.url)),
    '../../public/src/styles/facets.css'
);
const facetsCss = readFileSync(cssPath, 'utf8');

// Every hidden-capable element, in the wrapper the renderers actually emit.
// Sources: src/Facets/Renderer.php (active filters) and the Pro add-on's
// ProRenderer (swiper, wheel, bin, ask, visual DNA) + public/src/*.js.
const FIXTURE = `
    <div class="hof-active-filters" data-hof-active-filters hidden></div>

    <div class="hof-facet hof-facet-swiper" data-hof-display="swiper">
        <div class="hof-swiper-deck">
            <div class="hof-swiper-card" data-hof-swiper-card data-hof-swiped="right" hidden></div>
            <p class="hof-swiper-done" data-hof-swiper-done hidden></p>
        </div>
    </div>

    <div class="hof-facet hof-facet-visual-dna" data-hof-display="visual_dna">
        <div class="hof-visual-dna-drop" data-hof-visual-drop>
            <input type="file" class="hof-visual-dna-file" data-hof-visual-file hidden>
        </div>
        <div class="hof-visual-dna-actions">
            <button type="button" class="hof-visual-dna-eyedrop" data-hof-visual-eyedrop hidden></button>
        </div>
        <div class="hof-visual-dna-result" data-hof-visual-result hidden>
            <div class="hof-visual-dna-palette" data-hof-visual-palette hidden></div>
        </div>
        <p class="hof-visual-dna-status" data-hof-visual-status hidden></p>
    </div>

    <div class="hof-facet hof-facet-ask" data-hof-display="ask">
        <div class="hof-ask-heard" data-hof-ask-heard hidden></div>
        <p class="hof-ask-status" data-hof-ask-status hidden></p>
    </div>

    <div class="hof-facet hof-facet-wheel" data-hof-display="wheel">
        <button type="button" class="hof-wheel-clear" data-hof-wheel-clear hidden></button>
    </div>

    <div class="hof-facet hof-facet-bin" data-hof-display="saved_bin">
        <p class="hof-bin-empty" data-hof-bin-empty hidden></p>
        <button type="button" class="hof-bin-clear" data-hof-bin-clear hidden></button>
    </div>
`;

const HIDDEN_SELECTORS = [
    '.hof-active-filters',
    '.hof-swiper-card',
    '.hof-swiper-done',
    '.hof-visual-dna-file',
    '.hof-visual-dna-eyedrop',
    '.hof-visual-dna-result',
    '.hof-visual-dna-palette',
    '.hof-visual-dna-status',
    '.hof-ask-heard',
    '.hof-ask-status',
    '.hof-wheel-clear',
    '.hof-bin-empty',
    '.hof-bin-clear',
];

let styleEl;

beforeEach(() => {
    styleEl = document.createElement('style');
    styleEl.textContent = facetsCss;
    document.head.appendChild(styleEl);
    document.body.innerHTML = FIXTURE;
});

afterEach(() => {
    styleEl.remove();
    document.body.innerHTML = '';
});

// Flatten the sheet (recursing into @media etc.) and pull every `display`
// declaration whose selector matches `el`. Selectors jsdom can't evaluate
// (pseudo-elements, :has in older engines) are skipped — none of them set
// display on the elements under test.
function displayDeclarationsFor(el, rules) {
    const found = [];
    for (const rule of rules) {
        if (rule.cssRules && rule.cssRules.length) {
            found.push(...displayDeclarationsFor(el, rule.cssRules));
            continue;
        }
        if (!rule.selectorText || !rule.style) continue;
        const value = rule.style.getPropertyValue('display');
        if (!value) continue;
        let matches = false;
        try {
            matches = el.matches(rule.selectorText);
        } catch {
            continue;
        }
        if (matches) {
            found.push({
                selector: rule.selectorText,
                value: value.trim(),
                important: rule.style.getPropertyPriority('display') === 'important',
            });
        }
    }
    return found;
}

describe('facets.css respects the hidden attribute', () => {
    it.each(HIDDEN_SELECTORS)('%s with [hidden] stays display: none', (selector) => {
        const el = document.querySelector(selector);
        expect(el, `fixture is missing ${selector}`).not.toBeNull();
        expect(el.hasAttribute('hidden')).toBe(true);

        const decls = displayDeclarationsFor(el, styleEl.sheet.cssRules);
        const importants = decls.filter((d) => d.important);

        // Hidden survives the cascade iff no author rule touches display,
        // or an !important none guard matches and nothing !important
        // overrides it.
        const hiddenWins =
            decls.length === 0 ||
            (importants.length > 0 && importants.every((d) => d.value === 'none'));

        expect(
            hiddenWins,
            `author display rules defeat [hidden] on ${selector}: ` + JSON.stringify(decls)
        ).toBe(true);
    });

    // Inverse: the guard must not clobber the visible state. These also prove
    // the stylesheet parsed and applies, so the checks above can't pass
    // vacuously.
    it.each([
        ['.hof-swiper-done', 'flex'],
        ['.hof-visual-dna-result', 'flex'],
        ['.hof-visual-dna-palette', 'flex'],
        ['.hof-visual-dna-eyedrop', 'inline-flex'],
        ['.hof-active-filters', 'flex'],
    ])('%s without [hidden] keeps display: %s', (selector, display) => {
        const el = document.querySelector(selector);
        el.removeAttribute('hidden');
        expect(getComputedStyle(el).display).toBe(display);
    });
});

describe('storefront defaults', () => {
    const tokenBlock = facetsCss.match(/\.hof-facet,\s*\.hof-results,\s*\.hof-active-filters\s*\{([\s\S]*?)\n\}/)[1];
    const token = (name) => tokenBlock.match(new RegExp(`${name}:\\s*([^;]+);`))?.[1].trim();

    it('titles facets in sentence case, not letter-spaced capitals', () => {
        expect(token('--hof-label-transform')).toBe('none');
        expect(token('--hof-label-letter-spacing')).toBe('normal');
    });

    it('draws no card around each facet unless a site opts in', () => {
        expect(token('--hof-facet-bg')).toBe('transparent');
        expect(token('--hof-facet-border-w')).toBe('0');
        expect(facetsCss).toMatch(/\.hof-facet \{[^}]*border: var\(--hof-facet-border-w\) solid var\(--hof-border\)/);
    });

    it('makes the whole option row the click target', () => {
        // The name sits outside the <label>, so the label's ::after has to
        // cover the row or clicking the name does nothing.
        expect(facetsCss).toMatch(/\.hof-facet-option > label::after \{[^}]*position: absolute;[^}]*inset: 0;/);
        expect(facetsCss).toMatch(/\.hof-facet-option \{[^}]*position: relative;/);
        // A crawlable name link stays above that layer.
        expect(facetsCss).toMatch(/\.hof-facet-option \.hof-facet-link \{[^}]*z-index: 1;/);
    });

    it('hides every renderer input marked screen-reader-text, without relying on the theme', () => {
        expect(facetsCss).toMatch(/\.hof-facet \.screen-reader-text \{[^}]*clip: rect\(0 0 0 0\)/);
    });

    it('ships app-scale controls, not 13px chrome', () => {
        expect(token('--hof-font-size-body')).toBe('1rem');
        expect(token('--hof-search-height')).toBe('54px');
        expect(token('--hof-input-height')).toBe('48px');
        expect(token('--hof-btn-height')).toBe('44px');
        expect(token('--hof-control-size')).toBe('20px');
    });

    it('draws counts as a tinted pill', () => {
        expect(token('--hof-count-bg')).toBe('var(--hof-tint)');
        expect(facetsCss).toMatch(/\.hof-facet-count \{[^}]*border-radius: var\(--hof-radius-pill\);[^}]*background: var\(--hof-count-bg\);/);
    });

    it('centres the search icon on the field, not on the facet', () => {
        expect(facetsCss).toMatch(/\.hof-facet-search-field \{[^}]*position: relative;/);
        expect(facetsCss).toMatch(/\.hof-facet-search-icon \{[^}]*top: 50%;[^}]*transform: translateY\(-50%\);/);
    });

    it('works out the wheel arc where the renderer sets the segment count', () => {
        // Pro prints --hof-wheel-n on .hof-wheel; an arc declared on the facet
        // would resolve before n exists and always draw 8 segments.
        expect(facetsCss).toMatch(/\.hof-wheel \{[^}]*--hof-wheel-arc: calc\(360deg \/ var\(--hof-wheel-n, 8\)\);/);
        expect(facetsCss.match(/\.hof-facet-wheel \{[^}]*\}/)[0]).not.toMatch(/--hof-wheel-arc:/);
    });

    it('shows the color and picture of a term on its swipe card', () => {
        // Pro prints both on .hof-swiper-card, and this element covers all of
        // it. A color no browser knows leaves the plain card.
        const cover = facetsCss.match(/\.hof-swiper-card-visual \{[^}]*\}/)[0];
        expect(cover).toContain('background-color: var(--hof-swiper-color, transparent);');
        expect(cover).toContain('background-image: var(--hof-swiper-image, none);');
        expect(facetsCss).toMatch(/\.hof-swiper-card \{[^}]*background: var\(--hof-swiper-card-bg\);/);
    });

    it('keeps the name on a swipe card readable, even on a white picture', () => {
        const [, red, green, blue, alpha, from] = facetsCss.match(
            /\.hof-swiper-card-text \{[^}]*padding: (?:\d+)px[^}]*linear-gradient\(180deg, transparent, rgba\((\d+), (\d+), (\d+), ([\d.]+)\) (\d+)px\)/
        ).map(Number);
        const shade = [red, green, blue].map((channel) => {
            const mixed = (channel * alpha + 255 * (1 - alpha)) / 255;
            return mixed <= 0.04045 ? mixed / 12.92 : ((mixed + 0.055) / 1.055) ** 2.4;
        });
        const luminance = 0.2126 * shade[0] + 0.7152 * shade[1] + 0.0722 * shade[2];
        expect(1.05 / (luminance + 0.05)).toBeGreaterThanOrEqual(4.5);
        // The letters start below the point where the shade is full.
        expect(Number(facetsCss.match(/\.hof-swiper-card-text \{[^}]*padding: (\d+)px/)[1])).toBeGreaterThanOrEqual(from);
    });

    it('sizes the Ask input like the search box', () => {
        expect(facetsCss).toMatch(/\.hof-ask-input \{[^}]*height: var\(--hof-search-height\);[^}]*font-size: var\(--hof-search-font-size\);/);
        expect(facetsCss).toMatch(/\.hof-ask-submit \{[^}]*width: var\(--hof-search-height\);/);
    });

    it('follows a dark theme switch without touching brand colors', () => {
        const dark = facetsCss.match(/html\[data-brx-theme="dark"\][\s\S]*?\{([\s\S]*?)\n\}/)[1];
        expect(dark).toMatch(/--hof-surface:/);
        expect(dark).not.toMatch(/--hof-primary:/);
    });

    // on-dark.js marks the facet itself. A theme's switch stands on something around it.
    it('gives a facet the script has marked the same colors, and its dropdown the lighter arrow', () => {
        const selectors = [...facetsCss.matchAll(/([^{}]*html\[data-brx-theme="dark"\][^{}]*)\{/g)].map(([, selector]) => selector);
        expect(selectors).toHaveLength(2);
        expect(selectors[0]).toMatch(/,\s*:is\(\.hof-facet, \.hof-active-filters\)\[data-hof-on-dark\]\s*$/);
        expect(selectors[1]).toMatch(/:where\([^)]*\[data-hof-on-dark\]\)\s*\.hof-facet-select/);
    });

    it('lets nothing fade while the script measures the colors', () => {
        expect(facetsCss).toMatch(/\[data-hof-still\],\s*\[data-hof-still\] \* \{\s*transition: none !important;/);
    });

    it('uses no sub-pixel hairlines', () => {
        expect(facetsCss).not.toMatch(/\b0\.5px\b/);
    });
});

describe('option rows under theme widget CSS', () => {
    // Classic and WooCommerce themes style sidebar lists with selectors like
    // `.widget ul li` (0,1,2), which outrank a bare `.hof-facet-option`
    // (0,1,0). The row then falls back to block: the checkbox sits on its own
    // line above its name, as in the 1.2 WordPress.org screenshots.
    let themeEl;

    beforeEach(() => {
        themeEl = document.createElement('style');
        themeEl.textContent = `
            .widget ul li { display: block; padding: 0; margin: 0 0 1em; }
            .widget ul { display: block; margin: 0 0 1em 1.5em; }
        `;
        document.head.appendChild(themeEl);
        document.body.innerHTML = `
            <div class="widget"><div class="hof-facet hof-facet-checkbox">
                <ul class="hof-facet-options">
                    <li class="hof-facet-option"><label><input type="checkbox"></label><span class="hof-facet-name">Alder</span><span class="hof-facet-count">5</span></li>
                </ul>
            </div></div>`;
    });

    afterEach(() => themeEl.remove());

    it('keeps the checkbox, name and count on one flex row', () => {
        const row = document.querySelector('.hof-facet-option');
        expect(getComputedStyle(row).display).toBe('flex');
        // (jsdom can't expand a padding shorthand that holds var(), so the
        // margin stands in for "the theme's box rules lost".)
        expect(getComputedStyle(row).marginBottom).toBe('0px');
    });

    it('keeps the option list a flex column', () => {
        const list = document.querySelector('.hof-facet-options');
        expect(getComputedStyle(list).display).toBe('flex');
        expect(getComputedStyle(list).marginLeft).toBe('-10px');
    });
});

describe('a list whose next items are on their way', () => {
    it.each(['hof-results', 'products', 'wp-block-post-template'])('is dimmed, as "%s" too', (kind) => {
        document.body.innerHTML = `<ul class="${kind}"></ul><ul class="${kind}" data-hof-loading></ul>`;
        const [before, now] = [...document.querySelectorAll('ul')].map((el) => Number(getComputedStyle(el).opacity || 1));
        expect(before).toBe(1);
        expect(now).toBeLessThan(1);
    });
});

describe('labels on the pages of WooCommerce', () => {
    // Its styles for block themes give every label room for a form field below
    // it. A checkbox then stands higher than its name.
    let shopEl;

    beforeEach(() => {
        shopEl = document.createElement('style');
        shopEl.textContent = '.woocommerce-page label { margin-bottom: .7em; }';
        document.head.appendChild(shopEl);
        document.body.className = 'woocommerce-page';
    });

    afterEach(() => {
        shopEl.remove();
        document.body.removeAttribute('class');
    });

    it.each([
        ['an option', '<ul class="hof-facet-options"><li class="hof-facet-option"><label></label></li></ul>'],
        ['a branch of the tree', '<label class="hof-hierarchy-label"></label>'],
        ['a swatch', '<label class="hof-facet-swatch-tile"></label>'],
        ['a switch', '<label class="hof-toggle-label"></label>'],
        ['a choice next to the wheel', '<label class="hof-wheel-option"></label>'],
        ['the switch of the saved items', '<label class="hof-bin-toggle"></label>'],
    ])('%s has no such room', (_, html) => {
        document.body.innerHTML = `<div class="hof-facet">${html}</div>`;
        expect(getComputedStyle(document.querySelector('label')).marginBottom).toBe('0px');
    });
});

describe('what needs its room', () => {
    const style = (html, selector) => {
        document.body.innerHTML = html;
        return getComputedStyle(document.querySelector(selector));
    };

    it('the number of a swatch stands under its name, not at the edge', () => {
        const swatch = `<div class="hof-facet"><span class="hof-facet-swatch-text">
            <span class="hof-facet-swatch-name">Rust</span><span class="hof-facet-count">12</span></span></div>`;
        expect(style(swatch, '.hof-facet-count').marginLeft).toBe('0px');
    });

    it('the x of a chip stays round next to a long name', () => {
        expect(style('<span class="hof-active-filters-chip-x"></span>', 'span').flexShrink).toBe('0');
    });

    it('a name of several lines does not touch the edge of its button, and one line makes no button higher', () => {
        const [, selectors, room] = facetsCss.match(/([^{}]*)\{\s*padding-block: ([^;]+);/);
        expect(selectors).toMatch(/\.hof-btn,\s*\.hof-wheel-option\s*$/);
        expect(room).toBe('min(8px, (var(--hof-btn-height) - 1.25em - 2px) / 2)');
    });

    it('the highlight of an option may be wider than the facet, but never makes the page wider', () => {
        const list = '<fieldset class="hof-facet-fieldset"><ul class="hof-facet-options"></ul></fieldset>';
        for (const kind of ['checkbox', 'radio']) {
            expect(style(`<div class="hof-facet hof-facet-${kind}">${list}</div>`, 'fieldset').contain).toBe('layout');
        }
        expect(style('<ul class="hof-facet-swatches"></ul>', 'ul').contain, 'nor does the tooltip of a swatch').toBe('layout');
    });

    it('the name of a swatch is one line, and ends where the facet does', () => {
        const swatch = `<div class="hof-facet"><ul class="hof-facet-swatches"><li class="hof-facet-swatch-item">
            <label class="hof-facet-swatch-tile"></label>
            <span class="hof-facet-swatch-text"><span class="hof-facet-swatch-name">Weathered rust with a hint of copper</span></span></li></ul></div>`;
        expect(style(swatch, 'li').minWidth).toMatch(/^0(px)?$/);
        expect(style(swatch, '.hof-facet-swatch-name').maxWidth, 'the size of the tile is unknown out here').toBe('100%');
    });

    // Laid out by the browser only: what jsdom can say is whether every box around a name may shrink, and the name break.
    it('a word that is longer than a phone is wide breaks, and its number or x stays in view', () => {
        const word = 'Kaffeevollautomatenhersteller';
        const count = '<span class="hof-facet-count">17</span>';
        const names = {
            option: `<div class="hof-facet hof-facet-radio"><fieldset class="hof-facet-fieldset"><ul class="hof-facet-options"><li class="hof-facet-option"><label><span class="hof-facet-name">${word}</span></label>${count}</li></ul></fieldset></div>`,
            tree: `<div class="hof-facet hof-facet-hierarchy"><ul class="hof-hierarchy-tree"><li class="hof-hierarchy-row hof-hierarchy-has-children"><details><summary><span class="hof-facet-name">${word}</span>${count}</summary></details></li></ul></div>`,
            wheel: `<div class="hof-facet hof-facet-wheel"><ul class="hof-wheel-options"><li class="hof-wheel-option-item"><label class="hof-wheel-option"><span class="hof-wheel-option-name">${word}</span>${count}</label></li></ul></div>`,
            chip: `<div class="hof-active-filters-chips"><span class="hof-active-filters-chip"><a class="hof-active-filters-link"><span class="hof-active-filters-chip-label">${word}</span><span class="hof-active-filters-chip-x"></span></a></span></div>`,
            card: `<div class="hof-swiper-card-text"><span class="hof-swiper-card-name">${word}</span>${count}</div>`,
        };
        const boxes = { option: ['fieldset', 'label'], tree: ['details'], wheel: ['li'], chip: ['.hof-active-filters-chip', 'a'], card: [] };
        for (const [where, html] of Object.entries(names)) {
            for (const box of [...boxes[where], '[class$="-name"], [class$="-label"]']) {
                expect(style(html, box).minWidth, `${where}: ${box}`).toMatch(/^0(px)?$/);
            }
            expect(style(html, '[class$="-name"], [class$="-label"]').getPropertyValue('overflow-wrap'), where).toBe('break-word');
        }
        // The name of a button is bare text, which only gets narrower this way.
        expect(style(`<button class="hof-btn">${word}</button>`, 'button').getPropertyValue('overflow-wrap')).toBe('anywhere');
    });
});

describe('drawn checkbox and radio controls', () => {
    it('draws option and hierarchy inputs instead of using the browser control', () => {
        const rule = facetsCss.match(/\.hof-facet \.hof-hierarchy-label input\[type='checkbox'\] \{([^}]*)\}/)[1];
        expect(rule).toMatch(/appearance: none;/);
        expect(rule).toMatch(/border-radius: var\(--hof-control-radius\);/);
        expect(facetsCss).not.toMatch(/accent-color:/);
    });

    it('rounds a checkbox no more than the small radius from Styles says', () => {
        expect(facetsCss).toMatch(/--hof-control-radius:\s*min\(6px, var\(--hof-radius-sm\)\);/);
    });

    it('rounds radios fully and fills checked controls with the option accent', () => {
        expect(facetsCss).toMatch(/\.hof-facet \.hof-facet-option input\[type='radio'\] \{\s*border-radius: 50%;/);
        expect(facetsCss).toMatch(/input:checked \{[^}]*background: var\(--hof-option-accent\);/);
    });

    it('gives the drawn controls a visible keyboard focus ring', () => {
        expect(facetsCss).toMatch(/\.hof-facet \.hof-facet-option input:focus-visible,[^{]*\{[^}]*outline: var\(--hof-focus-ring-w\) solid/);
    });

    it('respects reduced motion', () => {
        expect(facetsCss).toMatch(/@media \(prefers-reduced-motion: reduce\) \{\s*\.hof-facet \.hof-facet-option input,/);
    });
});

describe('hierarchy tree under theme widget CSS', () => {
    let themeEl;

    beforeEach(() => {
        themeEl = document.createElement('style');
        themeEl.textContent = '.widget ul { margin: 0 0 1em 1.5em; padding-left: 1em; }';
        document.head.appendChild(themeEl);
        document.body.innerHTML = `
            <div class="widget"><div class="hof-facet hof-facet-hierarchy">
                <ul class="hof-hierarchy-tree"><li class="hof-hierarchy-row">x</li></ul>
            </div></div>`;
    });

    afterEach(() => themeEl.remove());

    it('keeps the tree flush with the facet', () => {
        const tree = getComputedStyle(document.querySelector('.hof-hierarchy-tree'));
        expect(tree.marginLeft).toBe('0px');
        expect(tree.paddingLeft).toBe('0px');
    });
});

describe('hierarchy rows', () => {
    it('keep the name of a parent next to its checkbox, as for a value without children', () => {
        document.body.innerHTML = `
            <div class="hof-facet hof-facet-hierarchy"><ul class="hof-hierarchy-tree">
                <li class="hof-hierarchy-row hof-hierarchy-has-children"><details><summary>
                    <label class="hof-hierarchy-label"><input type="checkbox"></label>
                    <span class="hof-facet-name">Outdoor</span><span class="hof-facet-count">8</span>
                </summary></details></li>
                <li class="hof-hierarchy-row">
                    <label class="hof-hierarchy-label"><input type="checkbox"></label>
                    <span class="hof-facet-name">Apparel</span><span class="hof-facet-count">4</span>
                </li>
            </ul></div>`;
        const grow = (selector) => [...document.querySelectorAll(selector)].map((el) => getComputedStyle(el).flexGrow || '0');

        expect(grow('.hof-hierarchy-label')).toEqual(['0', '0']);
        expect(grow('.hof-facet-name')).toEqual(['1', '1']);
    });
});
