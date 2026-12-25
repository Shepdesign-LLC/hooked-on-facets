import { useEffect, useRef, useState } from 'react';
import { IconAlertTriangle, IconCheck } from '@tabler/icons-react';
import { request } from '../api.js';
import Notice from './ui/Notice.jsx';
import Tip from './ui/Tip.jsx';

// Providers Ask can talk to. Anthropic is the default: prompt caching keeps
// each turn cheap and its models handle structured filter output well. The
// list is what the UI knows about; which ones can be picked comes from the
// server (`providers` on GET /ai-settings), so a provider only becomes
// selectable once the installed Pro supports it.
export const PROVIDERS = [
    { id: 'anthropic', label: 'Anthropic (recommended)', name: 'Anthropic', placeholder: 'sk-ant-api03-…' },
    { id: 'openai', label: 'OpenAI', name: 'OpenAI', placeholder: 'sk-…' },
    { id: 'google', label: 'Google', name: 'Google', placeholder: 'AIza…' },
    { id: 'openrouter', label: 'OpenRouter', name: 'OpenRouter', placeholder: 'sk-or-…' },
];

const PROVIDER_TIP =
    'Anthropic is the default because prompt caching keeps each turn cheap and the models handle structured filter ' +
    'output well. Other providers become selectable when your version of Pro supports them.';

const LEDE = (
    <p className="hof-lede">
        The Ask facet lets shoppers type what they want, like &quot;red shoes under $50&quot;, and turns it into
        filters they can change. It answers through your own account with an AI provider. The key is stored on your
        site, and shoppers&apos; browsers never see it.
    </p>
);

// { configured, fingerprint, model, provider?, providers? }. The key itself is
// never sent back, only the fingerprint: its first 14 and last 6 characters.
const getAiSettings = () => request('ai-settings');

// Pro gives its reason for a refusal in `error`, WordPress in `message`.
const saveAiSettings = async (changes) => {
    const res = await request('ai-settings', { method: 'POST', body: JSON.stringify(changes), acceptErrorBody: true });
    if (res.httpStatus) throw new Error(res.message || res.error || `The server answered ${res.httpStatus}.`);
    return res;
};

