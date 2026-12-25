import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

vi.mock('../../admin/src/api.js', () => ({ saveTokens: vi.fn() }));
vi.mock('../../public/src/styles/facets.css?inline', () => ({ default: '' }));

import { saveTokens } from '../../admin/src/api.js';
import DesignTokens from '../../admin/src/components/DesignTokens.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const css = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../admin/src/styles/admin.css'), 'utf8');

// jsdom can't tell a color from a word. This knows what these tests type.
const READS = {
    color: /^(#([\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})|navy|inherit|(rgb|color-mix|var)\(.+)$/i,
    'border-radius': /^(0|\d+(px|rem)|inherit|(calc|clamp|var)\(.+)$/,
};

const BRAND = {
    '--hof-primary': '#534AB7',
    '--hof-text': '#1C1B19',
    '--hof-radius-sm': '6px',
    '--hof-font-body': 'inherit',
};
const PAGE_LOAD = { tokens: { ...BRAND }, brand: BRAND, custom_css: '', scope: 'site', facet: '' };
const FACETS = [{ name: 'brand', label: 'Brand' }, { name: 'color', label: 'Color' }];

// What PUT /tokens answers: the tokens as stored, plus what it refused.
const answer = (sent, over = {}) => ({ ...PAGE_LOAD, ...sent, rejected: [], css_changed: false, saved: true, ...over });

let root;
let host;
let app; // what App holds: { server, draft }

// Stands in for App: it keeps the saved styles and the draft, and only mounts
// the screen while it is open.
function Host({ onScreen, stored = PAGE_LOAD, facets = FACETS }) {
    const [server, setServer] = useState(stored);
    const [draft, setDraft] = useState(null);
    app = { server, draft };
    if (!onScreen) return null;
    return createElement(DesignTokens, {
        saved: server, draft, onDraft: setDraft, onSaved: setServer, facets,
    });
}

const show = (onScreen) => act(async () => root.render(createElement(Host, { onScreen })));
const $ = (sel) => host.querySelector(sel);
const button = (text) => [...host.querySelectorAll('button')].find((b) => b.textContent.trim() === text);
const field = (name) => $(`#hof-tk-${name}`);
const cssBox = () => $('textarea.hof-tk-css');
const click = (el) => act(async () => { el.dispatchEvent(new MouseEvent('click', { bubbles: true })); });
const type = (el, value) => act(async () => {
    const proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement : HTMLInputElement;
    Object.getOwnPropertyDescriptor(proto.prototype, 'value').set.call(el, value);
    el.dispatchEvent(new Event('input', { bubbles: true }));
});
const leave = (el) => act(async () => { el.dispatchEvent(new FocusEvent('focusout', { bubbles: true })); });
// What a field says about its value, to the eye and to a screen reader.
const says = (name) => {
    const text = document.getElementById(field(name).getAttribute('aria-describedby'))?.textContent;
    return field(name).getAttribute('aria-invalid') === 'true' ? text : null;
};
const canSave = () => {
    const b = button('Save styles');
    return !!b && !b.disabled && b.getAttribute('aria-disabled') !== 'true';
};

beforeEach(async () => {
    vi.stubGlobal('CSS', { supports: (property, value) => READS[property].test(value) });
    saveTokens.mockReset();
    saveTokens.mockImplementation(async (sent) => answer(sent));
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await show(true);
});

afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('Styles: nothing is lost when you open another screen', () => {
    it('shows what was saved last after coming back, and the next save still carries it', async () => {
        await type(field('hof-primary'), '#ff0000');
        await type(cssBox(), '.hof-facet { margin: 0; }');
        await click(button('Save styles'));
        await show(false);
        await show(true);

        expect(field('hof-primary').value).toBe('#ff0000');
        expect(cssBox().value).toBe('.hof-facet { margin: 0; }');

        await type(field('hof-radius-sm'), '10px');
        await click(button('Save styles'));

        const second = saveTokens.mock.calls[1][0];
        expect(second.tokens['--hof-primary']).toBe('#ff0000');
        expect(second.tokens['--hof-radius-sm']).toBe('10px');
        expect(second.custom_css).toBe('.hof-facet { margin: 0; }');
    });

    it('keeps edits that are not saved yet', async () => {
        await type(cssBox(), '.hof-facet{gap:4px}');
        await show(false);
        await show(true);

        expect(cssBox().value).toBe('.hof-facet{gap:4px}');
        expect(canSave()).toBe(true);
    });

    it('has nothing to save once an edit is put back', async () => {
        await type(field('hof-primary'), '#ff0000');
        expect(app.draft.tokens['--hof-primary']).toBe('#ff0000');

        await type(field('hof-primary'), '#534AB7');

        expect(app.draft).toBeNull();
        expect(canSave()).toBe(false);
    });

    it('does not call it a change when the scope is switched to a facet and back', async () => {
        await click(button('This facet'));
        await click(button('Site-wide'));

        expect(app.draft).toBeNull();
    });
});

describe('Styles: the facet your CSS is for', () => {
    const open = (over, facets = FACETS) => act(async () => root.render(createElement(Host, {
        key: 'another page load', onScreen: true, stored: { ...PAGE_LOAD, scope: 'facet', custom_css: '.b{gap:2px}', ...over }, facets,
    })));
    const box = () => field('facet');
    const options = () => [...box().options].map((o) => o.textContent);
    const choose = (value) => act(async () => {
        box().value = value;
        box().dispatchEvent(new Event('change', { bubbles: true }));
    });

    it('is shown as it was saved when that facet is gone, and choosing another one works', async () => {
        await open({ facet: 'gone' }, [FACETS[0]]);
        expect(box().selectedOptions[0].textContent).toBe('gone (no longer exists)');
        expect(options()).toEqual(['gone (no longer exists)', 'Brand']);
        expect(app.draft, 'opening the screen changes nothing').toBeNull();

        await choose('brand');
        expect($('[data-testid="tokens-css"]').textContent).toContain('.hof-facet--brand .b');
        await click(button('Save styles'));
        expect(saveTokens.mock.calls[0][0]).toMatchObject({ scope: 'facet', facet: 'brand' });
        expect(options()).toEqual(['Brand']);
    });

    it('says that this CSS is in one place at a time, before you choose another', async () => {
        const sentence = 'This CSS is in one place at a time. When you choose another, it moves there.';
        expect($('#hof-tk-scope-help').textContent).toBe(sentence);

        await open({ facet: 'brand' });
        expect(document.getElementById(box().getAttribute('aria-describedby')).textContent).toBe(sentence);
    });

    it('is asked for while none is chosen', async () => {
        await open({ facet: '' });
        expect(options()).toEqual(['Pick a facet', 'Brand', 'Color']);

        await open({ facet: '', custom_css: '' }, []);
        expect(options()).toEqual(['No facets yet']);
    });
});

describe('Styles: saving', () => {
    // Saves that answer only when told to.
    const slowSave = () => {
        let finish;
        saveTokens.mockImplementationOnce((sent) => new Promise((resolve) => { finish = (over) => resolve(answer(sent, over)); }));
        return (over) => act(async () => finish(over));
    };

    it('keeps what you type while a save runs, and says it is not saved yet', async () => {
        const finish = slowSave();
        await type(field('hof-primary'), '#ff0000');
        await click(button('Save styles'));
        await type(field('hof-text'), '#222222');
        await finish();

        expect(field('hof-text').value).toBe('#222222');
        expect(field('hof-primary').value).toBe('#ff0000');
        expect(app.draft.tokens['--hof-text']).toBe('#222222');
        expect(canSave()).toBe(true);
        expect($('[role="status"]').textContent).toBe('Saved. What you typed while saving is not saved yet.');
    });

    it('keeps an edit put back to the old value while a save runs', async () => {
        const finish = slowSave();
        await type(field('hof-primary'), '#ff0000');
        await click(button('Save styles'));
        await type(field('hof-primary'), '#534AB7');
        await finish();

        expect(field('hof-primary').value).toBe('#534AB7');
        expect(canSave()).toBe(true);
    });

    it('leaves nothing unsaved behind when you open another screen while it runs', async () => {
        const finish = slowSave();
        await type(field('hof-primary'), '#ff0000');
        await click(button('Save styles'));
        await show(false);
        await finish();

        expect(app.draft).toBeNull();
        expect(app.server.tokens['--hof-primary']).toBe('#ff0000');
    });

    it('keeps what you type after leaving and coming back while it runs', async () => {
        const finish = slowSave();
        await type(field('hof-primary'), '#ff0000');
        await click(button('Save styles'));
        await show(false);
        await show(true);
        await type(field('hof-text'), '#222222');
        await finish();

        expect(field('hof-text').value).toBe('#222222');
        expect(field('hof-primary').value).toBe('#ff0000');
        expect(canSave()).toBe(true);
    });

    it('sends one request, however often the button is pressed', async () => {
        const finish = slowSave();
        await type(field('hof-primary'), '#ff0000');
        const save = button('Save styles');
        await click(save);
        await click(save);
        await finish();

        expect(saveTokens).toHaveBeenCalledTimes(1);
    });

    it('leaves the keyboard focus on the button, while saving and after', async () => {
        const finish = slowSave();
        await type(field('hof-primary'), '#ff0000');
        const save = button('Save styles');
        save.focus();
        await click(save);
        expect(save.disabled).toBe(false);
        await finish();

        expect(save.disabled).toBe(false);
        expect(save.getAttribute('aria-disabled')).toBe('true');
        expect(css).toMatch(/\.hof-btn\[aria-disabled="true"\] \{[^}]*color: var\(--hof-muted\);/); // and it looks switched off, still readable
        expect(document.activeElement).toBe(save);
    });

    it('says Saved, in a status message, when everything was accepted', async () => {
        await type(field('hof-primary'), '#ff0000');
        await click(button('Save styles'));

        expect($('[role="status"]').textContent).toBe('Saved. Admin colors update on the next page load.');
        expect($('[role="alert"]')).toBeNull();
    });

    it('promises new admin colors only when one of them changed', async () => {
        const said = async (name, value) => {
            await type(field(name), value);
            await click(button('Save styles'));
            return $('[role="status"]').textContent;
        };

        expect(await said('hof-radius-sm', '4px')).toBe('Saved.');
        expect(await said('hof-surface', '#fafafa')).toBe('Saved.');
        expect(await said('hof-danger', '#aa0000')).toBe('Saved. Admin colors update on the next page load.');
    });

    it('drops the Saved message as soon as you edit again', async () => {
        await type(field('hof-primary'), '#ff0000');
        await click(button('Save styles'));
        await type(field('hof-primary'), '#ff0001');

        expect($('[role="status"]')).toBeNull();
    });
});

describe('Styles: only colors are colors, and only sizes are sizes', () => {
    const NO_COLOR = "That's not a color. Use a hex code like #0f766e, a name like navy, or a function like rgb().";
    const NO_SIZE = "That's not a size. Use a number with its unit, like 8px or 0.5rem. It can't be below zero.";

    it('gives a hex color the # it lost: in the preview, for the picker and when it is saved', async () => {
        await type(field('hof-primary'), '0B6B3A');

        expect($('[data-testid="tokens-css"]').textContent).toContain('--hof-primary: #0B6B3A;');
        const picker = $('[aria-label="Primary picker"]');
        expect([picker.value, picker.disabled]).toEqual(['#0b6b3a', false]);

        await leave(field('hof-primary'));
        expect(says('hof-primary')).toBeNull();
        await click(button('Save styles'));
        expect(saveTokens.mock.calls[0][0].tokens['--hof-primary']).toBe('#0B6B3A');
        expect(field('hof-primary').value).toBe('#0B6B3A');
    });

    it('says at the field what is wrong, once you are done typing', async () => {
        await type(field('hof-primary'), 'bananas');
        expect(says('hof-primary'), 'nobody types a color in one go').toBeNull();

        await leave(field('hof-primary'));
        expect(says('hof-primary')).toBe(NO_COLOR);

        await type(field('hof-primary'), 'navy');
        expect(says('hof-primary')).toBeNull();
        await leave(field('hof-primary'));
        expect(says('hof-primary')).toBeNull();
    });

    it('lets only text inherit its color: anything else would be left without one', async () => {
        await type(field('hof-text'), 'inherit');
        await leave(field('hof-text'));
        expect(says('hof-text')).toBeNull();

        await type(field('hof-primary'), 'inherit');
        await leave(field('hof-primary'));
        expect(says('hof-primary')).toBe(NO_COLOR);
    });

    it.each(['8', 'round', '-5px', 'inherit'])('takes no size like %s', async (value) => {
        await type(field('hof-radius-sm'), value);
        await leave(field('hof-radius-sm'));

        expect(says('hof-radius-sm')).toBe(NO_SIZE);
    });

    it.each([
        ['hof-primary', 'rgb(1 2 3 / .5)'], ['hof-primary', 'color-mix(in oklab, red, blue)'], ['hof-primary', 'var(--brand)'],
        ['hof-radius-sm', 'clamp(4px, 1vw, 12px)'], ['hof-radius-sm', 'calc(1px + (2px * 3))'], ['hof-radius-sm', '0'],
        ['hof-font-body', 'Georgia, serif'], ['hof-primary', ''],
    ])('takes %s: %s', async (name, value) => {
        await type(field(name), value);
        await leave(field(name));

        expect(says(name)).toBeNull();
    });

    it('saves nothing until every value is right, and takes you to the first that is not', async () => {
        await type(cssBox(), '.a{color:red}');
        await type(field('hof-radius-sm'), '8');
        await leave(field('hof-radius-sm'));
        await type(field('hof-text'), 'bananas');
        await leave(field('hof-text'));
        await click(button('Save styles'));

        expect(saveTokens).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(field('hof-text'));
        expect(app.draft.customCss).toBe('.a{color:red}');

        await type(field('hof-text'), '#222222');
        await click(button('Save styles'));
        expect(document.activeElement).toBe(field('hof-radius-sm'));

        await type(field('hof-radius-sm'), '8px');
        await click(button('Save styles'));
        expect(saveTokens).toHaveBeenCalledTimes(1);
        expect(canSave()).toBe(false);
    });
});

describe('Styles: what the server did not accept', () => {
    it('is marked at its field, and nothing counts as saved', async () => {
        saveTokens.mockResolvedValueOnce({ ...PAGE_LOAD, saved: false, rejected: ['--hof-primary', '--hof-font-body'], css_changed: false });
        await type(field('hof-primary'), 'var(--x)');
        await type(field('hof-font-body'), 'Georgia}');
        await type(cssBox(), '.a{color:red}');
        await click(button('Save styles'));

        expect(says('hof-primary')).toMatch(/^That's not a color\./);
        expect(says('hof-font-body')).toBe('Your site can\'t use that. Use font names with commas between them, like Georgia, serif.');
        expect(document.activeElement).toBe(field('hof-primary'));
        expect([field('hof-primary').value, cssBox().value]).toEqual(['var(--x)', '.a{color:red}']);
        expect(app.server.custom_css).toBe('');
        expect(canSave()).toBe(true);
        expect($('[role="status"]')).toBeNull();

        await type(field('hof-primary'), '#ff0000');
        await type(field('hof-font-body'), 'Georgia');
        expect([says('hof-primary'), says('hof-font-body')]).toEqual([null, null]);
        await click(button('Save styles'));
        expect(app.server.custom_css).toBe('.a{color:red}');
    });

    it('says when CSS was removed, and puts the cleaned CSS in the box', async () => {
        saveTokens.mockImplementation(async (sent) => answer({ ...sent, custom_css: '.a{color:red}' }, { css_changed: true }));
        await type(cssBox(), '@import "x.css";.a{color:red}');
        await click(button('Save styles'));

        expect($('[role="alert"]').textContent)
            .toBe('Saved. Some of your CSS was removed because it could load or run something. The box shows what was kept.');
        expect(cssBox().value).toBe('.a{color:red}');
        expect(canSave()).toBe(false);
    });

    it('keeps that message on screen while you fix it', async () => {
        saveTokens.mockImplementation(async (sent) => answer({ ...sent, custom_css: '' }, { css_changed: true }));
        await type(cssBox(), '@import "x.css";');
        await click(button('Save styles'));
        await type(cssBox(), '.a{color:red}');

        expect($('[role="alert"]')).toBeTruthy();
    });
});

describe('Styles: errors look like errors', () => {
    it('shows a failed save as an alert that stays until the next action, and keeps the edit', async () => {
        vi.useFakeTimers();
        saveTokens.mockRejectedValueOnce(new Error('403 Cookie check failed'));
        await type(field('hof-primary'), '#ff0000');
        await click(button('Save styles'));

        const alert = () => $('[role="alert"]');
        expect(alert().textContent).toBe('Could not save: 403 Cookie check failed');
        expect(alert().querySelector('.tabler-icon-check')).toBeNull();

        await act(async () => { vi.advanceTimersByTime(10000); });
        await type(field('hof-text'), '#222222');
        expect(alert()).toBeTruthy();
        expect(field('hof-primary').value).toBe('#ff0000');
        expect(canSave()).toBe(true);

        await click(button('Save styles'));
        expect(alert()).toBeNull();
    });

    it('shows a failed copy the same way', async () => {
        Object.defineProperty(navigator, 'clipboard', { value: { writeText: vi.fn().mockRejectedValue(new Error('no')) }, configurable: true });
        await click(button('Copy CSS'));

        expect($('[role="alert"]').textContent).toContain('Could not copy.');
    });
});

describe('Styles: honest help', () => {
    it('says that Reset to brand only fills the form', async () => {
        await type(field('hof-primary'), '#ff0000');
        await type(cssBox(), '.a{b:c}');
        await click(button('Save styles'));
        await click(button('Reset to brand'));

        expect(field('hof-primary').value).toBe('#534AB7');
        expect(cssBox().value).toBe('.a{b:c}');
        expect(saveTokens).toHaveBeenCalledTimes(1);
        expect($('[role="status"]').textContent).toBe('The brand values are in the form. Your site changes when you press Save styles.');
        expect(canSave()).toBe(true);
    });

    it('does not ask for a save when the site already uses the brand values', async () => {
        await click(button('Reset to brand'));

        expect($('[role="status"]').textContent).toBe('Your site already uses the brand values.');
        expect(canSave()).toBe(false);
    });

    it('describes what the server keeps and what it removes', async () => {
        const help = document.getElementById(cssBox().getAttribute('aria-describedby') || 'none')?.textContent;

        expect(help).toContain('Comments and media ranges like (width < 600px) are kept.');
        expect(help).toContain("imports, scripts and urls that don't start with http:// or https://");
    });

    it('mentions the size limit only when the CSS gets close to it', async () => {
        await type(cssBox(), 'a'.repeat(17000));
        expect(host.textContent).not.toContain('20,000');

        await type(cssBox(), 'a'.repeat(18500));
        expect(host.textContent).toContain('18,500 of 20,000 bytes used.');

        await type(cssBox(), 'é'.repeat(10001)); // two bytes each
        expect(host.textContent).toContain("20,002 of 20,000 bytes used. It can't be saved until it is shorter.");
    });

    it('never shows the internal shorthand for the plugin', () => {
        const tips = [...host.querySelectorAll('[data-tip]')].map((t) => t.dataset.tip).join(' ');

        expect(host.textContent + tips).not.toMatch(/\bHOF\b/);
    });
});
