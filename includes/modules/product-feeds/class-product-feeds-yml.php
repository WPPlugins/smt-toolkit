<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class SMTTOOL_Product_Feeds_YML {
    private XMLWriter $xml;
    private array $categories = [];
    private array $parents = [];
    private array $choices = [];

    public function __construct( private array $settings ) {
        $this->xml = new XMLWriter();
        $this->xml->openMemory();
        $terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'update_term_meta_cache' => false ] );
        if ( is_wp_error( $terms ) ) throw new RuntimeException( $terms->get_error_message() );
        foreach ( $terms as $term ) $this->categories[ $term->term_id ] = $term;
    }

    private static function clean( string $value ): string {
        $text = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = wp_strip_all_tags( $text, true );
        return trim( (string) preg_replace( '/[^\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text ) );
    }

    public function header(): string {
        $xml = $this->xml;
        $xml->startDocument( '1.0', 'UTF-8' );
        $xml->startElement( 'yml_catalog' );
        $xml->writeAttribute( 'date', wp_date( 'Y-m-d H:i' ) );
        $xml->startElement( 'shop' );
        $name = self::clean( get_bloginfo( 'name' ) );
        $xml->writeElement( 'name', $name );
        $xml->writeElement( 'company', $name );
        $xml->writeElement( 'url', home_url( '/' ) );
        $xml->startElement( 'currencies' );
        $xml->startElement( 'currency' );
        $xml->writeAttribute( 'id', 'UAH' );
        $xml->writeAttribute( 'rate', '1' );
        $xml->endElement();
        $xml->endElement();
        $xml->startElement( 'categories' );
        foreach ( $this->categories as $id => $term ) {
            $xml->startElement( 'category' );
            $xml->writeAttribute( 'id', (string) $id );
            if ( $term->parent && isset( $this->categories[ $term->parent ] ) ) {
                $xml->writeAttribute( 'parentId', (string) $term->parent );
            }
            $xml->text( self::clean( $term->name ) );
            $xml->endElement();
        }
        $xml->endElement();
        $xml->startElement( 'offers' );
        $xml->text( "\n" );
        return $xml->outputMemory();
    }

    public function offers( array $ids, array &$job ): string {
        global $wpdb;
        foreach ( $ids as $id ) {
            $product = wc_get_product( $id );
            if ( $wpdb->last_error || ! $product ) throw new RuntimeException( __( 'Could not read the product catalog.', 'smt-toolkit' ) );
            if ( $product->is_type( 'variable' ) ) continue;
            $reason = $this->offer( $product );
            if ( $wpdb->last_error ) throw new RuntimeException( __( 'Could not read the product catalog.', 'smt-toolkit' ) );
            if ( '' === $reason ) {
                ++$job['exported'];
                continue;
            }
            ++$job['skipped'];
            $job['reasons'][ $reason ] = ( $job['reasons'][ $reason ] ?? 0 ) + 1;
            if ( count( $job['samples'][ $reason ] ?? [] ) < 5 ) $job['samples'][ $reason ][] = (int) $id;
        }
        return $this->xml->outputMemory();
    }

    private function category( WC_Product $source ): int {
        $primary = (int) $source->get_meta( 'rank_math_primary_product_cat' );
        $best = 0;
        $depth = -1;
        foreach ( $source->get_category_ids() as $id ) {
            if ( ! isset( $this->categories[ $id ] ) ) continue;
            $path = [];
            $current = $id;
            while ( isset( $this->categories[ $current ] ) && ! isset( $path[ $current ] ) ) {
                $path[ $current ] = $current;
                $current = $this->categories[ $current ]->parent;
            }
            if ( array_intersect( $path, $this->settings['exclude_categories'] ) ) return 0;
            if ( $this->settings['categories'] && ! array_intersect( $path, $this->settings['categories'] ) ) continue;
            if ( count( $path ) > $depth || ( count( $path ) === $depth && $id === $primary ) ) {
                $depth = count( $path );
                $best = $id;
            }
        }
        return $best;
    }

    public static function valid_gtin( string $value ): bool {
        if ( ! preg_match( '/^(?:\d{8}|\d{12,14})$/D', $value ) || ! trim( $value, '0' ) ) return false;
        $sum = 0;
        for ( $i = strlen( $value ) - 1, $weight = 1; $i >= 0; --$i ) {
            $sum += (int) $value[ $i ] * $weight;
            $weight = 4 - $weight;
        }
        return 0 === $sum % 10;
    }

    /** Replace a complete sibling label in the parent title, never a numeric substring. */
    private function variation_model( string $model, string $value, WC_Product_Attribute $attribute, int $parent ): string {
        $key = $parent . ':' . $attribute->get_name();
        if ( ! isset( $this->choices[ $key ] ) ) {
            if ( $attribute->is_taxonomy() ) {
                $terms = get_the_terms( $parent, $attribute->get_name() );
                if ( is_wp_error( $terms ) ) throw new RuntimeException( $terms->get_error_message() );
                $labels = wp_list_pluck( $terms ?: [], 'name' );
            } else {
                $labels = $attribute->get_options();
            }
            $labels = array_filter( array_map( [ self::class, 'clean' ], $labels ), 'strlen' );
            usort( $labels, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
            $this->choices[ $key ] = $labels;
        }
        foreach ( array_unique( array_merge( [ $value ], $this->choices[ $key ] ) ) as $label ) {
            $pattern = '/(?<![\pL\pN])' . preg_quote( $label, '/' ) . '(?![\pL\pN])/iu';
            if ( preg_match( $pattern, $model ) ) {
                return preg_replace_callback( $pattern, static fn() => $value, $model, 1 );
            }
        }
        return $model . ' ' . $value;
    }

    private function offer( WC_Product $product ): string {
        $settings = $this->settings;
        $variation = $product->is_type( 'variation' );
        $source = $product;
        if ( $variation ) {
            if ( ! $settings['variations'] ) return 'type';
            $parent = $product->get_parent_id();
            $source = $this->parents[ $parent ] ??= wc_get_product( $parent );
            if ( ! $source || ! $source->is_type( 'variable' ) ) return 'visibility';
        } elseif ( ! $product->is_type( 'simple' ) ) {
            return 'type';
        }
        if ( 'publish' !== $source->get_status() || 'publish' !== $product->get_status()
            || '' !== get_post_field( 'post_password', $source->get_id(), 'raw' )
            || ( $settings['hide_hidden'] && 'hidden' === $source->get_catalog_visibility() )
            || ! $product->is_purchasable() ) return 'visibility';
        if ( array_intersect( [ $source->get_id(), $product->get_id() ], $settings['exclude_products'] ) ) return 'excluded';

        $available = 'instock' === $product->get_stock_status() && 'outofstock' !== $source->get_stock_status();
        $quantity = $product->get_stock_quantity();
        if ( $product->managing_stock() && null !== $quantity && $quantity <= 0 ) $available = false;
        if ( ( $settings['in_stock'] && ! $available ) ||
            ( $settings['min_stock'] > 0 && ( ! $product->managing_stock() || $quantity < $settings['min_stock'] ) ) ) return 'stock';

        $price = wc_get_price_to_display( $product, [ 'price' => (float) $product->get_price( 'edit' ) ] );
        if ( $price <= 0 || $price < $settings['min_price'] ) return 'price';
        $category = $this->category( $source );
        if ( ! $category ) return 'category';
        $brands = get_the_terms( $source->get_id(), 'product_brand' );
        if ( is_wp_error( $brands ) ) throw new RuntimeException( $brands->get_error_message() );
        $brands = wp_list_pluck( $brands ?: [], 'name', 'term_id' );
        if ( array_intersect_key( $brands, array_flip( $settings['exclude_brands'] ) ) ) return 'brand';
        if ( $settings['brands'] ) $brands = array_intersect_key( $brands, array_flip( $settings['brands'] ) );
        $brand = self::clean( (string) reset( $brands ) );
        if ( '' === $brand ) return 'brand';

        $barcode = trim( (string) $product->get_global_unique_id( 'edit' ) );
        if ( ! self::valid_gtin( $barcode ) ) $barcode = '';
        if ( $settings['require_barcode'] && ! $barcode ) return 'barcode';
        $image = wp_get_attachment_image_url( $product->get_image_id(), 'full' );
        if ( $settings['require_image'] && ! $image ) return 'image';
        $url = $product->get_permalink();
        $model = self::clean( $source->get_name( 'edit' ) );
        if ( ! $url || ! $model ) return 'content';

        $params = [];
        foreach ( $source->get_attributes() as $attribute ) {
            $key = $attribute->get_name();
            if ( $variation && $attribute->get_variation() ) {
                $value = self::clean( $product->get_attribute( $key ) );
                if ( '' === $value ) return 'ambiguous';
                $model = $this->variation_model( $model, $value, $attribute, $source->get_id() );
            } elseif ( $settings['attributes'] && $attribute->get_visible() ) {
                $value = self::clean( $source->get_attribute( $key ) );
            } else {
                continue;
            }
            if ( $settings['attributes'] && '' !== $value ) $params[ wc_attribute_label( $key, $source ) ] = $value;
        }

        $xml = $this->xml;
        $xml->startElement( 'offer' );
        $xml->writeAttribute( 'id', (string) $product->get_id() );
        $xml->writeAttribute( 'type', 'vendor.model' );
        $xml->writeAttribute( 'available', $available ? 'true' : 'false' );
        $xml->writeElement( 'url', $url );
        $xml->writeElement( 'price', number_format( $price, 2, '.', '' ) );
        if ( $settings['sales'] && $product->is_on_sale( 'edit' ) ) {
            $regular = wc_get_price_to_display( $product, [ 'price' => (float) $product->get_regular_price( 'edit' ) ] );
            if ( $regular > $price ) $xml->writeElement( 'oldprice', number_format( $regular, 2, '.', '' ) );
        }
        $xml->writeElement( 'currencyId', 'UAH' );
        $xml->writeElement( 'categoryId', (string) $category );
        if ( $image ) $xml->writeElement( 'picture', $image );
        $xml->writeElement( 'vendor', $brand );
        $xml->writeElement( 'model', $model );
        $code = self::clean( (string) $product->get_meta( '_mpn' ) );
        if ( $code ) $xml->writeElement( 'vendorCode', $code );
        if ( $settings['barcode'] && $barcode ) $xml->writeElement( 'barcode', $barcode );
        if ( $settings['description'] ) {
            $description = $product->get_short_description( 'edit' ) ?: $source->get_short_description( 'edit' );
            $description = self::clean( strip_shortcodes( $description ?: $source->get_description( 'edit' ) ) );
            if ( $description ) $xml->writeElement( 'description', wp_html_excerpt( $description, 500 ) );
        }
        foreach ( $params as $label => $value ) {
            $xml->startElement( 'param' );
            $xml->writeAttribute( 'name', self::clean( $label ) );
            $xml->text( $value );
            $xml->endElement();
        }
        $xml->endElement();
        $xml->text( "\n" );
        return '';
    }
}
