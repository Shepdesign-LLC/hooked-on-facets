import { indexStatus } from '../lib/indexStatus.js';
import Tip from './ui/Tip.jsx';

const COPY =
    'Filters read a fast lookup table instead of searching all your content. It updates when you edit something. ' +
    'A new facet, a different source, a bulk import and some updates of this plugin need a reindex, which you start ' +
    'on the Indexer screen. Until then shoppers get the old results.';

/**
 * The state of the whole index. `explain` adds the "?" that says what an index
 * is. With `onOpen` the words are a button to the screen where you can act.
 */
export default function IndexStatusPill({ stats, error = null, explain = true, onOpen = null }) {
    const { tone, label } = indexStatus(stats, error);

    return (
        <span className={`hof-pill ${tone && `hof-pill-${tone}`}`.trim()}>
            <i aria-hidden="true" />
            {onOpen ? <button type="button" className="hof-pill-open" onClick={onOpen}>{label}</button> : label}
            {explain && <Tip text={COPY} align="left" />}
        </span>
    );
}
