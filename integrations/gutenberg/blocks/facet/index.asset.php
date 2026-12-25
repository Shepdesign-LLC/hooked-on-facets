<?php
/**
 * Dependency manifest for index.js (editor script).
 *
 * WordPress reads this sidecar to enqueue the right wp-* packages before
 * the block editor script executes.
 *
 * @package HookedOnFacets
 */

defined( 'ABSPATH' ) || exit;

return [
    'dependencies' => [
        'wp-blocks',
        'wp-block-editor',
        'wp-components',
        'wp-element',
        'wp-i18n',
        'wp-server-side-render',
    ],
    // Browsers cache index.js by this, so it has to change with the plugin.
    'version'      => HOF_VERSION,
];
