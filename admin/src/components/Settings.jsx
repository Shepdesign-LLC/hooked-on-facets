import { useEffect, useRef, useState } from 'react';
import { getPostTypes, savePostTypes } from '../api.js';
import { lostWithout } from '../lib/facets.js';
import { fmt } from '../lib/format.js';
import AiSettings from './AiSettings.jsx';
import Notice from './ui/Notice.jsx';
import ViewHeader from './ui/ViewHeader.jsx';
import { Toggle } from './editor/TypeSettings.jsx';

// Post types first: every site has them. Ask needs Pro, and the tab says so.
const tabsFor = (proActive) => [
    { id: 'pts', label: 'Post types' },
    { id: 'sources', label: 'Sources' },
    { id: 'ask', label: proActive ? 'Ask' : 'Ask (Pro)' },
];

// Tabs with the usual keyboard model: arrows move and select, Home / End jump.
function Tabs({ tabs, tab, onChange }) {
    const refs = useRef({});
    const onKey = (e) => {
        const i = tabs.findIndex((t) => t.id === tab);
        let next = null;
        if (e.key === 'ArrowRight') next = tabs[(i + 1) % tabs.length];
        if (e.key === 'ArrowLeft') next = tabs[(i - 1 + tabs.length) % tabs.length];
        if (e.key === 'Home') next = tabs[0];
        if (e.key === 'End') next = tabs[tabs.length - 1];
        if (!next) return;
        e.preventDefault();
        onChange(next.id);
        refs.current[next.id]?.focus();
    };

    return (
        <div className="hof-tabs" role="tablist" aria-label="Settings" onKeyDown={onKey}>
            {tabs.map((t) => (
                <button
                    key={t.id}
                    ref={(el) => { refs.current[t.id] = el; }}
                    id={`hof-tab-${t.id}`}
                    type="button"
                    role="tab"
                    aria-selected={tab === t.id}
                    aria-controls={`hof-tabpanel-${t.id}`}
                    tabIndex={tab === t.id ? 0 : -1}
                    onClick={() => onChange(t.id)}
                >
                    {t.label}
                </button>
            ))}
        </div>
    );
}

const SOURCES = [
    { key: 'woocommerceActive', name: 'WooCommerce', sub: 'Categories, attributes, price, stock' },
    { key: 'acfActive', name: 'ACF', sub: 'Advanced Custom Fields' },
    { key: 'metaboxActive', name: 'Meta Box', sub: 'Meta Box fields' },
    { key: 'podsActive', name: 'Pods', sub: 'Pods fields' },
];

function Sources({ bootstrap }) {
    return (
        <div className="hof-panel hof-settings-list">
            {SOURCES.map((s) => {
                const on = !!bootstrap[s.key];
                return (
                    <div key={s.key} className="hof-setting-row">
                        <span>
                            {s.name}
                            <small>{on ? s.sub : 'Not installed or not active'}</small>
                        </span>
                        <span className={`hof-pill ${on ? 'hof-pill-good' : ''}`}>
                            <i aria-hidden="true" />{on ? 'Connected' : 'Off'}
                        </span>
                    </div>
                );
            })}
        </div>
    );
}

const describe = (row) =>
    [`${fmt(row.items)} item${row.items === 1 ? '' : 's'}`, row.woocommerce ? 'WooCommerce' : row.custom ? 'custom post type' : null]
        .filter(Boolean)
        .join(' · ');

