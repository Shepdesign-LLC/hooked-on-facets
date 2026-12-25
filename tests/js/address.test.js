import { afterEach, describe, expect, it, vi } from 'vitest';
import { addressOf, setAddress, viewAt } from '../../admin/src/lib/address.js';
import { availableViews } from '../../admin/src/lib/views.js';

const views = availableViews({ proActive: false, displays: ['checkbox'] });

afterEach(() => {
    vi.restoreAllMocks();
    window.history.replaceState(null, '', '#');
});

describe('addresses', () => {
    it('name a screen, or one facet on the Facets screen', () => {
        expect(addressOf('facets')).toBe('#facets');
        expect(addressOf('facets', 'brand')).toBe('#facets/brand');
        expect(addressOf('facets', '')).toBe('#facets/'); // a new facet without a slug
    });

    it('come out of the address bar the way they went in', () => {
        for (const slug of ['brand', 'my-brand_2', 'größe 100%', "it's"]) {
            const address = addressOf('facets', slug);
            setAddress(address);
            expect(window.location.hash).toBe(address);
        }
    });

    it('find their screen', () => {
        expect(viewAt('#tokens', views)).toBe('tokens');
        expect(viewAt('#facets/brand', views)).toBe('facets');
    });

    it('mean nothing when this site does not have the screen', () => {
        for (const address of ['', '#', '#nope', '#license', '#blueprint', '#wpbody-content', '#%']) {
            expect(viewAt(address, views), address).toBeNull();
        }
    });
});

describe('the address bar', () => {
    it('adds a step for the Back button only when asked to', () => {
        const steps = window.history.length;
        setAddress('#facets/size');
        expect(window.history.length).toBe(steps);

        setAddress('#facets', { push: true });
        expect(window.history.length).toBe(steps + 1);
        setAddress('#facets', { push: true });
        expect(window.history.length, 'already there').toBe(steps + 1);
    });

    it('survives the browser refusing, as Safari does after 100 changes in 30 seconds', () => {
        vi.spyOn(window.history, 'replaceState').mockImplementation(() => { throw new Error('SecurityError'); });

        expect(() => setAddress('#facets/size')).not.toThrow();
    });
});
