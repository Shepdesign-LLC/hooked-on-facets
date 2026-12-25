import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { IconArrowLeft, IconPlus, IconRefresh } from '@tabler/icons-react';
import { getSuggestions, reindex } from './api.js';
import { addressOf, setAddress, viewAt } from './lib/address.js';
import { describeChanges, groupFacets, netNewSuggestions, pickSuggestions } from './lib/facets.js';
import { reindexed } from './lib/format.js';
import useFacetList, { blankFacet, isBlank, twin } from './lib/useFacetList.js';
import useIndexStats from './lib/useIndexStats.js';
import useLeaveQuestion from './lib/useLeaveQuestion.js';
import useSeoSettings from './lib/useSeoSettings.js';
import { availableViews } from './lib/views.js';
import { countInvalid, fitSlug, validateFacet } from './validation.js';
import FacetsList from './components/FacetsList.jsx';
import Shell from './components/Shell.jsx';
import HelpDrawer from './components/HelpDrawer.jsx';
import FacetEditor from './components/FacetEditor.jsx';
import DesignTokens from './components/DesignTokens.jsx';
import Dashboard from './components/Dashboard.jsx';
import Blueprint from './components/Blueprint.jsx';
import Indexer from './components/Indexer.jsx';
import QueryLoops from './components/QueryLoops.jsx';
import Settings from './components/Settings.jsx';
import SeoSettings from './components/SeoSettings.jsx';
import LicenseSettings from './components/LicenseSettings.jsx';
import FacetsNotice, { notSaved } from './components/ui/FacetsNotice.jsx';
import Notice from './components/ui/Notice.jsx';
import TypesOff from './components/ui/TypesOff.jsx';
import ViewHeader from './components/ui/ViewHeader.jsx';

// Plugins that can suggest facets for the content they manage, and the
// bootstrap flag that says each one is active.
const SUGGESTERS = [
    { id: 'woocommerce', flag: 'woocommerceActive', name: 'WooCommerce' },
    { id: 'acf', flag: 'acfActive', name: 'ACF' },
    { id: 'metabox', flag: 'metaboxActive', name: 'Meta Box' },
    { id: 'pods', flag: 'podsActive', name: 'Pods' },
];

// Screens that show numbers from the index.
const INDEX_VIEWS = ['dashboard', 'facets', 'indexer'];

// A new facet starts on Products when it's indexed, else the first indexed type.
const defaultPostType = (stats) => {
    const types = stats?.post_types || [];
    return (types.find((p) => p.slug === 'product') || types[0])?.slug || '';
};

