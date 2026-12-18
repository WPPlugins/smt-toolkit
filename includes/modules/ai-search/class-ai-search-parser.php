<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Parses a free-text user query into structured WooCommerce-ready filters
 * by calling the OpenAI chat API with a tight system prompt.
 */
class SMTTOOL_AI_Search_Parser {

    private SMTTOOL_AI_Search_API $api;
    private string $model;

    public function __construct( SMTTOOL_AI_Search_API $api, string $model = 'gpt-4o-mini' ) {
        $this->api   = $api;
        $this->model = $model;
    }

    /**
     * Parse a user query.
     *
     * @param  string $query  Raw user input
     * @return array|WP_Error Parsed structure:
     *   { intent: "search"|"clarification", filters: {...}, question: "..." }
     */
    public function parse( string $query ): array|\WP_Error {
        $prompt   = $this->build_system_prompt();
        $response = $this->api->chat( [
            [ 'role' => 'system', 'content' => $prompt ],
            [ 'role' => 'user',   'content' => $query  ],
        ], $this->model );

        if ( is_wp_error( $response ) ) return $response;

        $content = trim( $response['choices'][0]['message']['content'] ?? '' );

        // Strip possible markdown code fences
        $content = preg_replace( '/^```(?:json)?\s*/i', '', $content );
        $content = preg_replace( '/\s*```$/', '', $content );

        $parsed = json_decode( $content, true );

        if ( ! is_array( $parsed ) ) {
            return new \WP_Error( 'parse_fail', 'Could not decode intent response: ' . substr( $content, 0, 200 ) );
        }

        return $parsed;
    }

    /* ------------------------------------------------------------------ */

    private function build_system_prompt(): string {
        $categories  = $this->get_category_slugs();
        $attributes  = $this->get_attribute_names();
        $attr_values = $this->get_attribute_values();
        $brands      = $this->get_top_brands();

        $attr_values_line = $attr_values ? "\nKnown attribute values (name: val1, val2...): {$attr_values}" : '';
        $brands_line      = $brands      ? "\nKnown brands: {$brands}"                                    : '';

        return "You are an e-commerce product search intent parser.\n"
            . "Extract structured filters from the user's query.\n"
            . "Return ONLY valid JSON - no explanation, no markdown code fences.\n"
            . "\n"
            . "Available filter keys:\n"
            . "- \"category\"    : WooCommerce category slug (string)\n"
            . "- \"problem\"     : user problem/need in English snake_case (e.g. \"dry_hair\", \"back_pain\", \"running\")\n"
            . "- \"product_type\": product type in English snake_case (e.g. \"shampoo\", \"sneakers\", \"serum\")\n"
            . "- \"price_min\"   : minimum price, number only\n"
            . "- \"price_max\"   : maximum price, number only\n"
            . "- \"attributes\"  : object {attribute_name: value} - use exact attribute values from the list below\n"
            . "- \"keywords\"    : array of additional search terms\n"
            . "\n"
            . "Price extraction rules:\n"
            . "- \"до 500\", \"less than 500\", \"under 500\", \"not more than 500\" -> price_max: 500\n"
            . "- \"від 200\", \"more than 200\", \"at least 200\"                  -> price_min: 200\n"
            . "- \"200-500\", \"between 200 and 500\"                            -> price_min:200, price_max:500\n"
            . "\n"
            . "Response format - search:\n"
            . "{\"intent\":\"search\",\"filters\":{\"category\":\"...\",\"problem\":\"...\",\"price_max\":500}}\n"
            . "\n"
            . "Response format - clarification needed:\n"
            . "{\"intent\":\"clarification\",\"question\":\"...\"}\n"
            . "\n"
            . "Rules:\n"
            . "- Omit filter keys you cannot confidently fill\n"
            . "- Use \"category\" only when the user explicitly names a store category, collection, or department. Do NOT infer a narrow category from hair type, hair concern, product type, or brand.\n"
            . "- Hair type / skin type / concern queries such as \"shampoo for curly hair\" should prefer attributes, problem, product_type, and keywords; leave category empty unless the category was explicitly named.\n"
            . "- Translate all values to English\n"
            . "- Use snake_case for problem/product_type values\n"
            . "- For attributes, prefer exact values from the \"Known attribute values\" list\n"
            . "- If clarification is needed, write the question in the same language as the user's query. Do not translate clarification questions to English.\n"
            . "\n"
            . 'Available store categories: ' . $categories . "\n"
            . 'Available product attributes: ' . $attributes . $attr_values_line . $brands_line;
    }

