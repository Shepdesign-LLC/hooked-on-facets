<?php
/**
 * Minimal WP_CLI: it remembers what a command prints. As in the real one,
 * error() is the end of the command.
 *
 * @package HookedOnFacets\Tests
 */

declare(strict_types=1);

/**
 * @internal Test-only stub. Not present in production runtime.
 */
final class WP_CLI {

    /** @var string[] What the command printed, as "kind: text". */
    public static array $said = [];

    public static function error( string $message ): never {
        self::$said[] = "error: {$message}";
        throw new \LogicException( 'The command has ended.' );
    }

    public static function __callStatic( string $kind, array $args ): void {
        self::$said[] = "{$kind}: {$args[0]}";
    }
}
