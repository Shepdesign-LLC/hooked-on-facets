// Small display formatters shared by the admin screens.

const nf = new Intl.NumberFormat('en-US');

/** 1234 → "1,234"; a missing number → "-". */
export function fmt(n) {
    if (typeof n !== 'number' || !Number.isFinite(n)) return '-';
    return nf.format(n);
}

/** "Hats &amp; Gloves", as WordPress stores a name → "Hats & Gloves", as a page shows it. */
export const plainName = (stored) => new DOMParser().parseFromString(stored, 'text/html').body.textContent;

/** Unix seconds → "just now", "5m ago", "2h ago", "3d ago", "2mo ago". */
export function ago(ts, now = Date.now() / 1000) {
    const seconds = Math.floor(now - ts);
    if (seconds < 5) return 'just now';
    if (seconds < 60) return `${seconds}s ago`;
    const mins = Math.floor(seconds / 60);
    if (mins < 60) return `${mins}m ago`;
    const hours = Math.floor(mins / 60);
    if (hours < 24) return `${hours}h ago`;
    const days = Math.floor(hours / 24);
    if (days < 30) return `${days}d ago`;
    return `${Math.floor(days / 30)}mo ago`;
}

/** Seconds → "19.4 s", or "2 min 5 s" past a minute. */
export function duration(seconds) {
    if (!Number.isFinite(seconds) || seconds < 0) return '';
    if (seconds < 60) return `${seconds.toFixed(1)} s`;
    const m = Math.floor(seconds / 60);
    return `${m} min ${Math.round(seconds - m * 60)} s`;
}

/** What a reindex that ran while you waited did → "Reindexed 1,596 items in 19.4 s." */
export function reindexed({ indexed, elapsed }) {
    return `Reindexed ${fmt(indexed)} item${indexed === 1 ? '' : 's'} in ${duration(elapsed)}.`;
}
