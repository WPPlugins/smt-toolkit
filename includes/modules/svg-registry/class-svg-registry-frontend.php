<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_SVG_Registry_Frontend {

	const DIR_NAME = 'smttool-svg';

	const RETRY_HOOK = 'smttool_svg_recompile_retry';

	public static function init() {
		add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue'], 99);
		add_filter('style_loader_tag', [__CLASS__, 'defer_stylesheet'], 10, 4);

		// Deferred recompile when a concurrent compile held the lock.
		add_action(self::RETRY_HOOK, [__CLASS__, 'recompile_now']);
	}
	
	public static function enqueue() {

		$data = SMTTOOL_Data_Provider::get_svg_css_data();

		if (empty($data['file']) || empty($data['hash'])) {
			return;
		}
		
		$upload_dir = wp_upload_dir();
		$dir  = trailingslashit($upload_dir['basedir']) . self::DIR_NAME . '/';
		$url  = trailingslashit($upload_dir['baseurl']) . self::DIR_NAME . '/';

		$filepath = $dir . $data['file'];

		// Plain file_exists: initialising WP_Filesystem (and requiring
		// wp-admin/includes/file.php) on every front-end request just for a
		// read-only existence check is wasted work on the hot path.
		if ( ! @file_exists( $filepath ) ) {
			return;
		}

		wp_enqueue_style(
			'smttool-svg-registry',
			$url . $data['file'],
			[],
			$data['hash']
		);
	}

	public static function defer_stylesheet(string $html, string $handle, string $href, string $media): string {
		if ('smttool-svg-registry' !== $handle) {
			return $html;
		}

		$id = $handle . '-css';

		// The stylesheet is already registered/enqueued (handle smttool-svg-registry);
		// this filter only rewrites its tag for non-blocking (media=print + onload) load.
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		return sprintf(
			'<link rel="stylesheet" id="%1$s" href="%2$s" media="print" onload="this.onload=null;this.media=\'all\'">%3$s<noscript><link rel="stylesheet" id="%1$s-noscript" href="%2$s" media="all"></noscript>%3$s',
			esc_attr($id),
			esc_url($href),
			"\n"
		);
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
	}
	
	public static function recompile_now(): void {
		// Serialise concurrent recompiles — without this, two simultaneous
		// admin saves can race the cleanup vs. enqueue of the new CSS file.
		if ( ! add_option( 'smttool_svg_recompile_lock', time(), '', 'no' ) ) {

			// Stale takeover: the finally below survives exceptions but NOT a
			// fatal/OOM mid-compile — without this, one crash would silently
			// block every future recompile until the option is deleted by hand.
			$started = (int) get_option( 'smttool_svg_recompile_lock', 0 );
			if ( $started && ( time() - $started ) > 5 * MINUTE_IN_SECONDS ) {
				delete_option( 'smttool_svg_recompile_lock' );
			}

			if ( ! add_option( 'smttool_svg_recompile_lock', time(), '', 'no' ) ) {
				// A live compile holds the lock — it may have read the items
				// BEFORE the write that triggered us, so a silent return could
				// leave the CSS stale. Re-run shortly instead.
				if ( ! wp_next_scheduled( self::RETRY_HOOK ) ) {
					wp_schedule_single_event( time() + 30, self::RETRY_HOOK );
				}
				return;
			}
		}
		try {
			self::compile_css( SMTTOOL_Data_Provider::get_svg_registry_items() );
		} finally {
			delete_option( 'smttool_svg_recompile_lock' );
		}
	}
	
	private static function compile_css( array $items ): void {

		$general = [];
		$dynamic = [];

		foreach ($items as $item) {

			$selector = trim($item['selector'] ?? '');
			$svg      = trim($item['svg'] ?? '');

			if (!$selector || !$svg) continue;
			if (!SMTTOOL_SVG_Registry_Store::validate_selector($selector)) continue;

			$svg = self::sanitize_svg($svg);
			if (!$svg) continue;

			$base64 = base64_encode($svg);

			$rule =
				"{$selector}{" .
				"background-image:url(\"data:image/svg+xml;base64,{$base64}\");" .
				"background-repeat:no-repeat;" .
				"background-position:center;" .
				"background-size:contain;" .
				"}";

			// Detect dynamic id selector
			if (preg_match('/\.id-\d+/', $selector)) {
				$dynamic[] = $rule;
			} else {
				$general[] = $rule;
			}
		}

		// Order: general first, dynamic last
		$css_blocks = array_merge($general, $dynamic);

		// No renderable items -> clear the stored CSS reference so nothing is enqueued
		if (empty($css_blocks)) {
			SMTTOOL_Data_Provider::update_svg_css_data( [] );
			return;
		}

		$css  = implode("\n", $css_blocks);
		$hash = substr(md5($css), 0, 12);

		$upload_dir = wp_upload_dir();
		$dir = trailingslashit($upload_dir['basedir']) . self::DIR_NAME . '/';

		$fs = self::fs();
		if ( ! $fs ) {
			return;
		}

		if (!$fs->is_dir($dir)) {
			wp_mkdir_p($dir);
		}

		$filename = "svg-{$hash}.css";
		$filepath = $dir . $filename;

		// Write file only when it does not already exist (hash guarantees same content)
		if ( ! $fs->exists( $filepath ) ) {
			$written = $fs->put_contents( $filepath, $css, FS_CHMOD_FILE );
			if ( ! $written ) {
				return;
			}
		}

		self::cleanup_old_css_files($dir, $filename);

		SMTTOOL_Data_Provider::update_svg_css_data( [
			'hash' => $hash,
			'file' => $filename,
		] );
	}
	
	private static function fs() {
		global $wp_filesystem;

		if ( ! function_exists('WP_Filesystem') ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}

		return $wp_filesystem;
	}
	
	private static function cleanup_old_css_files(string $dir, string $current_file): void {

		$fs = self::fs();
		if ( ! $fs ) return;

		if ( ! $fs->is_dir( $dir ) ) return;

		$list = $fs->dirlist( $dir, false );
		if ( empty($list) || !is_array($list) ) return;

		$files = [];

		foreach ($list as $name => $info) {

			if ( empty($info['type']) || $info['type'] !== 'f' ) continue;

			if ( ! preg_match('/^svg-[a-f0-9]{12}\.css$/', $name) ) continue;

			$files[] = [
				'name'  => $name,
				'mtime' => (int) ($info['lastm'] ?? 0),
			];
		}

		// Keep 5 most recent files (was 2) so a CDN/proxy still serving an
		// older URL for a brief window does not 404.
		if (count($files) <= 5) {
			return;
		}

		usort($files, static function ($a, $b) use ($current_file) {
			if ($a['name'] === $current_file) {
				return -1;
			}

			if ($b['name'] === $current_file) {
				return 1;
			}

			return $b['mtime'] <=> $a['mtime'];
		});

		$keep = array_column(array_slice($files, 0, 5), 'name');

		foreach ($files as $file) {
			if (in_array($file['name'], $keep, true)) {
				continue;
			}

			$fs->delete($dir . $file['name']);
		}
	}
	
	public static function sanitize_svg($raw_svg) {

		if (!class_exists('DOMDocument')) {
			return '';
		}

		$prev_libxml = libxml_use_internal_errors(true);

		// PHP < 8.0: libxml could resolve external entities. PHP 8+ disables
		// the loader by default. Explicit call on legacy versions only.
		$prev_entity_loader = null;
		if (\PHP_VERSION_ID < 80000 && function_exists('libxml_disable_entity_loader')) {
			// phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.libxml_disable_entity_loaderDeprecated
			$prev_entity_loader = libxml_disable_entity_loader(true);
		}

		// Remove XML declaration & DOCTYPE
		$raw_svg = preg_replace('/<\?xml.*?\?>/i', '', $raw_svg);
		$raw_svg = preg_replace('/<!DOCTYPE.*?>/i', '', $raw_svg);

		// Reject if still contains entity declarations
		if (preg_match('/<!ENTITY/i', $raw_svg)) {
			libxml_clear_errors();
			libxml_use_internal_errors($prev_libxml);
			if (\PHP_VERSION_ID < 80000 && $prev_entity_loader !== null && function_exists('libxml_disable_entity_loader')) {
				// phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.libxml_disable_entity_loaderDeprecated
				libxml_disable_entity_loader($prev_entity_loader);
			}
			return '';
		}

		$dom = new DOMDocument();
		$dom->preserveWhiteSpace = false;
		$dom->formatOutput = false;

		$loaded = $dom->loadXML($raw_svg, LIBXML_NONET | LIBXML_NOWARNING);

		$errors = libxml_get_errors();
		libxml_clear_errors();
		libxml_use_internal_errors($prev_libxml);
		if (\PHP_VERSION_ID < 80000 && $prev_entity_loader !== null && function_exists('libxml_disable_entity_loader')) {
			// phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.libxml_disable_entity_loaderDeprecated
			libxml_disable_entity_loader($prev_entity_loader);
		}

		if (!$loaded || !empty($errors)) {
			return '';
		}
		
		if ($dom->doctype) {
			return '';
		}

		$allowed = [
			'svg'    => ['xmlns','xmlns:xlink','viewBox','width','height','fill','stroke','aria-hidden','role'],
			'g'      => ['fill','stroke','stroke-width','opacity','transform'],
			'path'   => ['d','fill','stroke','stroke-width','opacity','transform','fill-rule','clip-rule','stroke-linecap','stroke-linejoin','stroke-miterlimit','stroke-dasharray','stroke-dashoffset'],
			'rect'   => ['x','y','width','height','rx','ry','fill','stroke','stroke-width','opacity','transform'],
			'circle' => ['cx','cy','r','fill','stroke','stroke-width','opacity','transform'],
			'ellipse'=> ['cx','cy','rx','ry','fill','stroke','stroke-width','opacity','transform'],
			'line'   => ['x1','y1','x2','y2','stroke','stroke-width','opacity','transform','stroke-linecap'],
			'polyline'=>['points','fill','stroke','stroke-width','opacity','transform','stroke-linecap','stroke-linejoin'],
			'polygon'=>['points','fill','stroke','stroke-width','opacity','transform','stroke-linejoin'],

			'text'   => ['x','y','dx','dy','fill','opacity','font-family','font-size','font-weight','letter-spacing','text-anchor','dominant-baseline','transform'],
			'tspan'  => ['x','y','dx','dy','fill','opacity','font-family','font-size','font-weight','letter-spacing','text-anchor','dominant-baseline'],

			'defs'   => [],
			'linearGradient' => ['id','x1','y1','x2','y2','gradientUnits','gradientTransform'],
			'radialGradient' => ['id','cx','cy','r','fx','fy','gradientUnits','gradientTransform'],
			'stop'   => ['offset','stop-color','stop-opacity'],

			'clipPath' => ['id'],
			'mask'     => ['id','x','y','width','height','maskUnits','maskContentUnits'],

			'use'    => ['href','xlink:href','x','y','width','height','transform'],
		];

		self::clean_node($dom->documentElement, $allowed);
		self::remove_comments_and_whitespace($dom->documentElement);

		$svg = $dom->saveXML($dom->documentElement);

		return self::minify_svg_string($svg);
	}
	
	private static function clean_node($node, $allowed, int $depth = 0) {

		// Guard against pathological deeply nested SVG (stack overflow / DoS).
		if ($depth > 50) {
			if ($node->parentNode) {
				$node->parentNode->removeChild($node);
			}
			return;
		}

		if ($node->nodeType !== XML_ELEMENT_NODE) {
			return;
		}

		if (!isset($allowed[$node->nodeName])) {
			if ($node->parentNode) {
				$node->parentNode->removeChild($node);
			}
			return;
		}

		// Clean attributes
		if ($node->hasAttributes()) {
			foreach (iterator_to_array($node->attributes) as $attr) {

				$name = strtolower($attr->nodeName);
				$value = preg_replace( '/[\x00-\x1f\x7f]/u', '', (string) $attr->nodeValue );

				// Remove event handlers
				if (strpos($name, 'on') === 0) {
					$node->removeAttribute($attr->nodeName);
					continue;
				}

				// Remove style attribute (security)
				if ($name === 'style') {
					$node->removeAttribute($attr->nodeName);
					continue;
				}

				// Allow only internal references
				if ($name === 'href' || $name === 'xlink:href') {
					if (strpos(trim($value), '#') !== 0) {
						$node->removeAttribute($attr->nodeName);
					}
					continue;
				}

				// Remove javascript: and data: URIs
				if (stripos($value, 'javascript:') !== false || stripos($value, 'data:') !== false) {
					$node->removeAttribute($attr->nodeName);
					continue;
				}

				// Whitelist check
				if (!in_array($attr->nodeName, $allowed[$node->nodeName], true)) {
					$node->removeAttribute($attr->nodeName);
				}
			}
		}

		// Recursive
		foreach (iterator_to_array($node->childNodes) as $child) {
			if ($child instanceof DOMElement) {
				self::clean_node($child, $allowed, $depth + 1);
			}
		}
	}
	
	private static function remove_comments_and_whitespace(DOMNode $node): void {

		foreach (iterator_to_array($node->childNodes) as $child) {

			// Remove comments
			if ($child->nodeType === XML_COMMENT_NODE) {
				$node->removeChild($child);
				continue;
			}

			// Remove empty text nodes
			if ($child->nodeType === XML_TEXT_NODE) {
				if (trim($child->nodeValue) === '') {
					$node->removeChild($child);
					continue;
				}
			}

			if ($child->hasChildNodes()) {
				self::remove_comments_and_whitespace($child);
			}
		}
	}
	
	private static function minify_svg_string(string $svg): string {

		$svg = preg_replace('/>\s+</', '><', $svg); // collapse whitespace between tags
		$svg = preg_replace('/\s{2,}/', ' ', $svg); // collapse multiple spaces
		$svg = trim($svg);

		return $svg;
	}
}
