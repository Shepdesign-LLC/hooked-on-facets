import { useEffect, useRef, useState } from 'react';
import { IconAlertTriangle, IconCheck } from '@tabler/icons-react';
import { activateLicense, deactivateLicense, getLicense } from '../api.js';
import Notice from './ui/Notice.jsx';
import ViewHeader from './ui/ViewHeader.jsx';

// Pro 1.4+ licenses through Creem: the admin enters the key from their
// receipt here and Pro activates it through the Shepdesign license server.
// An older Pro reports another provider; it gets a prompt to update.

const formatDate = (iso) => {
    const d = new Date(`${iso}T00:00:00`);
    return Number.isNaN(d.getTime())
        ? iso
        : d.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });
};

function StatusRow({ status, tone, label, meta, detail }) {
    const StatusIcon = tone === 'ok' ? IconCheck : IconAlertTriangle;
    return (
        <div className={`hof-ai-settings-row hof-ai-settings-row--${tone}`} data-status={status}>
            <span className="hof-ai-settings-row-icon">
                <StatusIcon size={16} stroke={1.75} aria-hidden="true" />
            </span>
            <div>
                <p className="hof-ai-settings-row-line"><strong>{label}</strong></p>
                {meta && <p className="hof-ai-settings-row-sub hof-license-meta">{meta}</p>}
                <p className="hof-ai-settings-row-sub">{detail}</p>
            </div>
        </div>
    );
}

// --- Creem (Pro 1.4+) -------------------------------------------------------

const CREEM_STATUS = {
    active:        { tone: 'ok',   label: 'Active' },
    expired:       { tone: 'warn', label: 'Expired' },
    disabled:      { tone: 'warn', label: 'Disabled' },
    invalid:       { tone: 'warn', label: 'Key not recognized' },
    not_activated: { tone: 'warn', label: 'Not activated' },
    unconfigured:  { tone: 'warn', label: 'Licensing isn\'t set up' },
};

const CREEM_DETAIL = {
    active:        'Pro is licensed on this site. Updates arrive on the WordPress Updates screen.',
    expired:       'Your license has expired. Pro keeps working, but updates stop until you renew. After renewing, press Check again.',
    disabled:      'This license has been disabled. Contact support if you think that\'s a mistake.',
    invalid:       'The saved key isn\'t valid for Hooked on Facets Pro. Enter the key from your receipt email.',
    not_activated: 'Enter the license key from your receipt email to get automatic updates for Pro.',
    unconfigured:  'This build has no license server set, so Pro runs without license checks or automatic updates.',
};

// What each button tries, for the notice when it fails.
const TRIED = {
    activate:   'activate the license',
    refresh:    'check the license',
    deactivate: 'deactivate the license',
};

function creemMeta(state, status) {
    const parts = [];
    if (state.key_hint) parts.push(`Key ${state.key_hint}`);
    if (state.activation_limit) parts.push(`${state.activations ?? 0} of ${state.activation_limit} sites`);
    if (state.expires) parts.push(`${status === 'expired' ? 'Expired' : 'Renews'} ${formatDate(state.expires)}`);
    else if (status === 'active') parts.push('No expiry');
    return parts.join(' · ') || null;
}

