import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

// Reads the admin's stylesheets the way a browser does, so a test can measure
// what the screen shows instead of trusting the name of a token.

const dir = resolve(dirname(fileURLToPath(import.meta.url)), '../../admin/src/styles');
const read = (file) =>
    readFileSync(resolve(dir, file), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/@import[^;]+;/g, '');

export const admin = read('admin.css');
const tokens = Object.fromEntries(
    [...read('tokens.css').matchAll(/(--hof-[\w-]+)\s*:\s*([^;]+);/g)].map((m) => [m[1], m[2].trim()])
);

/** A token's value as tokens.css spells it. */
export const token = (name) => tokens[name] ?? '';

// Walks into @media and @container and remembers which one a rule sits in:
// a rule that only applies on narrow screens must not answer for all of them.
function parse(css, within = '') {
    const found = [];
    let at = 0;
    for (let open = css.indexOf('{'); open >= 0; open = css.indexOf('{', at)) {
        let end = open + 1;
        for (let depth = 1; depth > 0; end++) depth += { '{': 1, '}': -1 }[css[end]] ?? 0;
        const head = css.slice(at, open).trim().replace(/\s+/g, ' ');
        const body = css.slice(open + 1, end - 1);
        if (/^@(media|container)/.test(head)) found.push(...parse(body, head));
        else if (!head.startsWith('@')) {
            found.push({
                within,
                selectors: head.split(/\s*,\s*(?![^(]*\))/),
                decls: body.split(';').filter((d) => d.trim()).map((d) => [d.slice(0, d.indexOf(':')).trim(), d.slice(d.indexOf(':') + 1).trim().replace(/\s+/g, ' ')]),
            });
        }
        at = end;
    }
    return found;
}

/** Every rule of admin.css, in source order. */
export const rules = parse(admin);

/** The value a selector gets for the first of these properties it sets, the later rule winning. Narrow-screen rules don't count. */
export const style = (selector, ...props) =>
    rules
        .filter((r) => !r.within && r.selectors.includes(selector))
        .flatMap((r) => r.decls)
        .filter(([prop]) => props.includes(prop))
        .at(-1)?.[1] ?? '';

/**
 * Turns a token or a color value into [r, g, b]. `saved` holds the colors a
 * site saved on Styles, which PHP prints over tokens.css.
 */
export function palette(saved = {}) {
    const color = (value) => {
        const ref = value.match(/^(?:var\()?(--hof-[\w-]+)\)?$/);
        if (ref) return color(saved[ref[1]] ?? token(ref[1]));
        const mix = value.match(/^color-mix\(in srgb, (.+?) ([\d.]+)%, (.+)\)$/);
        if (mix) {
            const [a, b, share] = [color(mix[1]), color(mix[3]), mix[2] / 100];
            return a.map((channel, i) => channel * share + b[i] * (1 - share));
        }
        // What is see-through sits on a card.
        if (value === 'transparent') return color('--hof-surface');
        const hex = { white: '#FFFFFF', black: '#000000' }[value] ?? value;
        return [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
    };
    return color;
}

/** admin.css with every token and mix spelled out, for jsdom, which can't read var() inside a shorthand. */
export function plain(color = palette()) {
    const spell = (css) => css.replace(/var\((--hof-[\w-]+)\)/g, (_, name) => spell(token(name)));
    const hex = (mix) => `#${color(mix).map((channel) => Math.round(channel).toString(16).padStart(2, '0')).join('')}`;
    let css = spell(admin);
    // Inner mixes first, until none is left.
    while (/color-mix\(in srgb, [^()]+\)/.test(css)) css = css.replace(/color-mix\(in srgb, [^()]+\)/g, hex);
    return css;
}

/** WCAG contrast between two [r, g, b] colors, 1 to 21. */
export function contrast(a, b) {
    const light = (rgb) => {
        const [r, g, bl] = rgb.map((v) => (v / 255 <= 0.04045 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4));
        return 0.2126 * r + 0.7152 * g + 0.0722 * bl;
    };
    const [hi, lo] = [light(a), light(b)].sort((x, y) => y - x);
    return (hi + 0.05) / (lo + 0.05);
}
