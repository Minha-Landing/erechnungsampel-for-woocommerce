# eRechnungsAmpel for WooCommerce

WordPress & WooCommerce plugin for German EN 16931 e-invoices (**XRechnung 3.0.2** and **ZUGFeRD / Factur-X**) backed by the official **KoSIT validator** via [eRechnungsAmpel](https://erechnungsampel.de).

## Features

- **Included from the Free Plan:** Create a free API key (50 validation credits/month, up to 2 active keys) in your [eRechnungsAmpel Dashboard](https://erechnungsampel.de/dashboard/keys) — no subscription or credit card required to get started. Starter (500 credits/month) and Pro (3,000 credits/month) scale up as needed.
- **WooCommerce Order → XRechnung 3.0.2 CII XML + KoSIT Validation (HPOS & Block Checkout native):** Generate EN 16931 XRechnung XML from any WooCommerce order (standard/reduced/mixed VAT rates, gross or net store pricing, 0 € bonus items, shipping charges, coupons/discounts, § 19 UStG small-business exemption, B2B/B2G Leitweg-ID & USt-IdNr. on both Block Checkout and Classic Checkout) and verify it live against the official KoSIT validator before delivery.
- **Orders Bulk Action & Pre-Validation Guard:** Select multiple orders in WooCommerce → Orders and run *eRechnungsAmpel: Generate & Validate XRechnung* (up to 20 orders per batch, skipping already verified orders). Missing buyer billing address fields are caught before calling the API so credits are never wasted.
- **Fail-Loud Guarantee:** An invoice rejected by KoSIT (`red`) is never marked valid, never attached to customer emails, and never offered in My Account. All violated rules (`BR-*` / `BR-DE-*`) are shown with fix guide links.
- **WP Admin Validator & Readable PDF Renderer:** Drag-and-drop any XRechnung XML or ZUGFeRD/Factur-X PDF in WP Admin (`WooCommerce → eRechnungsAmpel`, or `Tools → eRechnungsAmpel` standalone) to check compliance and download a formatted human-readable PDF.
- **Privacy & Opt-In:** Zero data leaves WordPress until an admin enters an API key and runs a check or enables opt-in automation. Files sent to `api.erechnungsampel.de` are processed in Frankfurt and deleted within 30 minutes.

## Development, Tests & Automated Release

- PHP >= 8.1, WordPress >= 6.4, WooCommerce >= 8.5 (HPOS and Cart/Checkout Blocks compatible).
- Run unit tests: `composer test` (or `php tests/run-tests.php`).
- Run WordPress.org Plugin Check (PCP): `wp plugin check erechnungsampel-for-woocommerce`.
- Build release ZIP respecting `.distignore`: `bash scripts/build-zip.sh`.
- **Automated WordPress.org SVN & GitHub Releases:** Pushing a matching version tag (e.g. `v1.0.1`) runs `.github/workflows/deploy-wporg.yml` to verify version numbers, lint PHP, run tests, publish the GitHub Release ZIP, and deploy to WordPress.org SVN automatically once `WPORG_USERNAME` and `WPORG_PASSWORD` repository secrets are configured.

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
