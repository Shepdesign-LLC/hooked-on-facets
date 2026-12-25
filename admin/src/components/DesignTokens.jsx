import { useEffect, useMemo, useRef, useState } from 'react';
import { IconCopy } from '@tabler/icons-react';
import { saveTokens } from '../api.js';
import Notice from './ui/Notice.jsx';
import Tip from './ui/Tip.jsx';
import ViewHeader from './ui/ViewHeader.jsx';
import publicCss from '../../../public/src/styles/facets.css?inline';
import { docUrl } from '../lib/help.js';
import {
    TOKEN_GROUPS,
    WRONG_VALUE,
    canUse,
    cleanValue,
    isHex,
    tokenBlock,
} from '../lib/tokens.js';

const TOKENS = TOKEN_GROUPS.flatMap((g) => g.tokens);

const TOKENS_TIP =
    'A token is a named value like --hof-primary. Facets use the name, not the color, so changing the value ' +
    'restyles everything at once. Bricks global classes on facet elements read these same variables.';

// The preview facets: a list and a button facet, as the front end renders them.
// Static text only.
const PREVIEW = `
<div class="hof-facet hof-facet-checkbox">
  <fieldset class="hof-facet-fieldset">
    <legend class="hof-facet-label">Brand</legend>
    <ul class="hof-facet-options">
      <li class="hof-facet-option"><label><input type="checkbox" checked></label><span class="hof-facet-name">Alder</span><span class="hof-facet-count">5</span></li>
      <li class="hof-facet-option"><label><input type="checkbox"></label><span class="hof-facet-name">Kestrel</span><span class="hof-facet-count">4</span></li>
      <li class="hof-facet-option"><label><input type="checkbox"></label><span class="hof-facet-name">Orin</span><span class="hof-facet-count">3</span></li>
    </ul>
  </fieldset>
</div>
<div class="hof-facet hof-facet-checkbox" data-hof-style="buttons" style="margin-top:14px">
  <fieldset class="hof-facet-fieldset">
    <legend class="hof-facet-label">Brand, as buttons</legend>
    <div class="hof-facet__buttons">
      <button type="button" class="hof-btn hof-btn--pill hof-btn--outline" aria-pressed="true">Alder <span class="hof-btn__count">5</span></button>
      <button type="button" class="hof-btn hof-btn--pill hof-btn--outline" aria-pressed="false">Kestrel <span class="hof-btn__count">4</span></button>
      <button type="button" class="hof-btn hof-btn--pill hof-btn--outline hof-btn--empty" aria-pressed="false" disabled>Tundra <span class="hof-btn__count">0</span></button>
    </div>
  </fieldset>
</div>`;

// Rendered in a shadow root so the public stylesheet applies to the preview
// alone. The admin has its own .hof-btn, and the public one must not fight it.
function ShadowPreview({ css }) {
    const host = useRef(null);
    const shadow = useRef(null);

    useEffect(() => {
        if (!host.current) return;
        shadow.current = host.current.shadowRoot || host.current.attachShadow({ mode: 'open' });
    }, []);

    useEffect(() => {
        const root = host.current?.shadowRoot || shadow.current;
        if (!root) return;
        const style = document.createElement('style');
        // The last facet's space below belongs to a sidebar, not to this card.
        const flush = '.hof-facet:last-child { margin-bottom: 0; padding-bottom: 0; border-bottom: 0; }';
        style.textContent = `${publicCss}\n${flush}\n${css}`;
        const body = document.createElement('div');
        body.innerHTML = PREVIEW;
        root.replaceChildren(style, body);
    }, [css]);

    return <div ref={host} className="hof-tk-shadow" data-testid="tokens-preview" />;
}

