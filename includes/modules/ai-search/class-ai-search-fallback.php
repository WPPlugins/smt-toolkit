<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Two-stage fallback search:
 *   Stage 1 - WP_Query 's' (WordPress native LIKE search on title/content/excerpt)
 *   Stage 2 - Cosine similarity on OpenAI embeddings (only when enabled + indexed)
 *
 * Hybrid scoring: if both stages return results, re-ranks by blending
 * text-match relevance (position in Stage 1 results) with semantic similarity.
 *
 * The mapping object is accepted from the caller so synonym normalization and
 * attribute alias lookup use the same stored config as the main query builder.
 */
class SMTTOOL_AI_Search_Fallback {

    private int  $limit;
    private bool $embeddings_enabled;
    private bool $semantic_deferred = false;
    private SMTTOOL_AI_Search_Mapping $mapping;

    public function __construct(
        int $limit = 20,
        bool $embeddings_enabled = false,
        ?SMTTOOL_AI_Search_Mapping $mapping = null
    ) {
        $this->limit              = $limit;
        $this->embeddings_enabled = $embeddings_enabled;
        // If no mapping supplied (e.g. in tests), use an empty one.
        $this->mapping            = $mapping ?? new SMTTOOL_AI_Search_Mapping();
    }

    /* ------------------------------------------------------------------ */

