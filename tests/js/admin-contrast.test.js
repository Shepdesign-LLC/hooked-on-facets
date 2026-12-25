import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { admin, contrast, palette, rules, style, token } from './admin-styles.js';

// WCAG AA: 4.5:1 for words, 3:1 for the lines and fills that show where a
// control is and what state it is in. A site can save its own primary color on
// Styles, so every pair is measured with the brand's purple and with a green.
const PALETTES = { brand: palette(), 'a saved green': palette({ '--hof-primary': '#1B7F4B' }) };

// Rules whose color paints an icon, not words.
const ICON = /svg$|-icon$|-row-invalid$|\.hof-icon-btn|-action-include|-swiper-btn-/;
// The mark in a box or ring only shows on the checked fill, never on the empty one.
const MARK = /input\[type="(checkbox|radio)"\]$/;

const last = (decls, ...props) => decls.filter(([prop]) => props.includes(prop)).at(-1)?.[1];
// A notice is drawn in one of two tones, which its rules call var(--tone).
const tones = rules.flatMap((r) => r.decls).filter(([prop]) => prop === '--tone').map(([, value]) => value);
const inTones = (value) => (value.includes('var(--tone)') ? tones.map((tone) => value.replace('var(--tone)', tone)) : [value]);

// A rule with its own background is a pair by itself. Any other text can sit
// on a card or straight on the page.
const pairs = rules.flatMap(({ selectors, decls }) => {
    const own = last(decls, 'background', 'background-color');
    const on = own && !/^(none|transparent)$/.test(own) ? inTones(own) : ['var(--hof-surface)', 'var(--hof-bg)'];
    const colors = inTones(last(decls, 'color') ?? '').filter((color) => color.includes('--hof-'));
    if (selectors.some((s) => MARK.test(s))) return [];
    return colors.flatMap((color) =>
        on.map((surface) => ({ name: selectors[0], color, surface, need: selectors.every((s) => ICON.test(s)) ? 3 : 4.5 }))
    );
});

// Pairs no single rule spells out: the text and the surface come from two rules.
pairs.push(
    ...['--hof-text', '--hof-muted'].flatMap((color) =>
        ['--hof-tint', '--hof-primary-tint', '--hof-danger-tint'].map((surface) => ({ name: 'copy', color, surface, need: 4.5 }))
    ),
    { name: 'suggestion on hover', color: '--hof-primary-text', surface: style('.hof-suggest-items button:hover', 'background'), need: 4.5 },
    { name: 'suggestion type on hover', color: '--hof-muted', surface: style('.hof-suggest-items button:hover', 'background'), need: 4.5 }
);

const short = (list) =>
    Object.entries(PALETTES).flatMap(([site, color]) =>
        list
            .map((p) => ({ ...p, site, ratio: contrast(color(p.color), color(p.surface)) }))
            .filter((p) => !(p.ratio >= p.need))
            .map((p) => `${p.name}: ${p.color} on ${p.surface} is ${p.ratio.toFixed(2)} with ${p.site}`)
    );

describe('contrast', () => {
    it('gives every text color 4.5:1 and every icon 3:1 on the surfaces it is used on', () => {
        expect(pairs.length).toBeGreaterThan(100);
        expect(short(pairs)).toEqual([]);
    });

    it('draws the edge of every field, box and switch at 3:1, on a card, the page and the tint', () => {
        const edges = [
            ['#hof-admin-root .hof-input', 'border'],
            ['#hof-admin-root .hof-tk-swatch', 'border'],
            ['#hof-admin-root .hof-tk-css', 'border'],
            ['#hof-admin-root .hof-ed-name:hover', 'border-color'],
            ['#hof-admin-root input[type="checkbox"]', 'border'],
            ['#hof-admin-root input[type="checkbox"]:focus', 'border-color'],
            ['.hof-switch', 'background'],
            ['.hof-tip', 'border'],
            ['.hof-pv-swatch', 'border'],
            ['.hof-seg button[aria-pressed="true"]', 'border-color'],
        ];
        const list = edges.flatMap(([name, prop]) =>
            ['--hof-surface', '--hof-bg', '--hof-tint'].map((surface) => ({
                name, surface, need: 3, color: style(name, prop).match(/(?:var|color-mix)\(.*\)/)?.[0] ?? '#FFFFFF',
            }))
        );

        expect(short(list)).toEqual([]);
    });

    it('fades no words: opacity is for dots, pictures and boxes only', () => {
        const GRAPHIC = /^\.hof-(pill i|icon-btn:disabled|switch:disabled|preview-matrix-bar|scrim)$|input\[type="(checkbox|radio)"\](:disabled)?$/;
        const faded = rules
            .filter(({ decls }) => decls.some(([prop, value]) => prop === 'opacity' && value !== '1'))
            .flatMap((r) => r.selectors)
            .filter((s) => !GRAPHIC.test(s));

        expect(faded).toEqual([]);
    });
});

describe('colors that follow the saved primary', () => {
    it('mixes the hover, light and tint shades from the saved color', () => {
        for (const name of ['--hof-primary-deep', '--hof-primary-light', '--hof-primary-tint', '--hof-primary-text']) {
            expect(token(name), name).toMatch(/^color-mix\(in srgb, var\(--hof-primary\)/);
        }
        for (const name of ['--hof-danger-tint', '--hof-danger-text']) {
            expect(token(name), name).toMatch(/^color-mix\(in srgb, var\(--hof-danger\)/);
        }
    });

    it('still gives the brand its own shades, within a hair', () => {
        const brand = palette();
        // Points of 255 per channel. White takes some blue out of the light shade: no mix gets closer.
        for (const [name, was, points] of [
            ['--hof-primary-deep', '#3C3489', 5],
            ['--hof-primary-light', '#7F77DD', 20],
            ['--hof-danger-tint', '#FAECE7', 1],
        ]) {
            const off = brand(name).map((channel, i) => Math.abs(Math.round(channel) - brand(was)[i]));
            expect(Math.max(...off), name).toBeLessThanOrEqual(points);
        }
    });

    it('uses no fixed purple or coral outside tokens.css', () => {
        expect(admin.match(/var\(--hof-color-[\w-]+\)/g) ?? []).toEqual([]);
    });

    it('never recolors the logo', () => {
        const shell = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../admin/src/components/Shell.jsx'), 'utf8');
        const fills = [...shell.match(/function Mark\(\)[\s\S]*?\n\}/)[0].matchAll(/fill="([^"]+)"/g)].map((m) => m[1]);

        expect(fills).toEqual([
            'var(--hof-color-purple-400)', 'var(--hof-color-hook-purple)', 'var(--hof-color-purple-700)', 'var(--hof-color-facet-coral)',
        ]);
    });
});
