<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * REST endpoint: POST /wp-json/smt/v1/ai-search
 * Also registers admin AJAX handlers for settings, reindex, test,
 * attribute-alias editing, and synonym editing.
 *
 * Rate-limiting architecture (applied only to uncached / real API requests):
 *
 *   - Per-IP burst  : max 2 requests per 10 seconds
 *   - Per-IP minute : max 5 requests per minute
 *   - Per-IP hour   : max 20 requests per hour
 *   - Global hour   : configurable hard cap (default 200/hour across all IPs)
 *   - In-flight lock: prevents duplicate concurrent requests for the same
 *                     uncached query from hitting OpenAI simultaneously.
 */
class SMTTOOL_AI_Search_Rest {

    private const MIN_AI_MEANINGFUL_WORDS = 4;

    public static function init(): void {
        SMTTOOL_Router::register( '/ai-search', [ __CLASS__, 'handle' ], 'public', 'POST' );

        // Fresh wp_rest nonce for the frontend widget. The nonce baked into the
        // page via wp_localize_script goes stale when a full-page cache serves
        // HTML older than the nonce lifetime (12-24h) — the widget would then
        // get 403 on every search. This endpoint is intentionally registered
        // WITHOUT the nonce permission (chicken-and-egg) and is uncacheable;
        // it leaks nothing (a logged-out wp_rest nonce is not a secret) and
        // the search route itself stays nonce-gated + rate-limited.
        add_action(
            'rest_api_init',
            static function (): void {
                register_rest_route( 'smt/v1', '/ai-search-nonce', [
                    'methods'             => 'POST',
                    'callback'            => static function () {
                        nocache_headers();
                        return rest_ensure_response( [ 'nonce' => wp_create_nonce( 'wp_rest' ) ] );
                    },
                    'permission_callback' => '__return_true',
                ] );
            }
        );

        add_action( 'wp_ajax_smttool_ai_search_save',            [ __CLASS__, 'ajax_save' ] );
        add_action( 'wp_ajax_smttool_ai_search_reindex',         [ __CLASS__, 'ajax_reindex' ] );
        add_action( 'wp_ajax_smttool_ai_search_test',            [ __CLASS__, 'ajax_test' ] );
        add_action( 'wp_ajax_smttool_ai_search_get_attr_terms',  [ __CLASS__, 'ajax_get_attr_terms' ] );
        add_action( 'wp_ajax_smttool_ai_search_save_attr',       [ __CLASS__, 'ajax_save_attr_mapping' ] );
        add_action( 'wp_ajax_smttool_ai_search_save_synonyms',   [ __CLASS__, 'ajax_save_synonyms' ] );
        add_action( 'wp_ajax_smttool_ai_search_save_stop_words', [ __CLASS__, 'ajax_save_stop_words' ] );
        add_action( 'wp_ajax_smttool_ai_search_save_segments',   [ __CLASS__, 'ajax_save_segments' ] );
    }

    /* ------------------------------------------------------------------ */

