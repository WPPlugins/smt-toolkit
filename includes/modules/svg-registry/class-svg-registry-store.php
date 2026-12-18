<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_SVG_Registry_Store {

	public static function get_items(): array {
		return SMTTOOL_Data_Provider::get_svg_registry_items();
    }

    public static function flush_cache(): void {
		SMTTOOL_Data_Provider::flush_svg_registry();
    }

	public static function selector_exists(string $selector): bool {
		$selector = self::normalize_selector( $selector );
		if ($selector === '') return false;

		$items = self::get_items();
		foreach ($items as $it) {
			if (!empty($it['selector']) && self::normalize_selector( (string) $it['selector'] ) === $selector) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalize a single selector or a comma-separated selector list into a
	 * canonical "a, b, c" form (trimmed parts, single space after each comma).
	 *
	 * Returns '' if the input is empty after trimming.
	 */
	public static function normalize_selector(string $selector): string {
		$parts = array_filter(
			array_map( 'trim', explode( ',', trim( $selector ) ) ),
			static fn( string $p ): bool => $p !== ''
		);
		return implode( ', ', $parts );
	}

	/**
	 * Validate a selector value. Accepts either a single selector or a
	 * comma-separated list (e.g. ".add-wishlist, .wishlist"). Each part is
	 * validated independently; the whole list is rejected if any part fails.
	 */
	public static function validate_selector(string $selector): bool {
		$selector = trim($selector);

		if ($selector === '') return false;
		if (strlen($selector) > 500) return false;

		$parts = array_map( 'trim', explode( ',', $selector ) );
		if (empty($parts)) return false;

		foreach ($parts as $part) {
			if ($part === '') return false;            // trailing/leading commas
			if (!self::validate_selector_part($part)) return false;
		}
		return true;
	}

	/**
	 * Validate a single selector (one entry in a comma list). Used by
	 * validate_selector() and kept private to keep the public API single-purpose.
	 */
	private static function validate_selector_part(string $part): bool {
		if (preg_match('/[{};"\']/', $part)) return false;
		if (preg_match('/\b(url|expression|@import|@charset)\b/i', $part)) return false;

		// Universal selectors (broad blast radius).
		if (preg_match('/(^|[\s>+~(])\*($|[\s>+~)\[])/', $part)) return false;

		// Disallow document-wide roots like body/html/:root as starting point.
		if (preg_match('/^(html|body|:root)\b/i', $part)) return false;

		if (!preg_match('/^[a-zA-Z0-9\s\.\#\-_\:\>\+\~\*\[\]=\^$|()]+$/', $part)) return false;

		return true;
	}

	/**
	 * Ensure selector exists in registry (SVG can be empty; user fills it in SVG module)
	 */
	public static function ensure_selector(string $selector): bool {

		if (!self::validate_selector($selector)) return false;

		$selector = self::normalize_selector($selector);
		if ($selector === '') return false;

		$items = self::get_items();

		foreach ($items as $it) {
			if (!empty($it['selector']) && self::normalize_selector( (string) $it['selector'] ) === $selector) {
				return true; // already exists
			}
		}

		$items[] = [
			'selector' => $selector,
			'svg'      => '', // empty by design
		];

		SMTTOOL_Data_Provider::update_svg_registry_items($items);
		return true;
	}

	public static function remove_selector(string $selector): bool {

		$selector = self::normalize_selector($selector);
		if ($selector === '') return false;

		$items = self::get_items();
		$before = count($items);

		$items = array_values(array_filter($items, function($it) use ($selector) {
			return empty($it['selector']) || self::normalize_selector( (string) $it['selector'] ) !== $selector;
		}));

		if (count($items) === $before) {
			return false; // nothing removed
		}

		SMTTOOL_Data_Provider::update_svg_registry_items($items);
		return true;
	}
}
