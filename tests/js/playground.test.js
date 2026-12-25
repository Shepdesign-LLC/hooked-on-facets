import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createElement, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

// An unfiltered POST /filter has no total: nothing is filtered, so nothing is counted.
vi.mock('../../admin/src/api.js', () => ({ applyFilter: vi.fn(async () => ({ ids: null, total: null })) }));

import { applyFilter } from '../../admin/src/api.js';
import Blueprint from '../../admin/src/components/Blueprint.jsx';
import useFacetList from '../../admin/src/lib/useFacetList.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const css = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../admin/src/styles/admin.css'), 'utf8');

const DECKS = [
    { name: 'color', label: 'Color', display: 'swiper', kind: 'taxonomy', source: 'pa_color', settings: { match: 'all' } },
    { name: 'size', label: 'Size', display: 'swiper', kind: 'taxonomy', source: 'pa_size', settings: { cardSize: 'Small', animation: 'Linear' } },
];
const SAVED = { variant: 'Card', cardSize: 'Medium', deckDepth: 3, animation: 'Spring' };

let root;
let host;
let app; // what App holds: { drafts, facets }
let onSaveSettings;

// Stands in for App: it keeps the drafts and the saved decks, and only mounts
// the screen while it is open. A save resolves with the decks the site then has.
function Host({ onScreen, decks }) {
    const { saved } = useFacetList({ facets: decks }); // the same facet stays the same one
    const [facets, setFacets] = useState(saved);
    const [drafts, setDrafts] = useState({});
    app = { drafts, setDrafts, facets, setFacets };
    if (!onScreen) return null;
    return createElement(Blueprint, {
        facets,
        drafts,
        onDrafts: setDrafts,
        onSaveSettings: async (patches) => {
            const site = await onSaveSettings(patches)
                || facets.map((f) => (patches[f.name] ? { ...f, settings: { ...f.settings, ...patches[f.name] } } : f));
            setFacets(site);
            return site;
        },
    });
}

const show = (onScreen, decks = DECKS) => act(async () => root.render(createElement(Host, { onScreen, decks })));
const $ = (sel) => host.querySelector(sel);
const buttons = () => [...host.querySelectorAll('button')];
const button = (text) => buttons().find((b) => b.textContent.trim().startsWith(text));
const group = (label) => $(`[role="group"][aria-label="${label}"]`);
const pick = (label, text) => [...group(label).querySelectorAll('button')].find((b) => b.textContent.startsWith(text));
const pressed = (label) => [...group(label).querySelectorAll('[aria-pressed="true"]')].map((b) => b.textContent);
const click = (el) => act(async () => { el.click(); });
const isOff = (el) => el.disabled || el.getAttribute('aria-disabled') === 'true';
const publish = () => $('.hof-view-actions .hof-btn');
const save = () => $('.hof-bp-sync');
const preview = () => $('.hof-bp-stage');

beforeEach(() => {
    onSaveSettings = vi.fn(async () => {});
    applyFilter.mockClear();
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
});

afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
});

describe('Playground without a Swipe deck facet', () => {
    beforeEach(() => show(true, []));

    it('says what it is for and what to create first', () => {
        expect($('.hof-view-title').textContent).toBe('Playground');
        expect(host.textContent).toContain('Your site has no Swipe deck facet yet.');
        expect(host.textContent).toContain('Create one on the Facets screen and save it');
    });

    it('offers nothing to save', () => {
        expect(buttons()).toHaveLength(0);
    });
});

