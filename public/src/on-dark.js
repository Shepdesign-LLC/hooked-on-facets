// Facets on a dark page.
//
// Their colors are made for a light one. The stylesheet knows the usual switches
// of dark themes, but a page can be dark without any of them, as with the style
// variations of a block theme. So this looks at what is painted behind each
// facet, and marks those whose text can't be read there. The stylesheet does the
// rest.
//
// Colors that can be read stay as they are, whoever has picked them. A page can
// also say itself what it is, with data-hof-theme.

const MARK = 'data-hof-on-dark';
const STILL = 'data-hof-still'; // Nothing fades. A color on its way is still the old one.
const DARK = 0.18; // Up to this brightness, white can be read better than black.
const READABLE = 3; // The lowest contrast that WCAG accepts for any text.
// What stands on the page itself. Fields and buttons have a background of their own.
const TEXTS = ['.hof-facet-label', '.hof-facet-name', '.hof-facet-swatch-name', '.hof-toggle-text-main', 'a.hof-pagination-btn'];
const COLORS = /(?:rgba?|(?:ok)?lab|(?:ok)?lch|color)\([^()]*\)/g; // As a browser writes them in a gradient.

let pixel = null;

/** Mark the facets that need the colors for a dark page. */
export function markOnDark() {
    pixel ??= Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
    if (!pixel) return; // The browser keeps it from scripts.

    // What counts are the colors without the mark.
    const before = [...document.querySelectorAll(`[${MARK}]`)];
    before.forEach((el) => {
        el.setAttribute(STILL, '');
        el.removeAttribute(MARK);
    });

    const lost = free('.hof-facet').filter(isLost);
    lost.forEach((el) => el.setAttribute(MARK, ''));

    // The filter bar can be read, on a light background of its own. Next to
    // those facets it would be the only light thing on the page, so it goes
    // along, unless the theme has given it a background that stays light.
    const bars = lost.length ? free('.hof-active-filters').filter((bar) => isDark(bar.parentElement)) : [];
    bars.forEach((bar) => {
        bar.setAttribute(MARK, '');
        if (!isDark(bar)) bar.removeAttribute(MARK);
    });

    if (!before.length) return;
    document.body.getBoundingClientRect(); // The colors are settled now, so nothing starts to fade below.
    before.forEach((el) => el.removeAttribute(STILL));
}

/** Those of these elements that are not in a part of the page that says itself what it is. */
const free = (selector) => [...document.querySelectorAll(selector)].filter((el) => !el.closest('[data-hof-theme]'));

/** Do so now, and whenever the page may have changed its colors. */
export function watchColors() {
    let late;
    const lookLater = () => {
        clearTimeout(late);
        late = setTimeout(markOnDark, 500);
    };
    const look = () => {
        markOnDark();
        lookLater(); // The page may fade, or load its colors first.
    };
    look();
    window.addEventListener('load', look);
    window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener('change', look);

    // The theme's own switch. A header that shrinks while the shopper scrolls
    // writes there in every frame, too: for that, once at the end is enough.
    const isSwitch = ({ target, attributeName, oldValue }) => attributeName !== 'style' && target.getAttribute(attributeName) !== oldValue;
    const switches = new MutationObserver((changes) => (changes.some(isSwitch) ? look() : lookLater()));
    for (const el of [document.documentElement, document.body]) switches.observe(el, { attributeOldValue: true });
}

/** Whether a text in a facet can't be read, because what is behind it is dark. Custom CSS may have colored the others. */
function isLost(facet) {
    const texts = TEXTS.map((text) => facet.querySelector(text)).filter(Boolean);
    return (texts.length ? texts : [facet]).some((el) => {
        const layers = ground(el);
        const behind = brightness(layers) + 0.05;
        const text = brightness([...layers, [getComputedStyle(el).color, 1]]) + 0.05;
        return behind < DARK + 0.05 && text / behind < READABLE && behind / text < READABLE;
    });
}

const isDark = (el) => brightness(ground(el)) < DARK;

/** What is painted there: the backgrounds of the element and of all around it, as color and strength, the lowest first. */
function ground(el) {
    const layers = [];
    for (let at = el; at; at = at.parentElement) {
        const { backgroundColor, backgroundImage } = getComputedStyle(at);
        const gradient = backgroundImage.match(COLORS) ?? [];
        // A gradient counts as the mean of its colors. A picture can't be told.
        layers.unshift([backgroundColor, 1], ...gradient.map((color, i) => [color, 1 / (i + 1)]));
    }
    return layers;
}

/**
 * How bright these layers are on top of each other, from 0 to 1. They are really
 * painted: that way it doesn't matter how a theme writes its colors.
 *
 * @param {Array<[string, number]>} layers
 */
function brightness(layers) {
    for (const [color, strength] of [['#fff', 1], ...layers]) {
        pixel.fillStyle = color;
        pixel.globalAlpha = strength;
        pixel.fillRect(0, 0, 1, 1);
    }
    const [r, g, b] = [...pixel.getImageData(0, 0, 1, 1).data].map((value) => {
        const part = value / 255;
        return part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}
