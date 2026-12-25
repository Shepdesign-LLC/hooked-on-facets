<?php
/**
 * Minimal WP_HTML_Tag_Processor surface: find a tag by its name and class, read
 * and change its attributes. The real one, in WordPress since 6.2, copes with
 * any HTML.
 *
 * Outside tests/php/ for the reason given in WP_Query.php.
 */

declare(strict_types=1);

if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
    return;
}

/** @internal Test-only stub. Not present in production runtime. */
class WP_HTML_Tag_Processor {

    private string $tag = '';

    public function __construct( private string $html ) {}

    /** @param array{tag_name: string, class_name: string} $query */
    public function next_tag( array $query ): bool {
        $found     = preg_match( "/<{$query['tag_name']}\\b[^>]*\\bclass=\"[^\"]*\\b{$query['class_name']}\\b[^>]*>/", $this->html, $m );
        $this->tag = $m[0] ?? '';
        return $found === 1;
    }

    public function get_attribute( string $name ): ?string {
        return preg_match( "/\\b{$name}=\"([^\"]*)\"/", $this->tag, $m ) ? html_entity_decode( $m[1] ) : null;
    }

    public function set_attribute( string $name, string $value ): bool {
        $changed    = preg_replace( "/\\b{$name}=\"[^\"]*\"/", $name . '="' . htmlspecialchars( $value ) . '"', $this->tag );
        $this->html = str_replace( $this->tag, $changed, $this->html );
        $this->tag  = $changed;
        return true;
    }

    public function get_updated_html(): string {
        return $this->html;
    }
}
