import {
    IconArrowDown,
    IconArrowLeft,
    IconArrowRight,
    IconPalette,
    IconPlayerPlay,
    IconSparkles,
} from '@tabler/icons-react';

// Static, illustrative previews for displays the admin can't run live
// (signature Pro displays and view-only types). The live-data preview for
// everything else lives in LivePreview.jsx.
export default function StaticPreview({ facet }) {
    const label = facet.label || facet.name || 'Untitled facet';

    if (facet.display === 'swiper') {
        return (
            <div className="hof-preview">
                <div className="hof-preview-label">{label}</div>
                <div className="hof-preview-swiper">
                    <div className="hof-preview-swiper-card hof-preview-swiper-card-back hof-preview-swiper-card-back-2"></div>
                    <div className="hof-preview-swiper-card hof-preview-swiper-card-back hof-preview-swiper-card-back-1"></div>
                    <div className="hof-preview-swiper-card">
                        <p className="hof-preview-swiper-card-meta">{label} · 1 of 12</p>
                        <p className="hof-preview-swiper-card-label">Top card</p>
                    </div>
                </div>
                <div className="hof-preview-swiper-controls">
                    <span className="hof-preview-swiper-btn hof-preview-swiper-btn-skip">
                        <IconArrowLeft size={16} stroke={1.75} aria-hidden="true" />
                    </span>
                    <span className="hof-preview-swiper-btn hof-preview-swiper-btn-include">
                        <IconArrowRight size={16} stroke={1.75} aria-hidden="true" />
                    </span>
                </div>
                <p className="hof-preview-note">
                    Shoppers swipe right to keep a value and left to skip it. Each card shows the color or image
                    of its term.
                </p>
            </div>
        );
    }

    if (facet.display === 'spin_the_wheel') {
        return (
            <div className="hof-preview">
                <div className="hof-preview-label">{label}</div>
                <div className="hof-preview-wheel">
                    <span className="hof-preview-wheel-pointer" />
                    <div className="hof-preview-wheel-dial" />
                    <span className="hof-preview-wheel-spin">Spin</span>
                </div>
                <p className="hof-preview-note">
                    Shoppers spin to land on one value, or pick one themselves.
                </p>
            </div>
        );
    }

    if (facet.display === 'saved_bin') {
        return (
            <div className="hof-preview">
                <div className="hof-preview-label">{label}</div>
                <ul className="hof-preview-bin">
                    <li className="hof-preview-bin-item">Trail Runner <span>×</span></li>
                    <li className="hof-preview-bin-item">Court Classic <span>×</span></li>
                </ul>
                <label className="hof-preview-bin-toggle">
                    <input type="checkbox" readOnly /> Show only saved (2)
                </label>
                <p className="hof-preview-note">
                    Shoppers save items with a button or by dragging, then show only those. Their browser
                    remembers them. Add the button with <code>[hof_bin_button]</code>.
                </p>
            </div>
        );
    }

    if (facet.display === 'matrix') {
        const rows = [
            { name: 'Waterproof', weight: 1.0, on: true },
            { name: 'Wireless',   weight: 0.6, on: true },
            { name: 'Foldable',   weight: 0.3, on: false },
        ];
        return (
            <div className="hof-preview">
                <div className="hof-preview-label">{label}</div>
                <ul className="hof-preview-matrix">
                    {rows.map((r) => (
                        <li key={r.name} className={`hof-preview-matrix-row${r.on ? ' is-on' : ''}`}>
                            <span className="hof-preview-matrix-dot" />
                            <span className="hof-preview-matrix-name">{r.name}</span>
                            <span className="hof-preview-matrix-bar" style={{ width: `${r.weight * 100}%` }} />
                        </li>
                    ))}
                </ul>
                <p className="hof-preview-note">
                    Shoppers stack values. An item has to match all of them.
                </p>
            </div>
        );
    }

    if (facet.display === 'visual_dna') {
        const settings = (facet.settings && typeof facet.settings === 'object') ? facet.settings : {};
        const ready = !!settings.target_facet;
        return (
            <div className="hof-preview">
                <div className="hof-preview-label">{label}</div>
                <div className="hof-preview-visual-drop">
                    <IconArrowDown className="hof-preview-visual-icon" size={16} stroke={1.75} aria-hidden="true" />
                    <span>
                        Drop · paste URL ·{' '}
                        <IconPalette className="hof-preview-visual-icon" size={14} stroke={1.75} aria-hidden="true" /> pick
                    </span>
                </div>
                <div className="hof-preview-visual-result">
                    <span className="hof-preview-visual-swatch" style={{ background: '#c84a2d' }} aria-hidden="true"></span>
                    <span className="hof-preview-visual-readout">
                        <code>#c84a2d</code>
                        <span className="hof-preview-visual-match">
                            <span className="hof-preview-visual-dot" style={{ background: '#f97316' }} aria-hidden="true"></span>
                            orange
                        </span>
                    </span>
                </div>
                <p className="hof-preview-note">
                    {ready
                        ? 'Shoppers pick a color or drop a photo and see the products whose images come closest. '
                            + 'Until the images are indexed, the color facet filters by its closest color.'
                        : 'Pick a target color facet first.'}
                </p>
            </div>
        );
    }

    if (facet.display === 'ask') {
        const settings = (facet.settings && typeof facet.settings === 'object') ? facet.settings : {};
        return (
            <div className="hof-preview">
                <div className="hof-preview-label">{label}</div>
                <div className="hof-preview-ask-input">
                    <IconSparkles className="hof-preview-ask-icon" size={16} stroke={1.75} aria-hidden="true" />
                    <span className="hof-preview-ask-placeholder">
                        {settings.placeholder || 'Describe what you\'re looking for…'}
                    </span>
                    <span className="hof-preview-ask-send">
                        <IconPlayerPlay size={14} stroke={1.75} aria-hidden="true" />
                    </span>
                </div>
                <div className="hof-preview-ask-heard">
                    <span className="hof-preview-ask-heard-label">I heard:</span>
                    <span className="hof-preview-ask-chip">color: red <em>×</em></span>
                    <span className="hof-preview-ask-chip">price: ≤50 <em>×</em></span>
                </div>
                <p className="hof-preview-note">
                    Shoppers can keep asking, and tap a chip to drop that filter.
                    The key goes under Settings → Ask.
                </p>
            </div>
        );
    }

    if (facet.display === 'pagination') {
        const settings = (facet.settings && typeof facet.settings === 'object') ? facet.settings : {};
        const showFL = settings.show_first_last !== false;
        const showPN = settings.show_prev_next !== false;
        return (
            <div className="hof-preview">
                <div className="hof-preview-label">{label}</div>
                <div className="hof-preview-pagination">
                    {showFL && <span className="hof-preview-page">«</span>}
                    {showPN && <span className="hof-preview-page">‹</span>}
                    <span className="hof-preview-page">1</span>
                    <span className="hof-preview-page hof-preview-page-current">2</span>
                    <span className="hof-preview-page">3</span>
                    <span className="hof-preview-page-gap">…</span>
                    <span className="hof-preview-page">12</span>
                    {showPN && <span className="hof-preview-page">›</span>}
                    {showFL && <span className="hof-preview-page">»</span>}
                </div>
                <p className="hof-preview-note">
                    Shows on your site when results span more than one page. Click a number to jump.
                    Filters stay on.
                </p>
            </div>
        );
    }

    // A type that another plugin adds: there is no picture of it.
    return null;
}
