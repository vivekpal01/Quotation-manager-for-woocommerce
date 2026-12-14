Quotation Manager for WooCommerce
Version: 1.0.0
License: GPL-2.0-or-later

OVERVIEW
Create quotation records from published WooCommerce products and generate customer-facing PDF quotations. The plugin includes a frontend quotation form, product search, quotation storage, an admin quotation list, and a bundled PDF engine.

REQUIREMENTS
- WordPress 6.2 or later (recommended)
- WooCommerce 8.0 or later
- PHP 7.4 or later
- A store configured for India (IN). This first release uses Indian state and PIN-code fields and an 18% GST calculation model. It is not yet a universal multi-country tax engine.

INSTALLATION
1. Download the ZIP release from GitHub.
2. In WordPress, open Plugins > Add New Plugin > Upload Plugin.
3. Select the downloaded ZIP and choose Install Now.
4. Activate Quotation Manager for WooCommerce.
5. Open WooCommerce > Settings (Quotation Manager's Settings submenu) and enter your business name, address, tax ID, phone, email, and shipping charges.
6. Create a WordPress page and add this shortcode:

   [quotation_form]

7. Publish the page. Visitors can search published products, add quantities, enter customer details, and generate a quotation PDF.

FEATURES
- Frontend form available through [quotation_form].
- Product lookup by product name or SKU.
- Supports simple and other purchasable non-variable products; variable, grouped, and external products are excluded.
- Saves quotation details in a dedicated WordPress database table.
- Customer PDF download through a token-protected link.
- Internal PDF download restricted to WooCommerce managers.
- Business identity and standard/express shipping charges are configurable in plugin settings.
- PDF dependency (Dompdf) is bundled; no Composer command is required on the production WordPress site.

IMPORTANT TAX NOTE
The current calculation model is designed for Indian GST workflows and assumes 18% GST. It splits CGST/SGST for Maharashtra destination addresses and uses IGST for other Indian states. Review the tax logic with a qualified tax professional before using generated quotations for actual transactions. WooCommerce product tax classes and arbitrary tax rates are not yet fully mapped into this quotation calculation.

DATA AND PRIVACY
Quotation records are stored in the WordPress database. Customer PDF links use a random token. Internal PDFs require a user with WooCommerce management capability. Deactivating the plugin does not delete quotation records. Back up the database before uninstalling or modifying the plugin.

TROUBLESHOOTING
- If product search returns no results, confirm WooCommerce is active and the products are published and purchasable.
- If PDF generation fails, reinstall the complete ZIP release; do not upload only the main PHP file.
- If the shortcode is displayed as plain text, ensure it was added in a shortcode-capable block or page-builder shortcode widget.

THIRD-PARTY SOFTWARE
PDF generation uses Dompdf, distributed in the vendor directory with its own license and notices. See vendor/dompdf/dompdf/LICENSE.LGPL and vendor/dompdf/dompdf/LICENSE.MIT where included, along with the bundled package notices.
