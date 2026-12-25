<?php
/**
 * The two statuses of Action Scheduler that a waiting and a running action
 * have. The functions of the library are stubbed by the test that needs them.
 */

declare(strict_types=1);

/**
 * @internal Test-only stub. Not present in production runtime.
 */
final class ActionScheduler_Store {

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'in-progress';
}
