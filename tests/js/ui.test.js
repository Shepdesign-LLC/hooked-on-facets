import { afterEach, describe, expect, it } from 'vitest';
import { createElement as h } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react';
import Notice from '../../admin/src/components/ui/Notice.jsx';
import StatusPill from '../../admin/src/components/ui/StatusPill.jsx';
import ViewHeader from '../../admin/src/components/ui/ViewHeader.jsx';

let root;
let host;

function render(element) {
    host = document.createElement('div');
    document.body.append(host);
    root = createRoot(host);
    act(() => root.render(element));
    return host;
}

afterEach(() => {
    act(() => root.unmount());
    host.remove();
});

describe('Notice', () => {
    it('interrupts for an error and waits its turn for good news', () => {
        expect(render(h(Notice, { type: 'error' }, 'Could not save.')).querySelector('[role="alert"]').textContent).toBe('Could not save.');
        expect(render(h(Notice, null, 'Saved.')).querySelector('[role="status"]').textContent).toBe('Saved.');
    });

    it('never marks an error with a check', () => {
        const el = render(h(Notice, { type: 'error' }, 'Could not save.'));

        expect(el.querySelector('.tabler-icon-check')).toBeNull();
        expect(el.querySelector('.tabler-icon-alert-circle')).not.toBeNull();
    });
});

describe('StatusPill', () => {
    it('never calls an old or empty index good', () => {
        for (const status of ['stale', 'pending', 'empty', 'unsaved', 'draft', 'something new']) {
            expect(render(h(StatusPill, { status })).querySelector('.hof-pill-good')).toBeNull();
        }
    });

    it('shows progress while indexing, when it is known', () => {
        expect(render(h(StatusPill, { status: 'indexing', percent: 41.6 })).textContent).toBe('Indexing 42%');
        expect(render(h(StatusPill, { status: 'indexing' })).textContent).toBe('Indexing');
    });
});

describe('ViewHeader', () => {
    it('gives every screen one level 2 title, and leaves out what it was not given', () => {
        const el = render(h(ViewHeader, { title: 'Styles' }));

        expect([...el.querySelectorAll('h2')].map((n) => n.textContent)).toEqual(['Styles']);
        expect(el.querySelector('.hof-lede, .hof-view-actions')).toBeNull();
    });
});
