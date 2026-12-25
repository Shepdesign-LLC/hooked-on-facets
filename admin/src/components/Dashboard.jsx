import {
    IconArrowRight,
    IconArrowsShuffle,
    IconBookmark,
    IconCalendar,
    IconCircleDot,
    IconCirclesRelation,
    IconFilter,
    IconHierarchy2,
    IconMessageChatbot,
    IconPalette,
    IconPlus,
    IconRotateClockwise2,
    IconRuler2,
    IconSearch,
    IconSelector,
    IconSparkles,
    IconTarget,
    IconToggleLeft,
} from '@tabler/icons-react';
import { displayLabel, facetStatus, sourceLabel, switchedOff } from '../lib/facets.js';
import { fmt } from '../lib/format.js';
import { isAvailable, typeDef } from '../lib/sources.js';
import Stat from './ui/Stat.jsx';
import StatusPill from './ui/StatusPill.jsx';
import Tip from './ui/Tip.jsx';

const AVG_TIP =
    'How long the index takes to answer a filter, measured on your site. Under 50 ms means a filter change feels instant.';

const ZERO_TIP =
    "Combinations shoppers tried that returned zero results. Each one is a product you don't stock, a value that's " +
    'mis-tagged, or a facet that could hide values with no results.';

const FACET_ICONS = {
    checkbox:       IconFilter,
    radio:          IconCircleDot,
    dropdown:       IconSelector,
    hierarchy:      IconHierarchy2,
    range:          IconRuler2,
    date_range:     IconCalendar,
    toggle:         IconToggleLeft,
    search:         IconSearch,
    swatch:         IconTarget,
    swiper:         IconArrowsShuffle,
    spin_the_wheel: IconRotateClockwise2,
    matrix:         IconCirclesRelation,
    saved_bin:      IconBookmark,
    ask:            IconMessageChatbot,
    visual_dna:     IconPalette,
};

const plural = (n, word) => `${word}${n === 1 ? '' : 's'}`;

/** Where one facet stands, or null while only the index could tell and hasn't answered yet. */
function statusOf(facet, savedNames, stats, available) {
    const status = facetStatus(facet, stats, savedNames, available);
    return status === 'pending' && !stats ? null : status;
}

/**
 * What to do next: add a facet, save it, place it, and then see it work.
 * Nothing places facets by itself, so never promise that they show up.
 * `facets` and `saved` count only what this site can show; `off` says that the
 * rest has its post type switched off, `needPro` that it is waiting for Pro.
 */
function heroCopy({ facets, saved, off, needPro, loops, hits, page }) {
    if (saved > 0 && loops > 0) {
        return {
            live: true,
            eyebrow: 'Live',
            headline: `Your facets filter ${fmt(loops)} ${plural(loops, 'list')} on your site.`,
            sub: `Filtered ${fmt(hits)} ${plural(hits, 'time')} so far. A new facet shows up where you place it: `
                + 'with a block, a shortcode or your page builder.',
        };
    }
    if (saved > 0) {
        return {
            eyebrow: 'Almost there',
            headline: `Place your facets on ${page}.`,
            sub: 'Open a facet to copy its shortcode, or add it with a block or your page builder. Already placed? '
                + 'Numbers show up here once someone filters.',
        };
    }
    if (facets > 0) {
        return {
            eyebrow: 'Not saved yet',
            headline: `Save your facets, then place them on ${page}.`,
            sub: 'Use a block, a shortcode or your page builder. Each facet shows you how, below its settings.',
        };
    }
    if (off) {
        return {
            eyebrow: 'Post type off',
            headline: 'Your facets have nothing to show.',
            sub: 'Their post type is off in Settings. Turn it on and their values come back.',
        };
    }
    if (needPro) {
        return {
            eyebrow: 'Needs Pro',
            headline: 'Your facets need the Pro add-on.',
            sub: "Shoppers don't see them without it. Turn Pro on, or open a facet and pick another type.",
        };
    }
    return {
        eyebrow: 'Getting started',
        headline: `Add a facet, then place it on ${page}.`,
        sub: 'Use a block, a shortcode or your page builder. Each facet shows you how, below its settings.',
    };
}

