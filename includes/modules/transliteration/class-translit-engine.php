<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Translit_Engine {

    private static ?array $cached_table = null;
    private static ?string $cached_pattern = null;

    private static function get_table(): array {
        if (self::$cached_table !== null) {
            return self::$cached_table;
        }

        // Build transliteration table (UA base + locale overrides)
        $table = [
            'А'=>'A','Б'=>'B','В'=>'V','Г'=>'H','Ґ'=>'G',
            'Д'=>'D','Е'=>'E','Є'=>'Ye','Ж'=>'Zh','З'=>'Z',
            'И'=>'Y','І'=>'I','Ї'=>'Yi','Й'=>'Y','К'=>'K',
            'Л'=>'L','М'=>'M','Н'=>'N','О'=>'O','П'=>'P',
            'Р'=>'R','С'=>'S','Т'=>'T','У'=>'U','Ф'=>'F',
            'Х'=>'Kh','Ц'=>'Ts','Ч'=>'Ch','Ш'=>'Sh','Щ'=>'Shch',
            'Ь'=>'','Ю'=>'Yu','Я'=>'Ya',

            'а'=>'a','б'=>'b','в'=>'v','г'=>'h','ґ'=>'g',
            'д'=>'d','е'=>'e','є'=>'ye','ж'=>'zh','з'=>'z',
            'и'=>'y','і'=>'i','ї'=>'yi','й'=>'y','к'=>'k',
            'л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p',
            'р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f',
            'х'=>'kh','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'shch',
            'ь'=>'','ю'=>'yu','я'=>'ya',

            'Ё'=>'Yo','ё'=>'yo',
            'Ъ'=>'','ъ'=>'',
            'Ы'=>'Y','ы'=>'y',
            'Э'=>'E','э'=>'e',
        ];

        $locale = get_locale();

        if (in_array($locale, ['ru', 'ru_RU', 'ru_RU_utf8'], true)) {
            $table = array_merge($table, [
                'Г'=>'G', 'г'=>'g', 'И'=>'I', 'и'=>'i',
            ]);
        }

        if ($locale === 'bg_BG') {
            $table = array_merge($table, [
                'Щ'=>'Sht', 'щ'=>'sht', 'Ъ'=>'A', 'ъ'=>'a',
            ]);
        }

        $custom = SMTTOOL_Data_Provider::get_translit_custom_table();
        if ($custom) {
            $table = array_merge($table, $custom);
        }

        self::$cached_table = $table;
        return $table;
    }

    private static function get_pattern(): string {
        if (self::$cached_pattern !== null) {
            return self::$cached_pattern;
        }

        $keep_underscore = SMTTOOL_Data_Provider::get_translit_keep_underscore();
        self::$cached_pattern = $keep_underscore
            ? '/[^a-z0-9\-_]/'
            : '/[^a-z0-9\-]/';

        return self::$cached_pattern;
    }

    // flush cache
    public static function flush_cache(): void {
        self::$cached_table = null;
        self::$cached_pattern = null;
    }

    /**
     * Transliteration logic
     */
	public static function sanitize($title, $raw_title = '', $context = 'save') {
        if ($context === 'query' || $context === 'display') {
            return $title;
        }

        $title = urldecode($title);
        $title = strtr($title, self::get_table());
        $title = strtolower($title);
        $title = preg_replace(self::get_pattern(), '-', $title);
        $title = preg_replace('/\-+/', '-', $title);
        $title = trim($title, '-');

        return $title ?: '';
    }

    public static function sanitize_file_name($filename) {

        $info = pathinfo($filename);
        $name = urldecode($info['filename'] ?? $filename);
        $ext  = isset($info['extension']) ? '.' . $info['extension'] : '';

        return self::sanitize($name) . $ext;

    }
}

/**
 * These filters are applied intentionally to ensure consistent transliteration
 * of product slugs and filenames.
 *
 * IMPORTANT:
 * This file is loaded only when the Transliteration module is enabled,
 * therefore the filters do NOT affect WordPress globally unless the module
 * is explicitly activated by the user.
 */
add_filter('sanitize_title',     ['SMTTOOL_Translit_Engine', 'sanitize'], 9, 3);
add_filter('sanitize_file_name', ['SMTTOOL_Translit_Engine', 'sanitize_file_name'], 9, 1);