describe('Playground controls', () => {
    beforeEach(() => show(true));

    it('has no button that does nothing', () => {
        const dead = buttons().filter((b) => {
            const props = b[Object.keys(b).find((k) => k.startsWith('__reactProps'))];
            return typeof props?.onClick !== 'function';
        });

        expect(dead.map((b) => b.getAttribute('aria-label') || b.textContent)).toEqual([]);
        expect(host.textContent).not.toContain('Desktop');
    });

    it('lists the deck facets it is given and names their type like every other screen', () => {
        expect([...group('Facet').querySelectorAll('button')].map((b) => b.textContent)).toEqual(['Color', 'Size']);
        expect($('.hof-bp-inspector-subtitle').textContent).toBe('Swipe deck facet');
    });

    it('says which option is chosen, in a labelled group', async () => {
        expect(pressed('Facet')).toEqual(['Color']);
        expect(pressed('Variant')).toEqual(['Card']);
        expect(pressed('Card size')).toEqual(['Medium']);

        await click(pick('Card size', 'Large'));
        expect(pressed('Card size')).toEqual(['Large']);
    });

    it('offers the animations like every other choice', async () => {
        expect(pressed('Animation')).toEqual(['Spring']);

        await click(pick('Animation', 'Linear'));
        expect(pressed('Animation')).toEqual(['Linear']);
    });

    it('hides the deck settings for a grid, which has no deck', async () => {
        expect($('[aria-label="Deck depth"]')).toBeTruthy();
        await click(pick('Variant', 'Grid'));

        expect($('[aria-label="Deck depth"]')).toBeNull();
        expect(group('Animation')).toBeNull();
    });

    it('never shows the internal shorthand for the plugin', () => {
        const tips = [...host.querySelectorAll('[data-tip]')].map((t) => t.dataset.tip).join(' ');

        expect(host.textContent + tips).not.toMatch(/\bHOF\b/);
    });
});

