import { useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

// From the icon to the bubble, and from the bubble to the window's edge.
const GAP = 8;

/**
 * The "?" affordance: help text on hover, keyboard focus and tap, put away with
 * Escape. The bubble is drawn at the end of the app and placed next to the icon
 * by script, because a scrolling table or the window's edge would cut it off.
 *
 * It is an image named by its text, not a button. Some tips sit inside a
 * <label>, and a button there would take the label away from its field.
 */
export default function Tip({ text, align = 'center' }) {
    const [open, setOpen] = useState(false);
    const icon = useRef(null);
    const bubble = useRef(null);

    useLayoutEffect(() => {
        if (!open) return undefined;
        const inside = (at, size, room) => Math.max(GAP, Math.min(at, room - size - GAP));
        const place = () => {
            const at = icon.current.getBoundingClientRect();
            const { width, height } = bubble.current.getBoundingClientRect();
            const { clientWidth, clientHeight } = document.documentElement;
            const left = align === 'left' ? at.right - width : at.left + (at.width - width) / 2;
            const below = at.bottom + GAP;
            const above = at.top - GAP - height;
            const top = below + height + GAP > clientHeight && above >= GAP ? above : below;
            bubble.current.style.left = `${inside(left, width, clientWidth)}px`;
            bubble.current.style.top = `${inside(top, height, clientHeight)}px`;
        };
        const onKey = (e) => {
            if (e.key === 'Escape') setOpen(false);
        };
        place();
        document.addEventListener('keydown', onKey);
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);
        return () => {
            document.removeEventListener('keydown', onKey);
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open, align, text]);

    return (
        <span
            ref={icon}
            className="hof-tip"
            tabIndex={0}
            role="img"
            aria-label={text}
            data-tip={text}
            onMouseEnter={() => setOpen(true)}
            onMouseLeave={() => setOpen(document.activeElement === icon.current)}
            onFocus={() => setOpen(true)}
            onBlur={() => setOpen(false)}
            onClick={(e) => {
                // Inside a checkbox's label, asking for help must not tick the box.
                e.preventDefault();
                setOpen(true);
            }}
        >
            ?
            {open && createPortal(
                <span ref={bubble} className="hof-tip-bubble" aria-hidden="true">{text}</span>,
                document.getElementById('hof-admin-root') ?? document.body
            )}
        </span>
    );
}
