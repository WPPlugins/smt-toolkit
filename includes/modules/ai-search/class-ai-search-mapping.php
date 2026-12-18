<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Manages the AI Search attribute alias map and synonym table.
 *
 * The mapping is stored entirely in the plugin config - there is no hardcoded
 * default. This avoids shipping hair-care / footwear data into every store.
 *
 * Structure of the stored $mapping array:
 *
 *   attribute_aliases:
 *     { attr_name: { "lowercased alias": "canonical WC value" } }
 *     e.g. { "brand": { "барекс": "barex", "loreal": "l'oreal" } }
 *
 *   problem / product_type:
 *     { key: [ "wc-tag-slug", ... ] }
 *     Used by expand() to convert AI filter keys to WooCommerce tag slugs.
 *     Falls back to str_replace('_','-', value) when no rule is defined.
 *
 *   synonyms:
 *     Array of strings, one group per element:
 *       "мл => милилитр, мілілітр, ml"   (canonical => aliases)
 *       ". , / , - , ;"                   (all are equivalent; first = canonical)
 *     Used by normalize_query() to rewrite the raw user query before
 *     it is sent to the OpenAI parser and/or the fallback text search.
 */
class SMTTOOL_AI_Search_Mapping {

    private array $mapping;

    /**
     * Lazily compiled attribute-alias regexes for normalize_query(). An
     * INSTANCE property on purpose: a `static` local would be shared across
     * all Mapping objects in the request, so a second instance built from a
     * different config (e.g. the admin tester right after saving aliases)
     * would silently reuse the first instance's patterns.
     *
     * @var array<int,array{0:string,1:array<string,string>}>|null
     */
    private ?array $compiled_alias_patterns = null;