function TokenRow({ token, value, problem, onChange, onLeave }) {
    const id = `hof-tk-${token.name.slice(2)}`;
    const color = cleanValue(token, value);
    return (
        <div className="hof-tk-row">
            <label htmlFor={id}>
                {token.label}
                <code>{token.name}</code>
            </label>
            {token.kind === 'color' && (
                <input
                    type="color"
                    className="hof-tk-swatch"
                    aria-label={`${token.label} picker`}
                    value={isHex(color) ? color : '#000000'}
                    disabled={!isHex(color)}
                    onChange={(e) => onChange(e.target.value)}
                />
            )}
            <input
                id={id}
                type="text"
                className="hof-input hof-mono"
                value={value ?? ''}
                spellCheck="false"
                aria-invalid={problem ? 'true' : 'false'}
                aria-describedby={problem ? `${id}-problem` : undefined}
                onChange={(e) => onChange(e.target.value)}
                onBlur={onLeave}
            />
            {problem && <p className="hof-field-error" id={`${id}-problem`}>{problem}</p>}
        </div>
    );
}

/**
 * @param {{ saved: object, draft: object|null, onDraft: React.Dispatch<React.SetStateAction<object|null>>,
 *           onSaved: (response: object) => void }} props
 *   App holds what is saved and what isn't yet, so opening another screen loses
 *   neither. This screen keeps no copy of its own.
 */
