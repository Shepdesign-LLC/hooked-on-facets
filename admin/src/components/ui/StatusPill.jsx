// Where a facet stands, in the same words on every screen. The first five come
// from GET /indexer/stats; `off` is a facet whose post type is switched off,
// `ready` one that has nothing to index, `unsaved` one that isn't on the site
// yet, and `draft` one that still misses its name or source. The last two have
// a type that this site can't show.
const STATUS = {
    indexed:  ['hof-pill-good', 'Indexed'],
    indexing: ['hof-pill-busy', 'Indexing'],
    stale:    ['hof-pill-busy', 'Needs a reindex'],
    pending:  ['hof-pill-busy', 'Not indexed yet'],
    empty:    ['', 'No values'],
    off:      ['', 'Post type off'],
    ready:    ['hof-pill-good', 'Ready'],
    unsaved:  ['', 'Unsaved'],
    draft:    ['', 'Draft'],
    pro:      ['hof-pill-busy', 'Needs Pro'],
    unavailable: ['', 'Not available'],
};

export default function StatusPill({ status, percent = null }) {
    const [className, label] = STATUS[status] || STATUS.pending;
    return (
        <span className={`hof-pill ${className}`.trim()}>
            <i aria-hidden="true" />
            {label}{status === 'indexing' && percent !== null && ` ${Math.round(percent)}%`}
        </span>
    );
}