    /**
     * Product identity lookup, before inferred segments or semantic search.
     * Null means a general query; an empty array means an unknown identifier.
     */
    public function direct_search( string $query, bool $allow_title_phrase = true ): ?array {
        $query = trim( $query );
        $exact_id = wc_get_product_id_by_sku( $query );
        if ( $exact_id ) {
            return $this->direct_products( [ (int) $exact_id ] );
        }

        // A compact code containing digits is not a semantic shopping request.
        if ( preg_match( '/^(?=.*[0-9])[\p{L}\p{N}_.\/-]{2,}$/u', $query ) ) {
            $ids = ( new \WP_Query( [
                'post_type' => [ 'product', 'product_variation' ],
                'post_status' => 'publish',
                'posts_per_page' => $this->limit * 4,
                'fields' => 'ids',
                'no_found_rows' => true,
                'meta_query' => [ [ 'key' => '_sku', 'value' => $query, 'compare' => 'LIKE' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            ] ) )->posts;
            return $this->direct_products( $ids ?: [] );
        }

        // Match the literal phrase in the title only, never description text.
        // Recognised broad attribute queries retain their segment restrictions;
        // only a complete product title may override them without leftover text.
        $ids = ( new \WP_Query( [
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $this->limit * 4,
            'fields' => 'ids',
            'no_found_rows' => true,
            's' => $query,
            'sentence' => true,
            'search_columns' => [ 'post_title' ],
            'orderby' => 'relevance',
            'has_password' => false,
            'tax_query' => [ self::visibility_clause() ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
        ] ) )->posts ?: [];
        if ( ! $allow_title_phrase ) {
            $ids = array_filter( $ids, static fn( $id ): bool =>
                smttool_strtolower( trim( get_the_title( $id ) ) ) === smttool_strtolower( $query )
            );
        }
        $products = $this->direct_products( $ids );
        return $products ?: null;
    }

    private function direct_products( array $ids ): array {
        $products = [];
        foreach ( $ids as $id ) {
            $product = wc_get_product( $id );
            if ( ! $product || $product->get_status() !== 'publish' ) continue;
            if ( $product->is_type( 'variation' ) ) {
                $product = wc_get_product( $product->get_parent_id() );
            }
            // Segment defaults are bypassed, not publication/catalog visibility.
            if ( ! self::is_searchable( $product ) ) continue;
            if ( isset( $products[ $product->get_id() ] ) ) continue;
            $products[ $product->get_id() ] = SMTTOOL_AI_Search_Query::format( $product );
        }
        return SMTTOOL_AI_Search_Query::prioritize_in_stock( array_values( $products ), $this->limit );
    }

    /**
     * Run fallback search.
     *
     * @param  string $query   Original user query
     * @param  array  $filters Parsed filters (price only, for fallback narrowing)
     * @return array           Formatted product array
     */
    public static function is_searchable( $product ): bool {
        if ( ! ( $product && $product->get_status() === 'publish'
            && in_array( $product->get_catalog_visibility(), [ 'visible', 'search' ], true )
            && ( 'yes' !== get_option( 'woocommerce_hide_out_of_stock_items' ) || $product->is_in_stock() )
            && ! post_password_required( $product->get_id() ) ) ) return false;
        // Honour store visibility extensions without using the REST request's is_search() flag.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return (bool) apply_filters( 'woocommerce_product_is_visible', true, $product->get_id() );
    }

    public static function visibility_clause(): array {
        $excluded = [ 'exclude-from-search' ];
        if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) $excluded[] = 'outofstock';
        return [ 'taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => $excluded, 'operator' => 'NOT IN' ];
    }

    public function semantic_deferred(): bool {
        return $this->semantic_deferred;
    }

    public function search( string $query, array $filters = [] ): array {
        // Normalise query with synonym table before text search
        $normalized = $this->mapping->normalize_query( $query );

        // Stage 1: text search
        $text_ids = $this->text_search( $normalized, $filters );

        // Stage 2: embeddings when lexical results cannot fill the configured
        // limit with available products.
        $sem_ids = [];
        if ( $this->embeddings_enabled && $this->count_in_stock_ids( $text_ids ) < $this->limit ) {
            $sem_ids = $this->filter_excluded_ids( $this->embedding_search( $normalized ), $filters );
        }

        if ( ! empty( $sem_ids ) ) {
            $merged = $this->hybrid_rank( $text_ids, $sem_ids );
        } else {
            $merged = $text_ids;
        }

        // Keep a wider candidate pool until stock-priority ordering is applied.
        $merged = array_slice( array_unique( $merged ), 0, $this->limit * 4 );
        return $this->ids_to_products( $merged );
    }

    /* ------------------------------------------------------------------ */

    /**
     * Lexical text search with two sub-passes:
     *   A - WP native 's' search (title + content + excerpt) with relevance ordering
     *   B - SKU exact + partial match (merged ahead of text results for precision)
     */
    private function text_search( string $query, array $filters ): array {
        $meta_query = $this->build_price_meta_query( $filters );
        $tax_query  = $this->build_exclusion_tax_query( $filters );
        $tax_query[] = self::visibility_clause();
        $query_variants = $this->mapping->expand_shade_query_variants( $query );
        if ( empty( $query_variants ) ) {
            $query_variants = [ $query ];
        }

        $text_ids = [];
        $sku_ids  = [];

        foreach ( $query_variants as $variant ) {
            // Sub-pass A: standard WP text search
            $args = [
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => $this->limit * 4,
                'fields'         => 'ids',
                's'              => $variant,
                'orderby'        => 'relevance',
                'no_found_rows'  => true,
                'has_password'   => false,
            ];
            if ( ! empty( $meta_query ) ) {
                $args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            }
            if ( ! empty( $tax_query ) ) {
                $args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
            }

            $text_ids = array_merge( $text_ids, ( new \WP_Query( $args ) )->posts ?: [] );

            // Sub-pass B: SKU lookup - exact match first, then partial LIKE
            $sku_ids = array_merge( $sku_ids, $this->sku_search( $variant, $meta_query, $tax_query, $filters ) );
        }

        $text_ids = array_values( array_unique( array_map( 'intval', $text_ids ) ) );
        $sku_ids  = array_values( array_unique( array_map( 'intval', $sku_ids ) ) );

        // SKU matches are ranked first (more precise), text matches fill the rest
        if ( ! empty( $sku_ids ) ) {
            return array_values( array_unique( array_merge( $sku_ids, $text_ids ) ) );
        }

        return $text_ids;
    }

    /**
     * Exact + partial SKU search.
     */
    private function sku_search( string $query, array $meta_query, array $tax_query = [], array $filters = [] ): array {
        $clean = sanitize_text_field( trim( $query ) );
        if ( strlen( $clean ) < 2 ) {
            return [];
        }

        $exact_id = wc_get_product_id_by_sku( $clean );
        $ids      = $exact_id ? $this->filter_excluded_ids( [ (int) $exact_id ], $filters ) : [];

        $sku_meta = array_merge(
            [ [ 'key' => '_sku', 'value' => $clean, 'compare' => 'LIKE' ] ],
            $meta_query
        );
        if ( count( $sku_meta ) > 1 ) {
            $sku_meta['relation'] = 'AND';
        }
        $args = [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => 10,
            'fields'         => 'ids',
            'meta_query'     => $sku_meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
        ];
        if ( ! empty( $tax_query ) ) {
            $args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
        }
        $partial = ( new \WP_Query( $args ) )->posts ?: [];

        return array_values( array_unique( array_merge( $ids, array_map( 'intval', $partial ) ) ) );
    }

    private function build_price_meta_query( array $filters ): array {
        $meta_query = [];
        if ( isset( $filters['price_min'] ) && is_numeric( $filters['price_min'] ) ) {
            $meta_query[] = [ 'key' => '_price', 'value' => (float) $filters['price_min'], 'compare' => '>=', 'type' => 'NUMERIC' ];
        }
        if ( isset( $filters['price_max'] ) && is_numeric( $filters['price_max'] ) ) {
            $meta_query[] = [ 'key' => '_price', 'value' => (float) $filters['price_max'], 'compare' => '<=', 'type' => 'NUMERIC' ];
        }
        if ( count( $meta_query ) > 1 ) {
            $meta_query['relation'] = 'AND';
        }
        return $meta_query;
    }

    private function build_exclusion_tax_query( array $filters ): array {
        $tax_query = [];
        foreach ( (array) ( $filters['_exclude_attributes'] ?? [] ) as $taxonomy => $slugs ) {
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
        if ( count( $tax_query ) > 1 ) {
            $tax_query['relation'] = 'AND';
        }
        return $tax_query;
    }

    private function filter_excluded_ids( array $ids, array $filters ): array {
        $ids        = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        $exclusions = (array) ( $filters['_exclude_attributes'] ?? [] );
        if ( empty( $ids ) || empty( $exclusions ) ) {
            return $ids;
        }

        $check_ids = [];
        foreach ( $ids as $id ) {
            $check_ids[] = wp_get_post_parent_id( $id ) ?: $id;
        }
        update_object_term_cache( array_values( array_unique( $check_ids ) ), 'product' );

        $kept = [];
        foreach ( $ids as $id ) {
            $term_object_id = wp_get_post_parent_id( $id ) ?: $id;
            $excluded       = false;
            foreach ( $exclusions as $taxonomy => $slugs ) {
                if ( taxonomy_exists( (string) $taxonomy ) && has_term( (array) $slugs, (string) $taxonomy, $term_object_id ) ) {
                    $excluded = true;
                    break;
                }
            }
            if ( ! $excluded ) {
                $kept[] = $id;
            }
        }
        return $kept;
    }

    private function embedding_search( string $query ): array {
        $config = SMTTOOL_AI_Search_Module::get_config();
        if ( empty( $config['openai_api_key'] ) ) return [];

        // Cap query length BEFORE hashing — keeps the cache key set bounded
        // and stops crafted long queries from polluting wp_options.
        $normalized = mb_substr( smttool_strtolower( trim( $query ) ), 0, 300 );
        $vector_key = 'smttool_ais_vec_' . md5(wp_json_encode([$normalized, $config['embed_model'] ?? 'text-embedding-3-small']));
        $cache_key = 'smttool_ais_sem_' . md5(wp_json_encode([
            $vector_key, $this->limit, SMTTOOL_AI_Search_Embeddings::index_version(),
        ]));
        $cached     = SMTTOOL_Cache::get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            return array_map( 'intval', $cached );
        }

        $lock = SMTTOOL_Concurrency::acquire( $cache_key, 120 );
        if ( ! $lock ) { $this->semantic_deferred = true; return []; }
        try {
            $cached = SMTTOOL_Cache::get_transient( $cache_key );
            if ( is_array( $cached ) ) return array_map( 'intval', $cached );
            if ( SMTTOOL_AI_Search_Rest::check_rate_limits( $config ) ) {
                $this->semantic_deferred = true;
                return [];
            }
            $query_vec = SMTTOOL_Cache::get_transient($vector_key);
            if (!is_array($query_vec) || !$query_vec) {
                $embedder = new SMTTOOL_AI_Search_Embeddings();
                $query_vec = $embedder->embed_text($query);
                if (is_wp_error($query_vec) || empty($query_vec)) {
                    $this->semantic_deferred = true;
                    return [];
                }
                SMTTOOL_Cache::set_transient($vector_key, $query_vec, DAY_IN_SECONDS);
            }
            $ids = $this->cosine_top_n($query_vec, $cache_key . '_progress');
            if (!$this->semantic_deferred) SMTTOOL_Cache::set_transient($cache_key, $ids, HOUR_IN_SECONDS);
            return $ids;
        } finally {
            SMTTOOL_Concurrency::release( $lock );
        }
    }

    /** Resume a bounded scan on the next search without dropping higher product IDs. */
    private function cosine_top_n(array $query_vec, string $progress_key): array {
        global $wpdb;
        $table = SMTTOOL_AI_Search_Module::get_embeddings_table();
        $progress = SMTTOOL_Cache::get_transient($progress_key);
        $after = (int) ($progress['after'] ?? 0);
        $scores = $progress['scores'] ?? [];
        $dimension = count($query_vec);
        $deadline = microtime(true) + 4;
        $batch = 500;
        $scanned = 0;

        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scan the embeddings table by indexed ID. Completed rankings and partial progress are cached above the row level.
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT product_id, embedding FROM %i WHERE product_id > %d ORDER BY product_id LIMIT %d',
                $table, $after, $batch
            ), ARRAY_A);
            if ($wpdb->last_error) {
                $this->semantic_deferred = true;
                break;
            }
            foreach ($rows as $row) {
                $after = (int) $row['product_id'];
                $vector = json_decode($row['embedding'], true);
                if (is_array($vector) && count($vector) === $dimension) {
                    $scores[$after] = $this->cosine($query_vec, $vector);
                }
            }
            arsort($scores, SORT_NUMERIC);
            $scores = array_slice($scores, 0, $this->limit * 4, true);
            $scanned += count($rows);
            if (count($rows) < $batch) {
                SMTTOOL_Cache::delete_transient($progress_key);
                break;
            }
            if ($scanned >= 10000 || microtime(true) >= $deadline) {
                SMTTOOL_Cache::set_transient($progress_key, ['after' => $after, 'scores' => $scores], DAY_IN_SECONDS);
                $this->semantic_deferred = true;
                break;
            }
        } while (true);
        return array_keys($scores);
    }

