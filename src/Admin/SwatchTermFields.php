<?php
/**
 * SwatchTermFields: a swatch color and image on the term screens.
 *
 * Term meta keys:
 *   _hof_swatch_image  → attachment ID (int)
 *   _hof_swatch_color  → CSS color string (#RRGGBB)
 *
 * Every product attribute has the fields, so colors can be set before the
 * facet exists. Any other taxonomy gets them once a swatch or swipe deck facet
 * reads it, so categories and tags keep their screens clean until then.
 *
 * @package HookedOnFacets
 */

declare(strict_types=1);

namespace HookedOnFacets\Admin;

use HookedOnFacets\Contracts\Bootable;
use HookedOnFacets\Design\CssValue;
use HookedOnFacets\Indexer;

defined( 'ABSPATH' ) || exit;

final class SwatchTermFields implements Bootable {

    public const META_IMAGE = '_hof_swatch_image';
    public const META_COLOR = '_hof_swatch_color';

    public function register_hooks(): void {
        // The plugin boots before init, where WooCommerce and themes register
        // their taxonomies. admin_init runs after it, on the term screens and
        // on the ajax request behind "Add new".
        add_action( 'admin_init', [ $this, 'register_term_hooks' ] );

        // Enqueue the WP media library on term edit screens (so the image picker works).
        add_action( 'admin_enqueue_scripts', [ $this, 'maybe_enqueue_media' ] );
    }

    /**
     * Hook the field renderers + savers for each taxonomy that has the fields.
     */
    public function register_term_hooks(): void {
        foreach ( $this->swatch_taxonomies() as $taxonomy ) {
            add_action( "{$taxonomy}_add_form_fields",  [ $this, 'render_add_form' ] );
            add_action( "{$taxonomy}_edit_form_fields", [ $this, 'render_edit_form' ], 10, 2 );
            add_action( "created_{$taxonomy}",          [ $this, 'save_term_meta' ] );
            add_action( "edited_{$taxonomy}",           [ $this, 'save_term_meta' ] );
        }
    }

    // ── Field renderers ─────────────────────────────────────────────────────

    public function render_add_form( string $taxonomy ): void {
        wp_nonce_field( 'hof_swatch_term_meta', 'hof_swatch_nonce' );
        ?>
        <div class="form-field hof-swatch-field">
            <label for="hof-swatch-color"><?php esc_html_e( 'Swatch color', 'hooked-on-facets' ); ?></label>
            <input type="text" id="hof-swatch-color" name="hof_swatch_color" value="" placeholder="#534AB7" />
            <p><?php esc_html_e( 'Optional. A hex code like #0f766e, or a color name like navy. Used when there is no swatch image.', 'hooked-on-facets' ); ?></p>
        </div>
        <div class="form-field hof-swatch-field">
            <label><?php esc_html_e( 'Swatch image', 'hooked-on-facets' ); ?></label>
            <?php $this->render_image_picker( 0 ); ?>
        </div>
        <?php
    }

    public function render_edit_form( \WP_Term $tag, string $taxonomy ): void {
        $color    = (string) get_term_meta( $tag->term_id, self::META_COLOR, true );
        $image_id = (int) get_term_meta( $tag->term_id, self::META_IMAGE, true );
        wp_nonce_field( 'hof_swatch_term_meta', 'hof_swatch_nonce' );
        ?>
        <tr class="form-field hof-swatch-field">
            <th scope="row">
                <label for="hof-swatch-color"><?php esc_html_e( 'Swatch color', 'hooked-on-facets' ); ?></label>
            </th>
            <td>
                <input type="text" id="hof-swatch-color" name="hof_swatch_color"
                       value="<?php echo esc_attr( $color ); ?>" placeholder="#534AB7" />
                <p class="description">
                    <?php esc_html_e( 'Optional. A hex code like #0f766e, or a color name like navy. Used when there is no swatch image.', 'hooked-on-facets' ); ?>
                </p>
            </td>
        </tr>
        <tr class="form-field hof-swatch-field">
            <th scope="row"><?php esc_html_e( 'Swatch image', 'hooked-on-facets' ); ?></th>
            <td><?php $this->render_image_picker( $image_id ); ?></td>
        </tr>
        <?php
    }

