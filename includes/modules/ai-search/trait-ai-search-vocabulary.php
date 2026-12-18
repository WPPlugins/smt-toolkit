<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Extracted ai-search responsibilities; public hooks and signatures are unchanged. */
trait SMTTOOL_AI_Search_Vocabulary {
    private function resolve_attribute_terms( string $taxonomy, array $values ): array {
        $slugs   = [];
        $matched = false;
        $terms_by_slug = [];
        $terms_by_name = [];

        // Strip 'pa_' prefix to get the bare attribute name used by alias lookup.
        $attr_name = str_starts_with( $taxonomy, 'pa_' ) ? substr( $taxonomy, 3 ) : $taxonomy;

        $maps          = self::load_taxonomy_term_maps( $taxonomy );
        $terms_by_slug = $maps['slug'];
        $terms_by_name = $maps['name'];

        foreach ( $values as $raw ) {
            $raw = (string) $raw;

            // Step 0: normalize through alias table (handles Cyrillic, misspellings, shortcuts).
            $raw = $this->mapping->normalize_attribute_value( $attr_name, $raw );

            $slug_candidate = sanitize_title( $raw );

            // 1. Exact slug
            if ( isset( $terms_by_slug[ $slug_candidate ] ) ) {
                $slugs[] = $terms_by_slug[ $slug_candidate ];
                $matched = true;
                continue;
            }

            // 2. Exact normalized name match
            $name_candidate = smttool_strtolower( trim( $raw ) );
            if ( isset( $terms_by_name[ $name_candidate ] ) ) {
                $slugs[] = $terms_by_name[ $name_candidate ];
                $matched = true;
                continue;
            }

            // 3. Fallback - pass the sanitized value and let WP handle it
            $slugs[] = sanitize_title( $raw );
        }

        return [
            'slugs'   => array_values( array_unique( $slugs ) ),
            'matched' => $matched,
        ];
    }

    private static function load_taxonomy_term_maps( string $taxonomy ): array {
        if ( isset( self::$attribute_term_cache[ $taxonomy ] ) ) {
            return self::$attribute_term_cache[ $taxonomy ];
        }

        // No artificial cap — attribute taxonomies for cosmetics are typically
        // <1000 terms. Warn if the soft cap is hit (possible silent truncation).
        $term_cap = 5000;
        $terms    = get_terms( [
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'number'     => $term_cap,
        ] );
        if ( ! is_wp_error( $terms ) && is_array( $terms ) && count( $terms ) >= $term_cap ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( "[SMTTOOL AI Search] Attribute taxonomy '{$taxonomy}' returned >= {$term_cap} terms — may be truncated." );
        }

        $slug_map = [];
        $name_map = [];
        $label_map = [];
        if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
            foreach ( $terms as $term ) {
                $slug_map[ (string) $term->slug ]                  = (string) $term->slug;
                $name_map[ smttool_strtolower( (string) $term->name ) ] = (string) $term->slug;
                $label_map[ (string) $term->slug ]                 = (string) $term->name;
            }
        }

