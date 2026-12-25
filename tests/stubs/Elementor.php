<?php
/**
 * Minimal Elementor surface: what the Hooked Facet widget extends and asks.
 *
 * Lives outside tests/php/ on purpose: composer's autoload-dev PSR-4 rule
 * scans tests/php/ for namespaced classes, and the Elementor namespace
 * declared there would trip the "doesn't comply with PSR-4" warning.
 *
 * @internal Test-only stub. Not present in production runtime.
 */

declare(strict_types=1);

namespace Elementor;

if ( class_exists( \Elementor\Widget_Base::class ) ) {
    return;
}

abstract class Widget_Base {

    /** @var array<string, mixed> What the widget's panel holds. */
    public array $settings = [];

    /** @return array<string, mixed> */
    public function get_settings_for_display(): array {
        return $this->settings;
    }
}

final class Plugin {

    /** Whether Elementor is drawing its editor. */
    public static bool $edit_mode = false;

    public self $editor;

    public static function instance(): self {
        $plugin         = new self();
        $plugin->editor = $plugin;
        return $plugin;
    }

    public function is_edit_mode(): bool {
        return self::$edit_mode;
    }
}
