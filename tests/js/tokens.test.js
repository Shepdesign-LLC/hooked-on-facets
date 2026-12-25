import { afterEach, describe, expect, it, vi } from 'vitest';
import { createElement, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';

vi.mock('../../admin/src/api.js', () => ({ saveTokens: vi.fn() }));
// The suite runs with css: false, which blanks ?inline imports. Hand the
// component the real public stylesheet instead.
vi.mock('../../public/src/styles/facets.css?inline', async () => {
    const { readFileSync } = await import('node:fs');
    return { default: readFileSync('public/src/styles/facets.css', 'utf8') };
});

import { saveTokens } from '../../admin/src/api.js';
import DesignTokens from '../../admin/src/components/DesignTokens.jsx';
import { cleanValue, isHex, tokenBlock } from '../../admin/src/lib/tokens.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
globalThis.CSS = { supports: () => true }; // jsdom has none; what it says is tested in styles-screen.test.js

const BRAND = {
    '--hof-primary': '#534AB7',
    '--hof-on-primary': '#FFFFFF',
    '--hof-text': '#221D52',
    '--hof-radius-sm': '6px',
    '--hof-font-body': 'inherit',
};
const INITIAL = {
    tokens: { ...BRAND, '--hof-primary': '#5b6cff' },
    brand: BRAND,
};

// App holds the saved styles and the draft; this stands in for it. What App
// adds (nothing is lost between screens) is tested in styles-screen.test.js.
function Host() {
    const [saved, onSaved] = useState(INITIAL);
    const [draft, onDraft] = useState(null);
    return createElement(DesignTokens, { saved, onSaved, draft, onDraft });
}

let root;
let host;
const mount = async () => {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => { root.render(createElement(Host)); });
};
const $ = (sel) => host.querySelector(sel);
const byText = (sel, text) => [...host.querySelectorAll(sel)].find((n) => n.textContent.trim() === text);
const type = async (el, value) => {
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, value);
        el.dispatchEvent(new Event('input', { bubbles: true }));
    });
};
const click = (el) => act(async () => { el.dispatchEvent(new MouseEvent('click', { bubbles: true })); });
const saveIsOff = () => byText('button', 'Save styles').getAttribute('aria-disabled') === 'true';

afterEach(async () => {
    await act(async () => root?.unmount());
    host?.remove();
    vi.clearAllMocks();
});

describe('tokens lib', () => {
    it('prints tokens on the selector public facets read, never :root', () => {
        const css = tokenBlock({ '--hof-primary': '#111111' });
        expect(css).toBe('.hof-facet, .hof-results {\n    --hof-primary: #111111;\n}');
        expect(css).not.toMatch(/:root/);
    });

    it('skips empty values', () => {
        expect(tokenBlock({ '--a': ' ', '--b': '1px' })).toBe('.hof-facet, .hof-results {\n    --b: 1px;\n}');
    });

    it('reads a value as the server does', () => {
        const color = (v) => cleanValue({ kind: 'color' }, v);
        expect([' #534AB7; ', '0B6B3A', 'abc', '0B6B3A80', '12345', 'navy', undefined].map(color))
            .toEqual(['#534AB7', '#0B6B3A', '#abc', '#0B6B3A80', '12345', 'navy', '']);
        expect(cleanValue({ kind: 'size' }, '100')).toBe('100');
    });

    it('recognises only 6-digit hex for the color picker', () => {
        expect(isHex('#5b6cff')).toBe(true);
        expect(isHex('#fff')).toBe(false);
        expect(isHex('var(--x)')).toBe(false);
    });
});

describe('Styles screen', () => {
    it('lists every token with its saved value', async () => {
        await mount();
        expect($('#hof-tk-hof-primary').value).toBe('#5b6cff');
        expect($('#hof-tk-hof-radius-sm').value).toBe('6px');
        expect($('#hof-tk-hof-font-body').value).toBe('inherit');
    });

    it('switches Save off until something changes', async () => {
        await mount();
        expect(saveIsOff()).toBe(true);
        await click(byText('button', 'Save styles'));
        expect(saveTokens).not.toHaveBeenCalled();
        await type($('#hof-tk-hof-primary'), '#123456');
        expect(saveIsOff()).toBe(false);
    });

    it('shows the generated CSS and updates it as a token changes', async () => {
        await mount();
        await type($('#hof-tk-hof-primary'), '#123456');
        expect($('[data-testid=tokens-css]').textContent).toContain('--hof-primary: #123456;');
    });

    it('renders the preview in a shadow root, with the real public CSS and the token override', async () => {
        await mount();
        await type($('#hof-tk-hof-primary'), '#123456');
        const shadow = $('[data-testid=tokens-preview]').shadowRoot;
        expect(shadow).toBeTruthy();
        expect(shadow.querySelector('.hof-btn--empty').disabled).toBe(true);
        expect(shadow.querySelectorAll('.hof-btn')).toHaveLength(3);
        const css = shadow.querySelector('style').textContent;
        expect(css).toContain('--hof-primary: #123456;');
        expect(css).toContain('.hof-btn--pill'); // the real public stylesheet, not a copy
        // The admin's own .hof-btn is not touched by the public styles.
        expect(host.querySelector('.hof-tk-shadow .hof-btn')).toBeNull();
    });

    it('resets tokens to brand without saving', async () => {
        await mount();
        await click(byText('button', 'Reset to brand'));
        expect($('#hof-tk-hof-primary').value).toBe('#534AB7');
        expect(saveTokens).not.toHaveBeenCalled();
        expect(saveIsOff()).toBe(false);
    });

    it('saves the tokens and nothing else, then goes clean', async () => {
        saveTokens.mockResolvedValue({ ...INITIAL, tokens: { ...INITIAL.tokens, '--hof-primary': '#123456' } });
        await mount();
        await type($('#hof-tk-hof-primary'), '#123456');
        await click(byText('button', 'Save styles'));
        expect(saveTokens).toHaveBeenCalledWith({
            tokens: expect.objectContaining({ '--hof-primary': '#123456' }),
        });
        expect(saveIsOff()).toBe(true);
        expect($('[role=status]').textContent).toContain('Saved');
    });

    it('raises an alert when saving fails and keeps the change', async () => {
        saveTokens.mockRejectedValue(new Error('403 Forbidden'));
        await mount();
        await type($('#hof-tk-hof-primary'), '#123456');
        await click(byText('button', 'Save styles'));
        expect($('[role=alert]').textContent).toContain('403 Forbidden');
        expect($('[role=status]')).toBeNull();
        expect(saveIsOff()).toBe(false);
    });

    it('copies the generated CSS', async () => {
        const writeText = vi.fn().mockResolvedValue();
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
        await mount();
        await click(byText('button', 'Copy CSS'));
        expect(writeText).toHaveBeenCalledWith($('[data-testid=tokens-css]').textContent);
        expect($('[role=status]').textContent).toContain('copied');
    });

    // WordPress.org takes no plugin that stores CSS someone types.
    it('has no box for CSS, and says where WordPress has one', async () => {
        await mount();
        expect($('textarea')).toBeNull();
        expect($('.hof-tk-side').textContent).toContain('in WordPress under Additional CSS');
    });

    it('links the docs and names the public filter', async () => {
        await mount();
        expect($('a[href$="/wiki/Developer-Guide#design-tokens"]').textContent).toBe('Docs');
        expect($('.hof-lede').textContent).toContain('hof_public_css_tokens');
    });
});