function PostTypes({ saved, stats, onChanged }) {
    const [rows, setRows] = useState(null);
    const [managed, setManaged] = useState(false);
    const [loadError, setLoadError] = useState('');
    const [saving, setSaving] = useState(null); // the change being saved, { slug, on }, or null
    const [note, setNote] = useState(null); // { type, text }
    const root = useRef(null);

    const show = (res) => {
        setRows(res.post_types || []);
        setManaged(!!res.managed_by_filter);
    };

    const load = () => {
        setLoadError('');
        getPostTypes().then(show).catch((e) => setLoadError(e.message));
    };
    useEffect(load, []);

    // The button goes away when it is pressed, so the panel takes the focus.
    const retry = () => {
        root.current.focus();
        load();
    };

    // One change at a time, because each sends the whole list. The switches stay
    // enabled: a disabled one would drop the keyboard focus.
    const toggle = async (row, on) => {
        if (saving) return;
        const indexed = rows.filter((r) => r.indexed && r.slug !== row.slug).map((r) => r.slug);
        if (on) indexed.push(row.slug);

        const lost = on ? 0 : lostWithout(row.slug, saved, stats, indexed.length === 0).length;
        if (lost > 0 && !window.confirm(
            `Turn ${row.label} off? ${lost} ${lost === 1 ? 'facet on your site stops' : 'facets on your site stop'} working until you turn it on again.`
        )) return;

        setSaving({ slug: row.slug, on });
        setNote(null);
        try {
            const res = await savePostTypes(indexed);
            show(res);
            setNote({ type: 'success', text: outcome(row.label, on, res.queued) });
            onChanged?.();
        } catch (e) {
            // The server refuses (409) while a rebuild is running, and reports why.
            setNote({ type: 'error', text: `Could not save: ${e.message}` });
        } finally {
            setSaving(null);
        }
    };

    return (
        <div ref={root} tabIndex={-1}>
            {loadError && (
                <Notice type="error" action={<button type="button" className="hof-btn hof-btn-sm" onClick={retry}>Try again</button>}>
                    Could not load your post types: {loadError}
                </Notice>
            )}
            {!rows && !loadError && <p className="hof-dash-empty">Loading post types…</p>}
            {rows && (
                <>
                    {managed && (
                        <p className="hof-note" role="note">
                            A <code>hof_indexed_post_types</code> filter is changing this list, so some changes here may
                            not take effect.
                        </p>
                    )}
                    <div className="hof-panel hof-settings-list">
                        {rows.map((row) => (
                            <div key={row.slug} className="hof-setting-row">
                                <span>
                                    {row.label}
                                    <small>{describe(row)}</small>
                                </span>
                                <Toggle
                                    label={`Index ${row.label.toLowerCase()}`}
                                    checked={saving?.slug === row.slug ? saving.on : row.indexed}
                                    onChange={(on) => toggle(row, on)}
                                />
                            </div>
                        ))}
                    </div>
                    {saving && <p className="hof-note" role="status">Saving…</p>}
                    {note && <Notice type={note.type}>{note.text}</Notice>}
                    <p className="hof-note">
                        Turning a post type on indexes it in the background and makes it available under Applies to in
                        the facet editor.
                    </p>
                </>
            )}
        </div>
    );
}

// What a change did. `queued` says how the new post type gets indexed.
function outcome(label, on, queued) {
    if (!on) return `${label} is off and removed from the index.`;
    if (queued === 'background') return `Indexing ${label} in the background. It's under Applies to in the facet editor now.`;
    if (queued === 'manual') return `${label} is on. Background jobs aren't available here, so run a reindex from the Indexer.`;
    return `${label} is on and available under Applies to.`;
}

// Ask without Pro: what it is and where to get it, not a form that can't save.
function AskNeedsPro() {
    return (
        <div className="hof-panel hof-settings-upsell">
            <p>
                Ask is part of Pro. It adds a box where shoppers type what they want, like &quot;red shoes under
                $50&quot;, and turns that into filters. With Pro active, you set it up in this tab.{' '}
                <a href="https://hookedonfacets.com/#pricing" target="_blank" rel="noopener noreferrer">See Pro on hookedonfacets.com</a>
            </p>
        </div>
    );
}

/**
 * @param {{ bootstrap: object, saved: object[], stats: object|null, onPostTypesChanged: () => void }} props
 *   saved: the facets on the site, to say what a post type takes along.
 */
export default function Settings({ bootstrap, saved = [], stats = null, onPostTypesChanged }) {
    const [tab, setTab] = useState('pts');

    return (
        <div className="hof-settings">
            <ViewHeader
                title="Settings"
                lede="Post types, sources and the Ask facet. Nothing here is needed to make your first facet."
            />

            <Tabs tabs={tabsFor(bootstrap.proActive)} tab={tab} onChange={setTab} />

            <div id={`hof-tabpanel-${tab}`} role="tabpanel" aria-labelledby={`hof-tab-${tab}`} className="hof-tabpanel">
                {tab === 'pts' && <PostTypes saved={saved} stats={stats} onChanged={onPostTypesChanged} />}
                {tab === 'sources' && <Sources bootstrap={bootstrap} />}
                {tab === 'ask' && (bootstrap.proActive ? <AiSettings /> : <AskNeedsPro />)}
            </div>
        </div>
    );
}
