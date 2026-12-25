<?php
/**
 * PHPUnit bootstrap.
 *
 * No live WordPress here — Brain Monkey stubs WP functions per-test. We only
 * need three things in place:
 *   - ABSPATH defined so production files' "defined('ABSPATH') || exit;"
 *     guards pass without bailing out. It leads to tests/stubs/, for files of
 *     WordPress that production code loads itself.
 *   - The composer autoloader, which also exposes the PSR-4 test namespace
 *     declared in composer.json's autoload-dev.
 *   - HOF_VERSION etc. for any production file that reads plugin constants
 *     during class load.
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/stubs/' );
}

if ( ! defined( 'HOF_VERSION' ) ) {
    define( 'HOF_VERSION', 'test' );
}

// $wpdb->get_results() output-format constant, used by the indexer's
// ID-resolution queries. Defined here since there's no live WordPress.
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

// Time constant used by the REST rate limiter's window sizing.
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// Global WP class stubs live outside tests/php/ to avoid composer's
// autoload-dev PSR-4 scan flagging them as misplaced.
require_once dirname( __DIR__ ) . '/stubs/WP_Query.php';
require_once dirname( __DIR__ ) . '/stubs/WP_Post.php';
require_once dirname( __DIR__ ) . '/stubs/WP_Term.php';
require_once dirname( __DIR__ ) . '/stubs/WP_REST.php';
require_once dirname( __DIR__ ) . '/stubs/WP_HTML_Tag_Processor.php';

// \Bricks\Elements stub so the Bricks bridge's element registration has a
// target to call into without a live Bricks theme.
require_once dirname( __DIR__ ) . '/stubs/Bricks.php';

// Elementor stubs so the Hooked Facet widget can be drawn without Elementor.
require_once dirname( __DIR__ ) . '/stubs/Elementor.php';

// WooCommerce class stub so class_exists('WooCommerce') gates (QueryHook's
// loop_shop_post_in feed) can be exercised without a live install.
require_once dirname( __DIR__ ) . '/stubs/WooCommerce.php';

// WooCommerce's tax calculation, for a shop that shows prices with tax.
require_once dirname( __DIR__ ) . '/stubs/WC_Tax.php';

// WP-CLI's output functions, for the wp hof commands.
require_once dirname( __DIR__ ) . '/stubs/WP_CLI.php';

// Action Scheduler's names for its statuses, for the background rebuild.
require_once dirname( __DIR__ ) . '/stubs/ActionScheduler_Store.php';

// \ET_Builder_Module stub so the Divi bridge's module registration can
// construct its FacetModule subclass without a live Divi builder.
require_once dirname( __DIR__ ) . '/stubs/ET_Builder_Module.php';

// HOF_PLUGIN_DIR is read by the Bricks bridge when registering its element.
if ( ! defined( 'HOF_PLUGIN_DIR' ) ) {
    define( 'HOF_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}

// HOF_PLUGIN_FILE is what the WooCommerce integration hands to FeaturesUtil
// when declaring feature compatibility.
if ( ! defined( 'HOF_PLUGIN_FILE' ) ) {
    define( 'HOF_PLUGIN_FILE', dirname( __DIR__, 2 ) . '/hooked-on-facets.php' );
}
