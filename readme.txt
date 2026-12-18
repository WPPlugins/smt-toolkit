=== SMT Toolkit for WooCommerce ===
Contributors: limchik
Donate link: https://ko-fi.com/J3J41RU9NJ
Tags: woocommerce, wishlist, rewards, ai-search, abandon-cart
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 1.8.2
Requires PHP: 8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Modular WooCommerce toolkit: AI search, cart recovery, wishlist, loyalty rewards, role-based pricing, discounts, AJAX archive and more.

== Description ==

SMT Toolkit for WooCommerce provides independent modules for store management, pricing, checkout, customer engagement and integrations. Enable only the modules your store needs.

Available modules include scheduled discounts and promotions, role-based pricing, rewards, wishlist, AJAX catalog navigation, cart recovery, newsletters, social integrations, product imports, store configuration, AI product search, and an optional CRM connection.

Product Feeds publishes a static YML catalog for price comparison services. Enable publishing to create a public file with selected product details and UAH prices. The module checks for changes hourly and builds the file in background batches. See MODULES.txt for setup and filtering options.

Monopay and LiqPay provide hosted payment pages, verified bank notifications, payment status checks, manager-confirmed full or partial refunds, bank receipts, and closing or blocking outdated unpaid payment attempts. Refunds start only after a manager confirms the action. Unknown outcomes block duplicate requests.

Monopay receipts are downloaded as PDF; LiqPay sends receipts only to the signed-in manager's profile email, never to the customer. LiqPay's documented receipt API does not return a PDF or download URL. Closing a LiqPay checkout form blocks access on the site, while an already opened bank page may remain payable until expiry. Existing payments from other gateway plugins are not migrated.

Configure payment keys in WooCommerce > Settings > Payments after enabling the module. Finish outstanding old-gateway payments before switching. Detailed module features, migration instructions and operational limits are included in MODULES.txt.

Optional external services and their data use are documented in the External Services section. AI Search uses a store-configured OpenAI key. CRM endpoints require authentication and a dedicated service role with narrowly scoped read/write permissions. Period-wide payment reconciliation belongs in the CRM.

The plugin includes Ukrainian translations. WooCommerce-dependent modules require WooCommerce to be active.

== Frequently Asked Questions ==

= Is this plugin free? =
Yes. All features are fully available without restrictions. If you find it useful and want to support further development, you can do so via the donation link.

= Can I disable unused modules? =
Yes. Each module can be enabled or disabled independently.

= Does it work only with WooCommerce? =
Currently optimized for WooCommerce stores, but the architecture allows future expansion.

= Is it safe to run imports automatically? =
Yes. Imports use batch processing, logging, and safety checks.

= Where can I find Google API setup instructions? =
Official Google Drive API documentation is available at:
https://developers.google.com/drive/api/guides/enable-drive-api

= Do I need cron to use this plugin? =
WordPress cron is used for automated imports, scheduled discounts, queued newsletter and abandoned-cart emails, social token/background publishing tasks, rewards maintenance and AI indexing. Manual operations and modules without scheduled work continue to function without an external system cron; WordPress's normal WP-Cron is sufficient unless you intentionally disable it.

= Does Role-Based Pricing work with variable products? =
Yes. Role-based prices apply to both simple and variable products. Per-product manual overrides are also supported on the product edit screen.

= Does AI Search require an OpenAI subscription? =
Yes. You need an OpenAI API key. The module can use OpenAI chat completions to parse natural-language customer search queries into structured filters. If semantic search is enabled, it also uses the embeddings endpoint to build and refresh a local vector index from product data.

= How are abandoned cart and loyalty notifications sent? =
Both modules use the shared SMT Mailer. Email branding (logo, From, footer) is sourced from the Newsletter module when configured, otherwise from your site defaults. Sending is rate-limited per module.

