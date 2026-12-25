// The tokens the Styles screen edits, in the order it lists them.
// Names are the CSS variables; PHP (brand-tokens.json) owns the brand values.
// The admin itself has the colors marked inAdmin (DesignTokens::ADMIN_TOKENS).
export const TOKEN_GROUPS = [
    {
        title: 'Color',
        tokens: [
            { name: '--hof-primary', label: 'Primary', kind: 'color', inAdmin: true },
            { name: '--hof-on-primary', label: 'On primary', kind: 'color', inAdmin: true },
            { name: '--hof-text', label: 'Text', kind: 'color', ofText: true },
            { name: '--hof-muted', label: 'Muted text', kind: 'color' },
            { name: '--hof-surface', label: 'Surface', kind: 'color' },
            { name: '--hof-bg', label: 'Background', kind: 'color' },
            { name: '--hof-border', label: 'Border', kind: 'color' },
            { name: '--hof-danger', label: 'Danger', kind: 'color', inAdmin: true },
        ],
    },
    {
        title: 'Shape',
        tokens: [
            { name: '--hof-radius-sm', label: 'Radius, small', kind: 'size' },
            { name: '--hof-radius-md', label: 'Radius, medium', kind: 'size' },
            { name: '--hof-radius-lg', label: 'Radius, large', kind: 'size' },
            { name: '--hof-radius-pill', label: 'Radius, pill', kind: 'size' },
        ],
    },
    {
        title: 'Type and space',
        tokens: [
            { name: '--hof-space', label: 'Space unit', kind: 'size' },
            { name: '--hof-font-body', label: 'Body font', kind: 'font' },
            { name: '--hof-font-mono', label: 'Mono font', kind: 'font' },
        ],
    },
];

// What a field says when its value is something else.
export const WRONG_VALUE = {
    color: "That's not a color. Use a hex code like #0f766e, a name like navy, or a function like rgb().",
    size: "That's not a size. Use a number with its unit, like 8px or 0.5rem. It can't be below zero.",
    font: "Your site can't use that. Use font names with commas between them, like Georgia, serif.",
};

// A value as the server stores it: without what gets pasted along at the ends,
// and a hex color with the # that is easily lost when it is copied.
export function cleanValue({ kind }, value) {
    const v = String(value ?? '').replace(/^[\p{Z}\p{C}]+|[\p{Z}\p{C};]+$/gu, '');
    return kind === 'color' && /^([\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})$/i.test(v) ? `#${v}` : v;
}

// Whether a browser can use the value, by its own answer. Only the server
// judges a font: it can be any name. An empty field means the default. Words
// that every property takes are neither a color nor a size: handed on in a
// variable, they leave what is drawn with it without one. Only text can have
// them, because it then has the color of the text around it.
const PROPERTY = { color: 'color', size: 'border-radius' };
const ANY_PROPERTY = /^(inherit|initial|unset|revert|revert-layer)$/i;
export const canUse = ({ kind, ofText = false }, value) =>
    value === '' || !PROPERTY[kind] || (ANY_PROPERTY.test(value) ? ofText : CSS.supports(PROPERTY[kind], value));

// Public facets read tokens from these two selectors, not :root, so an
// override on :root never reaches them. See public/src/styles/facets.css.
export const TOKEN_SELECTOR = '.hof-facet, .hof-results';

const HEX6 = /^#[0-9a-f]{6}$/i;
export const isHex = (v) => HEX6.test(String(v || '').trim());

export function tokenBlock(tokens) {
    const lines = Object.entries(tokens)
        .filter(([, v]) => String(v).trim() !== '')
        .map(([k, v]) => `    ${k}: ${String(v).trim()};`);
    return `${TOKEN_SELECTOR} {\n${lines.join('\n')}\n}`;
}