    private function count_in_stock_ids( array $ids ): int {
        $ids = array_unique( array_map( 'intval', $ids ) );
        if ( empty( $ids ) ) {
            return 0;
        }

        // Hidden/stale candidates cannot fill the public result quota.
        _prime_post_caches( $ids, false, true );

        $count = 0;
        foreach ( $ids as $id ) {
            if ( 'outofstock' !== get_post_meta( $id, '_stock_status', true ) && self::is_searchable( wc_get_product( $id ) ) ) {
                $count++;
                if ( $count >= $this->limit ) {
                    break;
                }
            }
        }

        return $count;
    }

    /**
     * Hybrid ranking: text-match position (0.7) + semantic score (0.3)
     */
    private function hybrid_rank( array $text_ids, array $sem_ids ): array {
        $all_ids = array_unique( array_merge( $text_ids, $sem_ids ) );
        $n_text  = count( $text_ids );
        $n_sem   = count( $sem_ids );

        $scores = [];
        foreach ( $all_ids as $id ) {
            $ti = array_search( $id, $text_ids, true );
            $si = array_search( $id, $sem_ids,  true );

            $text_score = $ti !== false ? ( 1 - $ti / max( 1, $n_text ) ) : 0.0;
            $sem_score  = $si !== false ? ( 1 - $si / max( 1, $n_sem  ) ) : 0.0;

            $scores[ $id ] = $text_score * 0.7 + $sem_score * 0.3;
        }

        arsort( $scores );
        return array_map( 'intval', array_keys( $scores ) );
    }

