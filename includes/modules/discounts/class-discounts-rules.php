<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Discounts_Rules {

	/**
	 * taxonomies
	 * values: ["pa_color:123", ...]
	 */
	public static function extract_attribute_taxonomies_from_rules(array $rules): array {

		$tax = [];

		foreach ($rules as $rule) {
			if (($rule['condition_type'] ?? '') !== 'attribute') continue;

			$values = json_decode($rule['values_json'] ?? '[]', true);
			if (!is_array($values)) $values = [];

			foreach ($values as $val) {
				$val = (string)$val;
				if (strpos($val, ':') === false) continue;

				[$t] = explode(':', $val, 2);
				$t = trim($t);
				if ($t !== '') $tax[$t] = true;
			}
		}

		$out = array_keys($tax);
		sort($out);
		return $out;
	}
	
	public static function extract_category_term_ids_from_rules(array $rules): array {
		$ids = [];
		foreach ($rules as $rule) {
			if (($rule['condition_type'] ?? '') !== 'category') continue;
			$values = json_decode($rule['values_json'] ?? '[]', true);
			if (!is_array($values)) continue;
			foreach ($values as $v) {
				$tid = (int)$v;
				if ($tid > 0) $ids[$tid] = true;
			}
		}
		return array_keys($ids);
	}
	
	protected static function normalize_rule_values(array $values): array {

	    $out = [];
	
	    foreach ($values as $v) {
	
	        // tag format {id,type,label}
	        if (is_array($v) && isset($v['id'])) {
	            $id = (int)$v['id'];
	        } else {
	            $id = (int)$v;
	        }
	
	        if ($id <= 0) continue;
	
	        $out[] = $id;
	    }
	
	    return array_values(array_unique($out));
	}

	/**
	 * Set-based: lookup.
	 * product/category/attribute - base_id (parent) => lookup
	 */
	public static function get_ids_for_rule(array $rule, array $lookup): array {

		$type     = (string)($rule['condition_type'] ?? 'all');
		$operator = (string)($rule['operator'] ?? 'in');
		$values   = json_decode($rule['values_json'] ?? '[]', true);
		if (!is_array($values)) $values = [];

		$ids = [];

		switch ($type) {

			case 'all':
				$ids = $lookup['all'];
				break;

			case 'product': {

			    $prod_ids = self::normalize_rule_values($values);

			    foreach ($prod_ids as $pid) {
			        $base_id = wp_get_post_parent_id($pid) ?: $pid;
			        if (isset($lookup['base_map'][$base_id])) {
			            $ids = array_merge($ids, $lookup['base_map'][$base_id]);
			        }
			    }
			    break;
			}

			case 'category': {

				$term_ids = self::normalize_rule_values($values);

				foreach ($term_ids as $term_id) {
					if (isset($lookup['categories'][$term_id])) {
						$ids = array_merge($ids, $lookup['categories'][$term_id]);
					}
				}

				break;
			}

			case 'attribute': {
				foreach ($values as $val) {

					if (!is_string($val) || strpos($val, ':') === false) {
						continue;
					}

					[$tax, $tid] = explode(':', $val, 2);
					$tid = (int)$tid;

					if ($tax !== '' && $tid > 0 && isset($lookup['attributes'][$tax][$tid])) {
						$ids = array_merge($ids, $lookup['attributes'][$tax][$tid]);
					}
				}
				break;
			}

			// Evaluate each numeric or stock condition before combining its set with AND/OR.
			case 'price':
			case 'in_stock':
				return array_values(array_filter($lookup['all'], static fn($id) => self::runtime_rule_matches((int) $id, $rule)));
		}

		$ids = array_values(array_unique($ids));

		$is_not = in_array($operator, ['not_in'], true);

		if ($is_not) {
			$ids = array_values(array_diff($lookup['all'], $ids));
		}

		return $ids;
	}

	/**
	 * Runtime (variation-level): price / stock
	 */
	public static function runtime_rule_matches(int $product_id, array $rule): bool {

	    $type     = (string)($rule['condition_type'] ?? 'all');
	    $operator = (string)($rule['operator'] ?? 'in');
	    $values   = json_decode($rule['values_json'] ?? '[]', true);
	    if (!is_array($values)) $values = [];
	
	    // -------- PRICE --------
	    if ($type === 'price') {
	
	        $regular = (float)get_post_meta($product_id, '_regular_price', true);
	        $price   = (float)get_post_meta($product_id, '_price', true);
	        $base_price = $regular > 0 ? $regular : $price;
	
	        if ($base_price <= 0) return false;
	
	        $val = isset($values[0]) ? (float)$values[0] : 0;
	
	        if ($operator === 'min') {
	            return $base_price >= $val;
	        }
	
	        if ($operator === 'max') {
	            return $base_price <= $val;
	        }
	
	        return true;
	    }
	
	    // -------- STOCK --------
	    if ($type === 'in_stock') {

			$stock_status = get_post_meta($product_id, '_stock_status', true);
			$is_in_stock = ($stock_status === 'instock');

			if ($operator === 'in') {
				return $is_in_stock === true;
			}

			if ($operator === 'not_in') {
				return $is_in_stock === false;
			}

			return false;
		}
	
	    return true;
	}
}
