import { useCallback, useEffect, useRef, useState } from 'react';
import { SESSION_EXPIRED, getIndexerStats } from '../api.js';

const POLL_MS = 4000;
const LONGEST_WAIT_MS = 60000;

/**
 * The index's numbers and status, from the server. While a job runs it keeps
 * asking, also after an answer that failed: one dropped request must not leave
 * the screen at "Indexing 40%". Every further failure doubles the wait, up to a
 * minute. Once nobody is logged in no answer can come, so it stops until
 * refresh() is called.
 *
 * @returns {{ stats: object|null, error: string|null, refresh: () => Promise<void> }}
 */
export default function useIndexStats() {
    const [state, setState] = useState({ stats: null, error: null, failures: 0, expired: false });
    const latest = useRef(0);

    const refresh = useCallback(async () => {
        const request = ++latest.current;
        const answer = await getIndexerStats().then(
            (stats) => () => ({ stats, error: null, failures: 0, expired: false }),
            (e) => (prev) => ({
                ...prev, error: e.message, failures: prev.failures + 1, expired: e.code === SESSION_EXPIRED,
            }),
        );
        // A newer request makes this answer old news.
        if (request === latest.current) setState(answer);
    }, []);

    // `state` is new after every answer, good or bad, so this always asks again.
    useEffect(() => {
        if (!state.stats?.background?.running || state.expired) return undefined;
        const wait = Math.min(POLL_MS * 2 ** Math.max(0, state.failures - 1), LONGEST_WAIT_MS);
        const timer = setTimeout(refresh, wait);
        return () => clearTimeout(timer);
    }, [state, refresh]);

    return { stats: state.stats, error: state.error, refresh };
}