= Do wishlist and rewards work for guests? =
Wishlist: guest lists are kept in a cookie and merge into the user account on login. Rewards: points are tied to the user account, so customers need to sign in to earn or use them as payment.

== Screenshots ==

1. Modules management screen
2. Google Drive Importer profiles
3. Import progress and logs
4. Discount profiles and rules
5. Transliteration tools

== External Services ==

= Monopay / LiqPay (optional) =

When enabled and configured, Monopay sends the order reference, amount, currency, payment description and callback/return URLs to api.monobank.ua. The customer pays on the bank-hosted page. LiqPay sends equivalent signed checkout data to www.liqpay.ua and uses its server API for status checks. Merchant credentials authenticate server requests; private credentials are never included in checkout forms or logs. No card details are collected by SMT Toolkit. Requests occur when starting a payment, receiving a notification or checking status manually/by cron.

Documentation: https://api.monobank.ua/docs/acquiring.html and https://www.liqpay.ua/doc/api/information/status_payment
Provider terms/privacy: https://monobank.ua/terms and https://www.liqpay.ua/uk/information/user

This plugin connects to external services to provide its functionality.

= Google Drive API =

The Google Drive Importer module connects to the Google Drive API to allow users to import files and images from their own Google Drive accounts into WooCommerce.

What data is sent:
- Google Drive file IDs
- Google Drive folder IDs
- API key supplied by the site owner

When data is sent:
- When an administrator starts an import manually
- When an administrator-configured scheduled import runs

Why data is sent:
- To retrieve selected files and images from the user's Google Drive account

Service provider:
- Google LLC

Terms of Service:
https://policies.google.com/terms

Privacy Policy:
https://policies.google.com/privacy

= OpenAI API =

The AI Search module connects to the OpenAI API to parse natural-language search queries and, when enabled, build a semantic embeddings index from your product catalog.

What data is sent:
- Customer search queries typed into the AI Search widget, used for intent parsing
- Product titles, short descriptions, brand and taxonomy terms, used for embeddings indexing (no customer account data)
- API key supplied by the site owner

When data is sent:
- When a visitor submits an uncached search query that is long enough to use AI parsing
- During an index build or rebuild, manually triggered by an administrator or by an admin-configured cron task
- Short/local-only searches and cached searches may be handled without an OpenAI request

Why data is sent:
- To convert natural-language search text into structured WooCommerce filters
- To compute vector embeddings used for semantic matching

Service provider:
- OpenAI, L.L.C.

Terms of Service:
https://openai.com/policies/terms-of-use

Privacy Policy:
https://openai.com/policies/privacy-policy

= Nova Poshta API (optional) =

The Store Settings module can connect to the Nova Poshta API to provide city autocomplete and a warehouse/parcel-locker picker during Classic checkout.

What data is sent:
- Nova Poshta API key supplied by the site owner
- City search text entered by the visitor
- Selected settlement reference when loading warehouses

When data is sent:
- Only when the Nova Poshta picker is enabled and a visitor searches for a city or loads warehouses

Why data is sent:
- To find Nova Poshta settlements, branches and parcel lockers

Service provider:
- Nova Poshta LLC

API License Agreement:
https://static.novaposhta.ua/sitecard/misc/doc/API_license_agreement.pdf

Privacy Policy:
https://static.novaposhta.ua/sitecard/misc/doc/Privacy_policy.pdf

= Social Login Providers (optional) =

The Social module can optionally connect to Google and Facebook for one-click login. These connections only run when an administrator has configured the corresponding OAuth credentials and a user clicks the login button.

What data is sent:
- OAuth token round-trips initiated by the visitor's click

When data is sent:
- Only on explicit user action (clicking a social-login button)

Why data is sent:
- To authenticate the user via the chosen provider

Service providers:
- Google LLC: https://policies.google.com/terms / https://policies.google.com/privacy
- Meta Platforms, Inc. (Facebook): https://www.facebook.com/legal/terms / https://www.facebook.com/privacy/policy/

