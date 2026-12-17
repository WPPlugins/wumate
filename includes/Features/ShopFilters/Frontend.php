<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WUMATE_Shop_Filters {

    private $opt = 'wumate_';

    public function __construct() {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
        add_action( 'pre_get_posts', [ $this, 'apply_tax_filters' ] );
        add_action( 'widgets_init', [ $this, 'register_widgets' ] );
    }

    private function get( $key, $default = '' ) {
        // false (option never written), null and '' all mean "not set".
        return wumate_get_option( $this->opt . $key, $default );
    }

    public function enqueue() {
        if ( ! function_exists( 'is_shop' ) ) {
            return;
        }

        if ( ! ( is_shop() || is_product_taxonomy() || is_product_category() || is_product_tag() ) ) {
            return;
        }

        $disable_ajax = (bool) get_option( $this->opt . 'filter_disable_ajax' );

        wp_enqueue_script(
            'wumate-filters',
            WUMATE_URL . 'assets/public/js/wumate-filters.js',
            [ 'jquery' ],
            WUMATE_VERSION,
            true
        );

        wp_localize_script( 'wumate-filters', 'WumateFilters', [
            'ajax' => $disable_ajax ? 'no' : 'yes',
        ] );

        wp_enqueue_style(
            'wumate-filters',
            WUMATE_URL . 'assets/public/css/wumate-filters.css',
            [],
            WUMATE_VERSION
        );

        // Optional Select2
        if ( get_option( $this->opt . 'filter_use_select2' ) ) {
            wp_enqueue_script(
                'wumate-select2',
                WUMATE_URL . 'assets/vendor/select2/js/select2.min.js',
                ['jquery'],
                '4.1.0',
                true
            );

            wp_enqueue_style(
                'wumate-select2',
                WUMATE_URL . 'assets/vendor/select2/css/select2.min.css',
                [],
                '4.1.0'
            );
        }
    }

    public function register_widgets() {
        register_widget( 'WUMATE_Widget_Search' );
        register_widget( 'WUMATE_Widget_Tax_Filter' );
    }

    public function apply_tax_filters( $q ) {
        if ( is_admin() || ! $q->is_main_query() ) {
            return;
        }

        if ( ! ( is_shop() || is_product_taxonomy() || is_product_category() || is_product_tag() ) ) {
            return;
        }

        $csv = $this->get( 'filter_taxonomies', '' );
        if ( ! $csv ) {
            return;
        }

        $taxes = array_slice( array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', $csv ) ) ) ), 0, 5 );
        if ( ! $taxes ) {
            return;
        }

        $tax_query = [];
        foreach ( $taxes as $tax ) {
            if ( ! taxonomy_exists( $tax ) ) {
                continue;
            }

            $key = 'wumate_tax_' . $tax;
            $raw_value = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only shop filter.
            if ( '' === $raw_value ) {
                continue;
            }

            $slugs = array_filter( array_map( 'sanitize_title', explode( ',', $raw_value ) ) );
            if ( ! $slugs ) {
                continue;
            }

            $tax_query[] = [
                'taxonomy' => $tax,
                'field'    => 'slug',
                'terms'    => $slugs,
            ];
        }

        if ( $tax_query ) {
            // Add to the existing conditions (WooCommerce's catalog visibility /
            // hide out of stock, layered nav, other filter plugins), nested so
            // their own relation is kept.
            $existing = $q->get( 'tax_query' );
            $merged   = [ 'relation' => 'AND' ];
            if ( is_array( $existing ) && $existing ) {
                $merged[] = $existing;
            }
            $q->set( 'tax_query', array_merge( $merged, $tax_query ) );
        }
    }
}

/* =========================
 * Widget: Search
 * ========================= */
class WUMATE_Widget_Search extends WP_Widget {
    public function __construct() {
        parent::__construct( 'wumate_search', 'Wumate Product Search', [ 'classname' => 'wumate-search' ] );
    }

    public function widget( $args, $instance ) {
        echo wp_kses_post( $args['before_widget'] );
        ?>
        <form class="wumate-filter-search" method="get" action="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>">
            <input type="hidden" name="post_type" value="product">
            <label class="screen-reader-text" for="wumate-s"><?php esc_html_e( 'Search products', 'wumate' ); ?></label>
            <input id="wumate-s" type="search" name="s" value="<?php echo esc_attr( get_search_query( false ) ); ?>" placeholder="<?php esc_attr_e( 'Search products...', 'wumate' ); ?>">
            <button type="submit"><?php esc_html_e( 'Search', 'wumate' ); ?></button>
        </form>
        <?php
        echo wp_kses_post( $args['after_widget'] );
    }
}

/* =========================
 * Widget: Taxonomy Filter
 * ========================= */
class WUMATE_Widget_Tax_Filter extends WP_Widget {
    private $opt = 'wumate_';

    public function __construct() {
        parent::__construct( 'wumate_tax_filter', 'Wumate Taxonomy Filter', [ 'classname' => 'wumate-tax-filter' ] );
    }

    public function widget( $args, $instance ) {
        echo wp_kses_post( $args['before_widget'] );

        $csv  = get_option( $this->opt . 'filter_taxonomies', '' );
        $taxes = array_slice( array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', (string) $csv ) ) ) ), 0, 5 );

        foreach ( $taxes as $tax ) {
            $tax_obj = get_taxonomy( $tax );
            if ( ! $tax_obj ) {
                continue;
            }

            $terms = get_terms( [
                'taxonomy'   => $tax,
                'hide_empty' => true,
            ] );

            if ( is_wp_error( $terms ) || empty( $terms ) ) {
                continue;
            }

            $param = 'wumate_tax_' . $tax;
            $current = isset( $_GET[ $param ] ) ? sanitize_title( sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only shop filter.

            echo '<div class="wumate-filter__block wumate-tax-block">';
            echo '<label for="' . esc_attr( $param ) . '">' . esc_html( $tax_obj->labels->name ) . '</label>';
            echo '<select class="wumate-filter__select" data-tax="' . esc_attr( $tax ) . '" name="' . esc_attr( $param ) . '" id="' . esc_attr( $param ) . '">';
            echo '<option value="">' . esc_html__( 'All', 'wumate' ) . '</option>';
            foreach ( $terms as $term ) {
                echo '<option value="' . esc_attr( $term->slug ) . '" ' . selected( $current, $term->slug, false ) . '>' . esc_html( $term->name ) . '</option>';
            }
            echo '</select>';
            echo '</div>';
        }

        echo wp_kses_post( $args['after_widget'] );
    }
}
