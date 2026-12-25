import { useEffect, useMemo, useRef, useState } from 'react';
import { IconCopy } from '@tabler/icons-react';
import { saveTokens } from '../api.js';
import Notice from './ui/Notice.jsx';
import Tip from './ui/Tip.jsx';
import ViewHeader from './ui/ViewHeader.jsx';
import { Seg } from './editor/TypeSettings.jsx';
import publicCss from '../../../public/src/styles/facets.css?inline';
import { fmt } from '../lib/format.js';
import { docUrl } from '../lib/help.js';
import {
    MAX_CSS_BYTES,
    TOKEN_GROUPS,
    WRONG_VALUE,
    canUse,
    cleanValue,
    customCssFor,
    generatedCss,
    isHex,
    previewSafe,
    tokenBlock,
} from '../lib/tokens.js';

const TOKENS = TOKEN_GROUPS.flatMap((g) => g.tokens);

const TOKENS_TIP =
    'A token is a named value like --hof-primary. Facets use the name, not the color, so changing the value ' +
    'restyles everything at once. Bricks global classes on facet elements read these same variables.';

const CSS_TIP =
    'Anything you write here loads after the tokens, on your site and in this preview. Use the hof- classes and ' +
    'the tokens above. Scope it to one facet with .hof-facet--<slug>, or leave it site-wide.';

// The preview facets: a list and a button facet, as the front end renders them.
// Static text only. The facet slug is the one part that varies, and it is
// reduced to [a-z0-9_-] before it gets here.
function previewMarkup(slug) {
    const safeSlug = String(slug).replace(/[^a-z0-9_-]/gi, '');
    const cls = `hof-facet--${safeSlug}`;
    return `
<div class="hof-facet hof-facet-checkbox ${cls}">
  <fieldset class="hof-facet-fieldset">
    <legend class="hof-facet-label">Brand</legend>
    <ul class="hof-facet-options">
      <li class="hof-facet-option"><label><input type="checkbox" checked></label><span class="hof-facet-name">Alder</span><span class="hof-facet-count">5</span></li>
      <li class="hof-facet-option"><label><input type="checkbox"></label><span class="hof-facet-name">Kestrel</span><span class="hof-facet-count">4</span></li>
      <li class="hof-facet-option"><label><input type="checkbox"></label><span class="hof-facet-name">Orin</span><span class="hof-facet-count">3</span></li>
    </ul>
  </fieldset>
</div>
<div class="hof-facet hof-facet-checkbox ${cls}" data-hof-style="buttons" style="margin-top:14px">
  <fieldset class="hof-facet-fieldset">
    <legend class="hof-facet-label">Brand, as buttons</legend>
    <div class="hof-facet__buttons">
      <button type="button" class="hof-btn hof-btn--pill hof-btn--outline" aria-pressed="true">Alder <span class="hof-btn__count">5</span></button>
      <button type="button" class="hof-btn hof-btn--pill hof-btn--outline" aria-pressed="false">Kestrel <span class="hof-btn__count">4</span></button>
      <button type="button" class="hof-btn hof-btn--pill hof-btn--outline hof-btn--empty" aria-pressed="false" disabled>Tundra <span class="hof-btn__count">0</span></button>
    </div>
  </fieldset>
</div>`;
}

// Rendered in a shadow root so the public stylesheet and the site's custom CSS
// apply to the preview alone. The admin has its own .hof-btn, and the public
// one must not fight it.
function ShadowPreview({ tokens, customCss, slug }) {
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
        style.textContent = `${publicCss}\n${flush}\n${tokenBlock(tokens)}\n${previewSafe(customCss)}`;
        const body = document.createElement('div');
        body.innerHTML = previewMarkup(slug);
        root.replaceChildren(style, body);
    }, [tokens, customCss, slug]);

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
 *           onSaved: (response: object) => void, facets: object[] }} props
 *   App holds what is saved and what isn't yet, so opening another screen loses
 *   neither. This screen keeps no copy of its own. facets are the ones on the
 *   site, because CSS for one facet goes by its slug there.
 */
