<<<<<<< HEAD
# Quotation Manager for WooCommerce

A WordPress plugin that lets a WooCommerce store collect quotation requests, save quotation records, and generate customer and internal PDF documents.

## Features

- Frontend quotation form using `[quotation_form]`.
- Product search by product name or SKU.
- Customer, billing, and shipping detail collection.
- Quotation records stored in a dedicated WordPress database table.
- Customer PDF download using a token-protected link.
- Internal PDF download restricted to WooCommerce managers.
- Configurable business details and standard/express shipping amounts.
- Bundled Dompdf dependency; Composer is not required on the WordPress server.

## Requirements

- WordPress 6.2 or later (recommended)
- WooCommerce 8.0 or later
- PHP 7.4 or later

## Installation

1. Download the installable ZIP from the **Assets** section of the latest [GitHub Release](../../releases/latest).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**.
3. Upload `quotation-manager-for-woocommerce.zip`, install it, and activate it.
4. Open the plugin settings under **WooCommerce → Settings** and enter your business details and shipping amounts.
5. Create a WordPress page and add the shortcode:

   ```text
   [quotation_form]
   ```

6. Publish the page.

## Current tax and product limitations

This release is designed around an Indian store workflow. It requires Indian state and six-digit PIN/postcode fields and calculates GST using a fixed 18% model. It splits CGST/SGST for Maharashtra destinations and uses IGST for other Indian states. It does **not** yet map arbitrary WooCommerce tax classes or rates, and it is not a universal multi-country tax engine. Variable, grouped, and external products are excluded from quotation selection. Review the tax logic with a qualified tax professional before using quotations for actual transactions.

## Build a release

The repository includes a GitHub Actions workflow at `.github/workflows/build-release.yml`.

1. Push the repository contents to GitHub.
2. Create and publish a GitHub Release with a tag such as `v1.0.0`.
3. The workflow packages the contents of `plugin/` into a WordPress-installable ZIP and attaches it to that release.

The ZIP is named `quotation-manager-for-woocommerce.zip` and contains a top-level plugin folder, as expected by WordPress.

## Data and privacy

Quotation records are stored in the WordPress database. Customer PDF links use a random token. Internal PDFs require a user with WooCommerce management capability. Deactivating the plugin does not delete quotation records. Back up the database before uninstalling or modifying the plugin.

## Third-party software

PDF generation uses Dompdf, included under `plugin/vendor/`. Dompdf and its dependencies retain their respective licenses and notices in the bundled vendor directory. The project license is GPL-2.0-or-later; see [LICENSE](LICENSE).

## Contributing

Bug reports and pull requests are welcome. Please include WordPress, WooCommerce, and PHP versions when reporting a problem.
=======
# quotation-manager-for-woocommerce
>>>>>>> 65020a73fd2232aa6516c21ae3eee9306075a3fb