        return self::$attribute_term_cache[ $taxonomy ] = [
            'slug'  => $slug_map,
            'name'  => $name_map,
            'label' => $label_map,
        ];
    }

    private static function resolve_taxonomy_name( string $attr_key ): string {
        $attr_key = (string) $attr_key;
        if ( taxonomy_exists( 'pa_' . $attr_key ) ) {
            return 'pa_' . $attr_key;
        }
        if ( taxonomy_exists( $attr_key ) ) {
            return $attr_key;
        }
        return '';
    }

    private function build_vocabulary(): array {
        if ( $this->vocabulary_cache !== null ) {
            return $this->vocabulary_cache;
        }

        $phrases    = [];
        $ambiguous  = [];
        $term_names = [];
        $max_words  = 1;

        // Parallel stem index: each phrase is also stored under its stemmed
        // form so inflected queries ("шампуню", "маску") match the canonical
        // term ("Шампунь", "Маска") without enumerating every case in the
        // alias map. Exact matches always take priority; stems are a fallback.
        $stems           = [];
        $stems_ambiguous = [];

        $add = static function ( string $phrase, string $taxonomy, string $slug, string $label ) use ( &$phrases, &$ambiguous, &$term_names, &$max_words, &$stems, &$stems_ambiguous ): void {
            $phrase = self::normalize_detector_phrase( $phrase );
            if ( $phrase === '' || $slug === '' || isset( $ambiguous[ $phrase ] ) ) {
                return;
            }

            if ( isset( $phrases[ $phrase ] ) ) {
                $existing = $phrases[ $phrase ];
                if ( $existing['tax'] !== $taxonomy || $existing['slug'] !== $slug ) {
                    unset( $phrases[ $phrase ] );
                    $ambiguous[ $phrase ] = true;
                }
                return;
            }

            $phrases[ $phrase ] = [ 'tax' => $taxonomy, 'slug' => $slug ];
            $term_names[ $taxonomy ][ $slug ] = $label !== '' ? $label : $slug;
            $words              = substr_count( $phrase, ' ' ) + 1;
            if ( $words > $max_words ) {
                $max_words = $words;
            }

            // Index the stemmed phrase. If it is identical to the exact phrase
            // (no ending stripped) there is nothing extra to add. Two different
            // terms that collapse to the same stem are blacklisted so the
            // detector never strict-filters on an ambiguous root.
            $stem = self::stem_phrase( $phrase );
            if ( $stem === '' || $stem === $phrase || isset( $stems_ambiguous[ $stem ] ) ) {
                return;
            }
            if ( isset( $stems[ $stem ] ) ) {
                $existing = $stems[ $stem ];
                if ( $existing['tax'] !== $taxonomy || $existing['slug'] !== $slug ) {
                    unset( $stems[ $stem ] );
                    $stems_ambiguous[ $stem ] = true;
                }
                return;
            }
            $stems[ $stem ] = [ 'tax' => $taxonomy, 'slug' => $slug ];
        };

        foreach ( $this->mapping->get_attribute_taxonomy_keys() as $attr_key ) {
            $taxonomy = self::resolve_taxonomy_name( $attr_key );
            if ( $taxonomy === '' ) {
                continue;
            }

            $maps = self::load_taxonomy_term_maps( $taxonomy );

            // Real term names + slugs are the source of truth — this catches
            // terms that have no alias entry (e.g. "Шампунь").
            foreach ( $maps['name'] as $name_lc => $slug ) {
                $add( $name_lc, $taxonomy, $slug, $maps['label'][ $slug ] ?? $name_lc );
            }
            foreach ( $maps['slug'] as $slug => $_ ) {
                $add( str_replace( '-', ' ', (string) $slug ), $taxonomy, (string) $slug, $maps['label'][ $slug ] ?? (string) $slug );
            }

            // Admin aliases (Cyrillic spellings, misspellings, shortcuts) →
            // resolve the canonical to its real term slug, then index the alias.
            foreach ( $this->mapping->get_attribute_alias_pairs( $attr_key ) as $alias_lc => $canonical ) {
                $canon_lc = smttool_strtolower( trim( (string) $canonical ) );
                $slug     = $maps['name'][ $canon_lc ] ?? '';
                if ( $slug === '' ) {
                    $canon_slug = sanitize_title( (string) $canonical );
                    $slug       = isset( $maps['slug'][ $canon_slug ] ) ? $canon_slug : '';
                }
                if ( $slug !== '' ) {
                    $add( (string) $alias_lc, $taxonomy, $slug, $maps['label'][ $slug ] ?? (string) $canonical );
                }
            }
        }

        // Default-segment exclusions: terms hidden unless explicitly requested,
        // plus the trigger words that confirm the default (e.g. "жіночий").
        $segment_default = []; // taxonomy => [ slug => true ] excluded by default
        $triggers        = []; // exact trigger phrase => true
        $trigger_stems   = []; // stemmed trigger phrase => true
        $implicit        = []; // exact marker phrase => implied {tax, slug}
        $implicit_stems  = []; // stemmed marker phrase => implied {tax, slug}
        $implicit_ambiguous       = [];
        $implicit_stems_ambiguous = [];

        foreach ( $this->mapping->get_segment_exclusions() as $attr_key => $cfg ) {
            $taxonomy = self::resolve_taxonomy_name( $attr_key );
            if ( $taxonomy === '' ) {
                continue;
            }
            $maps = self::load_taxonomy_term_maps( $taxonomy );

            foreach ( $cfg['terms'] as $term ) {
                $term_lc = smttool_strtolower( trim( $term ) );
                $slug    = $maps['name'][ $term_lc ] ?? ( $maps['slug'][ sanitize_title( $term ) ] ?? '' );
                if ( $slug !== '' ) {
                    $segment_default[ $taxonomy ][ $slug ] = true;
                }
            }

            foreach ( $cfg['triggers'] as $trigger ) {
                $phrase = self::normalize_detector_phrase( $trigger );
                if ( $phrase === '' ) {
                    continue;
                }
                $triggers[ $phrase ] = true;
                $words               = substr_count( $phrase, ' ' ) + 1;
                if ( $words > $max_words ) {
                    $max_words = $words;
                }
                $stem = self::stem_phrase( $phrase );
                if ( $stem !== '' && $stem !== $phrase ) {
                    $trigger_stems[ $stem ] = true;
                }
            }
        }

        foreach ( $this->mapping->get_implicit_segments() as $segment ) {
            $taxonomy = self::resolve_taxonomy_name( $segment['attribute'] );
            if ( $taxonomy === '' ) {
                continue;
            }
            $maps    = self::load_taxonomy_term_maps( $taxonomy );
            $term_lc = smttool_strtolower( trim( $segment['term'] ) );
            $slug    = $maps['name'][ $term_lc ] ?? ( $maps['slug'][ sanitize_title( $segment['term'] ) ] ?? '' );
            if ( $slug === '' ) {
                continue;
            }

            foreach ( $segment['markers'] as $marker ) {
                $phrase = self::normalize_detector_phrase( $marker );
                if ( $phrase === '' ) {
                    continue;
                }
                $target = [ 'tax' => $taxonomy, 'slug' => $slug, 'implicit' => true ];
                if ( isset( $implicit_ambiguous[ $phrase ] ) ) {
                    continue;
                }
                if ( ! isset( $implicit[ $phrase ] ) || $implicit[ $phrase ] === $target ) {
                    $implicit[ $phrase ] = $target;
                } else {
                    unset( $implicit[ $phrase ] );
                    $implicit_ambiguous[ $phrase ] = true;
                }
                $max_words = max( $max_words, substr_count( $phrase, ' ' ) + 1 );
                $stem      = self::stem_phrase( $phrase );
                if ( $stem !== '' && $stem !== $phrase ) {
                    if ( isset( $implicit_stems_ambiguous[ $stem ] ) ) {
                        continue;
                    }
                    if ( ! isset( $implicit_stems[ $stem ] ) || $implicit_stems[ $stem ] === $target ) {
                        $implicit_stems[ $stem ] = $target;
                    } else {
                        unset( $implicit_stems[ $stem ] );
                        $implicit_stems_ambiguous[ $stem ] = true;
                    }
                }
            }
        }

        return $this->vocabulary_cache = [
            'phrases'         => $phrases,
            'ambiguous'       => $ambiguous,
            'stems'           => $stems,
            'stems_ambiguous' => $stems_ambiguous,
            'term_names'      => $term_names,
            'segment_default' => $segment_default,
            'triggers'        => $triggers,
            'trigger_stems'   => $trigger_stems,
            'implicit'        => $implicit,
            'implicit_stems'  => $implicit_stems,
            'max_words'       => max( 1, $max_words ),
        ];
    }

    private static function normalize_detector_phrase( string $phrase ): string {
        $phrase = smttool_strtolower( $phrase );
        $phrase = preg_replace( '/[\s.,\/\\\\\-+()]+/u', ' ', $phrase ) ?? '';
        return trim( preg_replace( '/\s+/u', ' ', $phrase ) ?? '' );
    }

    private static function stem_suffixes(): array {
        static $cached = null;
        if ( $cached !== null ) {
            return $cached;
        }

        $suffixes = [
            'ього', 'його', 'ими', 'іми', 'ыми', 'ого', 'ему', 'ому', 'єму',
            'ами', 'ями', 'их', 'іх', 'ых', 'ий', 'ій', 'ый',
            'ою', 'ею', 'ая', 'яя', 'ое', 'ее', 'ую', 'юю', 'им', 'ім', 'ым',
            'ах', 'ях', 'а', 'я', 'е', 'о', 'у', 'ю', 'и', 'і', 'ы', 'ь', 'й',
        ];

        // Ukrainian verbal doublets: the active participle "-юч-/-уч-/-яч-" and
        // the verbal adjective "-вальн-" sit on the SAME verb stem (the thematic
        // vowel у/ю/я stays in the stem), so stripping either family yields one
        // root — "зволожуючий" and "зволожувальний" both reduce to "зволожу",
        // "зміцнюючий"/"зміцнювальний" to "зміцню". This lets a single alias
        // (e.g. "зволожуючий") match the "-вальний" form without listing it.
        $suffixes = array_merge( $suffixes, [
            // verbal adjective -вальн- (all genders / cases)
            'вальними', 'вального', 'вальному', 'вальній', 'вальною', 'вальний',
            'вальних', 'вальним', 'вальна', 'вальне', 'вальні', 'вальну',
            // active participle -юч-
            'ючими', 'ючого', 'ючому', 'ючий', 'ючих', 'ючим', 'ючій', 'ючою',
            'юча', 'юче', 'ючі', 'ючу',
            // hard variant -уч-
            'учими', 'учого', 'учому', 'учий', 'учих', 'учим', 'учій', 'учою',
            'уча', 'уче', 'учі', 'учу',
            // -яч-
            'ячими', 'ячого', 'ячому', 'ячий', 'ячих', 'ячим', 'ячій', 'ячою',
            'яча', 'яче', 'ячі', 'ячу',
        ] );

        /** @var string[] $suffixes */
        $suffixes = (array) apply_filters( 'smttool_ais_stem_suffixes', $suffixes );

        // Longest first so the most specific ending is stripped.
        usort( $suffixes, static fn( $a, $b ): int => mb_strlen( (string) $b ) <=> mb_strlen( (string) $a ) );

        return $cached = $suffixes;
    }

    private static function stem_word( string $word ): string {
        if ( mb_strlen( $word ) <= self::STEM_MIN_LEN ) {
            return $word;
        }
        foreach ( self::stem_suffixes() as $suffix ) {
            $slen = mb_strlen( $suffix );
            if ( $slen === 0 ) {
                continue;
            }
            if ( mb_substr( $word, -$slen ) === $suffix && ( mb_strlen( $word ) - $slen ) >= self::STEM_MIN_LEN ) {
                return mb_substr( $word, 0, mb_strlen( $word ) - $slen );
            }
        }
        return $word;
    }

    private static function stem_phrase( string $phrase ): string {
        if ( $phrase === '' ) {
            return '';
        }
        $tokens = explode( ' ', $phrase );
        foreach ( $tokens as &$token ) {
            $token = self::stem_word( $token );
        }
        unset( $token );
        return implode( ' ', $tokens );
    }

    public function detect_attribute_filter( string $query, array $stop_words = [] ): array {
        $vocab = $this->build_vocabulary();
        if ( empty( $vocab['phrases'] ) && empty( $vocab['ambiguous'] ) ) {
            return [ 'tax_terms' => [], 'tax_operators' => [], 'exclude_terms' => [], 'labels' => [], 'leftover' => $query, 'taxonomy_count' => 0, 'has_ambiguity' => false, 'has_implicit' => false ];
        }

        $normalized = self::normalize_detector_phrase( $query );
        $tokens     = $normalized !== '' ? explode( ' ', $normalized ) : [];

        $n         = count( $tokens );
        $max_ngram = $vocab['max_words'];
        $tax_terms = [];
        $tax_hits  = [];
        $leftover  = [];
        $has_ambiguity = false;
        $has_implicit  = false;

        // Greedy longest-phrase-first scan so multi-word terms ("Для дітей",
        // "Сухий шампунь") win over their individual tokens.
        $i = 0;
        while ( $i < $n ) {
            $hit     = null;
            $hit_len = 0;
            for ( $len = min( $max_ngram, $n - $i ); $len >= 1; $len-- ) {
                $phrase = implode( ' ', array_slice( $tokens, $i, $len ) );

                // 1. Exact match (highest confidence).
                if ( isset( $vocab['ambiguous'][ $phrase ] ) ) {
                    $leftover     = array_merge( $leftover, array_slice( $tokens, $i, $len ) );
                    $has_ambiguity = true;
                    $hit_len       = $len;
                    break;
                }
                if ( isset( $vocab['phrases'][ $phrase ] ) ) {
                    $hit     = $vocab['phrases'][ $phrase ];
                    $hit_len = $len;
                    break;
                }
                if ( isset( $vocab['implicit'][ $phrase ] ) ) {
                    $hit     = $vocab['implicit'][ $phrase ];
                    $hit_len = $len;
                    break;
                }

                // Default-segment trigger (e.g. "жіночий"): consume it so it
                // never reaches the keyword search. The default exclusion is
                // applied after the scan regardless of this word.
                if ( isset( $vocab['triggers'][ $phrase ] ) ) {
                    $hit_len = $len; // $hit stays null → consumed, not leftover
                    break;
                }

                // 2. Stemmed match — collapses inflected forms ("шампуню" →
                //    "шампун") onto the canonical term without per-case aliases.
                $stem = self::stem_phrase( $phrase );
                if ( $stem !== $phrase && $stem !== '' ) {
                    if ( isset( $vocab['stems_ambiguous'][ $stem ] ) ) {
                        $leftover      = array_merge( $leftover, array_slice( $tokens, $i, $len ) );
                        $has_ambiguity = true;
                        $hit_len       = $len;
                        break;
                    }
                    if ( isset( $vocab['stems'][ $stem ] ) ) {
                        $hit     = $vocab['stems'][ $stem ];
                        $hit_len = $len;
                        break;
                    }
                    if ( isset( $vocab['implicit_stems'][ $stem ] ) ) {
                        $hit     = $vocab['implicit_stems'][ $stem ];
                        $hit_len = $len;
                        break;
                    }
                    if ( isset( $vocab['trigger_stems'][ $stem ] ) ) {
                        $hit_len = $len;
                        break;
                    }
                }
            }
            if ( $hit !== null ) {
                $tax_terms[ $hit['tax'] ][] = $hit['slug'];
                $tax_hits[ $hit['tax'] ][]  = [ 'start' => $i, 'end' => $i + $hit_len ];
                $matched_phrase  = implode( ' ', array_slice( $tokens, $i, $hit_len ) );
                $matched_stem    = self::stem_phrase( $matched_phrase );
                $implicit_target = $vocab['implicit'][ $matched_phrase ]
                    ?? ( $vocab['implicit_stems'][ $matched_stem ] ?? null );

                // An implicit marker may also be a real term in another
                // taxonomy. Keep both constraints instead of letting the
                // explicit vocabulary match suppress the implied segment.
                if ( is_array( $implicit_target ) ) {
                    if ( $implicit_target['tax'] !== $hit['tax'] || $implicit_target['slug'] !== $hit['slug'] ) {
                        $tax_terms[ $implicit_target['tax'] ][] = $implicit_target['slug'];
                        $tax_hits[ $implicit_target['tax'] ][]  = [ 'start' => $i, 'end' => $i + $hit_len ];
                    }
                    $leftover = array_merge( $leftover, array_slice( $tokens, $i, $hit_len ) );
                    $has_implicit = true;
                }
                $i += $hit_len;
            } elseif ( $hit_len > 0 ) {
                $i += $hit_len;
            } else {
                $leftover[] = $tokens[ $i ];
                $i++;
            }
        }

        $stop_lookup = array_fill_keys( array_map( 'mb_strtolower', $stop_words ), true );
        $leftover    = array_values( array_filter( $leftover, static fn( $t ) => ! isset( $stop_lookup[ $t ] ) ) );

        foreach ( $tax_terms as $tax => $slugs ) {
            $tax_terms[ $tax ] = array_values( array_unique( $slugs ) );
        }

        $tax_operators = [];
        foreach ( $tax_terms as $taxonomy => $slugs ) {
            $explicit_or = false;
            $hits        = $tax_hits[ $taxonomy ] ?? [];
            for ( $hit_index = 1, $hit_count = count( $hits ); $hit_index < $hit_count; $hit_index++ ) {
                $between = array_slice(
                    $tokens,
                    (int) $hits[ $hit_index - 1 ]['end'],
                    max( 0, (int) $hits[ $hit_index ]['start'] - (int) $hits[ $hit_index - 1 ]['end'] )
                );
                if ( array_intersect( $between, self::disjunction_tokens() ) ) {
                    $explicit_or = true;
                    break;
                }
            }
            $tax_operators[ $taxonomy ] = self::attribute_terms_operator(
                $taxonomy,
                count( $slugs ),
                $explicit_or ? 'IN' : ''
            );
        }

        $labels = [];
        foreach ( $tax_terms as $tax => $slugs ) {
            foreach ( $slugs as $slug ) {
                $label = $vocab['term_names'][ $tax ][ $slug ] ?? $slug;
                $labels[] = self::humanize_term_label( (string) $label );
            }
        }

        // Default-segment exclusions: hide configured terms unless the query
        // positively requested that exact term (e.g. "Для чоловіків" stays out
        // of a generic shampoo search but "чоловічий шампунь" keeps it in).
        $exclude_terms = [];
        foreach ( $vocab['segment_default'] ?? [] as $taxonomy => $slug_set ) {
            $requested = isset( $tax_terms[ $taxonomy ] ) ? array_flip( $tax_terms[ $taxonomy ] ) : [];
            $excl      = [];
            foreach ( array_keys( $slug_set ) as $slug ) {
                if ( ! isset( $requested[ $slug ] ) ) {
                    $excl[] = $slug;
                }
            }
            if ( ! empty( $excl ) ) {
                $exclude_terms[ $taxonomy ] = $excl;
            }
        }

        return [
            'tax_terms'      => $tax_terms,
            'tax_operators'  => $tax_operators,
            'exclude_terms'  => $exclude_terms,
            'labels'         => array_values( array_unique( array_filter( $labels ) ) ),
            'leftover'       => implode( ' ', $leftover ),
            'taxonomy_count' => count( $tax_terms ),
            'has_ambiguity'  => $has_ambiguity,
            'has_implicit'   => $has_implicit,
        ];
    }

    private static function humanize_term_label( string $label ): string {
        return trim( str_replace( [ '-', '_' ], ' ', $label ) );
    }

    private static function disjunction_tokens(): array {
        return [ 'або', 'чи', 'або ж', 'или', 'либо', 'or' ];
    }
}
