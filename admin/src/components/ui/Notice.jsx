import { IconAlertCircle, IconCheck } from '@tabler/icons-react';

// What just happened, said the same way on every screen. An error interrupts a
// screen reader and should stay until the next action; good news waits its turn.
export default function Notice({ type = 'success', action = null, children }) {
    const isError = type === 'error';
    const Icon = isError ? IconAlertCircle : IconCheck;
    return (
        <div className={`hof-notice hof-notice-${type}`} role={isError ? 'alert' : 'status'}>
            <Icon size={16} stroke={1.75} aria-hidden="true" />
            <span>{children}</span>
            {action}
        </div>
    );
}
