<?php
if (!defined('ABSPATH')) exit;

/**
 * Nova Poshta API wrapper for the checkout warehouse picker.
 *
 * Wraps the public NP JSON-RPC endpoint:
 *   POST https://api.novaposhta.ua/v2.0/json/
 *
 * Responses are cached via SMTTOOL_Cache so a single API call serves many
 * site visitors. Per-IP rate limiting is enforced before any outbound call.
 */
class SMTTOOL_Store_Settings_NP {

	const API_URL = 'https://api.novaposhta.ua/v2.0/json/';

	// Cache TTLs (seconds).
	const TTL_CITIES_QUERY = 86400;     // 24 h
	const TTL_WAREHOUSES   = 43200;     // 12 h

	// Per-IP rate limiting (best-effort, sliding window).
	const RATE_PER_MIN  = 30;
	const RATE_PER_HOUR = 300;

	/* =====================================================
	   PUBLIC ENTRY POINTS (consumed by REST handlers)
	===================================================== */

	/**
	 * Search settlements/cities by a partial name.
	 *
	 * @return array{cities: array<int, array{ref:string,label:string,area:string}>, fallback:bool}
	 */
	public static function search_cities(string $query, string $api_key, string $lang = 'ua'): array {

		$query = trim($query);
		if ($query === '' || mb_strlen($query) < 2) {
			return ['cities' => [], 'fallback' => false];
		}

		$cache_query = function_exists('mb_strtolower')
			? mb_strtolower($query, 'UTF-8')
			: strtolower($query);
		$cache_key = 'np_cities_' . md5($cache_query . '|' . $lang);
		$cached    = SMTTOOL_Cache::get_transient($cache_key);
		if (is_array($cached)) {
			return $cached;
		}

		$body = [
			'apiKey'           => $api_key,
			'modelName'        => 'AddressGeneral',
			'calledMethod'     => 'getSettlements',
			'methodProperties' => [
				'FindByString' => $query,
				'Limit'        => 20,
				'Page'         => 1,
			],
		];

		$response = self::request($body);
		if (!$response['success']) {
			return ['cities' => [], 'fallback' => true];
		}

		$cities = [];
		foreach (($response['data'] ?? []) as $row) {
			$ref = (string) ($row['Ref'] ?? '');
			if ($ref === '') {
				continue;
			}
			$name_field = ($lang === 'ru') ? 'DescriptionRu' : 'Description';
			$area_field = ($lang === 'ru') ? 'AreaDescriptionRu' : 'AreaDescription';
			$cities[] = [
				'ref'   => $ref,
				'label' => (string) ($row[$name_field] ?? $row['Description'] ?? ''),
				'area'  => (string) ($row[$area_field] ?? $row['AreaDescription'] ?? ''),
			];
		}

		$result = ['cities' => $cities, 'fallback' => false];
		SMTTOOL_Cache::set_transient($cache_key, $result, self::TTL_CITIES_QUERY);

		return $result;
	}

