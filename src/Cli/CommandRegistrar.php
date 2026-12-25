<?php
/**
 * Registers the `wp hof` commands.
 *
 * Kept apart from Commands because WP-CLI turns every public method of a
 * command class into a subcommand, which used to list `wp hof register` and
 * `wp hof register_hooks` next to the real ones.
 *
 * @package HookedOnFacets\Cli
 */

declare(strict_types=1);

namespace HookedOnFacets\Cli;

use HookedOnFacets\Contracts\Bootable;

defined( 'ABSPATH' ) || exit;

final class CommandRegistrar implements Bootable {

    /** `cli_init` fires only under WP-CLI, so this costs nothing elsewhere. */
    public function register_hooks(): void {
        add_action( 'cli_init', [ $this, 'register' ] );
    }

    public function register(): void {
        if ( class_exists( \WP_CLI::class ) ) {
            \WP_CLI::add_command( 'hof', Commands::class );
        }
    }
}