export default function DesignTokens({ saved, draft, onDraft, onSaved }) {
    const base = useMemo(() => snapshot(saved), [saved]);
    const state = draft || base;
    const dirty = !same(state, base);
    const [busy, setBusy] = useState(false);
    const [note, setNote] = useState(null); // { type, text }

    // What the form shows now, for when a save comes back and edits went on.
    const latest = useRef(state);
    latest.current = state;

    // An edit that ends up at the saved values leaves nothing to save. An error
    // stays while you fix it; "Saved" would be wrong next to a new edit.
    const edit = (tokens) => {
        const next = { tokens: { ...latest.current.tokens, ...tokens } };
        latest.current = next;
        onDraft(same(next, base) ? null : next);
        setNote((n) => (n?.type === 'error' ? n : null));
    };

    // Nobody types a color in one go, so a field says what is wrong with it
    // once you leave it. What the server refused is wrong until it changes.
    const [typing, setTyping] = useState(null);
    const [refused, setRefused] = useState({}); // name → value
    const wrong = useMemo(() => TOKENS.filter((t) => {
        const value = state.tokens[t.name];
        return (value !== base.tokens[t.name] && !canUse(t, cleanValue(t, value)))
            || (t.name in refused && refused[t.name] === value);
    }), [state, base, refused]);

    // A save that stops at a wrong value takes you to its field, which by then
    // says why.
    const list = useRef(null);
    const [stopped, setStopped] = useState(0);
    useEffect(() => {
        if (stopped > 0) list.current.querySelector('[aria-invalid="true"]')?.focus();
    }, [stopped]);

    const tokens = useMemo(() => Object.fromEntries(Object.entries(state.tokens).map(([name, value]) =>
        [name, cleanValue(TOKENS.find((t) => t.name === name) || {}, value)]
    )), [state.tokens]);

    const css = useMemo(() => tokenBlock(tokens), [tokens]);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(css);
            setNote({ type: 'success', text: 'CSS copied.' });
        } catch {
            setNote({ type: 'error', text: 'Could not copy. Select the text under Generated CSS and copy it by hand.' });
        }
    };

    // Only fills the form. The site keeps its styles until they are saved.
    const reset = () => {
        edit(saved.brand);
        setNote({
            type: 'success',
            text: same(latest.current, base)
                ? 'Your site already uses the brand values.'
                : 'The brand values are in the form. Your site changes when you press Save styles.',
        });
    };

    const save = async () => {
        if (busy || !dirty) return;
        const sent = state;
        const stop = () => {
            setTyping(null);
            setStopped((n) => n + 1);
        };
        setNote(null);
        if (wrong.length > 0) {
            stop();
            return;
        }
        setBusy(true);
        try {
            const res = await saveTokens({ tokens });
            if (res.saved === false) {
                setRefused(Object.fromEntries(res.rejected.map((name) => [name, sent.tokens[name]])));
                stop();
                return;
            }
            const stored = snapshot(res);
            const unsaved = (now) => {
                const next = keepNewer(now, sent, stored);
                return same(next, stored) ? null : next;
            };
            onSaved(res);
            // App's draft of this moment: you may have left this screen and come back.
            onDraft((now) => unsaved(now || base));
            const recolored = TOKENS.some((t) => t.inAdmin && stored.tokens[t.name] !== base.tokens[t.name]);
            setNote({ type: 'success', text: outcome(unsaved(latest.current) !== null, recolored) });
        } catch (e) {
            setNote({ type: 'error', text: `Could not save: ${e.message}` });
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="hof-tokens">
            <ViewHeader
                title="Styles"
                lede={(
                    <>
                        Colors, corners and type for every facet on your site. Change a value and the preview
                        updates; save and your site follows. Developers can override them in theme CSS or with
                        the <code>hof_public_css_tokens</code> filter.
                        <Tip text={TOKENS_TIP} />
                    </>
                )}
                actions={(
                    <>
                        <button type="button" className="hof-btn" onClick={reset}>Reset to brand</button>
                        <button type="button" className="hof-btn" onClick={copy}>
                            <IconCopy size={14} stroke={1.75} aria-hidden="true" />
                            Copy CSS
                        </button>
                        <button
                            type="button"
                            className="hof-btn hof-btn-primary"
                            onClick={save}
                            aria-disabled={busy || !dirty}
                        >
                            {busy ? 'Saving…' : 'Save styles'}
                        </button>
                    </>
                )}
            />

            {note && <Notice type={note.type}>{note.text}</Notice>}

            <div className="hof-tk-grid">
                <div className="hof-panel hof-tk-list" ref={list}>
                    {TOKEN_GROUPS.map((g) => (
                        <section key={g.title}>
                            <h3 className="hof-tk-sec">{g.title}</h3>
                            {g.tokens.map((t) => (
                                <TokenRow
                                    key={t.name}
                                    token={t}
                                    value={state.tokens[t.name]}
                                    problem={typing !== t.name && wrong.includes(t) ? WRONG_VALUE[t.kind] : null}
                                    onChange={(v) => {
                                        setTyping(t.name);
                                        edit({ [t.name]: v });
                                    }}
                                    onLeave={() => setTyping(null)}
                                />
                            ))}
                        </section>
                    ))}
                </div>

                <div className="hof-tk-side">
                    <div className="hof-panel hof-tk-pad">
                        <h3 className="hof-tk-sec">Live preview</h3>
                        <ShadowPreview css={css} />
                    </div>

                    <div className="hof-panel hof-tk-pad">
                        <h3 className="hof-tk-sec">Generated CSS</h3>
                        <pre className="hof-tk-pre hof-mono" data-testid="tokens-css">{css}</pre>
                        <p className="hof-note">
                            CSS of your own goes in your theme, or in WordPress under Additional CSS. Facets have
                            hof- classes you can use there.{' '}
                            <a href={docUrl('design-tokens')} target="_blank" rel="noopener noreferrer">Docs</a>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    );
}

// The form's own shape, from what the server sends.
function snapshot(d) {
    return { tokens: { ...(d?.tokens || {}) } };
}

function same(a, b) {
    return Object.keys({ ...a.tokens, ...b.tokens }).every((name) => a.tokens[name] === b.tokens[name]);
}

// What changed in the form while a save was running stays as it is. Everything
// else takes what the server stored, which can differ from what was sent.
function keepNewer(now, sent, stored) {
    return {
        tokens: Object.fromEntries(Object.keys(stored.tokens).map((name) =>
            [name, now.tokens[name] === sent.tokens[name] ? stored.tokens[name] : now.tokens[name]]
        )),
    };
}

// What a save did.
function outcome(editedSince, recolored) {
    if (editedSince) return 'Saved. What you typed while saving is not saved yet.';
    return `Saved.${recolored ? ' Admin colors update on the next page load.' : ''}`;
}
