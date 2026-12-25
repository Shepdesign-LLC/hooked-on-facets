// The top of a screen: its title, one plain sentence about it, and the actions
// that apply to the whole screen.
export default function ViewHeader({ title, lede = null, actions = null }) {
    return (
        <header className="hof-view-header">
            <div className="hof-view-heading">
                <h2 className="hof-view-title">{title}</h2>
                {lede && <p className="hof-lede">{lede}</p>}
            </div>
            {actions && <div className="hof-view-actions">{actions}</div>}
        </header>
    );
}
