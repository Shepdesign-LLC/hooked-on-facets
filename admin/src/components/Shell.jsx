import { useEffect, useRef } from 'react';
import { indexStatus } from '../lib/indexStatus.js';
import { SECTION_ORDER } from '../lib/views.js';
import IndexStatusPill from './IndexStatusPill.jsx';

// Brand mark: three isometric planes, lit from above, with a coral spark.
// It uses the fixed brand colors, never --hof-primary: a site that saves its
// own primary color must not recolor the logo (BRAND.md). The paths match
// MenuRegistrar::MARK_PLANES, so the header and WordPress's menu show one logo.
function Mark() {
    return (
        <svg className="hof-mark" viewBox="0 0 20 20" role="img" aria-label="hooked on facets">
            <path d="M10 3.4L17 7.44L10 11.48L3 7.44Z" fill="var(--hof-color-purple-400)" />
            <path d="M3 7.44L10 11.48L10 19.57L3 15.52Z" fill="var(--hof-color-hook-purple)" />
            <path d="M17 7.44L17 15.52L10 19.57L10 11.48Z" fill="var(--hof-color-purple-700)" />
            <circle cx="10" cy="2.6" r="2.1" fill="var(--hof-color-facet-coral)" />
        </svg>
    );
}

/**
 * The app frame inside WordPress's content area: a top bar, and a vertical
 * rail carrying every screen in three groups with a footer showing version,
 * plan and index state. Below 900px the rail becomes a horizontal strip.
 * WordPress's own sidebar and admin bar are left alone.
 */
export default function Shell({
    views, view, onNavigate, version, proActive, stats, statsError = null, avgMs, actions = null, children,
}) {
    const plan = proActive ? 'Pro' : 'Free';
    const index = indexStatus(stats, statsError);

    // A press can remove the button that was pressed: it opens another screen,
    // or its notice is done. The browser then drops focus on the page body,
    // where a keyboard user has to start over, so hand it to the screen. React
    // reports no blur for an element it removes, so `focused` still has it.
    const main = useRef(null);
    const focused = useRef(null);
    useEffect(() => {
        if (!focused.current || focused.current.isConnected) return;
        focused.current = null;
        main.current.focus({ preventScroll: true });
    });

    // On a phone the rail is a strip that scrolls. It shows the screen you are
    // on, also after the phone is turned.
    const rail = useRef(null);
    useEffect(() => {
        const reveal = () => {
            const strip = rail.current.getBoundingClientRect();
            const item = rail.current.querySelector('[aria-current="page"]')?.getBoundingClientRect();
            if (item && (item.left < strip.left || item.right > strip.right)) {
                rail.current.scrollLeft += item.left - strip.left - 16;
            }
        };
        reveal();
        window.addEventListener('resize', reveal);
        return () => window.removeEventListener('resize', reveal);
    }, [view]);

    return (
        <div
            className="hof"
            onFocus={(e) => { focused.current = e.target; }}
            onBlur={() => { focused.current = null; }}
        >
            <header className="hof-topbar">
                <Mark />
                <span className="hof-wordmark">hooked on facets</span>
                <div className="hof-topbar-right">
                    <IndexStatusPill
                        stats={stats}
                        error={statsError}
                        onOpen={view === 'indexer' ? null : () => onNavigate('indexer')}
                    />
                    <span className={`hof-pill ${proActive ? 'hof-pill-pro' : ''}`}>{plan}</span>
                    {actions}
                </div>
            </header>

            <div className="hof-shell">
                <nav ref={rail} className="hof-rail" aria-label="hooked on facets">
                    {SECTION_ORDER.map((section) => {
                        const items = views.filter((v) => v.section === section);
                        if (items.length === 0) return null;
                        return (
                            <div key={section} className="hof-rail-group" role="group" aria-label={section}>
                                <span className="hof-rail-label" aria-hidden="true">{section}</span>
                                {items.map(({ id, label, Icon }) => (
                                    <button
                                        key={id}
                                        type="button"
                                        className="hof-rail-item"
                                        aria-current={view === id ? 'page' : undefined}
                                        onClick={() => onNavigate(id)}
                                    >
                                        <Icon size={15} stroke={1.75} aria-hidden="true" />
                                        {label}
                                    </button>
                                ))}
                            </div>
                        );
                    })}
                    <div className="hof-rail-foot">
                        <b>v{version || '0.1.0'}</b>
                        {plan}
                        <br />{index.label}
                        {index.tone === 'good' && typeof avgMs === 'number' && ` · ${avgMs.toFixed(1)} ms`}
                    </div>
                </nav>

                <main ref={main} className="hof-view" tabIndex={-1}>{children}</main>
            </div>
        </div>
    );
}