    private function render_image_picker( int $image_id ): void {
        $thumb_url = $image_id > 0 ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';
        ?>
        <div class="hof-swatch-image-picker" data-hof-swatch-picker>
            <input type="hidden" name="hof_swatch_image" value="<?php echo esc_attr( (string) $image_id ); ?>"
                   data-hof-swatch-input />
            <div class="hof-swatch-image-preview" data-hof-swatch-preview>
                <?php if ( $thumb_url ) : ?>
                    <img src="<?php echo esc_url( $thumb_url ); ?>" alt="" />
                <?php endif; ?>
            </div>
            <button type="button" class="button" data-hof-swatch-choose>
                <?php esc_html_e( 'Choose image', 'hooked-on-facets' ); ?>
            </button>
            <button type="button" class="button-link-delete" data-hof-swatch-remove
                <?php echo $image_id > 0 ? '' : 'hidden'; ?>>
                <?php esc_html_e( 'Remove', 'hooked-on-facets' ); ?>
            </button>
        </div>
        <?php
    }

    // ── Save ────────────────────────────────────────────────────────────────

    public function save_term_meta( int $term_id ): void {
        if ( ! isset( $_POST['hof_swatch_nonce'] )
            || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['hof_swatch_nonce'] ) ), 'hof_swatch_term_meta' ) ) {
            return;
        }
        $term = get_term( $term_id );
        if ( ! $term instanceof \WP_Term ) {
            return;
        }
        $tax_object = get_taxonomy( $term->taxonomy );
        if ( ! $tax_object || ! current_user_can( $tax_object->cap->edit_terms ) ) {
            return;
        }

        if ( array_key_exists( 'hof_swatch_color', $_POST ) ) {
            $raw   = sanitize_text_field( wp_unslash( $_POST['hof_swatch_color'] ) );
            $color = $this->sanitize_color( $raw );
            if ( $color !== '' ) {
                update_term_meta( $term_id, self::META_COLOR, $color );
            } elseif ( $raw === '' || CssValue::color( (string) get_term_meta( $term_id, self::META_COLOR, true ) ) === '' ) {
                // Only an emptied field removes the color. A typo keeps it,
                // because WordPress reports the term as saved either way. A word
                // that 2.0.0 took for one goes too: it left the tile empty.
                delete_term_meta( $term_id, self::META_COLOR );
            }
        }

        if ( array_key_exists( 'hof_swatch_image', $_POST ) ) {
            $image_id = absint( wp_unslash( $_POST['hof_swatch_image'] ) );
            if ( $image_id > 0 && get_post_type( $image_id ) === 'attachment' ) {
                update_term_meta( $term_id, self::META_IMAGE, $image_id );
            } else {
                delete_term_meta( $term_id, self::META_IMAGE );
            }
        }
    }

    // ── Asset enqueue ───────────────────────────────────────────────────────

    public function maybe_enqueue_media( string $hook ): void {
        // Both the term list ('edit-tags.php') and edit-term ('term.php') screens
        // host the form. Limit by taxonomy too so we don't load media JS on
        // unrelated taxonomies.
        if ( $hook !== 'edit-tags.php' && $hook !== 'term.php' ) {
            return;
        }
        // The screen has the taxonomy's own name, also when it isn't Latin.
        if ( ! in_array( get_current_screen()?->taxonomy, $this->swatch_taxonomies(), true ) ) {
            return;
        }

        wp_enqueue_media();

        // No file of its own: an empty handle carries the inline picker script
        // and styles through the enqueue API, after the media modal loads.
        wp_register_script( 'hof-swatch-picker', false, [ 'media-editor' ], HOF_VERSION, true );
        wp_enqueue_script( 'hof-swatch-picker' );
        wp_add_inline_script( 'hof-swatch-picker', $this->picker_script() );

        wp_register_style( 'hof-swatch-picker', false, [], HOF_VERSION );
        wp_enqueue_style( 'hof-swatch-picker' );
        wp_add_inline_style( 'hof-swatch-picker', $this->picker_css() );
    }

    /**
     * Media-picker behavior for the swatch image field — small enough to not
     * warrant a Vite entry. Added with wp_add_inline_script().
     */
    private function picker_script(): string {
        $strings = wp_json_encode( [
            'title'  => __( 'Choose swatch image', 'hooked-on-facets' ),
            'button' => __( 'Use this image', 'hooked-on-facets' ),
        ] );

        $js = <<<'JS'
        (function (strings) {
            if (!window.wp || !wp.media) return;
            var frame = null;

            function clear(picker) {
                picker.querySelector('[data-hof-swatch-input]').value = '0';
                picker.querySelector('[data-hof-swatch-preview]').innerHTML = '';
                picker.querySelector('[data-hof-swatch-remove]').hidden = true;
            }

            document.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-hof-swatch-choose]');
                if (btn) {
                    e.preventDefault();
                    var picker = btn.closest('[data-hof-swatch-picker]');
                    frame = wp.media({
                        title:  strings.title,
                        button: { text: strings.button },
                        library:  { type: 'image' },
                        multiple: false,
                    });
                    frame.on('select', function () {
                        var att = frame.state().get('selection').first().toJSON();
                        picker.querySelector('[data-hof-swatch-input]').value = att.id;
                        var preview = picker.querySelector('[data-hof-swatch-preview]');
                        preview.innerHTML = '';
                        var url = (att.sizes && att.sizes.thumbnail && att.sizes.thumbnail.url) || att.url;
                        var img = document.createElement('img');
                        img.src = url;
                        preview.appendChild(img);
                        picker.querySelector('[data-hof-swatch-remove]').hidden = false;
                    });
                    frame.open();
                    return;
                }

                var rm = e.target.closest('[data-hof-swatch-remove]');
                if (rm) {
                    e.preventDefault();
                    var p = rm.closest('[data-hof-swatch-picker]');
                    clear(p);
                    // Remove is hidden now, so keep the focus in the picker.
                    p.querySelector('[data-hof-swatch-choose]').focus();
                }
            });

            // After "Add new" WordPress empties the visible inputs only. The
            // image is in a hidden one, so the next term would get it too.
            jQuery(document).on('ajaxComplete', function (e, xhr, options) {
                if (String(options.data).indexOf('action=add-tag') === -1) return;
                if (!xhr.responseXML || xhr.responseXML.querySelector('wp_error')) return;
                document.querySelectorAll('[data-hof-swatch-picker]').forEach(clear);
            });
        })(__HOF_STRINGS__);
