<?php
defined('ABSPATH') || exit;

/** Seasonal decoration: a cache-safe date check, then interaction-only assets. */
final class SMTTOOL_Store_Settings_Customization {
    private const DATES = [
        'halloween' => '10-31',
        'christmas' => '12-25',
        'easter' => '',
        'independence' => '08-24',
        'womens_day' => '03-08',
    ];

    public static function init(): void {
        add_action('wp_footer', [__CLASS__, 'loader'], 99);
        add_action('wp_ajax_smttool_holiday', [__CLASS__, 'state']);
        add_action('wp_ajax_nopriv_smttool_holiday', [__CLASS__, 'state']);
    }

    public static function holidays(): array {
        $labels = [
            'halloween' => __('Halloween', 'smt-toolkit'),
            'christmas' => __('Christmas', 'smt-toolkit'),
            'easter' => __('Easter', 'smt-toolkit'),
            'independence' => __('Ukraine Independence Day', 'smt-toolkit'),
            'womens_day' => __('International Women’s Day', 'smt-toolkit'),
        ];
        $holidays = [];
        foreach (self::DATES as $key => $date) {
            $holidays[$key] = ['label' => $labels[$key], 'date' => $date];
        }
        return $holidays;
    }

    public static function sanitize($input): array {
        $input = is_array($input) ? $input : [];
        $result = [];
        foreach (self::DATES as $key => $date) {
            $row = isset($input[$key]) && is_array($input[$key]) ? $input[$key] : [];
            $result[$key] = ['enabled' => isset($row['enabled']) && (string) (is_scalar($row['enabled']) ? $row['enabled'] : '') === '1' ? 1 : 0];
            foreach (['before' => 7, 'after' => 1] as $field => $default) {
                $value = $row[$field] ?? $default;
                $result[$key][$field] = is_scalar($value) && is_numeric($value) ? max(0, min(90, (int) $value)) : $default;
            }
            if ($key === 'christmas') {
                // Older installations have dates but no explicit style.
                $style = $row['style'] ?? 'auto';
                $result[$key]['style'] = in_array($style, ['luxury', 'fashion'], true) ? $style : 'auto';
            }
        }
        return $result;
    }

