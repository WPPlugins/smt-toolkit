CRM Integration — SMT Toolkit 1.6.10

This optional connection-only module uses the standard **SMT Toolkit → Modules** card,
icon, status and switch. Its module tab explains service-account setup; synchronization directions and field
mapping are configured in CRM Truffle. It is disabled by default, including upgrades
from the earlier development connector.

## Enable access

1. Install/update the complete SMT Toolkit plugin and activate WooCommerce.
2. Enable **CRM Integration** in the Modules overview.
3. Open the CRM Integration tab. The module automatically creates and maintains
   the **CRM Service Account** role (`smttool_crm_service`) with only `read`,
   `smttool_crm_read` and `smttool_crm_write`. The write capability is limited to the
   dedicated product and order synchronization endpoints, not the general WooCommerce API or admin editor.
   Use **Create service user** to open the native WordPress user
   form and select this role. Do not use Administrator or Shop Manager. Existing
   users are never automatically reassigned and administrator permissions are not changed.
4. Create a WordPress Application Password for that user. Configure the username
   and application password in the CRM gateway's private server configuration.
   The module tab links to the service-user list; open the user profile to manage
   Application Passwords. Do not put credentials into a URL, plugin files, source control or browser scripts.
5. Check the connection from CRM. Enable Discount Engine if discount membership
   export is required. There is no automatic creation of users or broad privileges.

Authentication: https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/

## Current read-only API

- `GET /wp-json/smt-crm/v1/health`
- `GET /wp-json/smt-crm/v1/discount-memberships?after=0`
- `GET /wp-json/smt-crm/v1/customers?after=0`
- `GET /wp-json/smt-crm/v1/products?after=0`
- `GET /wp-json/smt-crm/v1/orders`
- `GET /wp-json/smt-crm/v1/promotions`

All require authentication and `smttool_crm_read`. Use HTTPS. Responses are marked
`no-store, private`. The module itself makes no outgoing requests and does not
collect telemetry. An explicitly configured gateway requests the exported data.

Membership export reads the existing `_smttool_discount_active_profile` product or
variation marker and SKU, plus the profile title and dates. It does not recalculate
rules or change products, stock, prices, orders, rewards or customers. Pages contain
at most 100 records. They are a live preview, not a transactional full-site snapshot.
Missing SKU/profile values must be reviewed, not silently matched to another item.

Promotion export includes the configured conditions and rewards when the Discounts
module is enabled. Profiles and rules are read on each poll. Product and reward SKU
lists are cached per profile for up to one day, keyed by its live configuration and
the catalog revision. Changes to product membership, SKU, price, stock status,
categories or attributes invalidate the catalog revision. The health response
reports module availability.

## Product exchange

`GET /wp-json/smt-crm/v1/product/{id}` returns a product snapshot and content revision.
`POST` to the same route requires both read and write capabilities, expected revision,
current SKU and a bounded field patch. Only SKU, name, descriptions, attributes,
regular/sale price, configured role prices, explicit mapped metadata, brand
and the complete stock tuple can be changed. The gateway additionally
enforces the saved direction, mapping and settings revision for each request. Unknown
fields, arbitrary metadata, creation, publishing and deletion are not exposed.

Writes use WooCommerce CRUD after locking and rereading the product. Stale snapshots
return 409; a retry whose mapped values already match does not save again. Attributes
use technical taxonomy names (for example `pa_color`); local attributes use their names.
Global attribute IDs are resolved on the site, not reused as CRM row IDs. Variation
values retain their slugs. See `docs/INTEGRATIONS.md` in the CRM repository
for mapping pairs and `docs/OPERATIONS.md` for deployment procedures.

`POST /products/read` returns bounded batches of current product snapshots.
Snapshots include ordered image URLs for import into CRM; image writes are not exposed.

## Order synchronization

`POST /orders/sync` requires the dedicated write capability. CRM document identity
prevents duplicate creation after a lost response. Existing orders share the payment
lock; saves are transactional and a failed write does not confirm completion.
Shipping stays on the website and is excluded from the goods-total comparison.
When goods totals differ, validated SKU lines replace the goods, fees and coupons.
Orders with redeemed points reject total rewrites to preserve the points debit.
Cancelled/refunded orders require manual review. Completing fulfillment is not bank
confirmation: a later verified bank payment records the payment without repeating
fulfillment hooks. Retry an unconfirmed operation with the same CRM document identity.

Customer pages scan at most 100 user IDs in ascending order and export only users
whose sole role is customer. A filtered page can be empty with hasMore=true; always
advance using nextAfter. Only name, account email, billing phone and loyalty values
are exported. Passwords, arbitrary metadata and privileged accounts are excluded.
Loyalty comes from the existing Discount User Levels / Rewards Points engines;
their normal derived-level cache may refresh. The endpoint never changes orders,
customer profile fields or the rewards ledger. Disabled modules return null, not 0.
Zero balance does not imply that a customer is not a rewards member.

Product identity pages return ID, SKU and name for products and variations in
publish/private/draft/pending/future status. Trash and auto-drafts are excluded.
Blank SKUs are retained for diagnostics, never silently matched. Pages contain
at most 100 items in ID order. This is a live paginated preview, not a transactionally
consistent snapshot; do not use it alone to authorize stock writes or deletions.

## Disable / remove

Turn off **CRM Integration**. Subsequent requests will no longer register these API
routes; permissions also check the module switch. Users, credentials, product data
and the other modules are not deleted or changed. Re-enable the switch to restore
the connection. Revoke the WordPress Application Password separately if access is
being permanently retired. Uninstalling the plugin removes the plugin-owned role,
but never deletes service users or their credentials.

Upgrading replaces the former unconditional connector with this opt-in module.
The obsolete `includes/class-smt-crm-export.php` is no longer used; official plugin
ZIP replacement removes it. If deploying manually by SFTP, remove that obsolete
file after verifying the new module files are present.