= Social Publishing, Instagram Feed and Sharing Links (optional) =

The Social module can publish newly created posts or products to configured social accounts, retrieve an Instagram Business feed, and create visitor-initiated sharing/contact links. Nothing is sent unless the relevant feature and provider are configured; sharing and contact links send data only after the visitor clicks them.

What data is sent:
- Site owner credentials or access tokens for enabled publishing/feed providers
- Published post or product title, permalink and generated sharing message
- Instagram Business account ID when retrieving feed items
- The current page URL, sharing text or configured contact identifier when a visitor clicks a sharing/contact link

When data is sent:
- After a post or product is first published and automatic publishing is enabled
- When an enabled Instagram feed is loaded or its cache is refreshed
- When a visitor explicitly clicks a social sharing or contact link

Why data is sent:
- To publish content, retrieve configured Instagram media, or open the selected third-party sharing/contact service

Service providers:
- Meta Platforms, Inc. (Facebook, Instagram, Threads and Messenger): https://www.facebook.com/legal/terms / https://www.facebook.com/privacy/policy/
- X Corp.: https://x.com/en/tos / https://x.com/en/privacy
- LinkedIn Corporation: https://www.linkedin.com/legal/user-agreement / https://www.linkedin.com/legal/privacy-policy
- Tumblr, Inc.: https://www.tumblr.com/policy/en/terms-of-service / https://www.tumblr.com/privacy
- Mastodon: the service provider, terms and privacy policy depend on the instance URL configured by the site owner
- Telegram Messenger Inc.: https://telegram.org/tos / https://telegram.org/privacy
- Viber Media S.a r.l.: https://www.viber.com/en/terms/ / https://www.viber.com/en/terms/viber-privacy-policy/
- WhatsApp LLC: https://www.whatsapp.com/legal/terms-of-service / https://www.whatsapp.com/legal/privacy-policy

= Google and Meta Analytics Scripts (optional) =

The Store Settings module can load Google Analytics/Google Ads and Meta Pixel scripts after interaction when a site owner enables delayed analytics and supplies the corresponding IDs.

What data is sent:
- Configured measurement, advertising or pixel ID
- Page, browser, device, cookie and interaction data collected by the enabled provider's script according to that provider's configuration and policies

When data is sent:
- Only when the site owner enables the corresponding analytics integration and the delayed script is loaded in a visitor's browser

Why data is sent:
- To provide analytics, advertising measurement and configured conversion tracking

Service providers:
- Google LLC: https://policies.google.com/terms / https://policies.google.com/privacy
- Meta Platforms, Inc.: https://www.facebook.com/legal/terms / https://www.facebook.com/privacy/policy/

== Changelog ==

= 1.8.2 =
* Refresh all five holidays with matching cursors. Christmas switches from Silk Ribbon to Pearl & Gold on December 26 by default. Both styles can also be selected manually.
* Update REST route registration, CSV imports, rollback journal parsing and image MIME checks for PHP 8.2 through 8.6.1.
* Load module translations after WordPress initializes.
* Tested locally on PHP 8.2.37, 8.3.38, 8.4.29, 8.5.14, 8.6.0 and 8.6.1.

= 1.8.1 =
* Use products.xml for YML feeds to improve compatibility with hosts that block .yml files. Automatically migrate existing feeds and update the copy and download links.

= 1.8.0 =
* Publish a shared YML product feed for Oberemo, Hotline, E-Katalog and Price.ua with hourly change checks, variation names, URL validation and GTIN checks.
* Toggle discount and promo profiles directly in their tables and disable expired profiles automatically.
* Batch CRM updates and discount cleanup to reduce database writes and repeated cache purges.
* Apply the subscriber filter consistently when counting and queuing newsletter recipients.

