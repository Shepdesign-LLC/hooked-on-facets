import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';
import Tip from '../../admin/src/components/ui/Tip.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const TEXT = 'How many facets have to be active before the page is marked noindex.';

let root;
let host;
// Where the icon is and how big the bubble gets: jsdom lays nothing out.
let icon;
const bubbleSize = { width: 250, height: 100 };

const mount = async (el) => {
    host = document.createElement('div');
    host.id = 'hof-admin-root';
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => { root.render(el); });
};
const tip = () => host.querySelector('.hof-tip');
const bubble = () => document.querySelector('.hof-tip-bubble');
const spot = () => ({ left: parseFloat(bubble().style.left), top: parseFloat(bubble().style.top) });
const point = (type, to, from = null) => act(async () => { to.dispatchEvent(new MouseEvent(type, { bubbles: true, relatedTarget: from })); });
const hover = () => point('mouseover', tip());
const key = (name) => act(async () => { document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true })); });

beforeEach(() => {
    icon = { left: 392, right: 408, top: 292, bottom: 308, width: 16, height: 16 };
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function rect() {
        return this.classList.contains('hof-tip-bubble') ? bubbleSize : icon;
    });
    vi.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(800);
    vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(600);
});

afterEach(async () => {
    await act(async () => root?.unmount());
    host?.remove();
    vi.restoreAllMocks();
});

describe('Tip', () => {
    it('shows its text on hover and puts it away again', async () => {
        await mount(createElement(Tip, { text: TEXT }));
        expect(bubble()).toBeNull();

        await hover();
        expect(bubble().textContent).toBe(TEXT);

        await point('mouseout', tip(), host);
        expect(bubble()).toBeNull();
    });

    it('shows its text on keyboard focus until focus moves on', async () => {
        await mount(createElement(Tip, { text: TEXT }));
        expect(tip().tabIndex).toBe(0);

        await act(async () => tip().focus());
        expect(bubble()).not.toBeNull();

        await act(async () => tip().blur());
        expect(bubble()).toBeNull();
    });

    it('closes with Escape, whether focus or the pointer opened it', async () => {
        await mount(createElement(Tip, { text: TEXT }));

        await act(async () => tip().focus());
        expect(bubble()).not.toBeNull();
        await key('Escape');
        expect(bubble()).toBeNull();
        expect(document.activeElement).toBe(tip());

        await act(async () => tip().blur());
        await hover();
        expect(bubble()).not.toBeNull();
        await key('Escape');
        expect(bubble()).toBeNull();
    });

    it('stays open while the pointer moves onto the text', async () => {
        await mount(createElement(Tip, { text: TEXT }));
        await hover();

        await point('mouseout', tip(), bubble());
        expect(bubble()).not.toBeNull();

        await point('mouseout', bubble(), host);
        expect(bubble()).toBeNull();
    });

    it('draws the text outside a scrolling table, so the table cannot cut it off', async () => {
        await mount(createElement('div', { className: 'hof-table-wrap' }, createElement(Tip, { text: TEXT })));
        await hover();

        expect(bubble().closest('.hof-table-wrap')).toBeNull();
        expect(bubble().closest('#hof-admin-root')).not.toBeNull();
    });

    it('is read out once: the text names the icon, the bubble is for the eye', async () => {
        await mount(createElement(Tip, { text: TEXT }));
        await hover();

        expect(tip().getAttribute('role')).toBe('img');
        expect(tip().getAttribute('aria-label')).toBe(TEXT);
        expect(bubble().getAttribute('aria-hidden')).toBe('true');
    });

    it('sits centered under the icon', async () => {
        await mount(createElement(Tip, { text: TEXT }));
        await hover();

        expect(spot()).toEqual({ left: 400 - 125, top: 308 + 8 });
    });

    it('lines up with the right edge of the icon with align="left"', async () => {
        await mount(createElement(Tip, { text: TEXT, align: 'left' }));
        await hover();

        expect(spot().left).toBe(408 - 250);
    });

    it('stays 8px inside the window at the left and right edges', async () => {
        icon = { ...icon, left: 10, right: 26 };
        await mount(createElement(Tip, { text: TEXT }));
        await hover();
        expect(spot().left).toBe(8);

        icon = { ...icon, left: 780, right: 796 };
        await act(async () => { window.dispatchEvent(new Event('resize')); });
        expect(spot().left).toBe(800 - 250 - 8);
    });

    it('opens above the icon when there is no room below', async () => {
        icon = { ...icon, top: 550, bottom: 566 };
        await mount(createElement(Tip, { text: TEXT }));
        await hover();

        expect(spot().top).toBe(550 - 8 - 100);
    });

    it('follows the icon when something scrolls under it', async () => {
        await mount(createElement(Tip, { text: TEXT }));
        await hover();

        icon = { ...icon, top: 192, bottom: 208 };
        await act(async () => { host.dispatchEvent(new Event('scroll')); });
        expect(spot().top).toBe(208 + 8);
    });

    it('leaves a checkbox alone when the tip in its label is clicked', async () => {
        await mount(createElement('label', null, createElement('input', { type: 'checkbox' }), createElement(Tip, { text: TEXT })));

        const click = new MouseEvent('click', { bubbles: true, cancelable: true });
        await act(async () => { tip().dispatchEvent(click); });

        // jsdom leaves the box alone by itself. Chrome ticks it unless the click is stopped.
        expect(click.defaultPrevented).toBe(true);
        expect(bubble()).not.toBeNull();
        // A <button> would take the label for itself.
        expect(host.querySelector('label').control).toBe(host.querySelector('input'));
    });
});
