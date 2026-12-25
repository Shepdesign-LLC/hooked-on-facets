import { useState } from 'react';
import { IconRefresh } from '@tabler/icons-react';
import { reindex } from '../api.js';
import { ago, duration, fmt, reindexed } from '../lib/format.js';
import { facetStatus, isEverywhere, postTypeLabel } from '../lib/facets.js';
import IndexStatusPill from './IndexStatusPill.jsx';
import Notice from './ui/Notice.jsx';
import Stat from './ui/Stat.jsx';
import StatusPill from './ui/StatusPill.jsx';
import TypesOff from './ui/TypesOff.jsx';
import ViewHeader from './ui/ViewHeader.jsx';

const WP_CLI_ALL = 'wp hof reindex';
const WP_CLI_ONE = 'wp hof reindex --post=123';

/**
 * What the index holds, and the button that builds it again.
 *
 * @param {{ facets: object[], stats: object|null, error: string|null, availableDisplays: string[]|null,
 *           onRefresh: () => Promise<void>, onOpenSettings: () => void }} props
 *   facets are the ones on the site: the index knows nothing about unsaved ones.
 */
export default function Indexer({
    facets = [], stats = null, error = null, availableDisplays = null, onRefresh = () => {}, onOpenSettings = () => {},
}) {
    const [starting, setStarting] = useState(false);   // the request itself
    const [failed, setFailed] = useState(null);
    const [note, setNote] = useState(null);

    const bg = stats?.background || {};
    const rebuilding = starting || !!bg.running;

    const runReindex = async () => {
        if (rebuilding) return;
        setStarting(true);
        setFailed(null);
        setNote(null);
        try {
            const done = await reindex();
            await onRefresh();
            if (done.mode === 'sync') setNote(reindexed(done));
        } catch (e) {
            setFailed(`Could not start the reindex: ${e.message}`);
        } finally {
            setStarting(false);
        }
    };

    // Any job counts, also one that only added a post type, so this can't
    // promise that the whole index was rebuilt.
    const took = bg.started_at ? duration(bg.finished_at - bg.started_at) : '';
    const lastRun = bg.finished_at && !bg.running && !bg.error
        ? `Last run ${ago(bg.finished_at)}${took ? ` · ${took}` : ''}`
        : null;

    const postTypes = stats?.post_types || [];
    const rows = facets
        .filter((f) => f.name && stats?.facets?.[f.name])
        .map((f) => ({ facet: f, s: stats.facets[f.name] }));
    const inIndex = rows.filter((r) => r.s.rows > 0).length;

    return (
        <div className="hof-indexer">
            <ViewHeader
                title="Indexer"
                lede={
                    'Filters read a fast lookup table, the index, instead of searching all your content. It updates ' +
                    'when you edit something. Reindex after you add a facet, change its source or import in bulk. ' +
                    'Shoppers keep the old results until the reindex reaches each item.'
                }
                actions={(
                    <>
                        <IndexStatusPill stats={stats} error={error} explain={false} />
                        {lastRun && <span className="hof-pill">{lastRun}</span>}
                        <button
                            type="button"
                            className="hof-btn hof-btn-primary"
                            onClick={runReindex}
                            aria-disabled={rebuilding}
                        >
                            <IconRefresh size={14} stroke={1.75} aria-hidden="true" className={rebuilding ? 'hof-spin' : ''} />
                            {rebuilding ? 'Reindexing…' : 'Reindex now'}
                        </button>
                    </>
                )}
            />

            {error && (
                <Notice
                    type="error"
                    action={<button type="button" className="hof-btn hof-btn-sm" onClick={onRefresh}>Try again</button>}
                >
                    Could not load the index status: {error}
                </Notice>
            )}

            {bg.error && !bg.running && (
                <Notice
                    type="error"
                    action={(
                        <button type="button" className="hof-btn hof-btn-sm" onClick={runReindex} aria-disabled={rebuilding}>
                            {rebuilding ? 'Reindexing…' : 'Try again'}
                        </button>
                    )}
                >
                    {bg.error}
                </Notice>
            )}

            {failed && <Notice type="error">{failed}</Notice>}

            {bg.running && (
                <Notice>Reindexing in the background. Progress shows here, and your filters keep working.</Notice>
            )}

            {note && <Notice>{note}</Notice>}

            <TypesOff facets={facets} stats={stats} onOpenSettings={onOpenSettings} />

            <div className="hof-dash-stats">
                <Stat label="Index rows" value={fmt(stats?.totals.rows)} />
                <Stat label="Items indexed" value={fmt(stats?.totals.objects)} />
                <Stat label="Facets in index" value={stats ? fmt(inIndex) : '-'} />
                <Stat
                    label="Post types"
                    value={stats
                        ? <>{fmt(postTypes.length)}<span className="hof-stat-unit"> of {fmt(stats.registered_post_types)}</span></>
                        : '-'}
                />
            </div>

            <h3 className="hof-dash-section-label">Per-facet breakdown</h3>

            {!stats ? (
                <p className="hof-dash-empty">{error ? 'No numbers to show until the status loads.' : 'Checking the index…'}</p>
            ) : rows.length === 0 ? (
                <p className="hof-dash-empty">No facets yet. Save one on the Facets screen, then reindex here.</p>
            ) : (
                <div className="hof-table-wrap">
                    <table className="hof-table">
                        <thead>
                            <tr>
                                <th scope="col">Facet</th>
                                <th scope="col">Post type</th>
                                <th scope="col" className="hof-num">Rows</th>
                                <th scope="col" className="hof-num">Items</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map(({ facet, s }) => (
                                <tr key={facet.name}>
                                    <td><span className="hof-row-name">{facet.label || facet.name}</span></td>
                                    <td data-label="Post type">{isEverywhere(facet) ? 'All' : postTypeLabel(s.post_type, stats) || s.post_type || '-'}</td>
                                    <td data-label="Rows" className="hof-num">{s.rows > 0 ? fmt(s.rows) : '-'}</td>
                                    <td data-label="Items" className="hof-num">{s.objects > 0 ? fmt(s.objects) : '-'}</td>
                                    <td data-label="Status">
                                        <StatusPill
                                            status={facetStatus(facet, stats, null, availableDisplays)}
                                            percent={bg.percent || 0}
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            <p className="hof-note">
                WP-CLI: <code>{WP_CLI_ALL}</code> for everything, <code>{WP_CLI_ONE}</code> for one item.
            </p>
        </div>
    );
}