export default function DesignTokens({ saved, draft, onDraft, onSaved, facets = [] }) {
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
    const edit = (patch) => {
        const next = { ...latest.current, ...patch };
        latest.current = next;
        onDraft(same(next, base) ? null : next);
        setNote((n) => (n?.type === 'error' ? n : null));
    };
    const setToken = (name, value) => edit({ tokens: { ...latest.current.tokens, [name]: value } });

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

    const slug = state.scope === 'facet' && state.facet ? state.facet : 'preview';
    const css = useMemo(() => generatedCss({ ...state, tokens }), [state, tokens]);
    // The preview applies the same scoping the front end will.
    const previewCss = useMemo(() => customCssFor(state), [state]);
    const cssBytes = useMemo(() => new TextEncoder().encode(state.customCss).length, [state.customCss]);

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
        edit({ tokens: { ...saved.brand } });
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
            const res = await saveTokens({
                tokens,
                custom_css: sent.customCss,
                scope: sent.scope,
                facet: sent.facet,
            });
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
            setNote(outcome(res.css_changed, unsaved(latest.current) !== null, recolored));
        } catch (e) {
            setNote({ type: 'error', text: `Could not save: ${e.message}` });
        } finally {
            setBusy(false);
        }
    };

    const chooseScope = (scope) => {
        edit({ scope, facet: scope === 'facet' ? state.facet || facets[0]?.name || '' : state.facet });
    };

    // The facet this CSS was saved for can be gone since. Without an option of
    // its own the box would show the first facet, as if the CSS were for that one.
    const listed = facets.some((f) => f.name === state.facet);
    const unlisted = facets.length > 0 ? 'Pick a facet' : 'No facets yet';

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
                                        setToken(t.name, v);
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
                        <ShadowPreview tokens={tokens} customCss={previewCss} slug={slug} />
                    </div>

                    <div className="hof-panel hof-tk-pad">
                        <div className="hof-step-head">
                            <h3 className="hof-tk-sec">Custom CSS</h3>
                            <Tip text={CSS_TIP} />
                            <a href={docUrl('design-tokens')} target="_blank" rel="noopener noreferrer">Docs</a>
                        </div>
                        <div className="hof-row">
                            <span>Scope</span>
                            <Seg
                                label="Scope"
                                value={state.scope}
                                onChange={chooseScope}
                                options={[
                                    { value: 'site', label: 'Site-wide' },
                                    { value: 'facet', label: 'This facet' },
                                ]}
                            />
                        </div>
                        {state.scope === 'facet' && (
                            <div className="hof-row">
                                <label htmlFor="hof-tk-facet">Facet</label>
                                <select
                                    id="hof-tk-facet"
                                    className="hof-input"
                                    aria-describedby="hof-tk-scope-help"
                                    value={state.facet}
                                    onChange={(e) => edit({ facet: e.target.value })}
                                >
                                    {!listed && (
                                        <option value={state.facet}>
                                            {state.facet ? `${state.facet} (no longer exists)` : unlisted}
                                        </option>
                                    )}
                                    {facets.map((f) => (
                                        <option key={f.name} value={f.name}>{f.label || f.name}</option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <p className="hof-note" id="hof-tk-scope-help">
                            This CSS is in one place at a time. When you choose another, it moves there.
                        </p>
                        <textarea
                            className="hof-tk-css hof-mono"
                            rows={7}
                            spellCheck="false"
                            aria-label="Custom CSS"
                            aria-describedby="hof-tk-css-help"
                            value={state.customCss}
                            onChange={(e) => edit({ customCss: e.target.value })}
                        />
                        <p className="hof-note" id="hof-tk-css-help">
                            The preview updates as you type. Comments and media ranges like (width &lt; 600px) are
                            kept. Saving removes anything that could load or run something: imports, scripts and urls
                            that don&apos;t start with http:// or https://.
                        </p>
                        {cssBytes > MAX_CSS_BYTES * 0.9 && (
                            <p className={`hof-note ${cssBytes > MAX_CSS_BYTES ? 'hof-field-warn' : ''}`}>
                                {fmt(cssBytes)} of {fmt(MAX_CSS_BYTES)} bytes used.
                                {cssBytes > MAX_CSS_BYTES && " It can't be saved until it is shorter."}
                            </p>
                        )}
                    </div>

                    <div className="hof-panel hof-tk-pad">
                        <h3 className="hof-tk-sec">Generated CSS</h3>
                        <pre className="hof-tk-pre hof-mono" data-testid="tokens-css">{css}</pre>
                    </div>
                </div>
            </div>
        </div>
    );
}

// The form's own shape, from what the server sends.
function snapshot(d) {
    return {
        tokens: { ...(d?.tokens || {}) },
        customCss: d?.custom_css || '',
        scope: d?.scope === 'facet' ? 'facet' : 'site',
        facet: d?.facet || '',
    };
}

// The same as far as saving goes: the facet only counts when the CSS is for one.
function same(a, b) {
    return a.customCss === b.customCss
        && a.scope === b.scope
        && (a.scope === 'site' || a.facet === b.facet)
        && Object.keys({ ...a.tokens, ...b.tokens }).every((name) => a.tokens[name] === b.tokens[name]);
}

// What changed in the form while a save was running stays as it is. Everything
// else takes what the server stored, which can differ from what was sent.
function keepNewer(now, sent, stored) {
    const pick = (a, b, c) => (a === b ? c : a);
    return {
        tokens: Object.fromEntries(Object.keys(stored.tokens).map((name) =>
            [name, pick(now.tokens[name], sent.tokens[name], stored.tokens[name])]
        )),
        customCss: pick(now.customCss, sent.customCss, stored.customCss),
        scope: pick(now.scope, sent.scope, stored.scope),
        facet: pick(now.facet, sent.facet, stored.facet),
    };
}

// What a save did. Removed CSS reads as an error, because the site doesn't show
// what was typed.
function outcome(cssChanged, editedSince, recolored) {
    if (cssChanged) {
        return {
            type: 'error',
            text: 'Saved. Some of your CSS was removed because it could load or run something. The box shows what was kept.',
        };
    }
    return {
        type: 'success',
        text: editedSince
            ? 'Saved. What you typed while saving is not saved yet.'
            : `Saved.${recolored ? ' Admin colors update on the next page load.' : ''}`,
    };
}