    private function cosine( array $a, array $b ): float {
        $dot = $na = $nb = 0.0;
        $len = min( count( $a ), count( $b ) );
        for ( $i = 0; $i < $len; $i++ ) {
            $dot += $a[$i] * $b[$i];
            $na  += $a[$i] * $a[$i];
            $nb  += $b[$i] * $b[$i];
        }
        return ( $na > 0 && $nb > 0 ) ? ( $dot / ( sqrt( $na ) * sqrt( $nb ) ) ) : 0.0;
    }

    private function ids_to_products( array $ids ): array {
        if ( empty( $ids ) ) return [];
        $int_ids = array_map( 'intval', $ids );
        _prime_post_caches( $int_ids, false, true );

        // Stock-priority + slice BEFORE building product objects (see
        // SMTTOOL_AI_Search_Query::ids_to_products for rationale).
        $final = SMTTOOL_AI_Search_Query::stock_priority_ids( $int_ids, count( $int_ids ) );

        // Prime term cache so format()'s brand lookup hits the object cache
        // instead of N queries per result.
        if ( taxonomy_exists( 'product_brand' ) ) {
            update_object_term_cache( $final, 'product' );
        }
        // Use the same mapping object so alias normalisation is consistent.
        $q_obj = new SMTTOOL_AI_Search_Query( $this->mapping, $this->limit );
        $out   = [];
        foreach ( $final as $id ) {
            $product = wc_get_product( $id );
            if ( ! $product || $product->is_type( 'variation' ) || ! self::is_searchable( $product ) ) continue;
            $out[] = $q_obj->format( $product );
            if ( count( $out ) >= max( 1, $this->limit ) ) break;
        }
        return $out;
    }
}
