import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';

vi.mock('../../admin/src/api.js', async (importOriginal) => ({ ...(await importOriginal()), getIndexerStats: vi.fn() }));

import { getIndexerStats } from '../../admin/src/api.js';
import { indexStatus } from '../../admin/src/lib/indexStatus.js';
import useIndexStats from '../../admin/src/lib/useIndexStats.js';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const stats = ({ rows = 40, stale = false, background = {}, facets = ['indexed'] } = {}) => ({
    totals: { rows, objects: 12, products: 12 },
    stale,
    background: { running: false, ...background },
    facets: Object.fromEntries(facets.map((status, i) => [`f${i}`, { status }])),
});

describe('the state of the index in one line', () => {
    it('is good only when every saved facet is in it as it is now', () => {
        expect(indexStatus(stats())).toEqual({ tone: 'good', label: 'Index up to date' });
    });

    it('needs a reindex when the server says so', () => {
        for (const old of [
            { stale: true, facets: ['stale'] },
            { facets: ['indexed', 'pending'] },
            // The last job died halfway, so nobody knows which products it reached.
            { background: { error: 'Out of memory' } },
        ]) {
            expect(indexStatus(stats(old)), JSON.stringify(old)).toEqual({ tone: 'busy', label: 'Needs a reindex' });
        }
    });

    it('says so when nothing was ever indexed, and is never green then', () => {
        for (const none of [
            { rows: 0, facets: [] },
            { rows: 0, facets: ['pending'] },
            { rows: 0, facets: ['pending'], stale: true },
        ]) {
            expect(indexStatus(stats(none)), JSON.stringify(none)).toEqual({ tone: '', label: 'Nothing indexed yet' });
        }
    });

    it('does not ask for another reindex when the last one found no values', () => {
        expect(indexStatus(stats({ rows: 0, facets: ['empty'] })).label).toBe('Index up to date');
    });

    it('shows progress while a job runs, whatever else is true', () => {
        expect(indexStatus(stats({ stale: true, rows: 0, background: { running: true, percent: 41.6 } })))
            .toEqual({ tone: 'busy', label: 'Indexing 42%' });
    });

    it('does not guess: not loaded yet and could not be loaded are states of their own', () => {
        expect(indexStatus(null)).toEqual({ tone: '', label: 'Checking the index' });
        expect(indexStatus(null, 'Cookie check failed').label).toBe('Could not load the index status');
        expect(indexStatus(stats(), 'Cookie check failed')).toEqual({ tone: '', label: 'Could not load the index status' });
    });
});

describe('asking the server', () => {
    let root;
    let index;
    function Probe() {
        index = useIndexStats();
        return null;
    }
    const refresh = () => act(async () => { await index.refresh(); });
    const wait = (seconds = 4) => act(async () => { await vi.advanceTimersByTimeAsync(seconds * 1000); });
    const asked = () => getIndexerStats.mock.calls.length;
    const running = stats({ background: { running: true, percent: 40 } });

    beforeEach(() => {
        vi.useFakeTimers();
        getIndexerStats.mockReset();
        root = createRoot(document.createElement('div'));
        act(() => root.render(createElement(Probe)));
    });
    afterEach(() => {
        act(() => root.unmount());
        vi.useRealTimers();
    });

    it('keeps the last numbers when a request fails, and says why', async () => {
        const first = stats();
        getIndexerStats.mockResolvedValueOnce(first);
        await refresh();
        getIndexerStats.mockRejectedValueOnce(new Error('Cookie check failed'));
        await refresh();
        expect([index.stats, index.error]).toEqual([first, 'Cookie check failed']);

        getIndexerStats.mockResolvedValueOnce(first);
        await refresh();
        expect(index.error).toBeNull();
    });

    it('asks every four seconds while a job runs, also after an answer that failed', async () => {
        getIndexerStats
            .mockResolvedValueOnce(running)
            .mockRejectedValueOnce(new Error('502'))
            .mockResolvedValueOnce(running)
            .mockResolvedValue(stats());
        await refresh();
        await wait();
        expect(index.error).toBe('502');
        await wait();
        expect(index.error).toBeNull();
        await wait();
        expect(asked()).toBe(4);

        await wait(600);
        expect(asked(), 'the job is done').toBe(4);
    });

    it('waits longer after every failure in a row, up to a minute, and starts over after an answer', async () => {
        getIndexerStats.mockResolvedValueOnce(running).mockRejectedValue(new Error('502'));
        await refresh();
        for (const seconds of [4, 4, 8, 16, 32, 60, 60]) {
            const before = asked();
            await wait(seconds - 1);
            expect(asked(), `not before ${seconds} s`).toBe(before);
            await wait(1);
            expect(asked(), `after ${seconds} s`).toBe(before + 1);
        }

        getIndexerStats.mockResolvedValue(running);
        await wait(60);
        const answered = asked();
        await wait();
        expect(asked()).toBe(answered + 1);
    });

    it('stops when nobody is logged in anymore, and goes on when it is asked to', async () => {
        const expired = Object.assign(new Error('Your WordPress session has expired.'), { status: 403, code: 'rest_cookie_invalid_nonce' });
        getIndexerStats.mockResolvedValueOnce(running).mockRejectedValueOnce(expired).mockResolvedValue(running);
        await refresh();
        await wait();
        await wait(3600);
        expect(asked()).toBe(2);
        expect(index.error).toBe('Your WordPress session has expired.');

        await refresh();
        await wait();
        expect(asked()).toBe(4);
        expect(index.error).toBeNull();
    });

    it('ignores an answer that a newer one overtook', async () => {
        let late;
        const old = stats({ stale: true });
        const fresh = stats();
        getIndexerStats.mockImplementationOnce(() => new Promise((r) => { late = () => r(old); })).mockResolvedValueOnce(fresh);
        const first = index.refresh();
        await refresh();
        await act(async () => { late(); await first; });

        expect(index.stats).toBe(fresh);
    });
});