    public static function handle( \WP_REST_Request $request ): array|\WP_Error {
        $body  = $request->get_json_params() ?: [];
        $query = sanitize_text_field( $body['query'] ?? '' );

        $query_len = mb_strlen( $query );
        if ( $query_len < 2 ) {
            return new \WP_Error( 'query_short', __( 'Search query is too short.', 'smt-toolkit' ), [ 'status' => 400 ] );
        }
        if ( $query_len > 300 ) {
            return new \WP_Error( 'query_long', __( 'Search query is too long.', 'smt-toolkit' ), [ 'status' => 400 ] );
        }

        $config = SMTTOOL_AI_Search_Module::get_config();

        if ( empty( $config['search_enabled'] ) ) {
            return new \WP_Error( 'disabled', __( 'AI Search is disabled.', 'smt-toolkit' ), [ 'status' => 503 ] );
        }

        // Build mapping once - used for cache key, query builder, fallback, and synonym normalisation.
        $mapping = new SMTTOOL_AI_Search_Mapping( $config['mapping'] ?? [] );

        // Normalise for attribute/semantic routing, retaining raw identity text.
        $normalized_query = $mapping->normalize_query( $query );
        $meaningful_count = self::count_meaningful_words( $normalized_query );
        $use_ai           = $meaningful_count >= self::MIN_AI_MEANINGFUL_WORDS;

        // Routing is deterministic for raw + normalised query and config
        // (identity → attributes → AI → keyword), so the cache key does not need
        // an ai/local discriminator; a version token suffices.
        $config_hash = md5( serialize( [    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
            $config['mapping']            ?? [],
            empty($config['embeddings_enabled']) ? false : ['semantic-v2', $config['embed_model'] ?? 'text-embedding-3-small'],
            (int)  ( $config['results_limit']      ?? 20 ),
            'routing-identity-first-v8-ids',
            get_option( 'smttool_search_catalog_version', '' ),
            self::get_stop_words( $config ),
            'stock-first-v1',
            'clarification-language-v1',
            'reliable-structured-match-v1',
            get_locale(),
        ] ) );
        // Raw text matters for literal titles and SKUs (before synonym rewriting).
        $cache_key = 'smttool_ais_' . md5( trim( $query ) . '|' . $normalized_query . $config_hash );

        $cached = SMTTOOL_Cache::get_transient( $cache_key );
        if ( $cached !== false && is_array( $cached ) ) {
            return self::hydrate_cached_result( array_merge( $cached, [ 'cached' => true ] ) );
        }

        $results_limit = (int) ( $config['results_limit'] ?? 20 );

        // ---- STRICT LOCAL ATTRIBUTE FILTER --------------------------------
        // After identity lookup, deterministic controlled-vocabulary matching
        // takes priority over AI. When the query
        // names real attribute terms (e.g. "дитячий шампунь" → Для дітей +
        // Шампунь) we answer with a strict AND filter and skip the AI parser
        // and the fuzzy keyword/semantic fallback entirely — that is what stops
        // unrelated products leaking into the results.
        $attr_builder = new SMTTOOL_AI_Search_Query( $mapping, $results_limit );
        $attr         = $attr_builder->detect_attribute_filter( $normalized_query, self::get_stop_words( $config ) );
        $exclude_terms = $attr['exclude_terms'] ?? [];

        $direct = ( new SMTTOOL_AI_Search_Fallback( $results_limit, false, $mapping ) )->direct_search(
            $query,
            empty( $attr['tax_terms'] ) || self::count_meaningful_words( (string) ( $attr['leftover'] ?? '' ) ) > 0
        );
        if ( $direct !== null ) {
            $result = [
                'intent' => 'search',
                'filters' => [ 'keywords' => [ $query ] ],
                'products' => $direct,
                'count' => count( $direct ),
                'cached' => false,
                'search_mode' => 'local',
                'match_stage' => 'identity',
                'reliable_match' => ! empty( $direct ),
            ];
            $ttl = (int) ( $config['cache_ttl'] ?? 604800 );
            if ( empty( $direct ) ) $ttl = min( $ttl, 5 * MINUTE_IN_SECONDS );
            if ( $ttl > 0 ) self::cache_result( $cache_key, $result, $ttl );
            return $result;
        }

        if ( ! empty( $attr['tax_terms'] ) && empty( $attr['has_ambiguity'] ) ) {
            $products = $attr_builder->run_attribute_filter(
                $attr['tax_terms'],
                (string) $attr['leftover'],
                $exclude_terms,
                $attr['tax_operators'] ?? [],
                empty( $attr['has_implicit'] )
            );

            if ( ! empty( $products ) ) {
                $result = [
                    'intent'         => 'search',
                    'filters'        => [ 'attributes' => $attr['tax_terms'] ],
                    'filter_labels'  => $attr['labels'] ?? [],
                    'products'       => $products,
                    'count'          => count( $products ),
                    'cached'         => false,
                    'search_mode'    => 'attribute',
                    'match_stage'    => $attr_builder->get_last_match_stage(),
                    'reliable_match' => true,
                ];

                $ttl = (int) ( $config['cache_ttl'] ?? 604800 );
                if ( $ttl > 0 ) {
                    self::cache_result( $cache_key, $result, $ttl );
                }
                return $result;
            }
            // Matched vocabulary but zero products even after relaxing the
            // leftover text → fall through to AI / semantic for a useful answer.
        }

        $lock_key = null;
        if ( $use_ai && ! empty( $config['openai_api_key'] ) ) {
            $rate_error = self::check_rate_limits( $config );
            if ( is_wp_error( $rate_error ) ) {
                return $rate_error;
            }

            $lock_key  = 'smttool_ais_lock_' . md5( strtolower( trim( $normalized_query ) ) . $config_hash );
            $lock_key = SMTTOOL_Concurrency::acquire( $lock_key, 120 );
            if ( ! $lock_key ) return new \WP_Error( 'in_flight', __( 'Query is being processed. Please retry in a moment.', 'smt-toolkit' ), [ 'status' => 429 ] );
        }

        try {
            $filters  = [];
            $intent   = 'search';
            $question = null;
            $meta     = [
                'search_mode' => $use_ai ? 'ai' : 'local',
            ];

            if ( $use_ai && ! empty( $config['openai_api_key'] ) ) {
                $api    = new SMTTOOL_AI_Search_API( $config['openai_api_key'] );
                $parser = new SMTTOOL_AI_Search_Parser( $api, $config['chat_model'] ?? 'gpt-4o-mini' );
                // Send the synonym-normalised query to the parser for better accuracy.
                $parsed = $parser->parse( $normalized_query );

                if ( ! is_wp_error( $parsed ) ) {
                    $intent   = $parsed['intent']   ?? 'search';
                    $filters  = $parsed['filters']  ?? [];
                    $question = $parsed['question'] ?? null;
                } else {
                    // Log the full parser error server-side (may contain key/
                    // prompt fragments) and return a generic flag to the client.
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log( '[SMTTOOL AI Search] parse error: ' . $parsed->get_error_message() );
                    $meta['parse_error'] = 'ai_parse_failed';
                    $filters = [ 'keywords' => [ $normalized_query ] ];
                }
            } else {
                $filters = [ 'keywords' => [ $normalized_query ] ];
            }

            if ( ! empty( $exclude_terms ) ) {
                $filters['_exclude_attributes'] = $exclude_terms;
            }
            if ( ! empty( $attr['tax_operators'] ) ) {
                $filters['_attribute_operators'] = $attr['tax_operators'];
            }

            if ( $intent === 'clarification' && $question ) {
                $result = [
                    'intent'   => 'clarification',
                    'question' => wp_kses_post( $question ),
                    'products' => [],
                    'filters'  => [],
                    'count'    => 0,
                    'cached'   => false,
                ];

                $ttl = (int) ( $config['cache_ttl'] ?? 604800 );
                if ( $ttl > 0 ) {
                    self::cache_result( $cache_key, $result, $ttl );
                }

                return $result;
            }

            $builder  = new SMTTOOL_AI_Search_Query( $mapping, (int) ( $config['results_limit'] ?? 20 ) );
            $products = $builder->run( $filters );
            $meta['match_stage']    = $builder->get_last_match_stage();
            $meta['reliable_match'] = $builder->has_reliable_match();

            $results_limit  = (int) ( $config['results_limit'] ?? 20 );
            $in_stock_count = count( array_filter( $products, static fn( array $product ): bool => ! empty( $product['in_stock'] ) ) );
            if (
                ! $builder->has_reliable_match()
                && $in_stock_count < $results_limit
                && ! empty( $config['fallback_enabled'] )
            ) {
                $fallback = new SMTTOOL_AI_Search_Fallback(
                    $results_limit,
                    ! empty( $config['embeddings_enabled'] ),
                    $mapping   // pass the same mapping object
                );
                $fallback_products = $fallback->search( $query, $filters );
                if ( $fallback->semantic_deferred() ) $meta['semantic_deferred'] = true;
                if ( ! empty( $fallback_products ) ) {
                    $products = self::merge_products( $products, $fallback_products, $results_limit );
                    $meta['used_fallback'] = true;
                }
            }

            $public_filters = $filters;
            unset( $public_filters['_exclude_attributes'], $public_filters['_attribute_operators'] );

            $result = array_merge( [
                'intent'   => 'search',
                'filters'  => $public_filters,
                'products' => $products,
                'count'    => count( $products ),
                'cached'   => false,
            ], $meta );

            // Negative cache: a one-off misfire shouldn't stick around for a
            // week. Empty result sets get a short TTL so the next attempt
            // re-runs the search.
            $positive_ttl = (int) ( $config['cache_ttl'] ?? 604800 );
            $ttl          = empty( $products )
                ? min( 5 * MINUTE_IN_SECONDS, $positive_ttl )
                : $positive_ttl;
            // A parse failure means this result was computed via the degraded
            // keyword-only path. Caching it for the full TTL would freeze the
            // worse result for a week after a transient OpenAI outage — keep
            // it short so the next attempt retries the AI parser.
            if ( ! empty( $meta['parse_error'] ) ) {
                $ttl = min( $ttl, 5 * MINUTE_IN_SECONDS );
            }
            if ( $ttl > 0 && empty($meta['semantic_deferred']) ) {
                self::cache_result( $cache_key, $result, $ttl );
            }

            return $result;

        } finally {
            if ( $lock_key ) {
                SMTTOOL_Concurrency::release( $lock_key );
            }
        }
    }