    public function __construct( array $mapping = [] ) {
        $this->mapping = $mapping;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Expand a filter field+value -> array of WooCommerce term slugs.
     *
     * @param string $field  'problem' | 'product_type'
     * @param string $value  AI-returned key, e.g. 'dry_hair'
     * @return string[]      WC tag slugs; falls back to the hyphenated value
     */
    public function expand( string $field, string $value ): array {
        return $this->mapping[ $field ][ $value ] ?? [ str_replace( '_', '-', $value ) ];
    }

    /**
     * Parse compact alias lines ("Canonical => alias1, alias2, ...") into a flat
     * { alias_lowercase: canonical } lookup map.
     *
     * This is the same syntax as the synonym table so the two systems share
     * one mental model.  Used internally by normalize_attribute_value() and
     * normalize_query(), and publicly by the REST handler.
     *
     * @param  array $lines  Numerically-indexed array of "Canonical => a1, a2" strings.
     * @return array         { mb_strtolower(alias) => canonical }
     */
    public static function parse_alias_lines( array $lines ): array {
        $map = [];
        foreach ( $lines as $line ) {
            $line = trim( (string) $line );
            if ( '' === $line || strpos( $line, '=>' ) === false ) continue;
            [ $canonical, $aliases_str ] = explode( '=>', $line, 2 );
            $canonical = trim( $canonical );
            if ( '' === $canonical ) continue;
            foreach ( array_map( 'trim', explode( ',', $aliases_str ) ) as $alias ) {
                if ( '' !== $alias ) {
                    $map[ smttool_strtolower( $alias ) ] = $canonical;
                }
            }
        }
        return $map;
    }

    /**
     * Normalize an attribute value through the alias table.
     *
     * Lookup is case-insensitive; the first match wins.
     * Returns the canonical value (or the original if no alias found).
     *
     * @param string $attr_name  Attribute name without 'pa_' prefix, e.g. 'brand'
     * @param string $value      Raw value from the AI parser
     * @return string            Canonical value ready for slug / name resolution
     */
    public function normalize_attribute_value( string $attr_name, string $value ): string {
        $raw = $this->mapping['attribute_aliases'][ $attr_name ] ?? [];
        if ( empty( $raw ) ) return $value;

        // Compact format (new): numerically-indexed ["Canonical => alias1, alias2"].
        // Dict format (legacy): { alias_lowercase: canonical }.
        $aliases = isset( $raw[0] ) ? self::parse_alias_lines( $raw ) : $raw;

        $lower = smttool_strtolower( trim( $value ) );
        return $aliases[ $lower ] ?? $value;
    }

    /**
     * Resolve an AI category string to a real WooCommerce slug.
     * Tries: exact slug -> name LIKE -> first word match.
     */
    public function resolve_category( string $value ): ?string {
        $term = get_term_by( 'slug', sanitize_title( $value ), 'product_cat' );
        if ( $term ) return $term->slug;

        $terms = get_terms( [
            'taxonomy'   => 'product_cat',
            'name__like' => $value,
            'hide_empty' => false,
            'number'     => 1,
        ] );
        if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
            return $terms[0]->slug;
        }

        return null;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Normalize a raw user query using the synonym table.
     *
     * Applied both before sending to the OpenAI parser and inside the
     * fallback text search so that e.g. "милилитр" -> "мл" and "1/1" -> "1 1".
     *
     * Synonym line formats (one line per group):
     *   "мл => милилитр, мілілітр, ml"   - canonical on the left, aliases on the right
     *   ". , / , - , space"               - all are equivalent; first becomes canonical
     *
     * @param  string $query Raw user input.
     * @return string        Query with aliases replaced by canonical forms.
     */
    public function normalize_query( string $query ): string {
        $synonyms = $this->mapping['synonyms'] ?? [];

        foreach ( $synonyms as $line ) {
            $line = trim( (string) $line );
            if ( '' === $line ) continue;

            if ( strpos( $line, '=>' ) !== false ) {
                // canonical => alias1, alias2, ...
                [ $canonical, $aliases_str ] = explode( '=>', $line, 2 );
                $canonical = trim( $canonical );
                if ( '' === $canonical ) continue;
                $aliases = array_filter( array_map( 'trim', explode( ',', $aliases_str ) ) );
                $pattern = self::build_alias_pattern( $aliases );
                if ( $pattern ) {
                    $query = preg_replace( $pattern, $canonical, $query ) ?? $query;
                }
            } else {
                // All tokens are equivalent - normalise to the first one
                $parts = array_values( array_filter( array_map( 'trim', explode( ',', $line ) ) ) );
                if ( count( $parts ) < 2 ) continue;
                $canonical = $parts[0];
                $pattern = self::build_alias_pattern( array_slice( $parts, 1 ) );
                if ( $pattern ) {
                    $query = preg_replace( $pattern, $canonical, $query ) ?? $query;
                }
            }
        }

        // Apply attribute alias substitutions so that brand/attribute aliases work
        // in fallback text search, not only in the AI-parser normalisation path.
        //
        // normalize_attribute_value() is called only when the AI extracts a
        // structured attribute (e.g. {brand: "барекс"}).  In fallback mode the
        // raw query goes straight to WP_Query, so "барекс" would never match
        // products whose titles contain "Barex".
        //
        // preg_replace with /iu handles Unicode case-insensitivity correctly
        // for Cyrillic (str_ireplace is ASCII-only and misses "Б" ↔ "б" pairs).
        //
        // Batch all aliases per taxonomy into ONE preg_replace call instead of
        // O(attrs × aliases) PCRE invocations per query. Compiled once per
        // Mapping INSTANCE (see $compiled_alias_patterns docblock) so repeated
        // searches don't rebuild it.
        if ( null === $this->compiled_alias_patterns ) {
            $this->compiled_alias_patterns = [];
            foreach ( $this->mapping['attribute_aliases'] ?? [] as $tax_key => $raw_aliases ) {
                if ( ! is_array( $raw_aliases ) ) continue;
                $alias_map = isset( $raw_aliases[0] )
                    ? self::parse_alias_lines( $raw_aliases )
                    : $raw_aliases;
                $aliases = [];
                foreach ( $alias_map as $alias => $canonical ) {
                    if ( '' === $alias || '' === $canonical ) continue;
                    $aliases[ smttool_strtolower( $alias ) ] = (string) $canonical;
                }
                $pattern = self::build_alias_pattern( array_keys( $aliases ) );
                if ( $pattern ) {
                    $this->compiled_alias_patterns[ $tax_key ] = [ $pattern, $aliases ];
                }
            }
        }

        foreach ( $this->compiled_alias_patterns as [ $pattern, $aliases ] ) {
            $query = preg_replace_callback(
                $pattern,
                static function ( array $match ) use ( $aliases ): string {
                    return $aliases[ smttool_strtolower( $match[0] ) ] ?? $match[0];
                },
                $query
            ) ?? $query;
        }

        return $query;
    }

    private static function build_alias_pattern( array $aliases ): ?string {
        $aliases = array_values(
            array_filter(
                array_unique( array_map( 'trim', array_map( 'strval', $aliases ) ) ),
                static fn( string $alias ): bool => '' !== $alias
            )
        );

        if ( empty( $aliases ) ) {
            return null;
        }

        usort( $aliases, static fn( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );

        // Split into word-like aliases (contain a letter/digit) and pure
        // punctuation aliases (separator synonyms like "/", "-").
        //
        // Word-like aliases get Unicode word boundaries so a short alias never
        // rewrites a SUBSTRING of a longer word: without this, "дар" (alias of
        // "Подарунок") turned "подарунок" into "поПодарунокунок", and "грам"
        // would corrupt "програма". \b is ASCII-only under PCRE, so we assert
        // "not preceded/followed by a Unicode letter or number" instead.
        //
        // Punctuation aliases must stay UNBOUNDED — the shade-separator synonym
        // ("/" between digits in "1/1") sits between \p{N} chars and a boundary
        // assertion would (correctly) refuse to match it.
        $word_like   = [];
        $punctuation = [];
        foreach ( $aliases as $alias ) {
            if ( preg_match( '/[\p{L}\p{N}]/u', $alias ) ) {
                $word_like[] = preg_quote( $alias, '/' );
            } else {
                $punctuation[] = preg_quote( $alias, '/' );
            }
        }

        $parts = [];
        if ( ! empty( $word_like ) ) {
            $parts[] = '(?<![\p{L}\p{N}])(?:' . implode( '|', $word_like ) . ')(?![\p{L}\p{N}])';
        }
        if ( ! empty( $punctuation ) ) {
            $parts[] = '(?:' . implode( '|', $punctuation ) . ')';
        }

        if ( empty( $parts ) ) {
            return null;
        }

        return '/' . implode( '|', $parts ) . '/iu';
    }

    /**
     * Build equivalent query variants for hair-colour shade numbers.
     *
     * Some brands store shades as 1/1 while customers may type 1-1, 1,1 or
     * 1.1. We do not normalise to one canonical separator because product data
     * may legitimately contain either dot or slash. Instead, fallback search can
     * try both common catalogue forms and merge the results.
     *
     * @return string[]
     */
    public function expand_shade_query_variants( string $query ): array {
        $query = trim( $query );
        if ( '' === $query ) {
            return [];
        }

        $variants = [ $query ];

        if ( ! preg_match_all( '/(?<!\d)(\d{1,2})[\/.,-](\d{1,2})(?!\d)/u', $query, $matches, PREG_SET_ORDER ) ) {
            return $variants;
        }

        foreach ( $matches as $match ) {
            $original = $match[0];
            $dot      = $match[1] . '.' . $match[2];
            $slash    = $match[1] . '/' . $match[2];

            foreach ( [ $dot, $slash ] as $replacement ) {
                if ( $replacement === $original ) {
                    continue;
                }

                $variants[] = str_replace( $original, $replacement, $query );
            }
        }

        return array_values( array_unique( $variants ) );
    }

    /* ------------------------------------------------------------------ */

    /* ------------------------------------------------------------------ */

    /**
     * Attribute keys that participate in local detection through either an
     * alias block or a default-segment exclusion block.
     *
     * @return string[]
     */
    public function get_attribute_taxonomy_keys(): array {
        $keys = [];
        foreach ( [ 'attribute_aliases', 'segment_exclusions' ] as $mapping_key ) {
            $blocks = $this->mapping[ $mapping_key ] ?? [];
            if ( ! is_array( $blocks ) ) {
                continue;
            }
            foreach ( $blocks as $key => $config ) {
                if ( is_array( $config ) && ! empty( $config ) ) {
                    $keys[] = (string) $key;
                }
            }
        }
        foreach ( $this->get_implicit_segments() as $segment ) {
            $keys[] = $segment['attribute'];
        }
        return array_values( array_unique( $keys ) );
    }

    /**
     * Flat { alias_lowercase => canonical } map for one attribute, regardless
     * of whether it is stored in compact ("Canonical => a, b") or legacy dict
     * form. Mirrors the resolution used by normalize_attribute_value().
     *
     * @return array<string,string>
     */
    public function get_attribute_alias_pairs( string $attr_name ): array {
        $raw = $this->mapping['attribute_aliases'][ $attr_name ] ?? [];
        if ( empty( $raw ) || ! is_array( $raw ) ) {
            return [];
        }
        return isset( $raw[0] ) ? self::parse_alias_lines( $raw ) : $raw;
    }

    /**
     * Default-segment exclusions: attribute terms that should be hidden from
     * results UNLESS the query explicitly asks for them. Models an unmarked
     * default (e.g. women's products carry no "Для жінок" term, so men's and
     * kids' segments are excluded by default and "жіночий" merely confirms it).
     *
     * Config shape under the "segment_exclusions" mapping key:
     *   { "pryznachennia": {
     *        "terms":    [ "Для чоловіків", "Для дітей" ],
     *        "triggers": [ "жіночий, жіноча, для жінок, женский, женская" ]
     *   } }
     *
     * @return array<string,array{terms:string[],triggers:string[]}>
     */
    public function get_segment_exclusions(): array {
        $raw = $this->mapping['segment_exclusions'] ?? [];
        if ( ! is_array( $raw ) ) {
            return [];
        }

        $out = [];
        foreach ( $raw as $tax_key => $cfg ) {
            if ( ! is_array( $cfg ) ) {
                continue;
            }

            $terms = array_values( array_filter( array_map(
                static fn( $t ) => trim( (string) $t ),
                (array) ( $cfg['terms'] ?? [] )
            ) ) );
            if ( empty( $terms ) ) {
                continue;
            }

            // Triggers may be given as comma lists ("жіночий, женский") or as
            // individual entries — flatten either form.
            $triggers = [];
            foreach ( (array) ( $cfg['triggers'] ?? [] ) as $line ) {
                foreach ( explode( ',', (string) $line ) as $word ) {
                    $word = trim( $word );
                    if ( $word !== '' ) {
                        $triggers[] = $word;
                    }
                }
            }

            $out[ (string) $tax_key ] = [ 'terms' => $terms, 'triggers' => $triggers ];
        }

        return $out;
    }

    /**
     * Words that imply a segment while remaining in the keyword query.
     *
     * @return array<int,array{attribute:string,term:string,markers:string[]}>
     */
    public function get_implicit_segments(): array {
        $raw = $this->mapping['implicit_segments'] ?? [];
        if ( ! is_array( $raw ) ) {
            return [];
        }

        $out = [];
        foreach ( $raw as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $attribute = sanitize_key( (string) ( $entry['attribute'] ?? '' ) );
            $term      = trim( (string) ( $entry['term'] ?? '' ) );
            $markers   = array_values( array_unique( array_filter( array_map(
                static fn( $marker ): string => trim( (string) $marker ),
                (array) ( $entry['markers'] ?? [] )
            ) ) ) );
            if ( $attribute !== '' && $term !== '' && ! empty( $markers ) ) {
                $out[] = compact( 'attribute', 'term', 'markers' );
            }
        }
        return $out;
    }
}
