<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_AI_Search_Admin {

    public static function render_page(): void {
        $config   = SMTTOOL_AI_Search_Module::get_config();
        $stats    = SMTTOOL_AI_Search_Embeddings::get_stats();

        // Build attribute list for the editor dropdown
        $attr_options = self::get_editable_attributes();

        // Full mapping JSON for the read-only display
        $mapping     = $config['mapping'] ?? [];
        $mapping_json = $mapping
            ? wp_json_encode( $mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE )
            : '';

        // Synonyms from mapping.synonyms
        $synonyms_text = implode( "\n", $mapping['synonyms'] ?? [] );
        $stop_words_lines = $mapping['stop_words'] ?? [
            'і, й, та, а',
            'але, або, чи',
            'для, на, у, в, з, із, зі, до, по',
            'the, a, an',
            'and, or, for, to, in, on, at, of, with',
        ];
        $stop_words_text = implode( "\n", $stop_words_lines );
        $segment_lines = [];
        foreach ( (array) ( $mapping['segment_exclusions'] ?? [] ) as $attr => $segment ) {
            if ( ! is_array( $segment ) || empty( $segment['terms'] ) ) {
                continue;
            }
            $terms    = implode( ', ', array_map( 'strval', (array) $segment['terms'] ) );
            $triggers = implode( ', ', array_map( 'strval', (array) ( $segment['triggers'] ?? [] ) ) );
            $segment_lines[] = (string) $attr . ' => ' . $terms . ( $triggers !== '' ? ' | ' . $triggers : '' );
        }
        $segment_exclusions_text = implode( "\n", $segment_lines );
        $implicit_segments = (array) ( $mapping['implicit_segments'] ?? [] );
        if ( empty( $implicit_segments ) ) {
            $implicit_segments[] = [
                'attribute' => 'pryznachennia',
                'term'      => 'Для чоловіків',
                'markers'   => [ 'борода', 'вуса', 'барбер' ],
            ];
        }
        ?>
        <div class="smt-module-wrap smt-ai-search-admin">

            <!-- HEADER -->
            <div class="smt-card smt-module-header">
                    <p class="smt-card-desc">
                        <?php esc_html_e( 'Natural language product search powered by OpenAI. Converts user intent into WooCommerce filters automatically.', 'smt-toolkit' ); ?>
                    </p>
            </div>

            <!-- TWO-COLUMN LAYOUT -->
            <div class="smt-settings-layout">

                <!-- SIDEBAR NAV -->
                <nav class="smt-settings-nav smt-card">
                    <ul>
                        <li><a href="#" data-tab="general" class="active"><?php esc_html_e( 'General', 'smt-toolkit' ); ?></a></li>
                        <li><a href="#" data-tab="mapping"><?php esc_html_e( 'Mapping', 'smt-toolkit' ); ?></a></li>
                        <li><a href="#" data-tab="semantic"><?php esc_html_e( 'Semantic Search', 'smt-toolkit' ); ?></a></li>
                        <li><a href="#" data-tab="tester"><?php esc_html_e( 'Query Tester', 'smt-toolkit' ); ?></a></li>
                    </ul>
                </nav>

                <!-- CONTENT AREA -->
                <div class="smt-settings-content">

                    <!-- ================================================ -->
                    <!-- TAB: GENERAL                                       -->
                    <!-- ================================================ -->
                    <div class="smt-settings-tab active smt-card" data-tab="general">
                        <h3 class="smt-card-title"><?php esc_html_e( 'General Settings', 'smt-toolkit' ); ?></h3>

                        <div class="smt-toggle-row">
                            <div class="smt-toggle-text">
                                <span class="smt-toggle-title"><?php esc_html_e( 'Enable AI Search', 'smt-toolkit' ); ?></span>
                                <span class="smt-toggle-hint"><?php esc_html_e( 'Activate the REST endpoint and frontend widget.', 'smt-toolkit' ); ?></span>
                            </div>
                            <label class="smt-switch">
                                <input type="checkbox" id="smt-ais-enabled" <?php checked( ! empty( $config['search_enabled'] ) ); ?>>
                                <span class="smt-switch-ui"></span>
                            </label>
                        </div>

                        <div class="smt-toggle-row">
                            <div class="smt-toggle-text">
                                <span class="smt-toggle-title"><?php esc_html_e( 'Enable Fallback Search', 'smt-toolkit' ); ?></span>
                                <span class="smt-toggle-hint"><?php esc_html_e( 'If structured query returns nothing, run a text/semantic fallback.', 'smt-toolkit' ); ?></span>
                            </div>
                            <label class="smt-switch">
                                <input type="checkbox" id="smt-ais-fallback" <?php checked( ! empty( $config['fallback_enabled'] ) ); ?>>
                                <span class="smt-switch-ui"></span>
                            </label>
                        </div>

                        <div class="smt-toggle-row">
                            <div class="smt-toggle-text">
                                <span class="smt-toggle-title"><?php esc_html_e( 'Disable frontend styles', 'smt-toolkit' ); ?></span>
                                <span class="smt-toggle-hint"><?php esc_html_e( 'Do not enqueue the module CSS on the frontend. Use when the theme handles its own styling.', 'smt-toolkit' ); ?></span>
                            </div>
                            <label class="smt-switch">
                                <input type="checkbox" id="smt-ais-disable-styles" <?php checked( ! empty( $config['disable_frontend_styles'] ) ); ?>>
                                <span class="smt-switch-ui"></span>
                            </label>
                        </div>

                        <?php
                        // Never embed the full key into HTML. Show a masked
                        // placeholder reflecting whether a key is stored, and
                        // require the admin to RE-ENTER on every change.
                        $stored_key = (string) ( $config['openai_api_key'] ?? '' );
                        $masked     = '' !== $stored_key
                            ? ( substr( $stored_key, 0, 3 ) . '…' . substr( $stored_key, -4 ) )
                            : '';
                        ?>
                        <div class="smt-field smt-field-inline">
                            <label for="smt-ais-api-key">
                                <?php esc_html_e( 'OpenAI API Key', 'smt-toolkit' ); ?>
                                <span class="description"><?php esc_html_e( 'Used for intent parsing (gpt-4o-mini). Required.', 'smt-toolkit' ); ?></span>
                            </label>
                            <div class="smt-ais-api-key-wrap">
                                <input type="password" id="smt-ais-api-key"
                                       value=""
                                       placeholder="<?php echo $masked ? esc_attr( sprintf( /* translators: %s: masked key. */ __( 'Stored: %s — leave blank to keep', 'smt-toolkit' ), $masked ) ) : 'sk-...'; ?>"
                                       autocomplete="off"
                                       class="regular-text"
                                       data-has-stored="<?php echo $masked ? '1' : '0'; ?>"
                                       aria-describedby="smt-ais-key-help">
                                <button type="button" class="button" id="smt-ais-reveal-key"
                                        aria-pressed="false"
                                        title="<?php esc_attr_e( 'Show/hide', 'smt-toolkit' ); ?>">👁</button>
                            </div>
                            <p id="smt-ais-key-help" class="description"><?php esc_html_e( 'Empty input keeps the existing key. Type a new value to rotate.', 'smt-toolkit' ); ?></p>
                        </div>

                        <div class="smt-field smt-field-inline">
                            <label for="smt-ais-limit">
                                <?php esc_html_e( 'Max Results', 'smt-toolkit' ); ?>
                                <span class="description"><?php esc_html_e( 'Maximum products returned per search.', 'smt-toolkit' ); ?></span>
                            </label>
                            <input type="number" id="smt-ais-limit"
                                   value="<?php echo esc_attr( $config['results_limit'] ?? 20 ); ?>"
                                   min="1" max="100" class="small-text">
                        </div>

                        <div class="smt-field smt-field-inline">
                            <label for="smt-ais-cache-ttl">
                                <?php esc_html_e( 'Cache TTL (seconds)', 'smt-toolkit' ); ?>
                                <span class="description"><?php esc_html_e( '604800 = 7 days. 0 disables cache.', 'smt-toolkit' ); ?></span>
                            </label>
                            <input type="number" id="smt-ais-cache-ttl"
                                   value="<?php echo esc_attr( $config['cache_ttl'] ?? 604800 ); ?>"
                                   min="0" step="3600" class="small-text">
                        </div>

                        <div class="smt-field smt-field-inline">
                            <label for="smt-ais-global-limit">
                                <?php esc_html_e( 'Global API limit (per hour)', 'smt-toolkit' ); ?>
                                <span class="description"><?php esc_html_e( 'Max uncached AI calls/hour across all visitors. 0 = unlimited.', 'smt-toolkit' ); ?></span>
                            </label>
                            <input type="number" id="smt-ais-global-limit"
                                   value="<?php echo esc_attr( $config['global_hourly_limit'] ?? 200 ); ?>"
                                   min="0" step="10" class="small-text">
                        </div>

                        <div class="smt-ais-shortcode-box">
                            <span class="smt-ais-shortcode-label"><?php esc_html_e( 'Shortcode:', 'smt-toolkit' ); ?></span>
                            <code class="smt-ais-shortcode">[smttool_ai_search]</code>
                            <span class="smt-ais-shortcode-hint"><?php esc_html_e( 'Place the search widget anywhere on your site.', 'smt-toolkit' ); ?></span>
                        </div>

                        <div class="smt-actions">
                            <button type="button" class="button button-primary smt-wl-save-btn" id="smt-ais-save">
                                <span class="smt-save-text"><?php esc_html_e( 'Save Settings', 'smt-toolkit' ); ?></span>
                                <span class="smt-save-spinner" style="display:none;"></span>
                            </button>
                            <span class="smt-ais-save-msg" style="display:none; margin-left:12px; color:#1e9f4d; font-weight:600;"></span>
                        </div>
                    </div><!-- [general] -->

                    <!-- ================================================ -->
                    <!-- TAB: MAPPING                                       -->
                    <!-- ================================================ -->
                    <div class="smt-settings-tab smt-card" data-tab="mapping">
                        <h3 class="smt-card-title"><?php esc_html_e( 'Search Mapping', 'smt-toolkit' ); ?></h3>

                        <!-- ─── Area 1: Full mapping read-only ─────────── -->
                        <div class="smt-ais-mapping-section">
                            <h4><?php esc_html_e( 'Current Mapping (read-only)', 'smt-toolkit' ); ?></h4>
                            <p class="description"><?php esc_html_e( 'Complete stored mapping including attribute aliases, synonyms, problem/product_type rules. Edit via the sections below.', 'smt-toolkit' ); ?></p>
                            <textarea id="smt-ais-mapping-readonly"
                                      class="smt-ais-mapping-editor"
                                      rows="10"
                                      readonly
                                      spellcheck="false"><?php echo esc_textarea( $mapping_json ?: '{}' ); ?></textarea>
                        </div>

                        <hr style="margin:24px 0;">

                        <!-- ─── Area 2: Attribute alias editor ─────────── -->
                        <div class="smt-ais-mapping-section">
                            <h4><?php esc_html_e( 'Attribute Aliases', 'smt-toolkit' ); ?></h4>
                            <p class="description">
                                <?php esc_html_e( 'Map Cyrillic / misspelled / shorthand user inputs to the canonical attribute value stored in WooCommerce. Each alias is matched case-insensitively.', 'smt-toolkit' ); ?><br>
                                <?php esc_html_e( 'Example: attribute "brand", term "barex" - aliases: барекс, bareks, barex professional.', 'smt-toolkit' ); ?>
                            </p>

                            <div class="smt-field" style="margin-top:14px;">
                                <label for="smt-ais-attr-select"><strong><?php esc_html_e( 'Select attribute', 'smt-toolkit' ); ?></strong></label>
                                <select id="smt-ais-attr-select" style="margin-left:10px;min-width:220px;">
                                    <option value="">- <?php esc_html_e( 'choose', 'smt-toolkit' ); ?> -</option>
                                    <?php foreach ( $attr_options as $opt ) : ?>
                                        <option value="<?php echo esc_attr( $opt['value'] ); ?>">
                                            <?php echo esc_html( $opt['label'] ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div id="smt-ais-attr-editor" style="display:none;margin-top:18px;">
                                <div id="smt-ais-attr-loading" style="display:none; color:#888; padding:8px 0;">
                                    <?php esc_html_e( 'Loading terms...', 'smt-toolkit' ); ?>
                                </div>
                                <div id="smt-ais-attr-table-wrap">
                                    <table class="smt-ais-alias-table widefat striped" style="display:none;">
                                        <thead>
                                            <tr>
                                                <th style="width:35%"><?php esc_html_e( 'Attribute value', 'smt-toolkit' ); ?></th>
                                                <th><?php esc_html_e( 'Aliases (comma-separated) - empty = not saved', 'smt-toolkit' ); ?></th>
                                            </tr>
                                        </thead>
                                        <tbody id="smt-ais-attr-tbody"></tbody>
                                    </table>
                                </div>
                                <div class="smt-actions" style="margin-top:12px;">
                                    <button type="button" class="button button-primary" id="smt-ais-save-attr">
                                        <span class="smt-save-text"><?php esc_html_e( 'Save attribute aliases', 'smt-toolkit' ); ?></span>
                                        <span class="smt-save-spinner" style="display:none;"></span>
                                    </button>
                                    <span class="smt-ais-save-msg-attr" style="display:none;margin-left:12px;font-weight:600;"></span>
                                </div>
                            </div>
                        </div>

                        <hr style="margin:24px 0;">

                        <!-- ─── Area 3: Synonyms & terms/tags ──────────── -->
                        <div class="smt-ais-mapping-section">
                            <h4><?php esc_html_e( 'Synonyms & Unit/Separator Rules', 'smt-toolkit' ); ?></h4>
                            <p class="description">
                                <?php esc_html_e( 'One group per line. Applied to the raw query before AI parsing and fallback search.', 'smt-toolkit' ); ?><br>
                                <strong><?php esc_html_e( 'canonical => alias1, alias2, ...', 'smt-toolkit' ); ?></strong>
                                - <?php esc_html_e( 'replaces aliases with canonical in the query.', 'smt-toolkit' ); ?><br>
                                <strong><?php esc_html_e( 'term1, term2, term3', 'smt-toolkit' ); ?></strong>
                                - <?php esc_html_e( 'all are equivalent; other terms are replaced with the first.', 'smt-toolkit' ); ?>
                            </p>
                            <p class="description" style="margin-top:6px;">
                                <?php esc_html_e( 'Examples:', 'smt-toolkit' ); ?><br>
                                <code>мл => милилитр, мілілітр, ml, mililitr</code><br>
                                <code>nook => нук, nük, nook professional</code><br>
                                <code>. , / , - , ' '</code> &nbsp;<?php esc_html_e( '(treat all as the same separator -> "1/1" and "1.1" normalise to "1.")', 'smt-toolkit' ); ?>
                            </p>
                            <textarea id="smt-ais-synonyms"
                                      class="smt-ais-mapping-editor"
                                      rows="10"
                                      spellcheck="false"
                                      placeholder="мл => милилитр, мілілітр, ml<?php echo "\n"; ?>nook => нук<?php echo "\n"; ?>. , / , -"><?php echo esc_textarea( $synonyms_text ); ?></textarea>
                            <div class="smt-actions" style="margin-top:12px;">
                                <button type="button" class="button button-primary" id="smt-ais-save-synonyms">
                                    <span class="smt-save-text"><?php esc_html_e( 'Save synonyms', 'smt-toolkit' ); ?></span>
                                    <span class="smt-save-spinner" style="display:none;"></span>
                                </button>
                                <span class="smt-ais-save-msg-syn" style="display:none;margin-left:12px;font-weight:600;"></span>
                            </div>
                        </div>

                        <hr style="margin:24px 0;">

                        <div class="smt-ais-mapping-section">
                            <h4><?php esc_html_e( 'Stop Words', 'smt-toolkit' ); ?></h4>
                            <p class="description">
                                <?php esc_html_e( 'Use one group per line and separate words with commas. These words are ignored when counting meaningful words for AI search activation.', 'smt-toolkit' ); ?><br>
                                <?php esc_html_e( 'Short queries can still use local search, but OpenAI parsing starts only from the configured number of meaningful words.', 'smt-toolkit' ); ?>
                            </p>
                            <textarea id="smt-ais-stop-words"
                                      class="smt-ais-mapping-editor"
                                      rows="10"
                                      spellcheck="false"
                                      placeholder="і, та, в, бо&#10;и, или, если&#10;and, but, or"><?php echo esc_textarea( $stop_words_text ); ?></textarea>
                            <div class="smt-actions" style="margin-top:12px;">
                                <button type="button" class="button button-primary" id="smt-ais-save-stop-words">
                                    <span class="smt-save-text"><?php esc_html_e( 'Save stop words', 'smt-toolkit' ); ?></span>
                                    <span class="smt-save-spinner" style="display:none;"></span>
                                </button>
                                <span class="smt-ais-save-msg-stop" style="display:none;margin-left:12px;font-weight:600;"></span>
                            </div>
                        </div>

                        <hr style="margin:24px 0;">

                        <div class="smt-ais-mapping-section">
                            <h4><?php esc_html_e( 'Default Segment Exclusions', 'smt-toolkit' ); ?></h4>
                            <p class="description">
                                <?php esc_html_e( 'Hide marked segments from general results unless the query explicitly requests them. Use one attribute per line.', 'smt-toolkit' ); ?><br>
                                <strong><?php esc_html_e( 'attribute => excluded term 1, excluded term 2 | default trigger 1, default trigger 2', 'smt-toolkit' ); ?></strong><br>
                                <?php esc_html_e( 'Triggers describe the unmarked default and are removed from keyword search. The trigger section after | is optional.', 'smt-toolkit' ); ?>
                            </p>
                            <textarea id="smt-ais-segment-exclusions"
                                      class="smt-ais-mapping-editor"
                                      rows="7"
                                      spellcheck="false"
                                      placeholder="pryznachennia => Для чоловіків, Для дітей | жіночий, жіноча, для жінок"><?php echo esc_textarea( $segment_exclusions_text ); ?></textarea>
                            <h4 style="margin-top:24px;"><?php esc_html_e( 'Implicit Segments', 'smt-toolkit' ); ?></h4>
                            <p class="description">
                                <?php esc_html_e( 'Markers add the selected segment but remain in the keyword query. Example: "beard balm" keeps "beard" and also adds the segment for men.', 'smt-toolkit' ); ?>
                            </p>
                            <table class="widefat striped smt-ais-implicit-table" style="margin-top:12px;">
                                <thead>
                                    <tr>
                                        <th style="width:25%;"><?php esc_html_e( 'Attribute', 'smt-toolkit' ); ?></th>
                                        <th style="width:25%;"><?php esc_html_e( 'Segment term', 'smt-toolkit' ); ?></th>
                                        <th><?php esc_html_e( 'Markers (comma-separated)', 'smt-toolkit' ); ?></th>
                                        <th style="width:44px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="smt-ais-implicit-tbody">
                                    <?php foreach ( $implicit_segments as $implicit ) : ?>
                                        <tr>
                                            <td>
                                                <select class="widefat smt-ais-implicit-attribute">
                                                    <option value=""><?php esc_html_e( 'Choose attribute', 'smt-toolkit' ); ?></option>
                                                    <?php foreach ( $attr_options as $opt ) : ?>
                                                        <option value="<?php echo esc_attr( $opt['value'] ); ?>" <?php selected( $implicit['attribute'] ?? '', $opt['value'] ); ?>>
                                                            <?php echo esc_html( $opt['label'] ); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td><input type="text" class="widefat smt-ais-implicit-term" value="<?php echo esc_attr( $implicit['term'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'For men', 'smt-toolkit' ); ?>"></td>
                                            <td><input type="text" class="widefat smt-ais-implicit-markers" value="<?php echo esc_attr( implode( ', ', (array) ( $implicit['markers'] ?? [] ) ) ); ?>" placeholder="<?php esc_attr_e( 'beard, moustache, barber', 'smt-toolkit' ); ?>"></td>
                                            <td><button type="button" class="button smt-ais-remove-implicit" aria-label="<?php esc_attr_e( 'Remove row', 'smt-toolkit' ); ?>">&times;</button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <button type="button" class="button" id="smt-ais-add-implicit" style="margin-top:10px;"><?php esc_html_e( 'Add implicit segment', 'smt-toolkit' ); ?></button>
                            <div class="smt-actions" style="margin-top:18px;">
                                <button type="button" class="button button-primary" id="smt-ais-save-segments">
                                    <span class="smt-save-text"><?php esc_html_e( 'Save segment settings', 'smt-toolkit' ); ?></span>
                                    <span class="smt-save-spinner" style="display:none;"></span>
                                </button>
                                <span class="smt-ais-save-msg-segments" style="display:none;margin-left:12px;font-weight:600;"></span>
                            </div>
                        </div>
                    </div><!-- [mapping] -->

                    <!-- ================================================ -->
                    <!-- TAB: SEMANTIC SEARCH                              -->
                    <!-- ================================================ -->
                    <div class="smt-settings-tab smt-card" data-tab="semantic">
                        <h3 class="smt-card-title"><?php esc_html_e( 'Semantic Search (Embeddings)', 'smt-toolkit' ); ?></h3>
                        <p class="description" style="margin-bottom:16px;">
                            <?php esc_html_e( 'Phase 2 feature. Index product descriptions as OpenAI vectors for deeper semantic fallback. Requires extra API usage (~$0.0001/product).', 'smt-toolkit' ); ?>
                        </p>

                        <div class="smt-toggle-row">
                            <div class="smt-toggle-text">
                                <span class="smt-toggle-title"><?php esc_html_e( 'Enable Embeddings', 'smt-toolkit' ); ?></span>
                                <span class="smt-toggle-hint">
                                    <?php esc_html_e( 'Products are indexed in background once per day at 23:00 site time. Only runs if products were updated that day.', 'smt-toolkit' ); ?>
                                </span>
                            </div>
                            <label class="smt-switch">
                                <input type="checkbox" id="smt-ais-embeddings" <?php checked( ! empty( $config['embeddings_enabled'] ) ); ?>>
                                <span class="smt-switch-ui"></span>
                            </label>
                        </div>

                        <div class="smt-ais-index-stats" style="margin-top:18px;">
                            <div class="smt-ais-stat-item">
                                <span class="smt-ais-stat-value"><?php echo esc_html( $stats['indexed'] ); ?></span>
                                <span class="smt-ais-stat-label"><?php esc_html_e( 'Indexed', 'smt-toolkit' ); ?></span>
                            </div>
                            <div class="smt-ais-stat-sep">/</div>
                            <div class="smt-ais-stat-item">
                                <span class="smt-ais-stat-value"><?php echo esc_html( $stats['total'] ); ?></span>
                                <span class="smt-ais-stat-label"><?php esc_html_e( 'Total products', 'smt-toolkit' ); ?></span>
                            </div>
                            <?php if ( $stats['indexed'] > 0 && $stats['total'] > 0 ) :
                                $pct = round( ( $stats['indexed'] / $stats['total'] ) * 100 );
                            ?>
                            <div class="smt-ais-stat-progress">
                                <div class="smt-ais-progress-bar">
                                    <div class="smt-ais-progress-fill" style="width:<?php echo esc_attr( $pct ); ?>%"></div>
                                </div>
                                <span class="smt-ais-progress-label"><?php echo esc_html( $pct ); ?>%</span>
                            </div>
                            <?php endif; ?>
                        </div>

                        <?php if ( ! empty( $stats['reindexing'] ) ) : ?>
                        <p class="description" style="margin-top:10px;color:#d63638;">
                            <?php esc_html_e( ' Re-indexing in progress - batches of 20 products every ~30 seconds.', 'smt-toolkit' ); ?>
                        </p>
                        <?php elseif ( $stats['next_run'] ) : ?>
                        <p class="description" style="margin-top:10px;">
                            <?php /* translators: %s: next scheduled cron run datetime */ printf( esc_html__( 'Next scheduled index run: %s', 'smt-toolkit' ), '<strong>' . esc_html( $stats['next_run'] ) . '</strong>' ); ?>
                        </p>
                        <?php endif; ?>

                        <div class="smt-actions">
                            <button type="button" class="button" id="smt-ais-reindex">
                                <span class="smt-save-text"><?php esc_html_e( 'Re-index All Now', 'smt-toolkit' ); ?></span>
                                <span class="smt-save-spinner" style="display:none;"></span>
                            </button>
                            <span class="smt-ais-reindex-msg" style="display:none;margin-left:12px;font-weight:600;"></span>
                        </div>
                    </div><!-- [semantic] -->

                    <!-- ================================================ -->
                    <!-- TAB: QUERY TESTER                                 -->
                    <!-- ================================================ -->
                    <div class="smt-settings-tab smt-card" data-tab="tester">
                        <h3 class="smt-card-title"><?php esc_html_e( 'Query Tester', 'smt-toolkit' ); ?></h3>
                        <p class="description" style="margin-bottom:16px;">
                            <?php esc_html_e( 'Test how the AI parses a query and how many products it finds. Synonym normalization is applied first, as in real searches. API key required.', 'smt-toolkit' ); ?>
                        </p>

                        <div class="smt-ais-tester-row">
                            <input type="text" id="smt-ais-test-input"
                                   placeholder="<?php esc_attr_e( 'e.g. Барекс шампунь 250 мл', 'smt-toolkit' ); ?>"
                                   class="regular-text">
                            <button type="button" class="button button-primary" id="smt-ais-test-btn">
                                <span class="smt-save-text"><?php esc_html_e( 'Test', 'smt-toolkit' ); ?></span>
                                <span class="smt-save-spinner" style="display:none;"></span>
                            </button>
                        </div>

                        <div id="smt-ais-test-result" style="display:none;margin-top:16px;">
                            <div id="smt-ais-test-normalized" style="margin-bottom:8px;"></div>
                            <div class="smt-ais-test-parsed">
                                <strong><?php esc_html_e( 'Parsed intent:', 'smt-toolkit' ); ?></strong>
                                <pre id="smt-ais-test-json" class="smt-ais-json-preview"></pre>
                            </div>
                            <div class="smt-ais-test-count">
                                <strong><?php esc_html_e( 'Products found:', 'smt-toolkit' ); ?></strong>
                                <span id="smt-ais-test-product-count"></span>
                            </div>
                            <div id="smt-ais-test-products" class="smt-ais-test-product-list"></div>
                        </div>
                        <div id="smt-ais-test-error" style="display:none;" class="smt-ais-error-box"></div>
                    </div><!-- [tester] -->

                </div><!-- .smt-settings-content -->
            </div><!-- .smt-settings-layout -->

        </div><!-- .smt-ai-search-admin -->
        <?php
    }

    /* ------------------------------------------------------------------ */

    /**
     * Return attributes available in the alias editor:
     *   - All WooCommerce product attributes (pa_*)
     *   - WooBrand plugin taxonomies if active
     */
    private static function get_editable_attributes(): array {
        $options = [];

        $wc_attrs = wc_get_attribute_taxonomies();
        if ( is_array( $wc_attrs ) ) {
            foreach ( $wc_attrs as $attr ) {
                $options[] = [
                    'value' => $attr->attribute_name,
                    'label' => $attr->attribute_label . ' (pa_' . $attr->attribute_name . ')',
                ];
            }
        }

        // WooBrand / Perfect WooCommerce Brands
        foreach ( [ 'product_brand', 'pwb-brand' ] as $tax ) {
            if ( taxonomy_exists( $tax ) ) {
                $tax_obj = get_taxonomy( $tax );
                $label   = $tax_obj ? ( $tax_obj->labels->singular_name ?? 'Brand' ) : 'Brand';
                $options[] = [
                    'value' => $tax,
                    'label' => $label . ' (' . $tax . ') - WooBrand',
                ];
            }
        }

        return $options;
    }
}