    public static function date(string $key, int $year, DateTimeZone $zone): DateTimeImmutable {
        if ($key !== 'easter') return new DateTimeImmutable($year . '-' . self::DATES[$key], $zone);
        // Julian computus, converted to Gregorian without requiring PHP's calendar extension.
        $a = $year % 4; $b = $year % 7; $c = $year % 19;
        $d = (19 * $c + 15) % 30;
        $e = (2 * $a + 4 * $b - $d + 34) % 7;
        $month = intdiv($d + $e + 114, 31);
        $day = ($d + $e + 114) % 31 + 1;
        $offset = intdiv($year, 100) - intdiv($year, 400) - 2;
        return (new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $zone))->modify('+' . $offset . ' days');
    }

    private static function window(string $key, array $row, DateTimeImmutable $date): array {
        $window = [
            'key' => $key,
            'date' => $date->format('Y-m-d'),
            'start' => $date->modify('-' . $row['before'] . ' days')->getTimestamp(),
            'end' => $date->modify('+' . ($row['after'] + 1) . ' days')->getTimestamp(),
        ];
        if ($key === 'christmas') {
            $window['mode'] = $row['style'];
            // Midnight in the store timezone, even on cached pages and in January.
            $window['switchAt'] = $date->modify('+1 day')->getTimestamp();
        }
        return $window;
    }

    public static function active(array $settings, DateTimeImmutable $now): ?array {
        $best = null; $distance = PHP_INT_MAX;
        foreach (self::sanitize($settings) as $key => $row) {
            if (!$row['enabled']) continue;
            // Adjacent years cover Christmas windows crossing New Year.
            for ($year = (int) $now->format('Y') - 1; $year <= (int) $now->format('Y') + 1; $year++) {
                $date = self::date($key, $year, $now->getTimezone());
                $window = self::window($key, $row, $date);
                $delta = abs((int) $now->setTime(0, 0)->diff($date)->format('%r%a'));
                if ($now->getTimestamp() >= $window['start'] && $now->getTimestamp() < $window['end'] && $delta < $distance) {
                    $best = $window;
                    $distance = $delta;
                }
            }
        }
        return $best;
    }

    public static function render_admin($settings, callable $switch): void {
        $settings = self::sanitize($settings);
        echo '<div class="smt-card-title"><h3>' . esc_html__('Customization', 'smt-toolkit') . '</h3></div>';
        echo '<p class="description">' . esc_html__('Enable each holiday separately. Dates use the store timezone; Easter follows the Orthodox calendar. When periods overlap, the nearest holiday wins. Assets load only after the page has loaded and the visitor scrolls or clicks.', 'smt-toolkit') . '</p>';
        echo '<p class="description">' . esc_html__('0 means the holiday itself. Set 0–90 days before and after. Clear the page cache after changing these settings. All holidays are disabled by default.', 'smt-toolkit') . '</p>';
        foreach (self::holidays() as $key => $holiday) {
            $base = 'smttool_store_settings[customization][' . $key . ']';
            $date = self::date($key, (int) current_datetime()->format('Y'), wp_timezone());
            echo '<div class="smt-card"><h4>' . esc_html($holiday['label']) . ' <small>(' . esc_html($date->format('d.m.Y')) . ')</small></h4>';
            $switch($base . '[enabled]', (bool) $settings[$key]['enabled'], __('Enable holiday decoration', 'smt-toolkit'));
            if ($key === 'christmas') {
                $styles = [
                    'auto' => __('Automatic', 'smt-toolkit'),
                    'luxury' => __('Luxury — Silk Ribbon', 'smt-toolkit'),
                    'fashion' => __('Fashion — Pearl & Gold', 'smt-toolkit'),
                ];
                echo '<p><label>' . esc_html__('Christmas style', 'smt-toolkit') . ' <select name="' . esc_attr($base . '[style]') . '">';
                foreach ($styles as $value => $label) {
                    echo '<option value="' . esc_attr($value) . '" ' . selected($settings[$key]['style'], $value, false) . '>' . esc_html($label) . '</option>';
                }
                echo '</select></label></p>';
                echo '<p class="description">' . esc_html__('Automatic shows Silk Ribbon through December 25 and Pearl & Gold from December 26 until the selected period ends. Store time applies.', 'smt-toolkit') . '</p>';
            }
            foreach (['before' => __('Days before the holiday', 'smt-toolkit'), 'after' => __('Days after the holiday', 'smt-toolkit')] as $field => $label) {
                echo '<p><label>' . esc_html($label) . ' <input type="number" class="small-text" min="0" max="90" step="1" name="' . esc_attr($base . '[' . $field . ']') . '" value="' . esc_attr($settings[$key][$field]) . '"></label></p>';
            }
            echo '</div>';
        }
    }

    public static function loader(): void {
        if (is_admin() || is_feed() || is_embed()) return;
        $settings = SMTTOOL_Data_Provider::get_store_settings();
        $enabled = array_filter(self::sanitize($settings['customization'] ?? []), static fn($row) => $row['enabled']);
        if (!$enabled) return;
        $zone = wp_timezone();
        $year = (int) current_datetime()->format('Y');
        $windows = [];
        foreach ($enabled as $key => $row) {
            for ($y = $year - 1; $y <= $year + 1; $y++) {
                $date = self::date($key, $y, $zone);
                $windows[] = self::window($key, $row, $date);
            }
        }
        $base = SMTTOOL_URL . 'includes/modules/store-settings/assets/';
        $config = [
            'windows' => $windows, 'zone' => $zone->getName(),
            'script' => $base . 'js/holiday.js?ver=' . SMTTOOL_VERSION,
            'style' => $base . 'css/holiday.css?ver=' . SMTTOOL_VERSION,
            'close' => __('Hide holiday decorations', 'smt-toolkit'),
        ];
        $script = <<<'JS'
(function (config) {
    let touched = false, done = false;
    function run() {
        if (done || !touched || document.readyState !== 'complete') return;
        done = true;
        window.removeEventListener('scroll', touch);
        document.removeEventListener('click', touch);
        const now = Math.floor(Date.now() / 1000);
        const active = config.windows.filter(w => now >= w.start && now < w.end);
        if (!active.length) return;
        // Compare calendar days in the store zone, including fixed WordPress UTC offsets.
        let best = active[0];
        if (active.length > 1) {
            const offset = /^([+-])(\d{2}):(\d{2})$/.exec(config.zone);
            let day;
            if (offset) {
                const minutes = (Number(offset[2]) * 60 + Number(offset[3])) * (offset[1] === '-' ? -1 : 1);
                day = new Date((now + minutes * 60) * 1000).toISOString().slice(0, 10);
            } else {
                const parts = new Intl.DateTimeFormat('en', { timeZone: config.zone, year: 'numeric', month: '2-digit', day: '2-digit' })
                    .formatToParts(new Date(now * 1000));
                const part = key => parts.find(p => p.type === key).value;
                day = part('year') + '-' + part('month') + '-' + part('day');
            }
            const today = Date.parse(day);
            const distance = w => Math.abs(Date.parse(w.date) - today);
            for (const w of active) if (distance(w) < distance(best)) best = w;
        }
        const sessionKey = 'smttool-holiday-hidden-' + best.key + '-' + best.date;
        try { if (sessionStorage.getItem(sessionKey)) return; } catch (_) { /* Storage may be blocked. */ }
        window.SMTTOOL_HOLIDAY = { ...best, style: config.style, close: config.close, remaining: best.end - now };
        const script = document.createElement('script');
        script.src = config.script;
        document.head.appendChild(script);
    }
    function touch() { touched = true; run(); }
    window.addEventListener('scroll', touch, { passive: true });
    document.addEventListener('click', touch, { passive: true });
    if (document.readyState !== 'complete') window.addEventListener('load', run, { once: true });
})
JS;
        wp_print_inline_script_tag($script . '(' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');', ['id' => 'smttool-holiday-loader']);
    }

    public static function state(): void {
        // No nonce: public read-only decoration data, no user data or side effects.
        nocache_headers();
        $settings = SMTTOOL_Data_Provider::get_store_settings();
        $active = self::active((array) ($settings['customization'] ?? []), current_datetime());
        if (!$active) wp_send_json_success(null);
        $base = SMTTOOL_URL . 'includes/modules/store-settings/assets/';
        $active['script'] = $base . 'js/holiday.js?ver=' . SMTTOOL_VERSION;
        $active['style'] = $base . 'css/holiday.css?ver=' . SMTTOOL_VERSION;
        $active['remaining'] = max(1, $active['end'] - time());
        $active['close'] = __('Hide holiday decorations', 'smt-toolkit');
        wp_send_json_success($active);
    }
}
