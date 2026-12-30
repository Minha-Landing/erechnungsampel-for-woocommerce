# eRechnungsAmpel for WooCommerce

WordPress & WooCommerce plugin for German EN 16931 e-invoices (**XRechnung 3.0.2** and **ZUGFeRD / Factur-X**) backed by the official **KoSIT validator** via [eRechnungsAmpel](https://erechnungsampel.de).

## Features

- **Free API access.** [Create an API key](https://erechnungsampel.de/dashboard/keys) without a credit card. Free includes 15 credits per month and 1 active API key for accounts created on or after 1 January 2027 at 00:00 UTC. Earlier accounts keep 50 credits per month and 2 active API keys until 1 February 2027 at 00:00 UTC, when the same 15-credit and 1-key limits apply. Starter (500 credits/month, 5 keys) and Pro (3,000 credits/month, 20 keys) are unchanged.
- **WooCommerce Order → XRechnung 3.0.2 CII XML + KoSIT Validation (HPOS & Block Checkout native):** Generate EN 16931 XRechnung XML from any WooCommerce order (standard/reduced/mixed VAT rates, gross or net store pricing, 0 € bonus items, shipping charges, coupons/discounts, § 19 UStG small-business exemption, B2B/B2G Leitweg-ID & USt-IdNr. on both Block Checkout and Classic Checkout) and verify it live against the official KoSIT validator before delivery.
- **Orders Bulk Action & Pre-Validation Guard:** Select multiple orders in WooCommerce → Orders and run *eRechnungsAmpel: Generate & Validate XRechnung* (up to 20 orders per batch, skipping already verified orders). Missing buyer billing address fields are caught before calling the API so credits are never wasted.
- **Fail-Loud Guarantee:** An invoice rejected by KoSIT (`red`) is never marked valid, never attached to customer emails, and never offered in My Account. All violated rules (`BR-*` / `BR-DE-*`) are shown with fix guide links.
- **WP Admin Validator & Readable PDF Renderer:** Drag and drop an XRechnung XML or ZUGFeRD/Factur-X PDF under `WooCommerce → eRechnungsAmpel → Validate & PDF` to check the format and download a readable PDF.
- **Privacy & Opt-In:** Zero data leaves WordPress until an admin enters an API key and runs a check or enables opt-in automation. Files sent to `api.erechnungsampel.de` are processed in Frankfurt and deleted within 30 minutes.

## Setup and upgrades

Activate WooCommerce 8.5 or later, then activate this plugin. Open **WooCommerce → eRechnungsAmpel → Settings**, enter the API key, click **Test Connection** and save your settings. The connection test reads your account balance and costs 0 credits.

Version 1.0.2 uses only `https://api.erechnungsampel.de` and follows no redirects. The plugin ignores any previously saved API URL immediately and removes it on the next WordPress admin request. It keeps the saved key and seller settings.

## Development, Tests & Automated Release

- PHP >= 8.1, WordPress >= 6.4, WooCommerce >= 8.5 (HPOS and Cart/Checkout Blocks compatible).
- Run unit tests: `composer test` (or `php tests/run-tests.php`).
- Run WordPress.org Plugin Check (PCP): `wp plugin check erechnungsampel-for-woocommerce`.
- Build release ZIP respecting `.distignore`: `bash scripts/build-zip.sh`.
- **Automated WordPress.org SVN & GitHub Releases:** Pushing a matching version tag (e.g. `v1.0.2`) runs `.github/workflows/deploy-wporg.yml` to verify version numbers, lint PHP, run tests and publish the GitHub Release ZIP. Deploying to the WordPress.org directory requires approval for the plugin slug and the `WPORG_USERNAME` and `WPORG_PASSWORD` repository secrets. Without those secrets the workflow skips SVN deployment.

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