    /* ------------------------------------------------------------------ */


    private static function cache_result( string $key, array $result, int $ttl ): void {
        $result['product_ids'] = array_map( 'intval', array_column( $result['products'] ?? [], 'id' ) );
        unset( $result['products'] );
        SMTTOOL_Cache::set_transient( $key, $result, $ttl );
    }

    private static function hydrate_cached_result( array $result ): array {
        $result['products'] = [];
        foreach ( $result['product_ids'] ?? [] as $id ) {
            $product = wc_get_product( $id );
            if ( SMTTOOL_AI_Search_Fallback::is_searchable( $product ) ) {
                $result['products'][] = SMTTOOL_AI_Search_Query::format( $product );
            }
        }
        unset( $result['product_ids'] );
        $result['count'] = count( $result['products'] );
        return $result;
    }

    private static function merge_products( array $primary, array $secondary, int $limit ): array {
        $merged = [];
        $seen   = [];

        foreach ( [ $primary, $secondary ] as $list ) {
            foreach ( $list as $product ) {
                $id = (int) ( $product['id'] ?? 0 );
                if ( $id <= 0 || isset( $seen[ $id ] ) ) {
                    continue;
                }

                $seen[ $id ] = true;
                $merged[]    = $product;
            }
        }

        return SMTTOOL_AI_Search_Query::prioritize_in_stock( $merged, $limit );
    }

