=== eRechnungsAmpel for WooCommerce ===
Contributors: erechnungsampel
Tags: xrechnung, zugferd, e-rechnung, woocommerce, en16931
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create XRechnung 3.0 XML from WooCommerce orders, validate XRechnung & ZUGFeRD with the official KoSIT validator, and render readable PDFs.

== Description ==

**eRechnungsAmpel for WooCommerce** connects your WordPress and WooCommerce store to the official KoSIT validator via the [eRechnungsAmpel](https://erechnungsampel.de) API.

In Germany, B2B businesses must be able to receive structured electronic invoices (EN 16931: XRechnung or ZUGFeRD/Factur-X) under § 14 UStG, and issuing obligations phase in from January 1, 2027 (§ 27 Abs. 38 UStG). This plugin helps WooCommerce store owners and accountants generate, validate, and read German e-invoices directly inside WordPress.

= Key Features =

* **XRechnung 3.0.2 CII XML from WooCommerce Orders (HPOS Compatible):** Generate EN 16931 XRechnung 3.0 XML invoices from any WooCommerce order, including multiple VAT rates (19 %, 7 %, 0 %), shipping charges, fees, discounts, and optional small-business VAT exemption (§ 19 UStG).
* **Mandatory Official KoSIT Validation:** Every generated XRechnung XML is verified with the official KoSIT validator before being marked valid, attached to customer emails, or offered in My Account. Invoices that fail KoSIT rules (`Red`) are never delivered as valid — instead, each violated rule (`BR-*` / `BR-DE-*`) is shown directly inside the order with a link to its fix guide.
* **E-Invoice Validator & Readable PDF Renderer in WP Admin:** Upload any incoming or outgoing XRechnung XML (UBL/CII) or ZUGFeRD/Factur-X PDF — including files produced by other WooCommerce invoicing plugins or suppliers — to inspect the traffic-light result (`Green`, `Yellow`, `Red`), parsed invoice summary, rule violations, and download a formatted human-readable PDF.
* **Traffic-Light Status Column & Bulk Actions:** View KoSIT validation status (`Green`, `Yellow`, `Red`) directly in the WooCommerce Orders table (both High-Performance Order Storage / HPOS and legacy post storage) and validate up to 20 orders in one run via Bulk Actions.
* **B2B & B2G Ready (Block & Classic Checkout, Opt-in):** Optionally capture Buyer Reference / Leitweg-ID (`BT-10`) and Buyer VAT ID (`BT-48`) on both WooCommerce Block Checkout and Classic Checkout, or edit them directly on the order screen. Automatically reads common VAT ID meta fields when present.
* **Free API access.** No credit card is required. Free includes 15 credits per month and 1 active API key for accounts created on or after 1 January 2027 at 00:00 UTC. For earlier accounts these limits apply from 1 February 2027 at 00:00 UTC. Starter (500 credits/month, 5 keys) and Pro (3,000 credits/month, 20 keys) are unchanged.
* **Privacy & Strict Opt-In:** No data is transmitted upon plugin activation. External API requests only occur when an administrator enters an API key and triggers a check/generation or explicitly enables automatic validation.

= Format Validation Only =

This plugin validates the technical EN 16931 / XRechnung / ZUGFeRD format using the official KoSIT validator. It does not provide tax or legal advice, and eRechnungsAmpel does not archive invoices. Tax rates, VAT exemptions, and statutory archiving (GoBD) remain the responsibility of your business and your tax advisor.

== External Services ==

This plugin connects only to the **eRechnungsAmpel API** at `https://api.erechnungsampel.de` to test your API key, validate e-invoices with the official KoSIT validator, and render human-readable PDFs. It does not follow HTTP redirects.

* **Service provider:** eRechnungsAmpel (`https://erechnungsampel.de`)
* **When data is sent:** Only after an administrator enters an API key in the plugin settings and explicitly clicks *Test Connection*, *Validate with KoSIT*, *Download Readable PDF*, *Generate & Validate XRechnung*, or explicitly enables the opt-in *Generate and validate XRechnung automatically when an order is marked Completed* setting. Zero telemetry or background tracking is sent on activation or page loads.
* **Endpoints and data transmitted:**
  * `GET /v1/account` — Sends only the configured Bearer API key to verify credentials and retrieve plan name, remaining credit balance, and credit tariffs (no personal data, 0 credits consumed).
  * `POST /v1/validate` — Sends the raw XRechnung XML or ZUGFeRD/Factur-X PDF bytes (which contain invoice seller, buyer, line items, and payment details) to run official KoSIT validation and return a structured JSON report.
  * `POST /v1/visualize` — Sends the raw XRechnung XML or ZUGFeRD/Factur-X PDF bytes to render a human-readable PDF (`rechnung.pdf`).
* **Data handling & retention:** Invoice files sent to `api.erechnungsampel.de` are processed on servers in Frankfurt (Germany), are never written to application logs, and are deleted within 30 minutes.
* **Terms of Service:** [https://erechnungsampel.de/agb](https://erechnungsampel.de/agb)
* **Privacy Policy:** [https://erechnungsampel.de/datenschutz](https://erechnungsampel.de/datenschutz)

== Installation ==

1. Install and activate WooCommerce 8.5 or later.
2. Install and activate **eRechnungsAmpel for WooCommerce** through the WordPress Plugins screen, or upload the `erechnungsampel-for-woocommerce` folder to `/wp-content/plugins/` and activate it.
3. Open **WooCommerce → eRechnungsAmpel → Settings**.
4. [Create an API key](https://erechnungsampel.de/dashboard/keys) in your eRechnungsAmpel account. Paste it into the **API Key** field and click **Test Connection** to see your plan and remaining credits.
5. Fill in your mandatory EN 16931 / XRechnung 3.0 seller details (company name, street, postcode, city, country, VAT ID or tax number, contact name/phone/email, electronic address, and IBAN if accepting SEPA transfers) and save your settings.
6. Open any WooCommerce order and click **Generate & Validate XRechnung**, or upload an existing XRechnung/ZUGFeRD file under **Validate & PDF**.

== Frequently Asked Questions ==

= Do I need an eRechnungsAmpel account? =

Yes. Official KoSIT validation (`POST /v1/validate`) and readable PDF rendering (`POST /v1/visualize`) use the eRechnungsAmpel API. [Create an API key](https://erechnungsampel.de/dashboard/keys) with a Free account. Connection checks (`GET /v1/account`) consume 0 credits.

= Which Free limits apply to my store? =

The date you created your eRechnungsAmpel account determines your limits. The plugin installation date has no effect.

* Accounts created on or after 1 January 2027 at 00:00 UTC include 15 credits per month and 1 active API key.
* Earlier accounts keep 50 credits per month and 2 active API keys until 1 February 2027 at 00:00 UTC. From then on they also include 15 credits per month and 1 active API key.

= Is this plugin compatible with WooCommerce High-Performance Order Storage (HPOS)? =

Yes. The plugin explicitly declares HPOS (`custom_order_tables`) compatibility and uses WooCommerce CRUD methods (`wc_get_order()`, `$order->get_meta()`, `$order->update_meta_data()`) exclusively.

= Can I validate invoices created by other WooCommerce plugins (e.g., Germanized or PDF Invoices)? =

Yes. Under **WooCommerce → eRechnungsAmpel → Validate & PDF**, you can upload any XRechnung XML or ZUGFeRD/Factur-X PDF generated by another plugin or received from a supplier to run an official KoSIT check and render a readable PDF.

= Are generated XRechnung XML files publicly accessible? =

No. Generated XML files are saved in a protected directory (`wp-content/uploads/erechnungsampel/`) guarded by `.htaccess`, `web.config`, and `index.php`. Downloads are served exclusively through nonce-verified endpoints checking WooCommerce admin capabilities or logged-in order ownership.

= Does eRechnungsAmpel store or archive my invoices? =

No. On `api.erechnungsampel.de`, uploaded invoice bytes are processed in Frankfurt and deleted within 30 minutes, with no invoice content written to logs. Statutory archiving under GoBD remains handled by your accounting system.

== Screenshots ==

1. Validate any XRechnung XML or ZUGFeRD/Factur-X PDF with the official KoSIT validator and inspect traffic-light status, invoice summary, and rule explanations.
2. Settings screen with live API connection check (`GET /v1/account`), EN 16931 seller profile, and opt-in WooCommerce automation.
3. WooCommerce Order Meta Box (HPOS compatible) displaying KoSIT validation status, Buyer Reference / Leitweg-ID field, and XML / readable PDF downloads.
4. WooCommerce Orders list featuring the E-Invoice Traffic-Light (`Green` / `Yellow` / `Red`) column.

== Changelog ==

= 1.0.2 =
* Restricted account checks, invoice validation and PDF rendering to the official HTTPS API. Redirects are disabled. Previous API URL settings are ignored and removed without changing your key or seller details.
* Declared WooCommerce as a required plugin and added a notice for stores where WooCommerce 8.5 or later is unavailable.
* Updated the English and German setup screens and documentation for the January and February 2027 Free plan changes.
* Made setup steps expandable on small screens and cleared outdated connection results when you edit the API key.

= 1.0.1 =
* Updated onboarding and documentation for eRechnungsAmpel API access starting on the Free plan (50 checks/month, up to 2 active keys), Starter (500 credits/month), and Pro (3,000 credits/month).
* Redesigned admin header with official eRechnungsAmpel branding, live plan/credit status pill, 3-step setup progress bar, and drag-and-drop invoice upload dropzone.
* Added WooCommerce Checkout Block (`cart_checkout_blocks`) compatibility and registered optional Buyer Reference / Leitweg-ID (`BT-10`) and VAT ID (`BT-48`) fields via `woocommerce_register_additional_checkout_field()`.
* Added Orders Bulk Action (**Generate & Validate XRechnung (KoSIT)**) for HPOS and legacy order lists (up to 20 orders per batch, skipping already valid orders).
* Added pre-API buyer billing address check (`BT-44`, `BT-52`, `BT-53`, `BT-55`) so digital orders missing address data do not consume a validation credit.
* Normalized whitespace/case in Seller and Buyer VAT IDs to prevent `BR-CO-9` validation errors, and added helpful balance guidance on `402 insufficient_credits`.
* Added automated WordPress.org SVN deployment workflow (`10up/action-wordpress-plugin-deploy`) for tagged releases.

= 1.0.0 =
* Initial release.
* Added EN 16931 / XRechnung 3.0.2 CII XML generation for WooCommerce orders with mandatory official KoSIT validation.
* Added WP Admin E-Invoice Validator and Readable PDF renderer for XRechnung (UBL/CII) and ZUGFeRD/Factur-X files.
* Added full WooCommerce HPOS (`custom_order_tables`) support, Orders list traffic-light column, optional classic checkout B2B/B2G fields, optional email attachments, and optional My Account XML downloads.
* Added complete formal German (`de_DE` and `de_DE_formal`) translations.

== Upgrade Notice ==

= 1.0.2 =
Requires WooCommerce 8.5 or later. API requests now use only the official HTTPS endpoint. Saved keys and seller details are retained.

= 1.0.1 =
Adds Free plan API onboarding, branded admin header with 3-step setup guide, WooCommerce Block Checkout B2B/B2G fields, Orders Bulk Actions, and pre-API buyer address validation.

= 1.0.0 =
Initial release of eRechnungsAmpel for WooCommerce.
