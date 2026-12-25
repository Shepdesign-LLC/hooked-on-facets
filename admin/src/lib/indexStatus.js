/**
 * Where the index as a whole stands, in a few words. The top bar, the rail and
 * the Indexer all show this line, so they can't contradict each other. `tone`
 * is the modifier of `.hof-pill`; only an index that matches every saved facet
 * is "good".
 *
 * @param {object|null} stats GET /indexer/stats, null until it has answered
 * @param {string|null} error why the last request failed
 * @returns {{ tone: 'good'|'busy'|'', label: string }}
 */
export function indexStatus(stats, error = null) {
    if (error) return { tone: '', label: 'Could not load the index status' };
    if (!stats) return { tone: '', label: 'Checking the index' };

    const job = stats.background || {};
    if (job.running) return { tone: 'busy', label: `Indexing ${Math.round(job.percent || 0)}%` };

    const states = Object.values(stats.facets || {}).map((f) => f.status);
    const due = stats.stale || !!job.error || states.includes('pending') || states.includes('stale');
    // Zero rows after a rebuild means no facet has a value, not that a rebuild is due.
    if (!stats.totals?.rows && (due || states.length === 0)) return { tone: '', label: 'Nothing indexed yet' };
    if (due) return { tone: 'busy', label: 'Needs a reindex' };
    return { tone: 'good', label: 'Index up to date' };
}