JS;

        return str_replace( '__HOF_STRINGS__', (string) $strings, $js );
    }

    private function picker_css(): string {
        return <<<'CSS'
        .hof-swatch-image-picker { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .hof-swatch-image-preview { width: 48px; height: 48px; background: #f0f0f1; border-radius: 4px; display: flex; align-items: center; justify-content: center; overflow: hidden; }
        .hof-swatch-image-preview img { width: 100%; height: 100%; object-fit: cover; display: block; }
CSS;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Taxonomies that have the fields: every product attribute, and the source
     * of any facet that draws a term's color and image.
     *
     * @return array<int, string>
     */
    private function swatch_taxonomies(): array {
        $taxes = array_fill_keys( array_filter(
            get_object_taxonomies( 'product' ),
            static fn( string $tax ): bool => str_starts_with( $tax, 'pa_' )
        ), true );

        $facets = (array) get_option( Indexer::OPTION_FACETS, [] );
        foreach ( $facets as $facet ) {
            if ( ! is_array( $facet ) ) {
                continue;
            }
            if ( ! in_array( $facet['display'] ?? '', [ 'swatch', 'swiper' ], true ) ) {
                continue;
            }
            if ( ( $facet['kind'] ?? '' ) !== 'taxonomy' ) {
                continue;
            }
            $source = (string) ( $facet['source'] ?? '' );
            if ( $source !== '' && taxonomy_exists( $source ) ) {
                $taxes[ $source ] = true;
            }
        }
        return array_keys( $taxes );
    }

    /**
     * Accept a hex color with or without its #, or a named CSS color. Returns
     * '' for anything else, so the tile keeps the first letter of its name.
     */
    private function sanitize_color( string $raw ): string {
        $val = trim( $raw );
        if ( $val === '' ) {
            return '';
        }
        $hex = sanitize_hex_color( maybe_hash_hex_color( $val ) );
        if ( $hex ) {
            return $hex;
        }
        $name = strtolower( $val );
        return in_array( $name, CssValue::COLOR_NAMES, true ) ? $name : '';
    }
}
