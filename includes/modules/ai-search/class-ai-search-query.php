<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Converts structured AI filters into a WP_Query / WooCommerce product query.
 * Implements progressive relaxation: if strict query returns nothing, retries
 * without tag constraints to avoid empty results from precise-but-unmapped filters.
 */
require_once __DIR__ . '/trait-ai-search-vocabulary.php';

class SMTTOOL_AI_Search_Query {
    use SMTTOOL_AI_Search_Vocabulary;

    private SMTTOOL_AI_Search_Mapping $mapping;
    private int $limit;
    private string $last_match_stage = 'none';
    private bool $last_match_reliable = false;
    private static array $attribute_term_cache = [];
    private ?array $vocabulary_cache = null;

    public function __construct( SMTTOOL_AI_Search_Mapping $mapping, int $limit = 20 ) {
        $this->mapping = $mapping;
        $this->limit   = $limit;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Run query with three-stage progressive relaxation.
     *
     * Stage 1 - full strict query (category + problem/type + attributes + price + keywords)
     * Stage 2 - drop attributes only          (keeps category + problem/type)
     * Stage 3 - also drop problem/product_type (keeps category + price + keywords)
     *
     * This ensures we degrade gracefully: a mis-mapped attribute doesn't wipe out a
     * well-resolved category, and we only fall all the way back when truly necessary.
     *
     * @param  array $filters Parsed AI filters
     * @return array          Formatted product array
     */
    public function run( array $filters ): array {
        $this->last_match_stage    = 'none';
        $this->last_match_reliable = false;

        // Stage 1 - strict
        $ids = $this->query_ids( $filters );
        if ( ! empty( $ids ) ) {
            $this->last_match_stage    = 'strict';
            $this->last_match_reliable = $this->has_reliable_structured_filters( $filters );
            return $this->ids_to_products( $ids );
        }

        // Stage 2 - drop attributes (attribute values are most likely to miss)
        $no_attrs = $this->relax_attributes( $filters );
        if ( $no_attrs !== $filters ) {
            $ids = $this->query_ids( $no_attrs );
            if ( ! empty( $ids ) ) {
                $this->last_match_stage = 'without_attributes';
                return $this->ids_to_products( $ids );
            }
        }

        // Stage 3 - also drop problem/product_type (keep category + price + keywords)
        $loose = $this->relax_intent( $no_attrs );
        if ( $loose !== $no_attrs ) {
            $ids = $this->query_ids( $loose );
            if ( ! empty( $ids ) ) {
                $this->last_match_stage = 'loose';
                return $this->ids_to_products( $ids );
            }
        }

        return [];
    }

    private function query_ids( array $filters ): array {
        $args = [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            // Fetch a wider relevance pool so in-stock products that rank just
            // below unavailable matches can still fill the visible result set.
            'posts_per_page' => $this->limit * 4,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'has_password'   => false,
        ];

        $tax_query  = [ SMTTOOL_AI_Search_Fallback::visibility_clause() ];
        $meta_query = [];
        $reliable_requested = 0;
        $reliable_applied   = 0;

        // Category
        if ( ! empty( $filters['category'] ) ) {
            $reliable_requested++;
            $slug = $this->mapping->resolve_category( $filters['category'] );
            if ( $slug ) {
                $reliable_applied++;
                $tax_query[] = [
                    'taxonomy' => 'product_cat',
                    'field'    => 'slug',
                    'terms'    => [ $slug ],
                    'operator' => 'IN',
                ];
            }
        }

        // Problem + product_type -> product tags
        foreach ( [ 'problem', 'product_type' ] as $field ) {
            if ( empty( $filters[ $field ] ) ) continue;
            $terms = $this->mapping->expand( $field, $filters[ $field ] );
            if ( ! empty( $terms ) ) {
                $tax_query[] = [
                    'taxonomy' => 'product_tag',
                    'field'    => 'slug',
                    'terms'    => $terms,
                    'operator' => 'IN',
                ];
            }
        }

        // Price range
        if ( isset( $filters['price_min'] ) && is_numeric( $filters['price_min'] ) ) {
            $meta_query[] = [
                'key'     => '_price',
                'value'   => (float) $filters['price_min'],
                'compare' => '>=',
                'type'    => 'NUMERIC',
            ];
        }
        if ( isset( $filters['price_max'] ) && is_numeric( $filters['price_max'] ) ) {
            $meta_query[] = [
                'key'     => '_price',
                'value'   => (float) $filters['price_max'],
                'compare' => '<=',
                'type'    => 'NUMERIC',
            ];
        }

        // Product attributes (pa_* taxonomies) - resolve to real slugs before querying
        if ( ! empty( $filters['attributes'] ) && is_array( $filters['attributes'] ) ) {
            foreach ( $filters['attributes'] as $attr_name => $attr_value ) {
                $reliable_requested++;
                $taxonomy = 'pa_' . sanitize_key( $attr_name );
                if ( ! taxonomy_exists( $taxonomy ) ) continue;

                $resolution = $this->resolve_attribute_terms( $taxonomy, (array) $attr_value );
                if ( empty( $resolution['slugs'] ) ) continue;

                // Only a resolution that hit a REAL term counts as reliable.
                // Pass-through fallback slugs still constrain the query (they
                // just yield no rows and trigger relaxation), but they must
                // not satisfy the "unresolved request" guard below.
                if ( $resolution['matched'] ) {
                    $reliable_applied++;
                }
                $tax_query[] = [
                    'taxonomy' => $taxonomy,
                    'field'    => 'slug',
                    'terms'    => $resolution['slugs'],
                    'operator' => self::attribute_terms_operator(
                        $taxonomy,
                        count( $resolution['slugs'] ),
                        $filters['_attribute_operators'][ $taxonomy ] ?? $filters['_attribute_operators'][ $attr_name ] ?? ''
                    ),
                ];
            }
        }

        // Internal default-segment exclusions are preserved through every
        // relaxation stage, but are never exposed as user-facing filters.
        if ( ! empty( $filters['_exclude_attributes'] ) && is_array( $filters['_exclude_attributes'] ) ) {
            foreach ( $filters['_exclude_attributes'] as $taxonomy => $slugs ) {
                $taxonomy = sanitize_key( (string) $taxonomy );
                $slugs    = array_values( array_unique( array_filter( array_map( 'sanitize_title', (array) $slugs ) ) ) );
                if ( empty( $slugs ) || ! taxonomy_exists( $taxonomy ) ) {
                    continue;
                }
                $tax_query[] = [
                    'taxonomy' => $taxonomy,
                    'field'    => 'slug',
                    'terms'    => $slugs,
                    'operator' => 'NOT IN',
                ];
            }
        }

        // Never let an unresolved category/attribute request degrade into an
        // unrestricted "all products" query. Progressive relaxation/fallback
        // can still handle it safely.
        if ( $reliable_requested > 0 && 0 === $reliable_applied ) {
            return [];
        }

        // Keyword search within structured query
        if ( ! empty( $filters['keywords'] ) && is_array( $filters['keywords'] ) ) {
            $args['s'] = implode( ' ', array_map( 'sanitize_text_field', $filters['keywords'] ) );
        }

        if ( count( $tax_query ) > 1 ) {
            $tax_query['relation'] = 'AND';
        }
        if ( ! empty( $tax_query ) ) {
            $args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
        }
        if ( count( $meta_query ) > 1 ) {
            $meta_query['relation'] = 'AND';
        }
        if ( ! empty( $meta_query ) ) {
            $args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
        }

        $q = new \WP_Query( $args );
        return $q->have_posts() ? $q->posts : [];
    }

    /**
     * A strict result constrained by a real category or product attribute is
     * reliable enough to return without padding it with weaker fallback hits.
     */
    private function has_reliable_structured_filters( array $filters ): bool {
        return ! empty( $filters['category'] )
            || ( ! empty( $filters['attributes'] ) && is_array( $filters['attributes'] ) );
    }

    public function get_last_match_stage(): string {
        return $this->last_match_stage;
    }

    public function has_reliable_match(): bool {
        return $this->last_match_reliable;
    }

    /** Stage 2: remove attribute constraints (most likely to mis-match). */
    private function relax_attributes( array $filters ): array {
        unset( $filters['attributes'], $filters['_attribute_operators'] );
        return $filters;
    }

    /** Stage 3: also remove problem + product_type (keep category, price, keywords). */
    private function relax_intent( array $filters ): array {
        unset( $filters['problem'], $filters['product_type'] );
        return $filters;
    }

    /**
     * Resolve AI-provided attribute values to real WooCommerce term slugs.
     *
     * Resolution order (first match wins):
     *   0. Brand/attribute alias normalization (e.g. "барекс" -> "barex")
     *   1. Exact slug match via sanitize_title()
     *   2. Case-insensitive name LIKE match
     *   3. Fallback: sanitize_title( $raw ) - same original behaviour
     *
     * @param  string   $taxonomy  e.g. 'pa_color'
     * @param  string[] $values    Raw values from the AI parser
     * @return array{slugs:string[],matched:bool}  Resolved slugs (may include
     *               fallback slugs) + whether at least one REAL term matched.
     */
    // resolve_attribute_terms() is provided by SMTTOOL_AI_Search_Vocabulary.

    /**
     * Load (and request-cache) a taxonomy's term lookup maps:
     *   'slug' => [ slug => slug ], 'name' => [ name_lowercase => slug ].
     * Shared by resolve_attribute_terms() and the local attribute detector.
     *
     * @return array{slug:array<string,string>,name:array<string,string>,label:array<string,string>}
     */
    // load_taxonomy_term_maps() is provided by SMTTOOL_AI_Search_Vocabulary.

    /* ==================================================================
     * LOCAL ATTRIBUTE DETECTOR  (deterministic controlled-vocabulary match)
     *
     * Scans a query against the catalogue's own attribute term names/slugs
     * plus the admin alias map, and turns recognised words/phrases into a
     * strict taxonomy filter. This runs BEFORE the AI parser so a precise
     * query like "дитячий шампунь" behaves like a mini-filter
     * (pa_pryznachennia = Для дітей  AND  pa_typ-tovaru = Шампунь) instead of
     * a fuzzy full-text search that matches the words anywhere in the content.
     * ================================================================== */

    /**
     * Resolve an alias-map attribute key to a real taxonomy name.
     * Standard product attributes are prefixed "pa_"; brand-style taxonomies
     * (product_brand, pwb-brand) are stored under their own name.
     */
    // resolve_taxonomy_name() is provided by SMTTOOL_AI_Search_Vocabulary.

    /**
     * Build (request-cached) the phrase → {taxonomy, slug} vocabulary across
     * every attribute taxonomy that has an alias block configured.
     *
     * @return array{
     *   phrases:array<string,array{tax:string,slug:string}>,
     *   ambiguous:array<string,bool>,
     *   term_names:array<string,array<string,string>>,
     *   max_words:int
     * }
     */
    // build_vocabulary() is provided by SMTTOOL_AI_Search_Vocabulary.

    /**
     * Normalize both vocabulary phrases and user queries with the exact same
     * punctuation rules so terms such as "Оксидант/Активатор" remain matchable.
     */
    // normalize_detector_phrase() is provided by SMTTOOL_AI_Search_Vocabulary.

    /** Minimum characters that must remain after stripping an ending. */
    private const STEM_MIN_LEN = 4;

    /**
     * Inflectional endings stripped to obtain a pseudo-stem, longest first.
     * Covers the productive Ukrainian + Russian adjective/participle and
     * singular/most-plural noun cases. Masculine 2-letter noun endings
     * (-ом/-ем/-ам/-ов/-ів/-ей) are deliberately excluded: they collide with
     * real stems too often ("бальзам" → "бальз"), and the surviving forms are
     * rare in search queries. Tune via the smttool_ais_stem_suffixes filter.
     *
     * @return string[]
     */
    // stem_suffixes() is provided by SMTTOOL_AI_Search_Vocabulary.

    /**
     * Strip one inflectional ending from a single word, keeping at least
     * STEM_MIN_LEN characters. Short words are returned unchanged.
     */
    // stem_word() is provided by SMTTOOL_AI_Search_Vocabulary.

    /** Stem each token of a (possibly multi-word) phrase and re-join. */
    // stem_phrase() is provided by SMTTOOL_AI_Search_Vocabulary.

    /**
     * Detect controlled-vocabulary attribute terms in a query.
     *
     * @param  string   $query      Synonym-normalised query.
     * @param  string[] $stop_words Stop words to drop from the leftover text.
     * @return array{tax_terms:array<string,string[]>,tax_operators:array<string,string>,labels:string[],leftover:string,taxonomy_count:int,has_ambiguity:bool,has_implicit:bool}
     */
    // detect_attribute_filter() is provided by SMTTOOL_AI_Search_Vocabulary.

    // humanize_term_label() is provided by SMTTOOL_AI_Search_Vocabulary.

    /**
     * Strict attribute mini-filter: AND across taxonomies, each IN its matched
     * slugs. Optional leftover keywords are ANDed as a text search WITHIN the
     * filtered set; if that yields nothing they are dropped (the attribute
     * constraint alone is kept) rather than widening the search.
     *
     * @param array<string,string[]> $tax_terms     taxonomy => term slugs
     * @param array<string,string>   $tax_operators taxonomy => IN or AND
     * @param array<string,string[]> $exclude_terms taxonomy => term slugs (NOT IN)
     */
    public function run_attribute_filter( array $tax_terms, string $keywords = '', array $exclude_terms = [], array $tax_operators = [], bool $relax_keywords = true ): array {
        $this->last_match_stage    = 'attribute';
        $this->last_match_reliable = true;

        $run = function ( bool $with_keywords ) use ( $tax_terms, $keywords, $exclude_terms, $tax_operators ): array {
            $tax_query    = [ 'relation' => 'AND', SMTTOOL_AI_Search_Fallback::visibility_clause() ];
            $has_positive = false;
            foreach ( $tax_terms as $taxonomy => $slugs ) {
                $slugs = array_values( array_unique( array_filter( (array) $slugs ) ) );
                if ( empty( $slugs ) || ! taxonomy_exists( (string) $taxonomy ) ) {
                    continue;
                }
                $tax_query[]  = [
                    'taxonomy' => $taxonomy,
                    'field'    => 'slug',
                    'terms'    => $slugs,
                    'operator' => self::attribute_terms_operator(
                        (string) $taxonomy,
                        count( $slugs ),
                        $tax_operators[ $taxonomy ] ?? ''
                    ),
                ];
                $has_positive = true;
            }

            // Default-segment exclusions (e.g. hide men's / kids' products
            // unless explicitly requested). Products carrying none of these
            // terms — the unmarked default — are kept.
            foreach ( $exclude_terms as $taxonomy => $slugs ) {
                $slugs = array_values( array_unique( array_filter( (array) $slugs ) ) );
                if ( empty( $slugs ) || ! taxonomy_exists( (string) $taxonomy ) ) {
                    continue;
                }
                $tax_query[] = [
                    'taxonomy' => $taxonomy,
                    'field'    => 'slug',
                    'terms'    => $slugs,
                    'operator' => 'NOT IN',
                ];
            }

            // Require at least one positive clause — an exclusion-only query
            // ("everything except men's") is not a meaningful search.
            if ( ! $has_positive || count( $tax_query ) < 2 ) {
                return [];
            }

            $args = [
                'post_type'           => 'product',
                'post_status'         => 'publish',
                'posts_per_page'      => $this->limit * 4,
                'fields'              => 'ids',
                'ignore_sticky_posts' => true,
                'no_found_rows'       => true,
                'has_password'        => false,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
                'tax_query'           => $tax_query,
            ];
            if ( $with_keywords && $keywords !== '' ) {
                $args['s'] = $keywords;
            }

            $q = new \WP_Query( $args );
            return $q->have_posts() ? $q->posts : [];
        };

        $ids = $run( true );
        if ( empty( $ids ) && $keywords !== '' && $relax_keywords ) {
            // Leftover text too restrictive — keep the attribute filter, drop the words.
            $this->last_match_stage = 'attribute_relaxed';
            $ids                    = $run( false );
        }

        return $this->ids_to_products( $ids );
    }

    private static function attribute_terms_operator( string $taxonomy, int $term_count, string $requested = '' ): string {
        $requested = strtoupper( trim( $requested ) );
        if ( in_array( $requested, [ 'IN', 'AND' ], true ) ) {
            return $requested;
        }
        if ( $term_count < 2 ) {
            return 'IN';
        }

        // Multi-select-by-default taxonomies: several terms mean the product
        // must carry ALL of them (intersection). Hair-type / skin-type are
        // deliberately excluded — there a multi-term query reads as "for dry
        // OR damaged hair", so they fall through to IN (union) below.
        return in_array( $taxonomy, [
            'pa_pryznachennia',
            'pa_vlastyvosti',
            'pa_zastosuvannia',
        ], true ) ? 'AND' : 'IN';
    }

    // disjunction_tokens() is provided by SMTTOOL_AI_Search_Vocabulary.

    private function ids_to_products( array $ids ): array {
        return self::format_search_ids( $ids, $this->limit );
    }

    public static function format_search_ids( array $ids, int $limit ): array {
        if ( empty( $ids ) ) return [];
        $ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
        // Prime WP post cache + thumbnail cache in one batch to avoid N+1 queries.
        _prime_post_caches( $ids, false, true );

        // Keep stock priority, then drop invisible candidates before slicing.
        $products = [];
        foreach ( self::stock_priority_ids( $ids, count( $ids ) ) as $id ) {
            $product = wc_get_product( $id );
            if ( ! $product || $product->is_type( 'variation' ) || ! SMTTOOL_AI_Search_Fallback::is_searchable( $product ) ) continue;
            $products[$id] = $product;
            if ( count( $products ) >= max( 1, $limit ) ) break;
        }

        // Prime per-object term cache so format()'s wc_get_product_terms
        // brand lookup hits the object cache instead of issuing N queries.
        if ( taxonomy_exists( 'product_brand' ) ) {
            update_object_term_cache( array_keys( $products ), 'product' );
        }
        return array_values( array_map( [ self::class, 'format' ], $products ) );
    }

    /**
     * Order IDs in-stock-first (relevance preserved within each group) and
     * slice to $limit, reading stock from the primed post-meta cache. The
     * 'outofstock' check mirrors prioritize_in_stock(): onbackorder counts
     * as available, same as WC_Product::is_in_stock().
     *
     * @param  int[] $ids Candidate IDs — post meta caches must be primed.
     * @return int[]
     */
    public static function stock_priority_ids( array $ids, int $limit ): array {
        $in_stock     = [];
        $out_of_stock = [];

        foreach ( $ids as $id ) {
            if ( 'outofstock' !== get_post_meta( $id, '_stock_status', true ) ) {
                $in_stock[] = $id;
            } else {
                $out_of_stock[] = $id;
            }
        }

        return array_slice( array_merge( $in_stock, $out_of_stock ), 0, max( 1, $limit ) );
    }

    /**
     * Preserve relevance within each group, but fill the result limit with
     * available products before appending unavailable products.
     */
    public static function prioritize_in_stock( array $products, int $limit ): array {
        $in_stock     = [];
        $out_of_stock = [];

        foreach ( $products as $product ) {
            if ( ! empty( $product['in_stock'] ) ) {
                $in_stock[] = $product;
            } else {
                $out_of_stock[] = $product;
            }
        }

        return array_slice( array_merge( $in_stock, $out_of_stock ), 0, max( 1, $limit ) );
    }

    public static function format( \WC_Product $product ): array {
        $thumb = wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' );
        $brand = '';

        if ( taxonomy_exists( 'product_brand' ) ) {
            $brands = wc_get_product_terms( $product->get_id(), 'product_brand', [ 'fields' => 'names' ] );
            if ( ! is_wp_error( $brands ) && ! empty( $brands ) ) {
                $brand = (string) reset( $brands );
            }
        }

        return [
            'id'          => $product->get_id(),
            'name'        => $product->get_name(),
            'brand'       => $brand,
            'url'         => get_permalink( $product->get_id() ),
            // kses here so the frontend can insert price_html via innerHTML
            // without trusting third-party price filters blindly.
            'price_html'  => wp_kses_post( $product->get_price_html() ),
            'price'       => (float) $product->get_price(),
            'image'       => $thumb ?: wc_placeholder_img_src( 'woocommerce_thumbnail' ),
            'rating'      => (float) $product->get_average_rating(),
            'rating_count'=> (int)   $product->get_rating_count(),
            'in_stock'    => $product->is_in_stock(),
            'add_to_cart' => [
                'url'  => get_permalink( $product->get_id() ),
                'text' => $product->add_to_cart_text(),
            ],
        ];
    }
}