	/**
	 * List warehouses (Відділення) and parcel lockers (Поштомат) for a city.
	 *
	 * @return array{warehouses: array<int, array{ref:string, number:string, label:string, type:string, schedule:string, max_weight:string}>, fallback:bool}
	 */
	public static function list_warehouses(string $settlement_ref, string $api_key, string $lang = 'ua'): array {

		$settlement_ref = trim($settlement_ref);
		if ($settlement_ref === '') {
			return ['warehouses' => [], 'fallback' => false];
		}

		$cache_key = 'np_warehouses_v2_' . md5($settlement_ref . '|' . $lang);
		$cached    = SMTTOOL_Cache::get_transient($cache_key);
		if (is_array($cached)) {
			return $cached;
		}

		$body = [
			'apiKey'           => $api_key,
			'modelName'        => 'AddressGeneral',
			'calledMethod'     => 'getWarehouses',
			'methodProperties' => [
				'SettlementRef' => $settlement_ref,
				'Limit'         => 500,
				'Page'          => 1,
			],
		];

		$all = [];
		$started = microtime(true);
		for ($page = 1; $page <= 20; $page++) {
			$body['methodProperties']['Page'] = $page;
			$response = self::request($body);
			if (!$response['success']) return ['warehouses' => [], 'fallback' => true];
			$rows = $response['data'];
			foreach ($rows as $row) {
				if (!empty($row['Ref'])) $all[$row['Ref']] = $row;
			}
			if (count($rows) < 500) break;
			// Never cache an incomplete city as a successful result.
			if ($page === 20 || microtime(true) - $started > 20) return ['warehouses' => [], 'fallback' => true];
		}
		$response['data'] = array_values($all);

		$name_field   = ($lang === 'ru') ? 'DescriptionRu'         : 'Description';
		$short_field  = ($lang === 'ru') ? 'ShortAddressDescriptionRu' : 'ShortAddress';
		$type_field   = ($lang === 'ru') ? 'CategoryOfWarehouseRu' : 'CategoryOfWarehouse';

		$warehouses = [];
		foreach (($response['data'] ?? []) as $row) {
			$ref = (string) ($row['Ref'] ?? '');
			if ($ref === '') {
				continue;
			}

			$type_raw = (string) ($row['TypeOfWarehouse'] ?? '');
			// Type code maps:
			//   841339c7-591a-42e2-8233-7a0a00f0ed6f  → Branch (Відділення)
			//   f9316480-5f2d-425d-bc2c-ac7cd29decf0  → Branch (alt)
			//   9a68df70-0267-42a8-bb5c-37f427e36ee4  → PostBox / Locker
			//   95dc1bf3-122d-42b4-bda6-30fb6c14d8b8  → Cargo
			$type = 'branch';
			if (false !== stripos($row[$type_field] ?? '', 'поштомат') ||
				false !== stripos($row[$type_field] ?? '', 'почтомат') ||
				$type_raw === '9a68df70-0267-42a8-bb5c-37f427e36ee4') {
				$type = 'locker';
			}

			$warehouses[] = [
				'ref'        => $ref,
				'number'     => (string) ($row['Number'] ?? ''),
				'label'      => (string) ($row[$name_field] ?? $row['Description'] ?? ''),
				'short'      => (string) ($row[$short_field] ?? $row['ShortAddress'] ?? ''),
				'type'       => $type,
				'schedule'   => self::format_schedule($row['Schedule'] ?? []),
				'max_weight' => (string) ($row['PlaceMaxWeightAllowed'] ?? ''),
			];
		}

		$result = ['warehouses' => $warehouses, 'fallback' => false];
		SMTTOOL_Cache::set_transient($cache_key, $result, self::TTL_WAREHOUSES);

		return $result;
	}

	/* =====================================================
	   RATE LIMITING
	===================================================== */

	public static function check_rate_limit(string $bucket): bool {

		$ip = self::client_ip();
		if ($ip === '') {
			return true; // can't bucket → allow
		}

		return SMTTOOL_Concurrency::reserve('np-minute:' . $bucket . ':' . $ip, self::RATE_PER_MIN, 60)
			&& SMTTOOL_Concurrency::reserve('np-hour:' . $bucket . ':' . $ip, self::RATE_PER_HOUR, 3600);

	}

	/* =====================================================
	   INTERNAL
	===================================================== */