// The Ask tab in Settings: which provider answers, and the key it is paid with.
export default function AiSettings() {
    const [config, setConfig] = useState(null);
    const [loadError, setLoadError] = useState('');
    const [keyInput, setKeyInput] = useState('');
    const [saving, setSaving] = useState(null); // what is being saved, or null
    const [note, setNote] = useState(null); // { type, text }
    const root = useRef(null);
    const keyField = useRef(null);

    const load = () => {
        setLoadError('');
        getAiSettings().then(setConfig).catch((e) => setLoadError(e.message));
    };
    useEffect(load, []);

    // The button goes away when it is pressed, so the screen takes the focus.
    const retry = () => {
        root.current.focus();
        load();
    };

    if (!config) {
        return (
            <div className="hof-ai-settings" ref={root} tabIndex={-1}>
                {LEDE}
                {loadError ? (
                    <Notice type="error" action={<button type="button" className="hof-btn hof-btn-sm" onClick={retry}>Try again</button>}>
                        Could not load the Ask settings: {loadError}
                    </Notice>
                ) : (
                    <p className="hof-ai-settings-status">Loading…</p>
                )}
            </div>
        );
    }

    const supported = Array.isArray(config.providers) && config.providers.length ? config.providers : ['anthropic'];
    const chosen = (saving?.provider ?? config.provider) || 'anthropic';
    const provider = PROVIDERS.find((p) => p.id === chosen) || PROVIDERS[0];
    const key = keyInput.trim();

    // One save at a time. The form stays usable, so the focus stays put. What
    // the server refuses isn't kept: the choice goes back and the key stays typed.
    const save = async (changes, done, after = () => {}) => {
        if (saving) return;
        setSaving(changes);
        setNote(null);
        try {
            setConfig(await saveAiSettings(changes));
            setNote({ type: 'success', text: done });
            after();
        } catch (e) {
            setNote({ type: 'error', text: `Could not save: ${e.message}` });
        } finally {
            setSaving(null);
        }
    };

    const saveKey = (e) => {
        e.preventDefault();
        if (key === '') return;
        save({ api_key: key }, 'Key saved.', () => setKeyInput((now) => (now.trim() === key ? '' : now)));
    };

    // Clear key disappears with the key, so the empty field takes the focus.
    const clearKey = () => {
        if (saving || !window.confirm('Clear the key? Ask stops answering shoppers until you save a new one.')) return;
        save({ api_key: '' }, 'Key cleared.', () => keyField.current?.focus());
    };

    return (
        <div className="hof-ai-settings" ref={root} tabIndex={-1}>
            {LEDE}

            <section className="hof-ai-settings-section">
                <h3 className="hof-ai-settings-section-title">API key</h3>
                {config.configured ? (
                    <div className="hof-ai-settings-row hof-ai-settings-row--ok">
                        <span className="hof-ai-settings-row-icon"><IconCheck size={16} stroke={1.75} aria-hidden="true" /></span>
                        <div>
                            <p className="hof-ai-settings-row-line">
                                A key is saved: <code>{config.fingerprint}</code>
                            </p>
                            <p className="hof-ai-settings-row-sub">
                                Model: <code>{config.model}</code>
                            </p>
                        </div>
                    </div>
                ) : (
                    <div className="hof-ai-settings-row hof-ai-settings-row--warn">
                        <span className="hof-ai-settings-row-icon"><IconAlertTriangle size={16} stroke={1.75} aria-hidden="true" /></span>
                        <p className="hof-ai-settings-row-line">
                            No key saved yet. Ask can&apos;t answer shoppers until you save one.
                        </p>
                    </div>
                )}

                <div className="hof-ai-settings-input-row">
                    <div className="hof-ai-settings-label">
                        <label htmlFor="hof-ai-provider">Provider</label>
                        <Tip text={PROVIDER_TIP} />
                    </div>
                    <select
                        id="hof-ai-provider"
                        className="hof-input"
                        value={provider.id}
                        onChange={(e) => save({ provider: e.target.value }, 'Provider saved.')}
                    >
                        {PROVIDERS.map((p) => (
                            <option key={p.id} value={p.id} disabled={!supported.includes(p.id)}>
                                {p.label}{supported.includes(p.id) ? '' : ' · not available in this version'}
                            </option>
                        ))}
                    </select>
                </div>

                <form className="hof-ai-settings-input-row" onSubmit={saveKey}>
                    <label className="hof-ai-settings-label" htmlFor="hof-ai-key">
                        {config.configured ? 'Replace with a new key' : `Paste your ${provider.name} API key`}
                    </label>
                    <input
                        id="hof-ai-key"
                        ref={keyField}
                        type="password"
                        autoComplete="off"
                        spellCheck="false"
                        className="hof-input"
                        placeholder={provider.placeholder}
                        value={keyInput}
                        onChange={(e) => setKeyInput(e.target.value)}
                    />
                    <div className="hof-ai-settings-actions">
                        <button
                            type="submit"
                            className="hof-btn hof-btn-primary"
                            aria-disabled={Boolean(saving) || key === ''}
                        >
                            {saving?.api_key ? 'Saving…' : 'Save key'}
                        </button>
                        {config.configured && (
                            <button
                                type="button"
                                className="hof-btn hof-btn-danger"
                                aria-disabled={Boolean(saving)}
                                onClick={clearKey}
                            >
                                {saving?.api_key === '' ? 'Clearing…' : 'Clear key'}
                            </button>
                        )}
                    </div>
                </form>
                {note && <Notice type={note.type}>{note.text}</Notice>}
            </section>

            <section className="hof-ai-settings-section">
                <h3 className="hof-ai-settings-section-title">Cost and privacy</h3>
                <ul className="hof-ai-settings-list">
                    <li>
                        Each question is one request to {provider.name}, paid from your account there.
                        {provider.id === 'anthropic' && ' On Haiku 4.5 that is usually $0.0001 to $0.0005.'}
                    </li>
                    <li>
                        What the shopper typed, the filters they already have and your facets with their values are
                        sent to {provider.name}. Nothing else about the shopper is.
                    </li>
                    <li>
                        You can replace or withdraw the key in your {provider.name} account at any time. Save the new
                        one here.
                    </li>
                </ul>
            </section>
        </div>
    );
}