= 1.7.4 =
* Add independent Shop controls to noindex out-of-stock products and exclude them from XML sitemaps, with Rank Math and native WordPress support.
* Refresh the Rank Math product sitemap after stock changes. Backorders and available variations retain their existing indexing settings.
* Preserve unrelated Store Configuration settings during partial saves, protect concurrent updates, and respect product visibility in Quick View.

= 1.7.3 =
* Restart discount recalculation from the beginning of the catalog when the module is re-enabled.
* Stop recurring rewards and AI indexing jobs when their modules are disabled and restore them on reactivation according to the saved settings.
* Address Plugin Check findings in CRM and discount queries and clarify Google Drive image import errors.

= 1.7.2 =
* Preserve shared product photos during Google Drive imports and retry a CSV when a required image fails. Reuse folder lookups and avoid clearing the store-wide product cache when a profile is busy.
* Apply overnight discounts in the store's time zone and evaluate price and stock conditions in the saved AND/OR order for both storefront prices and CRM exports.
* Batch CRM promotion lookups. On the local 100-product test, the first export of a promotion's SKU list used 13 database queries, down from 310.
* Avoid duplicate mini-cart refreshes on classic cart updates and reduce database writes when scanning abandoned carts.
* Retry birthday rewards after a temporary account lock and prevent duplicate credits for the same year.
* Resume large semantic searches from the last product ID and reuse rankings after stock-only changes.
* Tested locally with WordPress 7.2 RC3, WooCommerce 11.3.1 and PHP 8.4.20.

See changelog.txt in the plugin package for releases before 1.7.2.

== Upgrade Notice ==

= 1.8.2 =
Improves PHP compatibility through 8.6.1 and refreshes seasonal decorations. Existing dates are preserved. Replace the complete plugin and clear page caches.

= 1.8.1 =
If you use Product Feeds, replace products.yml with products.xml in each aggregator. The YML format remains unchanged.

= 1.8.0 =
Product Feeds is optional and publishing is off by default. Keep WP-Cron running for scheduled discounts, profile expiration and feed updates.

= 1.7.4 =
Two optional out-of-stock SEO controls are available under Store Configuration > Shop. Both are off by default.

= 1.7.3 =
Fixes background job scheduling for discounts, rewards and AI search, and addresses Plugin Check findings.

= 1.7.2 =
Fixes overnight discounts, shared import photos and missed birthday rewards. Scheduled image imports recheck their CSV once after the update.

= 1.7.1 =
Protects active payments during CRM edits and improves partial refunds, search, CSV import reporting and rollback downloads. Leave Checkout on the classic WooCommerce flow for the existing checkout integrations.

= 1.7.0 =
Resolves Plugin Check false positives for CRM pricing and refund error messages without changing order calculations or refund behavior.

= 1.6.12 =
Fixes products missing from SKU and title searches due to segment exclusions. Search results refresh automatically; no catalog reindexing is required.

= 1.6.11 =
Fixes false payment completion with points and sends LiqPay receipts to managers. Review previously affected orders against bank records. For shared variation photos, update the CRM client and rerun image synchronization. Replace the complete plugin package.

= 1.6.10 =
Improves CRM order synchronization, points accounting and newsletter recovery. Replace the complete plugin package; existing settings and history are retained.

= 1.6.9 =
Adds optional holiday decorations, disabled by default. Configure date windows under Store Configuration > Customization and clear page caches. Deploy the complete plugin directory; four standalone JS files have been replaced by PHP-embedded scripts.

= 1.6.8 =
Improves payment, rewards and mail-queue reliability. Replace the complete plugin directory, back up the database, and clear caches. Includes a rewards-ledger schema update. Theme and CSV .htaccess protection are unchanged.

= 1.6.5 =
Compact bank operations in the order sidebar, with separate receipt and refund sections. Payment processing is unchanged.

= 1.6.4 =
Improves payment-message escaping and Plugin Check compliance. Full module documentation is included in MODULES.txt. Payment and CRM behavior remain unchanged.