export default function Dashboard({
    facets, saved, siteSlug, stats, productsIndexed, woocommerceActive, availableDisplays = null, telemetry,
    onCreateFacet, onOpenBlueprint = null, onOpenFacets,
}) {
    const savedNames  = saved.map((f) => f.name);
    // A search looks in every post type, so it has nothing left once all are off.
    const off         = (f) => !!switchedOff(f, stats) || stats?.post_types?.length === 0;
    const works       = (f) => isAvailable(f.display, availableDisplays) && !off(f);
    const total       = facets.length;
    const unsaved     = facets.filter((f) => !siteSlug(f)).length;
    const loops       = telemetry?.loops?.count ?? 0;
    const resolver    = telemetry?.resolver ?? {};
    const sampleSize  = resolver.sample_size ?? 0;
    const analytics   = telemetry?.facets ?? { usage: [], top_values: {}, zero_results: [], total: 0 };
    const hero        = heroCopy({
        facets: facets.filter(works).length,
        saved: saved.filter(works).length,
        off: facets.some(off),
        needPro: facets.some((f) => !works(f) && typeDef(f.display)?.pro),
        loops,
        hits: telemetry?.loops?.total_hits ?? 0,
        page: woocommerceActive ? 'your shop page' : 'a page',
    });

    return (
        <div className="hof-dash">
            <section className="hof-dash-hero">
                <div className="hof-dash-hero-text">
                    <p className="hof-eyebrow">
                        <span className={`hof-live-dot ${hero.live ? '' : 'hof-live-dot-muted'}`} aria-hidden="true"></span>
                        <span>{hero.eyebrow}</span>
                    </p>
                    <h1 className="hof-dash-headline">{hero.headline}</h1>
                    <p className="hof-dash-sub">{hero.sub}</p>
                </div>
                <div className="hof-dash-actions">
                    <button type="button" className="hof-btn hof-btn-primary" onClick={onCreateFacet}>
                        <IconPlus size={14} stroke={1.75} aria-hidden="true" />
                        New facet
                    </button>
                    {onOpenBlueprint && (
                        <button type="button" className="hof-btn" onClick={onOpenBlueprint}>
                            <IconSparkles size={14} stroke={1.75} aria-hidden="true" />
                            Open Playground
                        </button>
                    )}
                </div>
            </section>

            <div className="hof-dash-stats">
                <Stat
                    label={sampleSize > 0 ? `Filter speed · last ${fmt(sampleSize)}` : 'Filter speed'}
                    tip={AVG_TIP}
                    value={typeof resolver.avg_ms === 'number' ? msStat(resolver.avg_ms) : null}
                    empty="Shows up once shoppers use a filter."
                />
                {woocommerceActive ? (
                    <Stat label="Products indexed" value={fmt(stats ? stats.totals.products : productsIndexed)} />
                ) : (
                    <Stat label="Items indexed" value={fmt(stats?.totals.objects)} />
                )}
                <Stat
                    label="Saved facets"
                    value={<><span>{fmt(saved.length)}</span>{unsaved > 0 && <span className="hof-stat-unit">+ {fmt(unsaved)} unsaved</span>}</>}
                />
            </div>

            <Analytics analytics={analytics} resolver={resolver} saved={saved} works={works} />

            <div className="hof-dash-section-head">
                <h2 className="hof-dash-section-label">Your facets</h2>
                {total > 0 && onOpenFacets && (
                    <button type="button" className="hof-btn hof-btn-ghost hof-btn-sm" onClick={onOpenFacets}>
                        Manage <IconArrowRight size={14} stroke={1.75} aria-hidden="true" />
                    </button>
                )}
            </div>

            {total === 0 ? (
                <p className="hof-dash-empty">No facets yet. The ones you add are listed here, with their status.</p>
            ) : (
                <ul className="hof-dash-facets">
                    {facets.map((f, i) => {
                        const Icon = FACET_ICONS[f.display] || IconFilter;
                        const status = statusOf(f, savedNames, stats, availableDisplays);
                        return (
                            <li key={i} className="hof-dash-facet" data-hof-draft={status === 'draft' ? '1' : undefined}>
                                <span className="hof-dash-facet-icon" aria-hidden="true">
                                    <Icon size={18} stroke={1.75} />
                                </span>
                                <div className="hof-dash-facet-text">
                                    <p className="hof-dash-facet-name">{f.label || f.name || 'Untitled'}</p>
                                    <p className="hof-dash-facet-source">{sourceLabel(f) || 'No source picked yet'}</p>
                                </div>
                                <span className="hof-chip">{displayLabel(f.display)}</span>
                                {status && <StatusPill status={status} percent={stats?.background.percent} />}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}

// Usage analytics from the telemetry snapshot: facet/value popularity,
// zero-result combos, latency percentiles, and unused facets. Nothing here
// renders until there is something real to show. Shoppers use the facets as they
// are on the site, so this goes by `saved`, not by what is being worked on.
function Analytics({ analytics, resolver, saved, works }) {
    // The counts are from when the page was loaded. A facet may be gone since.
    const find  = (slug) => saved.find((f) => f.name === slug);
    const usage = (analytics.usage || []).filter((u) => find(u.facet));
    const zero  = (analytics.zero_results || []).filter((z) => z.filters.every(({ facet }) => find(facet)));
    const hasData = usage.length > 0 || zero.length > 0;

    // Unused facets: on the site but never applied by a shopper. Only
    // meaningful once shoppers have used *something*; before that every
    // facet would be flagged. One that needs Pro, or whose post type is off,
    // can't be used at all.
    const usedNames = new Set(usage.map((u) => u.facet));
    const unused = (f) => f.source && works(f) && !usedNames.has(f.name);
    const dead = hasData ? saved.filter(unused).map((f) => f.label || f.name) : [];

    const speed = [
        ['Typical (p50)', resolver.p50_ms],
        ['Slow (p95)', resolver.p95_ms],
        ['Slowest (p99)', resolver.p99_ms],
    ].filter(([, ms]) => ms !== null && ms !== undefined);

    const maxUsage = usage.reduce((m, u) => Math.max(m, u.count), 0) || 1;

    // The counts are kept under slugs. Shoppers and owners know the labels.
    const nameOf = (slug) => find(slug).label || slug;
    const inWords = (filters) => filters.map(({ facet, values }) => (
        values.length ? `${nameOf(facet)}: ${values.join(', ')}` : find(facet).settings?.on_label || nameOf(facet)
    )).join(' + ');

    return (
        <>
            <h2 className="hof-dash-section-label">Shopper activity</h2>

            {speed.length > 0 && (
                <div className="hof-dash-stats">
                    {speed.map(([label, ms]) => <Stat key={label} label={label} value={msStat(ms)} />)}
                </div>
            )}

            {!hasData ? (
                <p className="hof-dash-empty">
                    Nothing yet. As shoppers use your filters, you&apos;ll see what they reach for here.
                </p>
            ) : (
                <div className="hof-analytics-grid">
                    <section className="hof-analytics-card">
                        <h3 className="hof-analytics-title">Most-used facets</h3>
                        {usage.length === 0 ? (
                            <p className="hof-analytics-muted">No facet usage yet.</p>
                        ) : (
                            <ul className="hof-analytics-bars">
                                {usage.slice(0, 8).map((u) => (
                                    <li key={u.facet} className="hof-analytics-bar-row">
                                        <span className="hof-analytics-bar-label">{nameOf(u.facet)}</span>
                                        <span className="hof-analytics-bar-track">
                                            <span
                                                className="hof-analytics-bar-fill"
                                                style={{ width: `${Math.round((u.count / maxUsage) * 100)}%` }}
                                            />
                                        </span>
                                        <span className="hof-analytics-bar-count">{fmt(u.count)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section className="hof-analytics-card">
                        <h3 className="hof-analytics-title">Filters that find nothing<Tip text={ZERO_TIP} /></h3>
                        {zero.length === 0 ? (
                            <p className="hof-analytics-muted">Every filter so far found something.</p>
                        ) : (
                            <ul className="hof-analytics-list">
                                {zero.slice(0, 8).map((z) => (
                                    <li key={z.signature} className="hof-analytics-list-row">
                                        <span className="hof-analytics-sig" title={inWords(z.filters)}>{inWords(z.filters)}</span>
                                        <span className="hof-chip">{fmt(z.count)}×</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </div>
            )}

            {dead.length > 0 && (
                <p className="hof-analytics-dead">
                    <strong>{fmt(dead.length)} {plural(dead.length, 'facet')} not used yet:</strong>{' '}
                    {dead.slice(0, 6).join(', ')}{dead.length > 6 ? '…' : ''}. Check that{' '}
                    {dead.length === 1 ? 'it is' : 'they are'} on a page shoppers visit, or remove {dead.length === 1 ? 'it' : 'them'}.
                </p>
            )}
        </>
    );
}

function msStat(ms) {
    return <><span>{Number(ms).toFixed(1)}</span><span className="hof-stat-unit">ms</span></>;
}