export default function App({ bootstrap }) {
    const views = availableViews({ proActive: bootstrap.proActive, displays: bootstrap.availableDisplays });
    const suggesters = SUGGESTERS.filter((s) => bootstrap[s.flag]);

    const list = useFacetList(bootstrap);
    const { facets, saved, unsaved, saving } = list;
    const savedNames = useMemo(() => saved.map((f) => f.name), [saved]);
    const deckFacets = useMemo(() => saved.filter((f) => f.display === 'swiper'), [saved]);

    // The index only names the post types it covers. The page knows them all.
    const { stats: index, error: statsError, refresh } = useIndexStats();
    const stats = useMemo(() => index && { ...index, type_names: bootstrap.postTypes }, [index, bootstrap]);
    const [telemetry, setTelemetry] = useState(bootstrap.telemetry);

    // Styles and the Playground keep their unsaved edits here, so they are
    // still there after a look at another screen.
    const [tokens, setTokens] = useState(bootstrap.designTokens);
    const [tokensDraft, setTokensDraft] = useState(null);
    const [deckDrafts, setDeckDrafts] = useState({});

    const [notice, setNotice] = useState(null); // on the Facets screen: { type, text, reload }
    const [justSaved, setJustSaved] = useState(false); // there too, until you edit or move on
    const [adding, setAdding] = useState(null); // whose suggestions are on their way
    const [later, setLater] = useState(false);
    const [reindexing, setReindexing] = useState(false);
    const [rawSuggestions, setRawSuggestions] = useState([]);
    const [helpOpen, setHelpOpen] = useState(false);

    /** The index of the facet an address names, or null when there is none. */
    const facetAt = (address) => {
        const idx = facets.findIndex((f) => addressOf('facets', f.name) === address);
        return idx < 0 ? null : idx;
    };

    // Where you are. `open` is the index of the facet in the editor, null for
    // the list; it survives a look at another screen. `field` and `was` say
    // where focus goes next: a field of the editor, or the row of the facet
    // with that index, or New facet when there is no such row.
    const [place, setPlace] = useState(() => ({
        view: viewAt(window.location.hash, views) || 'dashboard',
        open: facetAt(window.location.hash),
        field: null,
        was: null,
    }));
    const { view, open } = place;
    const editing = (view === 'facets' && facets[open]) || null;
    const seo = useSeoSettings(view === 'seo');

    /** Every move ends here, whether a button or the browser's Back made it. */
    const show = (nextView, nextOpen, field = null) => {
        let to = nextOpen;
        // A new facet nobody filled in goes away when you leave it.
        if (open !== null && isBlank(facets[open]) && (nextView !== 'facets' || to !== open)) {
            list.change((all) => all.filter((_, i) => i !== open));
            if (to === open) to = null;
            else if (to > open) to -= 1;
        }
        const opening = nextView === 'facets' && to !== null && to !== open;
        if (view === 'facets') setNotice(null);
        setJustSaved(false);
        setPlace({
            view: nextView,
            open: to,
            field: field || (opening ? '.hof-ed-name' : null),
            was: view === 'facets' && nextView === 'facets' && to === null ? open : null,
        });
    };

    /** Move, as a step the browser's Back button can undo. */
    const go = (nextView, nextOpen = open, field = null) => {
        const slug = nextView === 'facets' && nextOpen !== null ? facets[nextOpen]?.name || '' : null;
        setAddress(addressOf(nextView, slug), { push: true });
        show(nextView, nextOpen, field);
    };

    // The address follows what changes without a move: a slug being typed, a
    // facet that is gone.
    const address = addressOf(view, editing ? editing.name : null);
    useEffect(() => setAddress(address));

    useEffect(() => {
        const onMove = () => {
            const to = window.location.hash;
            const nextView = viewAt(to, views);
            // WordPress has links of its own on this page, such as "Skip to main content".
            if (!nextView) setAddress(address);
            else show(nextView, nextView === 'facets' ? facetAt(to) : open);
        };
        window.addEventListener('hashchange', onMove);
        return () => window.removeEventListener('hashchange', onMove);
    });

    /** The indexes of the facets as their rows stand on the screen: by post type. */
    const rowOrder = () => groupFacets(facets, stats).flatMap((g) => g.entries.map((e) => e.index));

    // A move starts at the top of the page. Opening and closing a facet also
    // take the focus along, because the button that had it is gone.
    const drawn = useRef(place);
    const newFacetButton = useRef(null);
    useEffect(() => {
        const from = drawn.current;
        drawn.current = place;
        if (place === from) return; // the page has just loaded
        if (view !== from.view || open !== from.open) window.scrollTo(0, 0);
        if (place.field) {
            (document.querySelector(place.field) || document.querySelector('.hof-ed-name'))?.focus();
        } else if (place.was !== null) {
            const row = document.querySelectorAll('.hof-row-open')[rowOrder().indexOf(place.was)];
            (row || newFacetButton.current)?.focus();
        }
    }, [place]);

    useEffect(() => {
        if (!stats || INDEX_VIEWS.includes(view)) refresh();
    }, [view, refresh]);

    // "Found in your content": suggestions from every active source integration.
    useEffect(() => {
        let live = true;
        Promise.allSettled(suggesters.map((s) => getSuggestions(s.id))).then((results) => {
            if (live) setRawSuggestions(results.flatMap((r) => r.value?.facets || []));
        });
        return () => { live = false; };
    }, [bootstrap]);

    useLeaveQuestion(unsaved || tokensDraft !== null || deckFacets.some((f) => deckDrafts[f.name]));

    const addFacet = (facet = blankFacet(defaultPostType(stats))) => {
        go('facets', facets.length);
        list.change((all) => [...all, facet]);
    };

    /** Add what an integration suggests and the list doesn't cover yet. */
    const addSuggested = async ({ id, name }) => {
        if (adding) return;
        setAdding(id);
        setNotice(null);
        try {
            const res = await getSuggestions(id);
            if (!res.available) {
                setNotice({ type: 'error', text: `Could not get suggestions from ${name}: ${res.reason}` });
                return;
            }
            let fresh = [];
            list.change((all) => {
                fresh = netNewSuggestions(res.facets, all);
                return [...all, ...fresh];
            });
            setNotice({
                text: fresh.length > 0
                    ? `Added ${fresh.length} ${name} facet${fresh.length === 1 ? '' : 's'}. Check them, then save.`
                    : `Nothing new to add from ${name}.`,
            });
        } catch (e) {
            setNotice({ type: 'error', text: `Could not get suggestions from ${name}: ${e.message}` });
        } finally {
            setAdding(null);
        }
    };

    const deleteAt = (idx) => {
        const { name, label } = facets[idx];
        const what = label || name ? `"${label || name}"` : 'this facet';
        const effect = list.siteSlug(facets[idx])
            ? 'It leaves the pages it is on once you save.'
            : "It isn't on your site yet.";
        if (!window.confirm(`Delete ${what}? ${effect}`)) return;
        // Focus goes on with the row below, or the one above the last row.
        const order = rowOrder();
        const at = order.indexOf(idx);
        const next = order[at + 1] ?? order[at - 1] ?? -1;
        list.change((all) => all.filter((_, i) => i !== idx));
        setPlace({ view, open: null, field: null, was: next > idx ? next - 1 : next });
    };

    /** The copy goes right below its original, under a slug that is still free. */
    const duplicateAt = (idx) => {
        const src = facets[idx];
        const baseName = src.name || 'facet';
        const taken = new Set(facets.map((f) => f.name));
        let name = fitSlug(baseName, '-copy');
        for (let n = 2; taken.has(name); n++) name = fitSlug(baseName, `-copy-${n}`);
        const copy = { ...structuredClone(src), name, label: src.label ? `${src.label} (copy)` : '' };
        list.change((all) => [...all.slice(0, idx + 1), copy, ...all.slice(idx + 1)]);
    };

    const reorder = (from, to) => list.change((all) => {
        const next = [...all];
        next.splice(to, 0, ...next.splice(from, 1));
        return next;
    });

    const updateOpen = (patch) => list.change((all) => all.map((f, i) => (i === open ? { ...f, ...patch } : f)));

    /**
     * Back to what the site has. A facet that isn't there yet goes, and its
     * editor with it. Asks when it takes more along than the facet you look at.
     */
    const discard = () => {
        if (!unsaved) return;
        if (!onlyThisOne && !window.confirm(
            `Discard all unsaved changes (${describeChanges(list.changes)})? You can't bring them back.`
        )) return;
        setNotice(null);
        const site = list.discard();
        const at = editing ? site.indexOf(twin(editing, site)) : -1;
        setPlace(at < 0 ? { view, open: null, field: null, was: -1 } : { view, open: at, field: null, was: null });
    };

    // A save can leave the index behind. Only the server knows, so ask it, and
    // let the banner speak up again.
    const afterSave = () => {
        setLater(false);
        refresh();
    };

    const save = async () => {
        if (saving || !unsaved) return;
        setNotice(null);
        try {
            // A draft belongs to its facet, so it follows it to a new slug.
            const slugs = await list.save();
            setDeckDrafts((all) => Object.fromEntries(
                Object.entries(all).filter(([slug]) => slugs[slug]).map(([slug, draft]) => [slugs[slug], draft])
            ));
            setJustSaved(true);
            afterSave();
        } catch (e) {
            setNotice(notSaved(e));
        }
    };

    // An edit takes "Saved" away for good, also when you undo it.
    useEffect(() => {
        if (unsaved) setJustSaved(false);
    }, [unsaved, justSaved]);
    const showSaved = justSaved && !unsaved;

    // For the Playground. A failure is for that screen to show.
    const saveDecks = async (patches) => {
        const site = await list.saveSettings(patches);
        afterSave();
        return site;
    };

    const broken = (f) => !isBlank(f) && Object.keys(validateFacet(f, facets)).length > 0;
    const issues = countInvalid(facets.filter((f) => !isBlank(f)));

    /** Open the first facet that can't be saved, at the field that says why. */
    const fixIssues = () =>
        go('facets', editing && broken(editing) ? open : facets.findIndex(broken), '[aria-invalid="true"]:enabled');

    const reindexNow = async () => {
        if (reindexing) return;
        setReindexing(true);
        setNotice(null);
        try {
            const done = await reindex();
            await refresh();
            // A failure that came up meanwhile stays, such as a save that was refused.
            if (done.mode === 'sync') setNotice((n) => (n?.type === 'error' ? n : { text: reindexed(done) }));
        } catch (e) {
            setNotice({ type: 'error', text: `Could not start the reindex: ${e.message}` });
        } finally {
            setReindexing(false);
        }
    };

    // A save and a Discard are about the whole list, so say what else goes
    // along when it is more than the facet in the editor.
    const { edited, added, deleted, moved } = list.changes;
    const onlyThisOne = editing && !moved && deleted.length === 0 && [...edited, ...added].every((f) => f === editing);
    const unsavedLabel = onlyThisOne ? 'Unsaved changes' : `Unsaved: ${describeChanges(list.changes)}`;

    const saveActions = (
        <>
            <button className="hof-btn" onClick={discard} type="button" aria-disabled={!unsaved}>
                Discard
            </button>
            {unsaved && issues > 0 ? (
                <button className="hof-btn hof-btn-primary" onClick={fixIssues} type="button">
                    Fix {issues} issue{issues === 1 ? '' : 's'}
                </button>
            ) : (
                <button className="hof-btn hof-btn-primary" onClick={save} type="button" aria-disabled={saving || !unsaved}>
                    {saving ? 'Saving…' : 'Save changes'}
                </button>
            )}
        </>
    );

    // Polling gives up when the session is gone, so there has to be a way to go on.
    const statsNotice = statsError && (
        <Notice
            type="error"
            action={<button className="hof-btn hof-btn-sm" type="button" onClick={refresh}>Try again</button>}
        >
            Could not load the index status: {statsError}
        </Notice>
    );

    const openSettings = () => go('settings');

    const helpButtonRef = useRef(null);
    const closeHelp = useCallback(() => setHelpOpen(false), []);

    return (
        <>
            <Shell
                views={views}
                view={view}
                // Facets reopens the facet you left; pressed again, it goes up to the list.
                onNavigate={(id) => go(id, id === 'facets' && view === 'facets' ? null : open)}
                version={bootstrap.version}
                proActive={bootstrap.proActive}
                stats={stats}
                statsError={statsError}
                avgMs={telemetry?.resolver?.avg_ms}
                actions={(
                    <button
                        ref={helpButtonRef}
                        type="button"
                        className="hof-btn hof-btn-help"
                        aria-haspopup="dialog"
                        aria-expanded={helpOpen}
                        onClick={() => setHelpOpen(true)}
                    >
                        Help
                    </button>
                )}
            >
                {view === 'dashboard' && statsNotice}
                {view === 'dashboard' && <TypesOff facets={saved} stats={stats} onOpenSettings={openSettings} />}
                {view === 'dashboard' && (
                    <Dashboard
                        facets={facets}
                        saved={saved}
                        siteSlug={list.siteSlug}
                        stats={stats}
                        productsIndexed={bootstrap.productsIndexed}
                        woocommerceActive={bootstrap.woocommerceActive}
                        availableDisplays={bootstrap.availableDisplays}
                        telemetry={telemetry}
                        onCreateFacet={() => addFacet()}
                        onOpenBlueprint={views.some((v) => v.id === 'blueprint') ? () => go('blueprint') : null}
                        onOpenFacets={() => go('facets', null)}
                    />
                )}

                {view === 'facets' && (
                    <div className="hof-view-facets">
                        <span className="hof-sr-only" role="status">{showSaved && 'Saved.'}</span>
                        {editing ? (
                            <div className="hof-view-header">
                                <div className="hof-view-heading">
                                    <button className="hof-btn hof-btn-ghost" onClick={() => go('facets', null)} type="button">
                                        <IconArrowLeft size={14} stroke={1.75} aria-hidden="true" /> Facets
                                    </button>
                                </div>
                                <div className="hof-view-actions">
                                    <SaveState unsaved={unsaved && unsavedLabel} justSaved={justSaved} />
                                    {saveActions}
                                </div>
                            </div>
                        ) : (
                            <ViewHeader
                                title="Facets"
                                lede="Filters and search for any post type. Click one to edit it and watch it work."
                                actions={(
                                    <>
                                        {suggesters.map((s) => (
                                            <button
                                                key={s.id}
                                                className="hof-btn"
                                                onClick={() => addSuggested(s)}
                                                type="button"
                                                title={`Add the facets ${s.name} suggests for your site`}
                                                aria-disabled={adding !== null}
                                            >
                                                <IconPlus size={14} stroke={1.75} aria-hidden="true" />
                                                {adding === s.id ? 'Adding…' : `${s.name} facets`}
                                            </button>
                                        ))}
                                        <button
                                            ref={newFacetButton}
                                            className={`hof-btn ${unsaved ? '' : 'hof-btn-primary'}`}
                                            onClick={() => addFacet()}
                                            type="button"
                                        >
                                            <IconPlus size={14} stroke={1.75} aria-hidden="true" />
                                            New facet
                                        </button>
                                        {(unsaved || showSaved) && (
                                            // Together, also when there is no room for all in one row.
                                            <div className="hof-view-actions">
                                                <SaveState unsaved={unsaved && unsavedLabel} justSaved />
                                                {unsaved && saveActions}
                                            </div>
                                        )}
                                    </>
                                )}
                            />
                        )}

                        {notice && <FacetsNotice {...notice} />}

                        {statsNotice}

                        <TypesOff facets={editing ? [editing] : saved} stats={stats} onOpenSettings={openSettings} />

                        {stats?.stale && !stats.background.running && !later && (
                            <div className="hof-banner" role="status">
                                <span>
                                    Your filters are behind your latest changes. Shoppers get the old results until
                                    you reindex.
                                </span>
                                <button
                                    className="hof-btn hof-btn-primary"
                                    type="button"
                                    onClick={reindexNow}
                                    aria-disabled={reindexing}
                                >
                                    <IconRefresh size={14} stroke={1.75} aria-hidden="true" className={reindexing ? 'hof-spin' : ''} />
                                    {reindexing ? 'Reindexing…' : 'Reindex now'}
                                </button>
                                <button className="hof-btn hof-btn-ghost" type="button" onClick={() => setLater(true)}>
                                    Later
                                </button>
                            </div>
                        )}

                        {editing ? (
                            <section className="hof-facets-content">
                                <FacetEditor
                                    facet={editing}
                                    onChange={updateOpen}
                                    onDelete={() => deleteAt(open)}
                                    allFacets={facets}
                                    saved={saved}
                                    savedSlug={list.siteSlug(editing)}
                                    availableDisplays={bootstrap.availableDisplays}
                                    postTypes={stats?.post_types ?? null}
                                    stats={stats}
                                    onOpenTokens={() => go('tokens')}
                                />
                            </section>
                        ) : (
                            <FacetsList
                                facets={facets}
                                savedNames={savedNames}
                                availableDisplays={bootstrap.availableDisplays}
                                stats={stats}
                                suggestions={pickSuggestions(rawSuggestions, facets, stats)}
                                onOpen={(idx) => go('facets', idx)}
                                onAdd={() => addFacet()}
                                onAddSuggestion={addFacet}
                                onDuplicate={duplicateAt}
                                onDelete={deleteAt}
                                onMove={reorder}
                            />
                        )}
                    </div>
                )}

                {view === 'tokens' && (
                    <DesignTokens
                        saved={tokens}
                        draft={tokensDraft}
                        onDraft={setTokensDraft}
                        onSaved={setTokens}
                        facets={saved}
                    />
                )}

                {view === 'blueprint' && (
                    <Blueprint
                        facets={deckFacets}
                        drafts={deckDrafts}
                        onDrafts={setDeckDrafts}
                        onSaveSettings={saveDecks}
                    />
                )}

                {view === 'indexer' && (
                    <Indexer
                        facets={saved}
                        stats={stats}
                        error={statsError}
                        availableDisplays={bootstrap.availableDisplays}
                        onRefresh={refresh}
                        onOpenSettings={openSettings}
                    />
                )}

                {view === 'queryloops' && <QueryLoops postTypes={stats?.post_types} onTelemetry={setTelemetry} />}

                {view === 'seo' && <SeoSettings seo={seo} />}

                {view === 'license' && <LicenseSettings />}

                {view === 'settings' && (
                    <Settings bootstrap={bootstrap} saved={saved} stats={stats} onPostTypesChanged={refresh} />
                )}
            </Shell>
            <HelpDrawer
                open={helpOpen}
                onClose={closeHelp}
                view={view}
                facetsScreen={editing ? 'editor' : 'list'}
                proActive={!!bootstrap.proActive}
                returnFocusRef={helpButtonRef}
            />
        </>
    );
}

// Where your facets stand, next to the button that saves them. `unsaved` says
// what isn't saved yet, or is false.
function SaveState({ unsaved, justSaved }) {
    const [tone, label] = (unsaved && ['hof-pill-busy', unsaved])
        || (justSaved && ['hof-pill-good', 'Saved'])
        || ['', 'No changes'];
    return <span className={`hof-pill ${tone}`.trim()}><i aria-hidden="true" />{label}</span>;
}