    /**
     * Multi-layer fixed-window rate limiting.
     * @param array $config Plugin config.
     * @return \WP_Error|null
     */
    /**
     * Resolve the client IP without trusting proxy-set headers unless
     * SMTTOOL_TRUSTED_PROXIES is defined (array of trusted REMOTE_ADDR /
     * CIDR strings). Stops every visitor collapsing into the LB IP bucket.
     */
    private static function resolve_client_ip(): string {
        $remote = isset( $_SERVER['REMOTE_ADDR'] )
            ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) )
            : '';
        $remote = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '0';

        $trusted = defined( 'SMTTOOL_TRUSTED_PROXIES' ) && is_array( SMTTOOL_TRUSTED_PROXIES )
            ? SMTTOOL_TRUSTED_PROXIES
            : [];

        if ( $remote === '0' || empty( $trusted ) || ! in_array( $remote, $trusted, true ) ) {
            return $remote;
        }

        foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR' ] as $key ) {
            if ( empty( $_SERVER[ $key ] ) ) continue;
            $raw = sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) );
            if ( false !== strpos( $raw, ',' ) ) $raw = trim( explode( ',', $raw )[0] );
            if ( filter_var( $raw, FILTER_VALIDATE_IP ) ) return $raw;
        }
        return $remote;
    }

    public static function check_rate_limits( array $config ): ?\WP_Error {
        $ip      = self::resolve_client_ip();
        $ip_hash = md5( strtolower( $ip ) );
        $now     = time();

        $burst_bucket  = (int) floor( $now / 10 );
        $minute_bucket = (int) floor( $now / 60 );
        $hour_bucket   = (int) floor( $now / 3600 );

        $burst_key  = 'smttool_ais_b_' . $ip_hash . '_' . $burst_bucket;
        $minute_key = 'smttool_ais_m_' . $ip_hash . '_' . $minute_bucket;
        $hour_key   = 'smttool_ais_h_' . $ip_hash . '_' . $hour_bucket;
        $global_key = 'smttool_ais_g_' . $hour_bucket;

        $burst_limit  = 2;
        $minute_limit = 5;
        $hour_limit   = 20;
        $global_limit = max( 0, (int) ( $config['global_hourly_limit'] ?? 200 ) );

        foreach ( [
            [ $burst_key, $burst_limit, 10 ], [ $minute_key, $minute_limit, 60 ],
            [ $hour_key, $hour_limit, 3600 ], [ $global_key, $global_limit, 3600 ],
        ] as [ $key, $limit, $window ] ) {
            if ( $limit && ! SMTTOOL_Concurrency::reserve( $key, $limit, $window ) ) {
                return new \WP_Error( 'rate_limit', __( 'Too many requests. Please try again later.', 'smt-toolkit' ), [ 'status' => 429 ] );
            }
        }

        return null;
    }

    private static function count_meaningful_words( string $query ): int {
        $tokens = preg_split( '/[\s.,\/\\\\\-+()]+/u', smttool_strtolower( $query ) ) ?: [];
        $tokens = array_values( array_filter( array_map( 'trim', $tokens ) ) );

        if ( empty( $tokens ) ) {
            return 0;
        }

        $config     = SMTTOOL_AI_Search_Module::get_config();
        $stop_words = self::get_stop_words( $config );
        $stop_lookup = array_fill_keys( $stop_words, true );

        $count = 0;
        foreach ( $tokens as $token ) {
            if ( ! isset( $stop_lookup[ $token ] ) ) {
                $count++;
            }
        }

        return $count;
    }

    public static function get_stop_words( ?array $config = null ): array {
        $config = $config ?? SMTTOOL_AI_Search_Module::get_config();
        $raw    = $config['mapping']['stop_words'] ?? [];

        $words = [];
        if ( is_array( $raw ) && ! empty( $raw ) ) {
            foreach ( $raw as $line ) {
                $parts = array_filter(
                    array_map(
                        static fn( string $part ): string => smttool_strtolower( trim( $part ) ),
                        explode( ',', (string) $line )
                    )
                );

                if ( ! empty( $parts ) ) {
                    $words = array_merge( $words, $parts );
                }
            }
        }

        if ( empty( $words ) ) {
            $words = [
                'і', 'й', 'та', 'а', 'але', 'або', 'чи', 'для', 'на', 'у', 'в', 'з', 'із', 'зі', 'до', 'по',
                'the', 'a', 'an', 'and', 'or', 'for', 'to', 'in', 'on', 'at', 'of', 'with',
            ];
        }

        return array_values( array_unique( $words ) );
    }

    /* ------------------------------------------------------------------ */
    /* Admin AJAX - General settings                                        */
    /* ------------------------------------------------------------------ */

    public static function ajax_save(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        $raw    = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $config = SMTTOOL_AI_Search_Module::get_config();

        // Empty submission KEEPS the existing key — the admin form never echoes
        // it back, so a "no change" save must not wipe the stored value.
        $posted_key = sanitize_text_field( $raw['openai_api_key'] ?? '' );
        if ( '' !== $posted_key ) {
            $config['openai_api_key'] = $posted_key;
        }
        $config['search_enabled']      = ! empty( $raw['search_enabled'] );
        $config['embeddings_enabled']  = ! empty( $raw['embeddings_enabled'] );
        $config['fallback_enabled']    = ! empty( $raw['fallback_enabled'] );
        $config['disable_frontend_styles'] = ! empty( $raw['disable_frontend_styles'] );
        $config['results_limit']       = max( 1, min( 100, (int) ( $raw['results_limit']       ?? 20 ) ) );
        $config['cache_ttl']           = max( 0, (int) ( $raw['cache_ttl']            ?? 604800 ) );
        // Whitelist models — arbitrary strings can burn paid calls until error.
        $chat_allowed  = [ 'gpt-4o-mini', 'gpt-4o', 'gpt-4.1-mini', 'gpt-4.1' ];
        $embed_allowed = [ 'text-embedding-3-small', 'text-embedding-3-large' ];
        $chat_in       = sanitize_text_field( $raw['chat_model']  ?? 'gpt-4o-mini' );
        $embed_in      = sanitize_text_field( $raw['embed_model'] ?? 'text-embedding-3-small' );
        $config['chat_model']          = in_array( $chat_in,  $chat_allowed,  true ) ? $chat_in  : 'gpt-4o-mini';
        $config['embed_model']         = in_array( $embed_in, $embed_allowed, true ) ? $embed_in : 'text-embedding-3-small';
        $config['global_hourly_limit'] = max( 0, (int) ( $raw['global_hourly_limit'] ?? 200 ) );

        SMTTOOL_AI_Search_Module::save_config( $config );

        if ( $config['embeddings_enabled'] ) {
            SMTTOOL_AI_Search_Embeddings::schedule();
        } else {
            SMTTOOL_AI_Search_Embeddings::unschedule();
        }

        wp_send_json_success( [ 'message' => __( 'Settings saved.', 'smt-toolkit' ) ] );
    }

    /* ------------------------------------------------------------------ */
    /* Admin AJAX - Mapping: attribute aliases                              */
    /* ------------------------------------------------------------------ */

    /**
     * Return all terms for a given attribute + their currently-saved aliases.
     * POST: attr (attribute key, e.g. "brand" or "product_brand")
     */
    public static function ajax_get_attr_terms(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        $attr     = sanitize_key( wp_unslash( $_POST['attr'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $taxonomy = self::attr_to_taxonomy( $attr );

        if ( ! $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
            wp_send_json_error( [ 'message' => __( 'Attribute not found.', 'smt-toolkit' ) ] );
            return;
        }

        $terms = get_terms( [
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'number'     => 500,
            'orderby'    => 'name',
        ] );
        if ( is_wp_error( $terms ) ) {
            wp_send_json_error( [ 'message' => $terms->get_error_message() ] );
            return;
        }

        $config     = SMTTOOL_AI_Search_Module::get_config();
        $raw_aliases = $config['mapping']['attribute_aliases'][ $attr ] ?? [];

        // Compact format: ["Canonical => alias1, alias2"]. Legacy: {alias: canonical}.
        $aliases = isset( $raw_aliases[0] )
            ? SMTTOOL_AI_Search_Mapping::parse_alias_lines( $raw_aliases )
            : $raw_aliases;

        // For each term build a list of alias keys that point TO it.
        $result = [];
        foreach ( $terms as $term ) {
            $term_lower  = smttool_strtolower( $term->name );
            $term_aliases = [];
            foreach ( $aliases as $alias => $canonical ) {
                if ( smttool_strtolower( (string) $canonical ) === $term_lower ) {
                    $term_aliases[] = $alias;
                }
            }
            $result[] = [
                'name'    => $term->name,
                'slug'    => $term->slug,
                'aliases' => $term_aliases,
            ];
        }

        wp_send_json_success( $result );
    }

    /**
     * Save the alias table for one attribute.
     * POST: attr, terms (JSON array of {name, aliases})
     */
    public static function ajax_save_attr_mapping(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $attr       = sanitize_key( wp_unslash( $_POST['attr'] ?? '' ) );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded first, then each term/alias field is sanitized below before storage.
        $terms_json = wp_unslash( $_POST['terms'] ?? '[]' );
        // phpcs:enable

        $terms_data = json_decode( $terms_json, true );
        if ( ! $attr || ! is_array( $terms_data ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid data.', 'smt-toolkit' ) ] );
            return;
        }

        $config  = SMTTOOL_AI_Search_Module::get_config();
        $mapping = $config['mapping'] ?? [];

        // Build compact alias lines: ["Canonical => alias1, alias2, ..."]
        // This format mirrors the synonym syntax and is much more storage-efficient
        // than the old {alias_lower: canonical} dict (one line per term vs one key per alias).
        $new_aliases = [];
        foreach ( $terms_data as $entry ) {
            $canonical   = sanitize_text_field( $entry['name']    ?? '' );
            $aliases_raw = sanitize_textarea_field( $entry['aliases'] ?? '' );
            if ( '' === $canonical || '' === trim( $aliases_raw ) ) continue;

            $aliases_clean = implode( ', ', array_filter( array_map( 'trim', explode( ',', $aliases_raw ) ) ) );
            if ( '' !== $aliases_clean ) {
                $new_aliases[] = $canonical . ' => ' . $aliases_clean;
            }
        }

        if ( empty( $new_aliases ) ) {
            unset( $mapping['attribute_aliases'][ $attr ] );
            if ( isset( $mapping['attribute_aliases'] ) && empty( $mapping['attribute_aliases'] ) ) {
                unset( $mapping['attribute_aliases'] );
            }
        } else {
            $mapping['attribute_aliases']          = $mapping['attribute_aliases'] ?? [];
            $mapping['attribute_aliases'][ $attr ] = $new_aliases;
        }

        $config['mapping'] = $mapping;
        SMTTOOL_AI_Search_Module::save_config( $config );

        wp_send_json_success( [
            'message'      => __( 'Attribute aliases saved.', 'smt-toolkit' ),
            'mapping_json' => wp_json_encode( $mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ),
        ] );
    }

    /**
     * Save the synonyms list.
     * POST: synonyms (one group per line, plain text)
     */
    public static function ajax_save_synonyms(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        $raw   = sanitize_textarea_field( wp_unslash( $_POST['synonyms'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $lines = array_values( array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) );

        $config  = SMTTOOL_AI_Search_Module::get_config();
        $mapping = $config['mapping'] ?? [];

        if ( empty( $lines ) ) {
            unset( $mapping['synonyms'] );
        } else {
            $mapping['synonyms'] = $lines;
        }

        $config['mapping'] = $mapping;
        SMTTOOL_AI_Search_Module::save_config( $config );

        wp_send_json_success( [
            'message'      => __( 'Synonyms saved.', 'smt-toolkit' ),
            'mapping_json' => wp_json_encode( $mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ),
        ] );
    }

    public static function ajax_save_stop_words(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        $raw   = sanitize_textarea_field( wp_unslash( $_POST['stop_words'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $lines = array_values(
            array_filter(
                array_map(
                    static fn( string $line ): string => trim( preg_replace( '/\s*,\s*/u', ', ', $line ) ?? $line ),
                    explode( "\n", $raw )
                )
            )
        );

        $config  = SMTTOOL_AI_Search_Module::get_config();
        $mapping = $config['mapping'] ?? [];

        if ( empty( $lines ) ) {
            unset( $mapping['stop_words'] );
        } else {
            $mapping['stop_words'] = $lines;
        }

        $config['mapping'] = $mapping;
        SMTTOOL_AI_Search_Module::save_config( $config );

        wp_send_json_success( [
            'message'      => __( 'Stop words saved.', 'smt-toolkit' ),
            'mapping_json' => wp_json_encode( $mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ),
        ] );
    }

    public static function ajax_save_segments(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        $raw     = sanitize_textarea_field( wp_unslash( $_POST['segment_exclusions'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $lines   = array_values( array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) );
        $segments = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded and sanitized field-by-field below.
        $implicit_raw  = wp_unslash( $_POST['implicit_segments'] ?? '[]' );
        $implicit_data = json_decode( $implicit_raw, true );
        if ( ! is_array( $implicit_data ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid implicit segment data.', 'smt-toolkit' ) ] );
            return;
        }

        foreach ( $lines as $line_number => $line ) {
            if ( ! str_contains( $line, '=>' ) ) {
                wp_send_json_error( [
                    'message' => sprintf(
                        /* translators: %d: line number */
                        __( 'Invalid segment exclusion format on line %d.', 'smt-toolkit' ),
                        $line_number + 1
                    ),
                ] );
                return;
            }

            [ $attr_raw, $rules_raw ] = array_map( 'trim', explode( '=>', $line, 2 ) );
            $attr = sanitize_key( $attr_raw );
            if ( $attr === '' || ! taxonomy_exists( self::attr_to_taxonomy( $attr ) ) ) {
                wp_send_json_error( [
                    'message' => sprintf(
                        /* translators: %d: line number */
                        __( 'Unknown attribute in segment exclusion on line %d.', 'smt-toolkit' ),
                        $line_number + 1
                    ),
                ] );
                return;
            }

            $parts    = array_map( 'trim', explode( '|', $rules_raw, 2 ) );
            $terms    = self::parse_comma_list( $parts[0] ?? '' );
            $triggers = self::parse_comma_list( $parts[1] ?? '' );
            if ( empty( $terms ) ) {
                wp_send_json_error( [
                    'message' => sprintf(
                        /* translators: %d: line number */
                        __( 'Add at least one excluded term on line %d.', 'smt-toolkit' ),
                        $line_number + 1
                    ),
                ] );
                return;
            }

            $segments[ $attr ] = [
                'terms'    => $terms,
                'triggers' => $triggers,
            ];
        }

        $implicit_segments = [];
        foreach ( $implicit_data as $row_number => $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $attr       = sanitize_key( $entry['attribute'] ?? '' );
            $taxonomy   = self::attr_to_taxonomy( $attr );
            $term_input = sanitize_text_field( $entry['term'] ?? '' );
            $markers    = self::parse_comma_list( sanitize_textarea_field( $entry['markers'] ?? '' ) );
            if ( $attr === '' && $term_input === '' && empty( $markers ) ) {
                continue;
            }
            if ( $attr === '' || ! taxonomy_exists( $taxonomy ) ) {
                wp_send_json_error( [
                    'message' => sprintf(
                        /* translators: %d: row number */
                        __( 'Unknown attribute in implicit segment row %d.', 'smt-toolkit' ),
                        $row_number + 1
                    ),
                ] );
                return;
            }
            $term = get_term_by( 'name', $term_input, $taxonomy );
            if ( ! $term ) {
                $term = get_term_by( 'slug', sanitize_title( $term_input ), $taxonomy );
            }
            if ( ! $term || is_wp_error( $term ) || empty( $markers ) ) {
                wp_send_json_error( [
                    'message' => sprintf(
                        /* translators: %d: row number */
                        __( 'Add a valid segment term and at least one marker in implicit segment row %d.', 'smt-toolkit' ),
                        $row_number + 1
                    ),
                ] );
                return;
            }
            $implicit_segments[] = [
                'attribute' => $attr,
                'term'      => (string) $term->name,
                'markers'   => $markers,
            ];
        }

        $config  = SMTTOOL_AI_Search_Module::get_config();
        $mapping = $config['mapping'] ?? [];
        if ( empty( $segments ) ) {
            unset( $mapping['segment_exclusions'] );
        } else {
            $mapping['segment_exclusions'] = $segments;
        }
        if ( empty( $implicit_segments ) ) {
            unset( $mapping['implicit_segments'] );
        } else {
            $mapping['implicit_segments'] = $implicit_segments;
        }
        $config['mapping'] = $mapping;
        SMTTOOL_AI_Search_Module::save_config( $config );

        wp_send_json_success( [
            'message'      => __( 'Segment settings saved.', 'smt-toolkit' ),
            'mapping_json' => wp_json_encode( $mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ),
        ] );
    }

    /* ------------------------------------------------------------------ */
    /* Admin AJAX - Embeddings                                              */
    /* ------------------------------------------------------------------ */

    public static function ajax_reindex(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        // run_batch() exits early when embeddings are off or the key is
        // missing — starting a re-index in that state would set REINDEX_FLAG
        // with nothing to ever clear it ("Re-indexing in progress" forever).
        $config = SMTTOOL_AI_Search_Module::get_config();
        if ( empty( $config['embeddings_enabled'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Enable embeddings (and save settings) before re-indexing.', 'smt-toolkit' ) ] );
            return;
        }
        if ( empty( $config['openai_api_key'] ) ) {
            wp_send_json_error( [ 'message' => __( 'OpenAI API key is not configured.', 'smt-toolkit' ) ] );
            return;
        }

        SMTTOOL_AI_Search_Embeddings::reindex_all();
        wp_send_json_success( [ 'message' => __( 'Re-indexing started. Batches will process every ~30 seconds until complete.', 'smt-toolkit' ) ] );
    }

    /* ------------------------------------------------------------------ */
    /* Admin AJAX - Query tester                                            */
    /* ------------------------------------------------------------------ */

    public static function ajax_test(): void {
        check_ajax_referer( 'smttool_ai_search_nonce', 'nonce' );
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'smt-toolkit' ) ] );
            return;
        }

        $query = sanitize_text_field( wp_unslash( $_POST['query'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if ( ! $query ) {
            wp_send_json_error( [ 'message' => __( 'No query provided.', 'smt-toolkit' ) ] );
            return;
        }

        $config = SMTTOOL_AI_Search_Module::get_config();
        if ( empty( $config['openai_api_key'] ) ) {
            wp_send_json_error( [ 'message' => __( 'OpenAI API key is not configured.', 'smt-toolkit' ) ] );
            return;
        }

        // Apply synonym normalisation so the tester reflects real search behaviour.
        $mapping          = new SMTTOOL_AI_Search_Mapping( $config['mapping'] ?? [] );
        $normalized_query = $mapping->normalize_query( $query );
        $limit            = (int) ( $config['results_limit'] ?? 20 );

        // Mirror the live router: strict local attribute filter runs first.
        $builder = new SMTTOOL_AI_Search_Query( $mapping, $limit );
        $attr    = $builder->detect_attribute_filter( $normalized_query, self::get_stop_words( $config ) );

        if ( ! empty( $attr['tax_terms'] ) && empty( $attr['has_ambiguity'] ) ) {
            $products = $builder->run_attribute_filter(
                $attr['tax_terms'],
                (string) $attr['leftover'],
                $attr['exclude_terms'] ?? [],
                $attr['tax_operators'] ?? [],
                empty( $attr['has_implicit'] )
            );
            if ( ! empty( $products ) ) {
                wp_send_json_success( [
                    'normalized_query' => $normalized_query,
                    'parsed'           => [
                        'intent'       => 'search',
                        'search_mode'  => 'attribute',
                        'attributes'   => $attr['tax_terms'],
                        'operators'    => $attr['tax_operators'] ?? [],
                        'exclude'      => $attr['exclude_terms'] ?? [], // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Response field name, not a WP_Query/get_posts parameter.
                        'labels'       => $attr['labels'] ?? [],
                        'leftover'     => $attr['leftover'],
                        'has_implicit' => ! empty( $attr['has_implicit'] ),
                    ],
                    'match_stage'      => $builder->get_last_match_stage(),
                    'reliable_match'   => true,
                    'product_count'    => count( $products ),
                    'products'         => array_slice( $products, 0, 5 ),
                ] );
                return;
            }
        }

        $api    = new SMTTOOL_AI_Search_API( $config['openai_api_key'] );
        $parser = new SMTTOOL_AI_Search_Parser( $api, $config['chat_model'] ?? 'gpt-4o-mini' );
        $parsed = $parser->parse( $normalized_query );

        if ( is_wp_error( $parsed ) ) {
            wp_send_json_error( [ 'message' => $parsed->get_error_message() ] );
            return;
        }

        $filters  = $parsed['filters'] ?? [];
        if ( ! empty( $attr['exclude_terms'] ) ) {
            $filters['_exclude_attributes'] = $attr['exclude_terms'];
        }
        if ( ! empty( $attr['tax_operators'] ) ) {
            $filters['_attribute_operators'] = $attr['tax_operators'];
        }
        $products = $builder->run( $filters );

        wp_send_json_success( [
            'normalized_query' => $normalized_query,
            'parsed'           => $parsed,
            'match_stage'      => $builder->get_last_match_stage(),
            'reliable_match'   => $builder->has_reliable_match(),
            'product_count'    => count( $products ),
            'products'         => array_slice( $products, 0, 5 ),
        ] );
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Convert an attribute editor key to its WooCommerce taxonomy name.
     *
     * Standard pa_* attributes are stored as their bare name (e.g. "brand" -> "pa_brand").
     * Brand-plugin taxonomies ("product_brand", "pwb-brand") use the taxonomy as-is.
     */
    private static function attr_to_taxonomy( string $attr ): string {
        if ( taxonomy_exists( $attr ) ) {
            return $attr;
        }
        return 'pa_' . $attr;
    }

    private static function parse_comma_list( string $raw ): array {
        return array_values( array_unique( array_filter( array_map(
            static fn( string $value ): string => sanitize_text_field( trim( $value ) ),
            explode( ',', $raw )
        ) ) ) );
    }
}