// `onDone` runs after a change that takes the pressed button away with it.
function CreemLicense({ initial, onDone }) {
    const [state, setState] = useState(initial);
    const [keyInput, setKeyInput] = useState('');
    const [busy, setBusy] = useState(''); // which button is at work, or ''
    const [note, setNote] = useState(null); // { type, text }

    const status = CREEM_STATUS[state.status] ? state.status : 'unconfigured';
    const present = CREEM_STATUS[status];
    const hasKey = Boolean(state.key_hint);
    const canEnterKey = status !== 'active' && status !== 'unconfigured';
    const key = keyInput.trim();

    // One request at a time. Nothing gets disabled meanwhile: that would drop
    // the keyboard focus.
    const run = async (what, call, done) => {
        if (busy) return;
        const failed = (reason) => setNote({
            type: 'error',
            text: reason ? `Could not ${TRIED[what]}: ${reason}` : 'That didn\'t work. Try again.',
        });
        setBusy(what);
        setNote(null);
        try {
            const res = await call();
            if (typeof res.status === 'string') setState(res);
            // Pro answers a refusal with `ok: false`, WordPress with only an HTTP status.
            if (res.ok === false || res.httpStatus) {
                failed(res.message);
                return;
            }
            setNote({ type: 'success', text: done });
            setKeyInput('');
            if (what !== 'refresh') onDone();
        } catch (e) {
            failed(e.message);
        } finally {
            setBusy('');
        }
    };

    const activate = (e) => {
        e.preventDefault();
        if (key) run('activate', () => activateLicense(key), 'License activated.');
    };

    const deactivate = () => {
        if (busy || !window.confirm('Deactivate the license on this site? Pro keeps working, but gets no updates here until you activate it again.')) return;
        run('deactivate', deactivateLicense, 'License deactivated on this site. Its slot is free for another site.');
    };

    return (
        <>
            <StatusRow
                status={status}
                tone={present.tone}
                label={present.label}
                meta={creemMeta(state, status)}
                detail={CREEM_DETAIL[status]}
            />

            {canEnterKey && (
                <form className="hof-ai-settings-input-row" onSubmit={activate}>
                    <label className="hof-ai-settings-label" htmlFor="hof-license-key">
                        {hasKey ? 'Enter a different license key' : 'License key'}
                    </label>
                    <input
                        id="hof-license-key"
                        type="text"
                        autoComplete="off"
                        spellCheck="false"
                        className="hof-input"
                        placeholder="XXXXX-XXXXX-XXXXX-XXXXX"
                        value={keyInput}
                        onChange={(e) => setKeyInput(e.target.value)}
                        readOnly={Boolean(busy)}
                    />
                    <div className="hof-ai-settings-actions">
                        <button type="submit" className="hof-btn hof-btn-primary" aria-disabled={Boolean(busy) || key === ''}>
                            {busy === 'activate' ? 'Activating…' : 'Activate'}
                        </button>
                        {state.urls?.buy && (
                            <a className="hof-btn" href={state.urls.buy} target="_blank" rel="noopener noreferrer">Buy a license</a>
                        )}
                    </div>
                </form>
            )}

            {hasKey && (
                <div className="hof-ai-settings-actions hof-license-manage">
                    <button
                        type="button"
                        className="hof-btn"
                        aria-disabled={Boolean(busy)}
                        onClick={() => run('refresh', () => getLicense(true), 'Checked with the license server.')}
                    >
                        {busy === 'refresh' ? 'Checking…' : 'Check again'}
                    </button>
                    <button
                        type="button"
                        className="hof-btn hof-btn-danger"
                        aria-disabled={Boolean(busy)}
                        onClick={deactivate}
                    >
                        {busy === 'deactivate' ? 'Deactivating…' : 'Deactivate on this site'}
                    </button>
                </div>
            )}

            {note && <Notice type={note.type}>{note.text}</Notice>}
        </>
    );
}

// --- Older Pro ------------------------------------------------------------

// Pro 1.3 and earlier licensed through Freemius, which this plugin no longer
// bundles. Their license can't be managed here; updating Pro fixes that.
function OutdatedPro() {
    return (
        <StatusRow
            status="outdated_pro"
            tone="warn"
            label="Update Hooked on Facets Pro"
            meta={null}
            detail="This version of Pro uses an older licensing system. Update Pro to 1.4 or newer, then enter the license key from your receipt here."
        />
    );
}

// --- Screen -----------------------------------------------------------------

export default function LicenseSettings() {
    const [state, setState] = useState(null);
    const [loadError, setLoadError] = useState('');
    const root = useRef(null);

    const load = () => {
        setLoadError('');
        getLicense().then(setState).catch((e) => setLoadError(e.message));
    };
    useEffect(load, []);

    // For when the button that was pressed goes away: the screen takes the focus.
    const focusScreen = () => root.current?.focus();

    const retry = () => {
        focusScreen();
        load();
    };

    return (
        <div className="hof-ai-settings" id="license" ref={root} tabIndex={-1}>
            <ViewHeader
                title="License"
                lede={'Pro gets its updates with the license key from your receipt email. They arrive on the WordPress '
                    + 'Updates screen. The link in that email is where you change billing or renew.'}
            />

            {loadError && (
                <Notice type="error" action={<button type="button" className="hof-btn hof-btn-sm" onClick={retry}>Try again</button>}>
                    Could not load the license: {loadError}
                </Notice>
            )}
            {!state && !loadError && <p className="hof-ai-settings-status">Loading…</p>}

            {state && (
                <section className="hof-ai-settings-section">
                    <h3 className="hof-ai-settings-section-title">Current status</h3>
                    {state.provider === 'creem' ? <CreemLicense initial={state} onDone={focusScreen} /> : <OutdatedPro />}
                </section>
            )}
        </div>
    );
}