= 1.6.3 =
Adds Monopay and LiqPay, manager-confirmed refunds, receipts and unpaid-attempt closure. Finish old-gateway payments before switching; pending payments are not migrated. Test on staging. LiqPay closure does not immediately revoke an opened bank page.

= 1.6.2 =
Adds product catalog reconciliation support. Update the complete plugin and CRM gateway together. This release does not change products, prices or stock.

= 1.6.1 =
Adds read-only customer export for CRM. Update the complete plugin and CRM gateway together. No automatic imports, user-role reassignment or store-data migration.

= 1.6.0 =
Adds an opt-in CRM Integration module. After upgrading the earlier development connector, explicitly enable CRM Integration in Modules; the API is disabled by default. No store data is migrated or deleted.

= 1.5.3 =
Prevents checkout address errors when country fields are hidden and adds an option to suppress misleading “Free!” amounts for zero-cost flat rate delivery in emails.

= 1.5.2 =
Fixes empty Nova Poshta warehouse lists caused by duplicate settlement records for the same city and area.

= 1.5.1 =
WordPress 7.1 compatibility and audit release. Hardens social integrations, keeps AI Search working without mbstring, expands rewards account guidance and updates external-service disclosures.

= 1.4.4 =
AI Search now prioritizes available products, and product promo conditions show their required quantity or amount.

= 1.4.2 =
Code-quality release: clears all Plugin Check / WPCS findings and sets Requires at least to 6.9. No functional changes - safe drop-in upgrade.

= 1.4.1 =
AI Search tuning release. Shorter searches are handled more conservatively by local/semantic search, low-result AI matches are supplemented with fallback results, and the OpenAI API disclosure has been updated.

= 1.4.0 =
Promo engine update: conditions are AND-combined (a product must match every condition), with a shared quantity-or-amount threshold and AND/OR reward logic. Schema migrates automatically on first load. Review existing multi-condition promos - matching changed to an intersection.

= 1.3.8 =
Promo display and cache-correctness release. Improves cart/checkout promo notices, hardens reward AJAX validation, adds theme placement support for product promo blocks, and clears public promotion-page cache after discount or promo edits.

= 1.3.7 =
Stability and safety release. Adds stale-safe locks for newsletter queues, GDI manual imports, AI embedding batches and token refresh, plus REST rate limiting for rewards point redemption.

= 1.3.5 =
Facebook Post Share now expects a real Page Access Token and does not attempt fallback token resolution or refresh. Other supported social refresh flows remain active.

= 1.3.4 =
Fixes a token-refresh stalemate that could lock retries out for 45 days, restores checkout tracking via template_redirect, drops the deprecated Facebook link param, delays Threads publish 60s, and moves LinkedIn Post Share to /rest/posts. Upgrade strongly recommended.

= 1.3.3 =
Social token maintenance update. Adds 45-day refresh checks for providers that support refresh tokens and keeps Mastodon/OAuth1 providers stable without forced rotation.

= 1.3.2 =
Fixes add-to-cart from single product pages and Quick View after the AJAX Archive CSRF guard was added.

= 1.3.1 =
Packaging fix: includes the missing Nova Poshta checkout helper class required by Store Settings checkout helpers.

= 1.3.0 =
Security & stability release. Hardens GDI, AJAX add-to-cart, Nova Poshta limits, social AJAX, wishlist escaping, SVG sanitiser and newsletter queue. Fixes a points double-credit edge case and adds locks against read-modify-write races. Major caching/perf wins. Upgrade strongly recommended.

= 1.2.0 =
Six new modules: AI Search, Wishlist, Rewards, Abandon Cart, Newsletter and Social. Refund-aware rewards accrual, sidebar refresh after AJAX filtering, smoother grid transitions and many fixes. Upgrade recommended.

= 1.1.0 =
New Role-Based Pricing module. Internal data layer and caching rewritten for better performance. Several bug fixes - upgrade recommended.

= 1.0.0 =
Initial release.
