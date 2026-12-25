import { useEffect, useRef, useState } from 'react';
import { IconRotate, IconTrash } from '@tabler/icons-react';
import { getTelemetry, resetTelemetry } from '../api.js';
import Notice from './ui/Notice.jsx';
import Stat from './ui/Stat.jsx';
import ViewHeader from './ui/ViewHeader.jsx';
import { ago, fmt } from '../lib/format.js';

// How a list came to react to filters: [label, what it means]. The keys are
// the types QueryHook::loop_signature() and the page builder integrations send.
const FOUND_THROUGH = {
    archive:    ['Shop or archive page', 'The page that lists every item of this kind.'],
    tax:        ['Category page', 'The page of one category, tag or attribute.'],
    search:     ['Search results', 'The page shoppers see after searching your site.'],
    home:       ['Blog page', 'The page with your latest posts.'],
    main:       ['Page list', 'The main list of a page.'],
    opt_in:     ['Block or code', 'A block, shortcode or custom code turned filters on for this list.'],
    bricks:     ['Bricks', <>A query loop element with the CSS class <code>hof</code>.</>],
    elementor:  ['Elementor', <>A widget with the Query ID <code>hof</code>.</>],
    breakdance: ['Breakdance', 'A Post Loop Builder with an Array query that includes your filters.'],
    divi:       ['Divi', 'A Divi module with the filter code added.'],
};
const FOUND_OTHERWISE = ['Other', "The list was found in a way this version doesn't know."];

// The server sends only the post type's slug. These three have a common name,
// any other gets its label from the index, and an unknown one shows as missing.
const CONTENT = { product: 'Products', post: 'Posts', page: 'Pages', unknown: '-' };

const RESET_QUESTION =
    'Reset these counters? This also clears the numbers on the Dashboard: filter speed, the most used facets and the ' +
    'filters that found nothing.';

/**
 * The lists the filters work on, as recorded each time a shopper filters one.
 *
 * `onTelemetry` gets every answer: the Dashboard and the rail show some of the
 * same numbers, and Reset counters clears those too. `postTypes` are the ones
 * in the index.
 */
export default function QueryLoops({ postTypes = [], onTelemetry }) {
    const [telemetry, setTelemetry] = useState(null);
    const [busy, setBusy] = useState(''); // 'load', 'reset' or ''
    const [error, setError] = useState(null); // { text, retry }
    const root = useRef(null);

    const show = (answer) => {
        setTelemetry(answer);
        onTelemetry(answer);
    };

    const load = () => {
        setBusy('load');
        setError(null);
        getTelemetry()
            .then(show)
            .catch((e) => setError({ text: `Could not load your lists: ${e.message}`, retry: true }))
            .finally(() => setBusy(''));
    };
    useEffect(load, []);

    // The button goes away when it is pressed, so the screen takes the focus.
    const retry = () => {
        root.current.focus();
        load();
    };

    const lists = telemetry?.loops?.signatures || [];
    const avgMs = telemetry?.resolver?.avg_ms;

    const reset = async () => {
        if (busy || lists.length === 0 || !window.confirm(RESET_QUESTION)) return;
        setBusy('reset');
        setError(null);
        try {
            show(await resetTelemetry());
        } catch (e) {
            setError({ text: `Could not reset the counters: ${e.message}` });
        } finally {
            setBusy('');
        }
    };

    // Neither button is ever disabled: that would drop the keyboard focus.
    const actions = (
        <>
            <button type="button" className="hof-btn" onClick={() => !busy && load()} aria-disabled={busy !== ''}>
                <IconRotate size={14} stroke={1.75} aria-hidden="true" className={busy === 'load' ? 'hof-spin' : ''} />
                Reload
            </button>
            <button
                type="button"
                className="hof-btn hof-btn-danger"
                onClick={reset}
                aria-disabled={busy !== '' || lists.length === 0}
            >
                <IconTrash size={14} stroke={1.75} aria-hidden="true" />
                {busy === 'reset' ? 'Resetting…' : 'Reset counters'}
            </button>
        </>
    );

    return (
        <div className="hof-loops" ref={root} tabIndex={-1}>
            <ViewHeader
                title="Query loops"
                lede="The lists on your site that react to filters, like your shop page, found as shoppers filter them."
                actions={actions}
            />

            {error && (
                <Notice
                    type="error"
                    action={error.retry && <button type="button" className="hof-btn hof-btn-sm" onClick={retry}>Try again</button>}
                >
                    {error.text}
                </Notice>
            )}

            {!telemetry && !error && <p className="hof-dash-empty">Loading your lists…</p>}

            {telemetry && (
                <div className="hof-dash-stats">
                    <Stat label="Lists found" value={fmt(telemetry.loops?.count ?? 0)} />
                    <Stat label="Times filtered" value={fmt(telemetry.loops?.total_hits ?? 0)} />
                    <Stat
                        label="Filter speed"
                        value={typeof avgMs === 'number'
                            ? <>{avgMs.toFixed(1)}<span className="hof-stat-unit">ms</span></>
                            : null}
                        empty="Shows up once shoppers use a filter."
                    />
                </div>
            )}

            {telemetry && lists.length === 0 && (
                <p className="hof-dash-empty">
                    No lists yet. Open your shop, pick a filter, then come back here and press Reload. A list that still
                    doesn&apos;t show up isn&apos;t connected to your filters.
                </p>
            )}

            {lists.length > 0 && (
                <div className="hof-table-wrap">
                    <table className="hof-table">
                        <thead>
                            <tr>
                                <th scope="col">List</th>
                                <th scope="col">Found through</th>
                                <th scope="col">Last filtered</th>
                                <th scope="col" className="hof-num">Times filtered</th>
                            </tr>
                        </thead>
                        <tbody>
                            {lists.map((s) => {
                                const [label, meaning] = FOUND_THROUGH[s.type] || FOUND_OTHERWISE;
                                const content = CONTENT[s.post_type]
                                    || postTypes.find((p) => p.slug === s.post_type)?.label
                                    || s.post_type;
                                return (
                                    <tr key={s.signature}>
                                        <td><span className="hof-row-name">{content}</span></td>
                                        <td data-label="Found through">
                                            <span className="hof-chip">{label}</span>
                                            <p className="hof-dash-facet-source">{meaning}</p>
                                        </td>
                                        <td data-label="Last filtered">{s.last ? ago(s.last) : '-'}</td>
                                        <td data-label="Times filtered" className="hof-num">{fmt(s.count)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