describe('Playground preview', () => {
    beforeEach(() => show(true));

    it('is a picture: Skip and Include are decoration, not buttons', () => {
        expect(preview().getAttribute('role')).toBe('img');
        expect(preview().querySelectorAll('button')).toHaveLength(0);
        for (const el of preview().querySelectorAll('.hof-bp-action')) {
            expect(el.getAttribute('aria-hidden')).toBe('true');
        }
    });

    it('shows sample cards and calls them that, instead of invented products', () => {
        expect(host.textContent).not.toMatch(/Sunset coral|1 of 12|real products|update live|products…/);
        expect(preview().textContent).toContain('Sample');
        expect($('.hof-bp-canvas .hof-note').textContent).toContain('Sample cards.');
    });

    it('asks the server for nothing', () => {
        expect(applyFilter).not.toHaveBeenCalled();
    });

    it('moves the way the chosen animation does', async () => {
        const card = () => preview().querySelector('.hof-bp-deck-top');
        expect(card().dataset.anim).toBe('Spring');
        const before = card();

        await click(pick('Animation', 'Linear'));

        expect(card().dataset.anim).toBe('Linear');
        expect(card()).not.toBe(before); // a new element, so the movement plays again
        expect(css).toMatch(/\.hof-bp-deck-top \{\s*animation: hof-bp-swipe /);
        expect(css).toMatch(/\.hof-bp-deck-top\[data-anim="Linear"\] \{\s*animation-timing-function: linear;/);
    });

    it('follows the card size in the grid as well', async () => {
        await click(pick('Variant', 'Grid'));
        const columns = () => preview().querySelector('.hof-bp-grid-stage').getAttribute('style');
        const medium = columns();
        await click(pick('Card size', 'Large'));

        expect(columns()).not.toBe(medium);
    });
});

describe('Playground drafts', () => {
    beforeEach(() => show(true));

    it('survive a visit to another screen', async () => {
        await click(pick('Card size', 'Large'));
        await show(false);
        await show(true);

        expect(pressed('Card size')).toEqual(['Large']);
        expect(isOff(publish())).toBe(false);
    });

    it('hold only facets with unsaved edits', async () => {
        await click(pick('Card size', 'Large'));
        expect(app.drafts).toEqual({ color: { ...SAVED, cardSize: 'Large' } });

        await click(pick('Card size', 'Medium'));
        expect(app.drafts).toEqual({});
        expect(isOff(publish())).toBe(true);
    });

    it('stay with their facet when you switch, and mark it as unsaved', async () => {
        await click(pick('Card size', 'Large'));
        await click(pick('Facet', 'Size'));
        expect(pressed('Card size')).toEqual(['Small']);
        expect([...group('Facet').querySelectorAll('button')].map((b) => b.textContent)).toEqual(['Color (unsaved)', 'Size']);

        await click(pick('Facet', 'Color'));
        expect(pressed('Card size')).toEqual(['Large']);
    });
});

describe('Playground: the facet you chose', () => {
    it('stays the one you tune when a save that was still running gives it a new slug', async () => {
        await show(true);
        await click(pick('Facet', 'Size'));
        await act(async () => app.setFacets(app.facets.map((f) => (f.name === 'size' ? { ...f, name: 'sizes' } : f))));

        expect(pressed('Facet')).toEqual(['Size']);
        await click(pick('Card size', 'Large'));
        expect(Object.keys(app.drafts)).toEqual(['sizes']);
    });

    it('stays the first one you saw when that save puts another facet before it', async () => {
        await show(true);
        await act(async () => app.setFacets([...app.facets].reverse()));

        expect(pressed('Facet')).toEqual(['Color']);
    });
});

describe('Playground saving', () => {
    beforeEach(() => show(true));

    // A save that answers only when told to.
    const slowSave = () => {
        let finish;
        onSaveSettings.mockImplementationOnce(() => new Promise((resolve, reject) => { finish = { resolve, reject }; }));
        return (site) => act(async () => finish.resolve(site));
    };

    it('Save to facet sends the facet you are editing and leaves the others unsaved', async () => {
        await click(pick('Card size', 'Large'));
        await click(pick('Facet', 'Size'));
        await click(pick('Card size', 'Large'));
        await click(save());

        expect(onSaveSettings).toHaveBeenCalledWith({ size: { variant: 'Card', cardSize: 'Large', deckDepth: 3, animation: 'Linear' } });
        expect(app.drafts).toEqual({ color: { ...SAVED, cardSize: 'Large' } });
        expect($('[role="status"]').textContent).toBe('Saved "Size". It is live on your site.');
    });

    it('is explained: one facet, or every change at once', () => {
        const tip = $('.hof-view-actions [data-tip]').dataset.tip;

        expect($('.hof-lede').textContent).toContain('Save one facet, or publish every change at once.');
        expect(tip).toContain("Save to facet writes the facet you're editing.");
        expect(tip).toContain("Publish all saves every facet you've changed here in one go");
    });

    it('Publish all sends every changed facet at once', async () => {
        await click(pick('Card size', 'Large'));
        await click(pick('Facet', 'Size'));
        await click(pick('Variant', 'Swipe'));
        expect(publish().getAttribute('aria-label')).toBe('Publish all (2 changed facets)');
        await click(publish());

        expect(onSaveSettings.mock.calls).toEqual([[{
            color: { ...SAVED, cardSize: 'Large' },
            size: { variant: 'Swipe', cardSize: 'Small', deckDepth: 3, animation: 'Linear' },
        }]]);
        expect(app.drafts).toEqual({});
        expect($('[role="status"]').textContent).toBe('Published 2 facets. They are live on your site.');
    });

    it('answers next to the button you pressed, one thing at a time', async () => {
        const notices = () => [...host.querySelectorAll('.hof-notice')];
        await click(pick('Card size', 'Large'));
        await click(publish());
        expect(notices()).toHaveLength(1);
        expect(notices()[0]).toBe($('.hof-view-header').nextElementSibling);

        onSaveSettings.mockRejectedValue(new Error('500 nope'));
        await click(pick('Card size', 'Small'));
        await click(publish());
        expect(notices()[0]).toBe($('.hof-view-header').nextElementSibling);
        await click(save());
        expect(notices()).toHaveLength(1);
        expect(notices()[0]).toBe($('.hof-bp-inspector .hof-notice'));
    });

    it.each([['Save to facet', save], ['Publish all', publish]])(
        '%s says when somebody else changed the facets, and offers a reload like the Facets screen',
        async (_, pressed) => {
            const refusal = new Error('These facets were changed in another tab.');
            onSaveSettings.mockRejectedValueOnce(Object.assign(refusal, { code: 'hof_facets_changed' }));
            await click(pick('Card size', 'Large'));
            await click(pressed());

            expect($('[role="alert"] span').textContent).toBe('These facets were changed in another tab.');
            expect($('[role="alert"] button').textContent).toBe('Reload');
        },
    );

    it('tells a screen reader that it is publishing', async () => {
        const finish = slowSave();
        await click(pick('Card size', 'Large'));
        await click(publish());
        expect([publish().textContent, publish().getAttribute('aria-label')]).toEqual(['Publishing…', null]);

        await finish();
        expect(publish().getAttribute('aria-label')).toBe('Publish all (nothing to publish)');
    });

    it('shows a failed save as an alert that stays, and keeps the draft', async () => {
        onSaveSettings.mockRejectedValueOnce(new Error('500 nope'));
        await click(pick('Card size', 'Large'));
        await click(save());

        expect($('[role="alert"]').textContent).toBe('Could not save: 500 nope');
        expect(app.drafts).toEqual({ color: { ...SAVED, cardSize: 'Large' } });
        await click(pick('Variant', 'Swipe'));
        expect($('[role="alert"]')).toBeTruthy();
        expect(isOff(save())).toBe(false);
    });

    it('keeps an edit made while a save runs, also one back to the old value', async () => {
        const finish = slowSave();
        await click(pick('Card size', 'Large'));
        await click(save());
        await click(pick('Card size', 'Medium'));
        await finish();

        expect(pressed('Card size')).toEqual(['Medium']);
        expect(app.drafts).toEqual({ color: SAVED });
        expect(isOff(save())).toBe(false);
    });

    it.each(['works', 'fails'])('leaves no draft for an edit undone while a save runs that %s', async (how) => {
        let settle;
        onSaveSettings.mockImplementationOnce(() => new Promise((resolve, reject) => {
            settle = () => (how === 'works' ? resolve() : reject(new Error('500 nope')));
        }));
        await click(pick('Card size', 'Large'));
        await click(save());
        await click(pick('Facet', 'Size'));
        await click(pick('Card size', 'Large'));
        await click(pick('Card size', 'Small'));
        await act(async () => settle());

        expect(app.drafts).toEqual(how === 'works' ? {} : { color: { ...SAVED, cardSize: 'Large' } });
    });

    it('leaves no draft when its facet got a new slug while the save was waiting', async () => {
        const finish = slowSave();
        await click(pick('Card size', 'Large'));
        await click(save());
        // App moves the draft along as soon as the new slug is saved.
        await act(async () => app.setDrafts({ colour: { ...SAVED, cardSize: 'Large' } }));
        await finish([{ ...app.facets[0], name: 'colour', settings: { match: 'all', cardSize: 'Large' } }, app.facets[1]]);

        expect(app.drafts).toEqual({});
    });

    it('keeps that draft when the save fails, also one that says what a new deck starts with', async () => {
        let fail;
        onSaveSettings.mockImplementationOnce(() => new Promise((resolve, reject) => { fail = () => reject(new Error('500 nope')); }));
        await click(pick('Facet', 'Size'));
        await click(pick('Card size', 'Medium'));
        await click(pick('Animation', 'Spring'));
        await click(save());
        await act(async () => app.setDrafts({ sizes: SAVED }));
        await act(async () => fail());

        expect(app.drafts).toEqual({ sizes: SAVED });
    });

    it('leaves nothing unsaved behind when you open another screen while a save runs', async () => {
        const finish = slowSave();
        await click(pick('Card size', 'Large'));
        await click(save());
        await show(false);
        await finish();

        expect(app.drafts).toEqual({});
    });

    it('keeps a change made after leaving and coming back while a save runs', async () => {
        const finish = slowSave();
        await click(pick('Card size', 'Large'));
        await click(save());
        await show(false);
        await show(true);
        await click(pick('Facet', 'Size'));
        await click(pick('Card size', 'Large'));
        await finish();

        expect(Object.keys(app.drafts)).toEqual(['size']);
        expect(pressed('Card size')).toEqual(['Large']);
    });

    it('does not call a facet live that was deleted, or got another type, while the save was waiting', async () => {
        const [color, size] = app.facets;
        for (const site of [[color], [color, { ...size, display: 'checkbox' }]]) {
            await show(true);
            const finish = slowSave();
            await click(pick('Facet', 'Size'));
            await click(pick('Card size', 'Large'));
            await click(save());
            await finish(site);

            expect($('[role="alert"]').textContent).toBe('Not saved. The facet you tuned is no longer a Swipe deck on your site.');
            await act(async () => { app.setFacets([color, size]); app.setDrafts({}); });
        }
    });

    it('counts only what is live after Publish all', async () => {
        const finish = slowSave();
        await click(pick('Card size', 'Large'));
        await click(pick('Facet', 'Size'));
        await click(pick('Card size', 'Large'));
        await click(publish());
        await finish([app.facets[0]]);

        expect($('[role="status"]').textContent).toBe('Published 1 facet. It is live on your site.');
    });

    it('sends one request and leaves the keyboard focus on the button', async () => {
        const finish = slowSave();
        await click(pick('Card size', 'Large'));
        const el = save();
        el.focus();
        await click(el);
        await click(el);
        expect(el.disabled).toBe(false);
        await finish();

        expect(onSaveSettings).toHaveBeenCalledTimes(1);
        expect(el.disabled).toBe(false);
        expect(isOff(el)).toBe(true);
        expect(el.textContent, 'the notice says that it is saved').toBe('Save to facet');
        expect(document.activeElement).toBe(el);
    });
});
