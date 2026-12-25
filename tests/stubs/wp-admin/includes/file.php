<?php
/**
 * Functions that WordPress loads in wp-admin only. Code that runs in cron or on
 * a page of the shop has to ask for this file first.
 */

declare(strict_types=1);

function wp_tempnam( string $filename = '' ): string {
    return tempnam( sys_get_temp_dir(), $filename );
}
