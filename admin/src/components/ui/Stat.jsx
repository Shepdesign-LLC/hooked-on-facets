import Tip from './Tip.jsx';

// One number with its name. Without a number yet, `empty` says when there will be one.
export default function Stat({ label, tip = null, value, empty = null }) {
    return (
        <div className="hof-stat">
            <p className="hof-eyebrow">{label}{tip && <Tip text={tip} />}</p>
            {value === null
                ? <p className="hof-analytics-muted">{empty}</p>
                : <p className="hof-stat-value">{value}</p>}
        </div>
    );
}
