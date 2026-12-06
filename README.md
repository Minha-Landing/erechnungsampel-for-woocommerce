# eRechnungsAmpel for WooCommerce

WordPress & WooCommerce plugin for German EN 16931 e-invoices (**XRechnung 3.0.2** and **ZUGFeRD / Factur-X**) backed by the official **KoSIT validator** via [eRechnungsAmpel](https://erechnungsampel.de).

## Features

- **WooCommerce Order → XRechnung 3.0.2 CII XML + KoSIT Validation (HPOS native):** Generate EN 16931 XRechnung XML from any WooCommerce order (standard/reduced/mixed VAT rates, shipping charges, discounts, § 19 UStG small-business exemption, B2B/B2G Leitweg-ID) and verify it live against the official KoSIT validator before delivery.
- **Fail-Loud Guarantee:** An invoice rejected by KoSIT (`red`) is never marked valid, never attached to customer emails, and never offered in My Account. All violated rules (`BR-*` / `BR-DE-*`) are shown with fix guide links.
- **WP Admin Validator & Readable PDF Renderer:** Upload any XRechnung XML or ZUGFeRD/Factur-X PDF in WP Admin (`WooCommerce → eRechnungsAmpel`, or `Tools → eRechnungsAmpel` standalone) to check compliance and download a formatted human-readable PDF.
- **Privacy & Opt-In:** Zero data leaves WordPress until an admin enters an API key and runs a check or enables opt-in automation. Files sent to `api.erechnungsampel.de` are processed in Frankfurt and deleted within 30 minutes.

## Development & Tests

- PHP >= 8.1, WordPress >= 6.4, WooCommerce >= 8.5 (HPOS compatible).
- Run unit tests: `composer test` (or via Docker PHP 8.2).
- Run WordPress.org Plugin Check (PCP): `wp plugin check erechnungsampel-for-woocommerce`.
- Build release ZIP respecting `.distignore`: `bash scripts/build-zip.sh`.

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
