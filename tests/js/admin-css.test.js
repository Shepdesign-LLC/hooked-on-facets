import { readFileSync, readdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it } from 'vitest';
import { palette, plain, rules, style, token } from './admin-styles.js';

// The admin's look comes from tokens. tokens.css is the only file that spells
// a color, radius, shadow or font; everything else reads a --hof-* name. These
// guard that contract so a stray hex, gradient or ad-hoc shadow can't creep in.

const dir = resolve(dirname(fileURLToPath(import.meta.url)), '../../admin/src');
const read = (p) => readFileSync(resolve(dir, p), 'utf8');
const strip = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');

const admin = strip(read('styles/admin.css'));
const tokens = strip(read('styles/tokens.css'));
// Every component as one text, to ask which classes the app really uses.
const source = readdirSync(dir, { recursive: true }).filter((file) => /\.jsx?$/.test(file)).map(read).join('\n');

const declarations = (css) =>
    [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].flatMap((m) =>
        m[2].split(';').map((d) => d.trim()).filter(Boolean).map((d) => ({ selector: m[1].trim(), decl: d }))
    );
const decls = declarations(admin);

describe('admin.css reads tokens, not literals', () => {
    it('spells no hex colors', () => {
        expect(admin.match(/#[0-9a-fA-F]{3,8}\b/g) || []).toEqual([]);
    });

    it('spells no rgb(), hsl() or named-color functions', () => {
        expect(admin.match(/\b(rgba?|hsla?|hwb|lab|lch)\(/g) || []).toEqual([]);
    });

    it('draws no border thicker than 1px, except in the picture of the wheel, which is made of lines', () => {
        const thick = decls.filter((d) => /^border(-(top|right|bottom|left|width|block|inline))?\s*:/.test(d.decl)
            && [...d.decl.matchAll(/([\d.]+)px/g)].some(([, width]) => width > 1)
            && !d.selector.startsWith('.hof-preview-wheel'));
        expect(thick.map((d) => `${d.selector} { ${d.decl} }`)).toEqual([]);
    });

    it('uses no gradients', () => {
        expect(admin.match(/-gradient\(/g) || []).toEqual([]);
    });

    it('takes every shadow from an elevation token (or resets it with none)', () => {
        const ok = /^box-shadow\s*:\s*(none|var\(--hof-(shadow-(xs|sm|lg)|focus-ring)\))$/;
        const bad = decls.filter((d) => /^(box|text)-shadow\s*:/.test(d.decl) && !ok.test(d.decl));
        expect(bad.map((d) => `${d.selector} { ${d.decl} }`)).toEqual([]);
        expect(admin).not.toMatch(/drop-shadow\(/);
    });

    it('takes every font family from a token', () => {
        const bad = decls.filter((d) => /^font-family\s*:/.test(d.decl) && !/^font-family\s*:\s*(var\(--hof-font[a-z-]*\)|inherit)$/.test(d.decl));
        expect(bad.map((d) => `${d.selector} { ${d.decl} }`)).toEqual([]);
    });

    it('takes larger radii from tokens (only 4px/5px details and circles are literal)', () => {
        const bad = decls.filter((d) => {
            const m = d.decl.match(/^border-radius\s*:\s*(.+)$/);
            if (!m) return false;
            return m[1].split(/\s+/).some((v) => /^\d+px$/.test(v) && parseInt(v, 10) > 5);
        });
        expect(bad.map((d) => `${d.selector} { ${d.decl} }`)).toEqual([]);
    });

    it('defines every --hof-* token it reads', () => {
        const used = new Set([...admin.matchAll(/var\((--hof-[a-z0-9-]+)/g)].map((m) => m[1]));
        const defined = new Set([...(tokens + admin).matchAll(/(--hof-[a-z0-9-]+)\s*:/g)].map((m) => m[1]));
        // Blueprint sets the card size inline from the selected size (with a fallback in the rule).
        const inline = new Set(['--hof-bp-card-w', '--hof-bp-card-h']);
        const missing = [...used].filter((t) => !defined.has(t) && !inline.has(t));

        expect(missing).toEqual([]);
    });

    it('makes no request to a font CDN', () => {
        expect(read('styles/admin.css') + read('styles/tokens.css')).not.toMatch(/fonts\.googleapis|fonts\.gstatic|typekit/i);
    });
});

describe('brand tokens', () => {
    const value = (name) => tokens.match(new RegExp(`${name}\\s*:\\s*([^;]+);`))?.[1].trim();

    it('carries the brand palette in tokens.css', () => {
        expect(value('--hof-color-hook-purple')).toBe('#534AB7');
        expect(value('--hof-color-facet-coral')).toBe('#D85A30');
        expect(value('--hof-bg')).toBe('var(--hof-color-page)');
        expect(value('--hof-color-page')).toBe('#F7F7F5');
        expect(value('--hof-surface')).toBe('#FFFFFF');
    });

    it('keeps the neutrals neutral: purple is the accent, not the canvas', () => {
        // The old cool-lavender neutrals read as a blueprint; ink and page are warm gray now.
        for (const name of ['--hof-color-page', '--hof-color-tint', '--hof-color-line', '--hof-color-ink', '--hof-color-muted']) {
            const [r, g, b] = value(name).match(/[0-9A-F]{2}/gi).map((h) => parseInt(h, 16));
            expect(b - Math.min(r, g), name).toBeLessThanOrEqual(2);
        }
    });

    it('sizes panels at 12px and controls at 8px', () => {
        expect(value('--hof-radius-md')).toBe('12px');
        expect(value('--hof-radius-sm')).toBe('8px');
    });

    it('defines the elevation scale in tokens.css', () => {
        for (const name of ['--hof-shadow-xs', '--hof-shadow-sm', '--hof-shadow-lg', '--hof-focus-ring']) {
            expect(value(name), name).toBeTruthy();
        }
    });

    it('points the semantic names at the brand tokens', () => {
        expect(value('--hof-primary')).toBe('var(--hof-color-hook-purple)');
        expect(value('--hof-danger')).toBe('var(--hof-color-facet-coral)');
    });

    it('scopes the tokens to the page body so the content area follows --hof-bg', () => {
        expect(tokens).toMatch(/body\.toplevel_page_hooked-on-facets/);
    });
});

describe('page and panel surfaces', () => {
    const rule = (selector) => admin.match(new RegExp(`(?:^|\\})\\s*${selector.replace(/[.#[\]()]/g, '\\$&')}\\s*\\{([^}]*)\\}`))?.[1] || '';

    it('paints the page with --hof-bg', () => {
        expect(rule('#hof-admin-root')).toContain('background: var(--hof-bg)');
    });

    it('draws cards as --hof-surface with a 1px --hof-border, the panel radius and a soft lift', () => {
        for (const sel of ['.hof-panel', '.hof-stat', '.hof-table-wrap', '.hof-place-card']) {
            const body = rule(sel);
            expect(body, sel).toContain('background: var(--hof-surface)');
            expect(body, sel).toContain('border: 1px solid var(--hof-border)');
            expect(body, sel).toContain('border-radius: var(--hof-radius-md)');
            expect(body, sel).toContain('box-shadow: var(--hof-shadow-sm)');
        }
    });

    it('keeps a notice apart from what is next to it, wherever it shows up', () => {
        const headers = ['.hof-view', '.hof-view-facets', '.hof-tokens', '.hof-loops', '.hof-indexer'];
        const above = ['.hof-bp-inspector', '.hof-lp'];
        const below = ['.hof-step', '.hof-ai-settings-section'];

        for (const place of headers) expect(style(`${place} > .hof-notice`, 'margin-bottom'), place).toBe('16px');
        for (const place of above) expect(parseInt(style(`${place} > .hof-notice`, 'margin-bottom'), 10), place).toBeGreaterThanOrEqual(8);
        for (const place of below) expect(parseInt(style(`${place} > .hof-notice`, 'margin-top'), 10), place).toBeGreaterThanOrEqual(8);
        for (const next of ['.hof-ai-settings-input-row', '.hof-settings-list']) expect(style(`.hof-note + ${next}`, 'margin-top'), next).toBe('14px');
    });

    it('writes the label of a field, and what stands below the field, in one size on every screen', () => {
        const px = (selector) => parseFloat(style(selector, 'font-size')) * (style(selector, 'font-size').endsWith('rem') ? 16 : 1);
        const labels = ['.hof-field-label', '.hof-tk-row label', '.hof-row > span', '.hof-row > label', '.hof-ai-settings-label', '.hof-bp-field-label'];
        const below = ['.hof-field-help', '.hof-field-error', '.hof-ai-settings-row-sub', '.hof-note'];

        for (const selector of [...labels, ...below]) expect(px(selector), selector).toBe(13);
    });

    it('lets every row of buttons wrap on a narrow screen', () => {
        for (const row of ['.hof-view-actions', '.hof-dash-actions', '.hof-ai-settings-actions']) expect(style(row, 'flex-wrap'), row).toBe('wrap');
    });

    it('keeps UI labels in the sans face: no uppercase, letter-spaced eyebrows', () => {
        const shouty = decls.filter((d) => /^text-transform\s*:\s*uppercase$/.test(d.decl));
        expect(shouty.map((d) => d.selector)).toEqual([]);
    });

    it('draws controls with a 6px radius', () => {
        expect(admin).toMatch(/#hof-admin-root \.hof-input \{[^}]*border-radius: var\(--hof-radius-sm\)/);
        expect(rule('.hof-btn')).toContain('border-radius: var(--hof-radius-sm)');
    });
});

describe('buttons and pills', () => {
    it('tells Square from Pill in the preview: as high as in the shop, with corners of its default radius', () => {
        const shop = readFileSync(resolve(dir, '../../public/src/styles/facets.css'), 'utf8');
        const inShop = (name) => shop.match(new RegExp(`${name}:\\s*([^;]+);`))[1];
        const radius = (shape) => token(style(`.hof-pv-btn--${shape}`, 'border-radius').match(/--hof[\w-]+/)[0]);

        expect(style('.hof-pv-btn', 'min-height')).toBe(inShop('--hof-btn-height'));
        expect(radius('square')).toBe(inShop('--hof-radius-md'));
        expect(parseInt(radius('pill'), 10)).toBeGreaterThan(parseInt(style('.hof-pv-btn', 'min-height'), 10) / 2);
    });

    it('draws them in the colors of the shop: only a picked one is filled with the primary color', () => {
        const shop = readFileSync(resolve(dir, '../../public/src/styles/facets.css'), 'utf8');
        const inShop = (selector, name) => shop.split(`\n${selector} {`)[1].split('}')[0].match(new RegExp(`\\s${name}: ([^;]+);`))[1];

        for (const name of ['color', 'background']) expect(style('.hof-pv-btn', name), name).toBe(inShop('.hof-btn', name));
        expect(style('.hof-pv-btn', 'border')).not.toContain('primary');
        expect(style('.hof-pv-btn--tinted', 'border-color')).toBe(inShop('.hof-btn--tinted', 'border-color'));
        for (const name of ['color', 'background', 'border-color']) {
            expect(style('.hof-pv-btn[aria-pressed="true"]', name), name).toBe(inShop('.hof-btn[aria-pressed="true"]', name));
        }
    });

    const rule = (selector) => admin.match(new RegExp(`(?:^|\\})\\s*${selector.replace(/[.#[\]()]/g, '\\$&')}\\s*\\{([^}]*)\\}`))?.[1] || '';

    it('makes primary buttons --hof-primary on --hof-on-primary', () => {
        const body = rule('.hof-btn-primary');
        expect(body).toContain('background: var(--hof-primary)');
        expect(body).toContain('color: var(--hof-on-primary)');
    });

    it('outlines the Help button in --hof-danger with a label dark enough to read, never fills it', () => {
        const body = rule('.hof-btn-help');
        expect(body).toContain('border-color: var(--hof-danger)');
        expect(body).toContain(' color: var(--hof-danger-text)');
        expect(body).not.toContain('background');
    });

    it('has no other coral button', () => {
        expect(admin).not.toMatch(/\.hof-btn-coral/);
        const filled = decls.filter((d) => /^\.hof-btn/.test(d.selector) && /^background\s*:\s*var\(--hof-danger(-text)?\)$/.test(d.decl));
        // The destructive hover fill is the only allowed one.
        expect(filled.map((d) => d.selector)).toEqual(['.hof-btn-danger:hover:not(:disabled)']);
    });

    it('turns the dot on the Dashboard gray while no facet is live', () => {
        document.body.innerHTML = `<style>${plain()}</style><i class="hof-live-dot"></i><i class="hof-live-dot hof-live-dot-muted"></i>`;
        const [live, muted] = [...document.querySelectorAll('.hof-live-dot')].map((dot) => getComputedStyle(dot).backgroundColor);
        document.body.replaceChildren();
        const rgb = (name) => `rgb(${palette()(name).map(Math.round).join(', ')})`;

        expect([live, muted]).toEqual([rgb('--hof-good'), rgb('--hof-faint')]);
    });

    it('defines the four pill tones: neutral, good, busy (coral) and pro (purple)', () => {
        expect(rule('.hof-pill')).toBeTruthy();
        expect(rule('.hof-pill-good')).toContain('var(--hof-good-text)');
        expect(rule('.hof-pill-busy')).toContain('var(--hof-danger-text)');
        expect(rule('.hof-pill-pro')).toContain('var(--hof-primary-text)');
    });
});

describe('the rail', () => {
    it('marks the active item as a raised pill with a brand-colored icon', () => {
        expect(admin).toMatch(/\.hof-rail-item\[aria-current="page"\] \{[^}]*background: var\(--hof-surface\)[^}]*box-shadow: var\(--hof-shadow-xs\)/);
        expect(admin).toMatch(/\.hof-rail-item\[aria-current="page"\] svg \{[^}]*color: var\(--hof-primary\)/);
    });

    it('becomes a horizontal scroll strip on narrow screens', () => {
        const narrow = admin.match(/@media \(max-width: 900px\) \{([\s\S]*?)\n\}\n/)?.[1] || '';
        expect(narrow).toMatch(/\.hof-rail \{[^}]*flex-direction: row/);
        expect(narrow).toMatch(/\.hof-rail \{[^}]*overflow-x: auto/);
        expect(narrow).toMatch(/\.hof-shell \{[^}]*grid-template-columns: 1fr/);
    });
});

describe('fonts', () => {
    it('bundles Geist Sans and Geist Mono instead of loading them from a CDN', () => {
        const main = readFileSync(resolve(dir, 'main.jsx'), 'utf8');
        expect(main).toContain("@fontsource-variable/geist/wght.css");
        expect(main).toContain("@fontsource-variable/geist-mono/wght.css");
    });

    it('lists the bundled families first in the font tokens', () => {
        expect(tokens).toMatch(/--hof-font-sans:\s*'Geist Variable'/);
        expect(tokens).toMatch(/--hof-font-mono:\s*'Geist Mono Variable'/);
    });
});

describe('WordPress form chrome', () => {
    // wp-admin's forms.css draws every checkbox and radio itself (appearance:
    // none, a grey box, a blue SVG check) and colors every link #2271b1, so
    // accent-color alone never shows inside WordPress.
    const rule = (selector) =>
        decls.filter((d) => d.selector.split(',').map((s) => s.trim()).includes(selector)).map((d) => d.decl);

    it('draws its own checkbox and radio instead of relying on accent-color', () => {
        const box = rule('#hof-admin-root input[type="checkbox"]');
        expect(box).toContain('appearance: none');
        expect(box).toContain('border-radius: 5px');
        expect(box).toContain('box-shadow: none');
        expect(rule('#hof-admin-root input[type="checkbox"]:checked')).toContain('background: var(--hof-primary)');
        expect(rule('#hof-admin-root input[type="radio"]')).toContain('border-radius: 50%');
    });

    it("replaces WordPress's blue check with its own mark", () => {
        const mark = rule('#hof-admin-root input[type="checkbox"]::before');
        expect(mark).toContain('content: ""');
        expect(mark).toContain('float: none');
    });

    it('colors plain links with the brand, not wp-admin blue', () => {
        expect(rule('#hof-admin-root a:not([class])')).toContain('color: var(--hof-primary-text)');
    });
});

describe('fields inside WordPress', () => {
    // The classes components put on a field you type or choose in. Boxes, rings
    // and sliders have rules of their own, and hof-mono only sets a font.
    const fields = new Set(
        source
            .split(/<(?=(?:input|select|textarea)\b)/)
            .slice(1)
            .map((tag) => tag.split(/<[a-z/]/i)[0])
            .filter((tag) => !/type="(checkbox|radio|range)"/.test(tag))
            .flatMap((tag) => (tag.match(/className="([^"]+)"/)?.[1] ?? '').split(' '))
            .filter((name) => name && name !== 'hof-mono')
    );

    afterEach(() => {
        document.body.replaceChildren();
        document.body.className = '';
    });

    it('are styled through #hof-admin-root, so forms.css (0,1,1) never wins', () => {
        expect([...fields]).toEqual(expect.arrayContaining(['hof-input', 'hof-ed-name', 'hof-tk-swatch']));

        const loose = rules
            .flatMap((r) => r.selectors)
            .filter((s) => !s.startsWith('#hof-admin-root'))
            .filter((s) => [...fields].some((name) => new RegExp(`\\.${name}(?![\\w-])[^\\s]*$`).test(s)));

        expect(loose).toEqual([]);
    });

    it('keep the arrow, the plain name and the red edge', () => {
        // What wp-admin's forms.css does to these fields, at its own specificity.
        const core = `
            input[type="text"], input[type="password"], input[type="color"], input[type="date"], input[type="search"], select {
                border: 1px solid #949494; border-radius: 2px; background-color: #fff;
            }
            input[type="text"], input[type="password"], input[type="date"], input[type="search"] { padding: 0 12px; }
            .wp-core-ui select { padding: 0 24px 0 12px; background: #fff url("arrow.svg") no-repeat right 5px top 55%; }`;
        document.body.className = 'wp-core-ui';
        document.body.innerHTML = `<style>${core}</style><style>${plain()}</style>
            <div id="hof-admin-root">
                <input type="text" class="hof-ed-name">
                <input type="text" class="hof-ed-name" aria-invalid="true">
                <select class="hof-input"></select>
                <div class="hof-pv-facet"><select class="hof-pv-select"></select><div class="hof-pv-dates"><input type="date"></div></div>
                <div class="hof-field is-invalid"><input type="text" class="hof-input"></div>
                <input type="color" class="hof-tk-swatch">
            </div>`;
        const look = (selector) => getComputedStyle(document.querySelector(selector));
        const rgb = (name) => `rgb(${palette()(name).map(Math.round).join(', ')})`;

        for (const select of ['select.hof-input', '.hof-pv-select']) {
            expect(look(select).backgroundImage, select).toContain('arrow.svg');
            expect(look(select).paddingRight, select).toBe('32px');
        }
        expect(look('.hof-pv-dates input').borderTopColor).toBe(rgb('--hof-control-border'));
        expect(look('.hof-ed-name').borderTopColor).toBe('rgba(0, 0, 0, 0)');
        expect(look('.hof-ed-name').backgroundColor).toBe('rgba(0, 0, 0, 0)');
        expect(look('.is-invalid .hof-input').borderTopColor).toBe(rgb('--hof-danger'));
        expect(look('.hof-ed-name[aria-invalid]').borderTopColor).toBe(rgb('--hof-danger'));
        expect(look('.hof-tk-swatch').borderRadius).toBe('999px');
        expect(look('.hof-tk-swatch').paddingLeft).toBe('0px');
    });

    it('fill the whole swatch with its color, without the frame browsers draw around it', () => {
        expect(style('#hof-admin-root .hof-tk-swatch::-webkit-color-swatch-wrapper', 'padding')).toBe('0');
        expect(style('#hof-admin-root .hof-tk-swatch::-webkit-color-swatch', 'border')).toBe('0');
        expect(style('#hof-admin-root .hof-tk-swatch::-moz-color-swatch', 'border')).toBe('0');
    });

    it('have text of 16px on phones and tablets, or an iPhone zooms in on them', () => {
        const large = rules.filter((r) => r.within === '@media (max-width: 782px)' && r.decls.some(([prop, value]) => prop === 'font-size' && value === '16px'));
        document.body.innerHTML = `<div id="hof-admin-root">
            <input type="text" class="hof-input"><input type="number"><input type="search" class="hof-pv-search">
            <div class="hof-pv-dates"><input type="date"></div>
            <select class="hof-pv-select"></select><textarea class="hof-tk-css"></textarea>
            <input type="text" class="hof-ed-name">
        </div>`;
        const reached = (el) => large.some((r) => r.selectors.some((s) => el.matches(s)));
        const [title, ...others] = [...document.querySelectorAll('input, select, textarea')].reverse();

        expect(others.map((el) => [el.outerHTML, reached(el)])).toEqual(others.map((el) => [el.outerHTML, true]));
        expect(reached(title), 'the facet name is 24px already').toBe(false);
    });

    it('keep the arrow of a select on its right, where the text leaves room for it, on a right-to-left site too', () => {
        expect(style('#hof-admin-root select.hof-input', 'padding-right')).toBe('32px');
        expect(style('#hof-admin-root select.hof-input', 'background-position')).toBe('right 8px top 55%');
        expect(style('#hof-admin-root .hof-pv-select', 'background-position')).toBe('right 8px top 55%');
    });

    it('show the facet name as a 24px title that turns into a field on hover and focus', () => {
        expect(style('#hof-admin-root .hof-ed-name', 'font-size')).toBe('24px');
        expect(style('#hof-admin-root .hof-ed-name:hover', 'border-color')).toBe('var(--hof-control-border)');
        expect(style('#hof-admin-root .hof-ed-name:focus', 'border-color')).toBe('var(--hof-primary)');
        expect(style('#hof-admin-root .hof-ed-name:focus', 'background-color')).toBe('var(--hof-surface)');
    });
});

describe('layouts at real window widths', () => {
    const px = (value) => parseInt(value, 10);
    // Window and WordPress menu: open, folded, and gone on phones.
    const windows = [
        [1440, 160], [1440, 36], [1280, 160], [1280, 36], [1024, 160], [1024, 36],
        [961, 160], [961, 36], [783, 160], [783, 36], [782, 0], [390, 0],
    ];
    // What is left for a screen after the menu, the page's own edges and the rail.
    const room = (width, menu) => {
        const edges = 2 * (width > 600 ? px(style('.hof', 'padding').split(' ')[1]) : 16);
        const rail = width > 900 ? px(style('.hof-shell', 'grid-template-columns')) + px(style('.hof-shell', 'gap')) : 0;
        return Math.min(px(style('.hof', 'max-width')), width - menu) - edges - rail;
    };
    // The grid's own width decides, not the window's: a folded menu gives it 124px more.
    const stacksAt = (selector) =>
        px(rules.find((r) => r.within.startsWith('@container view') && r.selectors.includes(selector))?.within.match(/max-width: (\d+)px/)[1]);

    it('measures the screen, not the window', () => {
        expect(style('.hof-view', 'container-type')).toBe('inline-size');
        expect(style('.hof-view', 'container-name')).toBe('view');
        const byWindow = rules.filter((r) => r.within.startsWith('@media (max-width') && r.selectors.some((s) => /hof-(tk|bp)-/.test(s)));

        expect(byWindow).toEqual([]);
    });

    it.each(windows)('has room for the Styles preview at %ipx with a %ipx menu', (width, menu) => {
        const content = room(width, menu);
        const tokenList = px(style('.hof-tk-grid', 'grid-template-columns').match(/, (\d+)px\)/)[1]);
        const column = content <= stacksAt('.hof-tk-grid') ? content : content - tokenList - px(style('.hof-tk-grid', 'gap'));

        // Less than 300px inside the card wraps the preview's three buttons twice.
        expect(column - 2 * px(style('.hof-tk-pad', 'padding')) - 2).toBeGreaterThanOrEqual(300);
    });

    it.each(windows)('has room for the Playground card and both buttons at %ipx with a %ipx menu', (width, menu) => {
        const content = room(width, menu);
        const inspector = content <= stacksAt('.hof-bp-grid') ? 0 : px(style('.hof-bp-grid', 'grid-template-columns').match(/(\d+)px$/)[1]);
        const stage = content - 2 - inspector - 2 * px(style('.hof-bp-canvas', 'padding'));
        const button = px(style('.hof-bp-action', 'width'));
        const card = px(style('.hof-bp-deck', 'width').match(/(\d+)px/)[1]);

        expect(stage).toBeGreaterThanOrEqual(2 * button + 2 * px(style('.hof-bp-stage', 'gap')) + card);
    });

    it('puts the buttons of a screen at its top right, and beside a long text too', () => {
        expect(style('.hof-view-header', 'align-items')).toBe('flex-start');
        // The text gets narrower and the buttons wrap among themselves: neither pushes the other below.
        expect(style('.hof-view-header', 'flex-wrap')).toBe('');
        expect(style('.hof-view-heading', 'flex')).toBe('1');
        expect(style('.hof-view-actions', 'justify-content')).toBe('flex-end');
        expect(px(style('.hof-view-heading', 'min-width'))).toBeLessThanOrEqual(stacksAt('.hof-view-header') / 2);
    });

    it('lets long names wrap in a table, and keeps the buttons of a row in reach', () => {
        expect(style('.hof-table td:first-child', 'overflow-wrap')).toBe('anywhere');
        expect(style('.hof-table .hof-row-source', 'overflow-wrap')).toBe('anywhere');
        expect(style('.hof-row-actions', 'position')).toBe('sticky');
        expect(style('.hof-row-actions', 'inset-inline-end')).toBe('0');
        expect(style('.hof-row-actions', 'background'), 'what scrolls below it must not show through').toBe('inherit');
        expect(style('.hof-table-row', 'background')).toBe('var(--hof-surface)');
    });

    it('turns the rows of a table into cards before the table gets too wide for its box', () => {
        const card = (selector, prop) => rules.find((r) => r.within.startsWith('@container view') && r.selectors.includes(selector))?.decls.find(([name]) => name === prop)?.[1];

        expect(stacksAt('.hof-table')).toBeGreaterThanOrEqual(px(style('.hof-table', 'min-width')));
        expect(card('.hof-table thead', 'display')).toBe('none');
        expect(card('.hof-table td[data-label]::before', 'content')).toBe('attr(data-label)');
    });

    it('breaks code only where it has a space, or lets it scroll', () => {
        expect(rules.flatMap((r) => r.decls).filter(([prop, value]) => prop === 'word-break' && value !== 'normal')).toEqual([]);
        // WordPress breaks words in every code element on a phone.
        expect(style('.hof-place-card > code', 'word-break')).toBe('normal');
        expect(style('.hof-place-card > code', 'overflow-wrap')).toBe('normal');
        expect(style('.hof-place-card > code', 'overflow-x')).toBe('auto');
    });

    it('writes a rule for narrow screens after the rule it changes, or it would have no effect', () => {
        const lost = rules.flatMap((narrow, i) =>
            narrow.within.includes('max-width')
                ? rules
                    .slice(i)
                    .filter((later) => !later.within && later.selectors.some((s) => narrow.selectors.includes(s)))
                    .filter((later) => later.decls.some(([prop]) => narrow.decls.some(([changed]) => changed === prop)))
                    .flatMap((later) => later.selectors)
                : []
        );

        expect(lost).toEqual([]);
    });

    it('breaks a long word in "Your facets" instead of running it under the type and status', () => {
        expect(style('.hof-dash-facet-text', 'overflow-wrap')).toBe('anywhere');
    });

    it('breaks a long word everywhere else a name or a value stands, or the screen gets wider than a phone', () => {
        for (const text of ['.hof-pv-facet', '.hof-explain', '.hof-analytics-dead']) expect(style(text, 'overflow-wrap'), text).toBe('anywhere');
        expect(style('.hof-pv-n', 'flex'), 'the number next to it keeps its digits together').toBe('none');
    });

    it('keeps a long name on one line in the sample card of the Playground, whose height is fixed', () => {
        for (const [prop, value] of [['overflow', 'hidden'], ['text-overflow', 'ellipsis'], ['white-space', 'nowrap']]) {
            expect(style('.hof-bp-card-meta', prop)).toBe(value);
        }
    });

    it('puts the type and status of a facet below its name where the screen is narrow, and nowhere else', () => {
        expect(style('.hof-dash-facet', 'grid-template-columns')).toBe('32px minmax(0, 1fr) auto auto');
        const narrow = (selector) => rules.find((r) => r.within === '@container view (max-width: 560px)' && r.selectors.includes(selector))?.decls;

        expect(narrow('.hof-dash-facet-text')).toEqual([['grid-column', '2 / -1']]);
        expect(narrow('.hof-dash-facet > .hof-chip')).toEqual([['grid-column', '2']]);
    });

    it('gives the status of a facet a line of its own on the smallest phones, where it does not fit next to a long type', () => {
        const smallest = rules.find((r) => r.within === '@container view (max-width: 350px)' && r.selectors.includes('.hof-dash-facet > .hof-pill'))?.decls;

        expect(smallest).toEqual([['grid-column', '2 / -1']]);
    });

    it('scrolls the menu far enough to show the whole entry the keyboard is on', () => {
        const strip = rules.find((r) => r.within === '@media (max-width: 900px)' && r.selectors.includes('.hof-rail')).decls;

        expect(strip).toContainEqual(['overflow-x', 'auto']);
        expect(strip, 'a browser leaves an entry where it is when a part of it is in view').toContainEqual(['scroll-padding-inline', '120px']);
    });

    it('starts at the edge of the page, on a right-to-left site too', () => {
        expect(style('body.toplevel_page_hooked-on-facets #wpcontent', 'padding-inline-start')).toBe('0');
    });

    it('never squeezes the Playground buttons or lets a deep deck cover them', () => {
        expect(style('.hof-bp-action', 'flex')).toBe('none');
        expect(style('.hof-bp-deck', 'flex')).toBe('none');
        // The cards behind carry inline z-indexes of up to 9.
        expect(style('.hof-bp-deck', 'isolation')).toBe('isolate');
        expect(Number(style('.hof-bp-action', 'z-index'))).toBeGreaterThan(0);
    });

    it('lets the last facet in the Styles preview end the card, without a second gap under it', () => {
        expect(style('.hof-tk-pad:has(> .hof-tk-shadow)', 'padding-bottom')).toBe('0');
        expect(style('.hof-tk-shadow', 'margin-bottom')).toBe(style('.hof-tk-pad', 'padding'));
    });
});

describe('focus and targets', () => {
    it('never switches a focus outline off', () => {
        const off = rules.filter((r) => r.selectors.some((s) => s.includes(':focus')) && r.decls.some(([prop, value]) => prop === 'outline' && /^(none|0)$/.test(value)));

        expect(off.flatMap((r) => r.selectors)).toEqual([]);
    });

    it('draws the ring of a menu item inside it where the menu is a strip that scrolls', () => {
        const ring = rules.filter((r) => r.within && r.selectors.includes('#hof-admin-root .hof-rail-item:focus-visible'));

        expect(ring.flatMap((r) => r.decls)).toEqual([['outline-offset', '-2px']]);
    });

    it('pins help text to the window, above the WordPress admin bar (z-index 99999)', () => {
        expect(style('.hof-tip-bubble', 'position')).toBe('fixed');
        expect(Number(style('.hof-tip-bubble', 'z-index'))).toBeGreaterThan(99999);
    });

    it("gives every link the app's own focus outline, not the blue ring and label of wp-admin", () => {
        expect(style('#hof-admin-root a:focus', 'box-shadow')).toBe('none');
        expect(style('#hof-admin-root a.hof-btn:focus', 'color')).toBe('var(--hof-text)');
    });

    it('gives small controls a target of at least 24px', () => {
        for (const [selector, prop] of [
            ['.hof-icon-btn', 'height'],
            ['.hof-bp-slider-input', 'height'],
            ['.hof-pv-facet input[type="range"]', 'height'],
            ['.hof-ai-settings-label', 'min-height'],
        ]) {
            expect(parseInt(style(selector, prop), 10), `${selector} ${prop}`).toBeGreaterThanOrEqual(24);
        }
        // Drawn smaller, but the area that takes the click reaches past the edge.
        const reach = (selector) => Math.abs(parseInt(style(selector, 'inset'), 10));
        expect(parseInt(style('.hof-tip', 'height'), 10) - 2 + 2 * reach('.hof-tip::after')).toBeGreaterThanOrEqual(24);
        expect(parseInt(style('.hof-switch', 'height'), 10) + 2 * reach('.hof-switch::before')).toBeGreaterThanOrEqual(24);
    });

    it('stops every animation for people who ask for less motion, also on ::before and ::after', () => {
        const calm = rules.filter((r) => r.within === '@media (prefers-reduced-motion: reduce)');
        const selectors = calm.flatMap((r) => r.selectors);

        expect(selectors).toEqual(expect.arrayContaining(['#hof-admin-root *', '#hof-admin-root *::before', '#hof-admin-root *::after']));
        expect(calm.flatMap((r) => r.decls)).toEqual(expect.arrayContaining([['transition', 'none !important'], ['animation', 'none !important']]));
    });
});

describe('housekeeping', () => {
    it('names no class that no component uses', () => {
        const named = new Set([...admin.matchAll(/\.(hof-[\w-]+)/g)].map((m) => m[1]));
        // `hof-notice-${type}` and 'hof-notice-' + type are put together in the component.
        // Ids and field names are built the same way, but they are not classes.
        const classes = source.replace(/\b(id|name|aria-controls|aria-labelledby)\s*=\s*\{?`[^`]*`/g, '');
        const built = [...classes.matchAll(/(hof-[\w-]*-)(?=\$\{|['"`])/g)].map((m) => m[1]);
        const dead = [...named].filter((name) => !new RegExp(`(?<![\\w-])${name}(?![\\w-])`).test(source) && !built.some((start) => name.startsWith(start)));

        expect(dead).toEqual([]);
    });

    it('gives code no look that the rule for all code overrides', () => {
        const all = rules.find((r) => r.selectors.includes('#hof-admin-root code')).decls.map(([prop]) => prop);
        const lost = rules
            .filter((r) => r.selectors.some((s) => /^\.hof.* code$/.test(s)))
            .flatMap((r) => r.decls.filter(([prop]) => all.includes(prop)).map(([prop]) => `${r.selectors} { ${prop} }`));

        expect(lost).toEqual([]);
    });

    it('writes straight quotes on every screen', () => {
        expect(source.match(/.{0,30}([\u2018\u2019\u201c\u201d]|&[lr][sd]quo;)/g) || []).toEqual([]);
    });
});