	/**
	 * Send a POST request to the NP JSON-RPC endpoint.
	 *
	 * @return array{success:bool, data:array, errors:array, message:string}
	 */
	protected static function request(array $body): array {

		$response = wp_remote_post(
			self::API_URL,
			[
				'timeout'     => 10,
				'redirection' => 1,
				'blocking'    => true,
				'headers'     => [ 'Content-Type' => 'application/json' ],
				'body'        => wp_json_encode($body),
			]
		);

		if (is_wp_error($response)) {
			// Do not leak the raw transport error (may contain internal host).
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log('[SMTTOOL NP] transport error: ' . $response->get_error_message());
			return ['success' => false, 'data' => [], 'errors' => ['transport_error'], 'message' => 'NP API unavailable'];
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code < 200 || $code >= 300) {
			return ['success' => false, 'data' => [], 'errors' => ['http_' . $code], 'message' => 'http_error'];
		}

		$payload = json_decode((string) wp_remote_retrieve_body($response), true);
		if (!is_array($payload)) {
			return ['success' => false, 'data' => [], 'errors' => ['json_decode'], 'message' => 'parse_error'];
		}

		return [
			'success' => !empty($payload['success']),
			'data'    => is_array($payload['data']   ?? null) ? $payload['data']   : [],
			'errors'  => is_array($payload['errors'] ?? null) ? $payload['errors'] : [],
			'message' => '',
		];
	}

	protected static function format_schedule(array $schedule): string {

		if (empty($schedule)) {
			return '';
		}

		// Group same-time days. Output e.g. "Пн-Пт 09:00-20:00, Сб 09:00-18:00".
		$labels = [
			'Monday'    => 'Пн',
			'Tuesday'   => 'Вт',
			'Wednesday' => 'Ср',
			'Thursday'  => 'Чт',
			'Friday'    => 'Пт',
			'Saturday'  => 'Сб',
			'Sunday'    => 'Нд',
		];

		$parts = [];
		foreach ($labels as $day => $label) {
			$hours = (string) ($schedule[$day] ?? '');
			if ($hours === '' || $hours === '-' || $hours === '00:00-00:00') {
				continue;
			}
			$parts[] = $label . ' ' . $hours;
		}

		return implode(', ', $parts);
	}

	/**
	 * Trusted proxy IPs / CIDRs whose `X-Forwarded-For` / `CF-Connecting-IP`
	 * headers we accept. Empty by default — only REMOTE_ADDR is trusted. To
	 * honour Cloudflare/Nginx-proxied IPs add the proxy IP(s) here:
	 *
	 *   protected const TRUSTED_PROXIES = ['10.0.0.5', '192.168.1.0/24'];
	 */
	protected const TRUSTED_PROXIES = [];

	protected static function client_ip(): string {

		$remote = isset($_SERVER['REMOTE_ADDR'])
			? sanitize_text_field((string) wp_unslash($_SERVER['REMOTE_ADDR']))
			: '';
		$remote = filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';

		// Only honour proxy-set headers when REMOTE_ADDR is in TRUSTED_PROXIES.
		// Otherwise an attacker can spoof X-Forwarded-For to bypass rate limits.
		if ($remote !== '' && self::is_trusted_proxy($remote)) {
			foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'] as $key) {
				if (!empty($_SERVER[$key])) {
					$ip = sanitize_text_field((string) wp_unslash($_SERVER[$key]));
					if (false !== strpos($ip, ',')) {
						$ip = trim(explode(',', $ip)[0]);
					}
					if (filter_var($ip, FILTER_VALIDATE_IP)) {
						return $ip;
					}
				}
			}
		}

		return $remote;
	}

	protected static function is_trusted_proxy(string $ip): bool {
		foreach (self::TRUSTED_PROXIES as $trusted) {
			if ($ip === $trusted) return true;
			// Lightweight CIDR check (IPv4 only).
			if (strpos($trusted, '/') !== false) {
				[$subnet, $bits] = explode('/', $trusted, 2);
				$bits = (int) $bits;
				if ($bits < 0 || $bits > 32) continue;
				$ip_long     = ip2long($ip);
				$subnet_long = ip2long($subnet);
				if ($ip_long === false || $subnet_long === false) continue;
				$mask = $bits === 0 ? 0 : ~((1 << (32 - $bits)) - 1);
				if (($ip_long & $mask) === ($subnet_long & $mask)) return true;
			}
		}
		return false;
	}
}