    private function get_category_slugs(): string {
        $cached = SMTTOOL_Cache::get_transient( 'smttool_ais_cat_slugs' );
        if ( is_string( $cached ) && $cached !== '' ) return $cached;

        $terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 60 ] );
        if ( is_wp_error( $terms ) || empty( $terms ) ) return 'unknown';
        $result = implode( ', ', array_column( (array) $terms, 'slug' ) );
        SMTTOOL_Cache::set_transient( 'smttool_ais_cat_slugs', $result, HOUR_IN_SECONDS );
        return $result;
    }

    private function get_attribute_names(): string {
        $cached = SMTTOOL_Cache::get_transient( 'smttool_ais_attr_names' );
        if ( is_string( $cached ) && $cached !== '' ) return $cached;

        if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) return 'unknown';
        $attrs = wc_get_attribute_taxonomies();
        if ( empty( $attrs ) ) return 'none';
        $result = implode( ', ', array_map( static fn( $a ) => $a->attribute_name, $attrs ) );
        SMTTOOL_Cache::set_transient( 'smttool_ais_attr_names', $result, HOUR_IN_SECONDS );
        return $result;
    }

    /**
     * Build a compact "attribute: val1, val2" listing for the system prompt.
     * Capped at 8 attributes × 20 values to keep prompt size reasonable.
     */
    private function get_attribute_values(): string {
        $cached = SMTTOOL_Cache::get_transient( 'smttool_ais_attr_values' );
        if ( $cached === '-' ) return '';
        if ( is_string( $cached ) && $cached !== '' ) return $cached;

        if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) return '';
        $attrs = wc_get_attribute_taxonomies();
        if ( empty( $attrs ) ) {
            SMTTOOL_Cache::set_transient( 'smttool_ais_attr_values', '-', HOUR_IN_SECONDS );
            return '';
        }

        $lines = [];
        foreach ( array_slice( $attrs, 0, 8 ) as $attr ) {
            $taxonomy = 'pa_' . $attr->attribute_name;
            $terms    = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 20 ] );
            if ( is_wp_error( $terms ) || empty( $terms ) ) continue;
            $lines[] = $attr->attribute_name . ': ' . implode( ', ', array_column( (array) $terms, 'name' ) );
        }

        if ( empty( $lines ) ) {
            SMTTOOL_Cache::set_transient( 'smttool_ais_attr_values', '-', HOUR_IN_SECONDS );
            return '';
        }

        $result = implode( ' | ', $lines );
        SMTTOOL_Cache::set_transient( 'smttool_ais_attr_values', $result, HOUR_IN_SECONDS );
        return $result;
    }

    /**
     * Return top brands for the system prompt.
     * Checks pa_brand, product_brand, and pwb-brand (WooCommerce Brands plugin).
     */
    private function get_top_brands(): string {
        $cached = SMTTOOL_Cache::get_transient( 'smttool_ais_brands' );
        if ( $cached === '-' ) return '';
        if ( is_string( $cached ) && $cached !== '' ) return $cached;

        foreach ( [ 'pa_brand', 'product_brand', 'pwb-brand' ] as $taxonomy ) {
            if ( ! taxonomy_exists( $taxonomy ) ) continue;
            $terms = get_terms( [
                'taxonomy'   => $taxonomy,
                'hide_empty' => true,
                'number'     => 30,
                'orderby'    => 'count',
                'order'      => 'DESC',
            ] );
            if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
                $result = implode( ', ', array_column( (array) $terms, 'name' ) );
                SMTTOOL_Cache::set_transient( 'smttool_ais_brands', $result, HOUR_IN_SECONDS );
                return $result;
            }
        }

        SMTTOOL_Cache::set_transient( 'smttool_ais_brands', '-', HOUR_IN_SECONDS ); // no brand taxonomy
        return '';
    }
}
