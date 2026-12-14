<?php
/**
 * Plugin Name: Quotation Manager for WooCommerce
 * Description: Create and manage customer quotations from WooCommerce products, with downloadable PDF quotations.
 * Version: 1.0.0
 * Author: Independent Developer
 * Requires PHP: 7.4
 */
if (!defined('ABSPATH')) exit;

final class QMW_Quotation_Manager {
    const VERSION = '1.0.0';
    const TABLE_SUFFIX = 'qmw_quotations';

    public static function boot() {
        register_activation_hook(__FILE__, [__CLASS__, 'activate']);
        add_action('admin_notices', [__CLASS__, 'dependency_notice']);
        add_shortcode('quotation_form', [__CLASS__, 'render_shortcode']);
        add_action('wp_ajax_qmw_search_products', [__CLASS__, 'search_products']);
        add_action('wp_ajax_nopriv_qmw_search_products', [__CLASS__, 'search_products']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('wp_ajax_qmw_prepare_quotation', [__CLASS__, 'prepare_quotation']);
        add_action('wp_ajax_nopriv_qmw_prepare_quotation', [__CLASS__, 'prepare_quotation']);
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_action('admin_post_qmw_internal_pdf', [__CLASS__, 'download_internal_pdf']);
        add_action('admin_post_qmw_customer_pdf', [__CLASS__, 'download_customer_pdf']);
        add_action('admin_post_nopriv_qmw_customer_pdf', [__CLASS__, 'download_customer_pdf']);
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            quote_number varchar(40) NOT NULL,
            created_at datetime NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'prepared',
            customer_json longtext NOT NULL,
            shipping_json longtext NOT NULL,
            company_json longtext NOT NULL,
            customer_items_json longtext NOT NULL,
            internal_items_json longtext NOT NULL,
            totals_json longtext NOT NULL,
            token_hash char(64) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY quote_number (quote_number),
            KEY created_at (created_at),
            KEY token_hash (token_hash)
        ) {$charset};";
        dbDelta($sql);
    }

    public static function dependency_notice() {
        if (!current_user_can('manage_woocommerce')) return;
        if (!file_exists(plugin_dir_path(__FILE__) . 'vendor/autoload.php') && !file_exists(plugin_dir_path(__FILE__) . 'dompdf/autoload.inc.php')) {
            echo '<div class="notice notice-error"><p><strong>Quotation Manager:</strong> The bundled PDF library could not be loaded. Reinstall the plugin ZIP and try again.</p></div>';
        }
    }

    private static function load_dompdf() {
        $composer = plugin_dir_path(__FILE__) . 'vendor/autoload.php';
        $packaged = plugin_dir_path(__FILE__) . 'dompdf/autoload.inc.php';
        if (file_exists($composer)) require_once $composer;
        elseif (file_exists($packaged)) require_once $packaged;
        else return false;
        return class_exists('Dompdf\\Dompdf');
    }

    private static function text($key) {
        return sanitize_text_field(wp_unslash($_POST[$key] ?? ''));
    }
    private static function textarea($key) {
        return sanitize_textarea_field(wp_unslash($_POST[$key] ?? ''));
    }
    private static function state_code($input, $states) {
        $input = trim((string)$input);
        foreach ($states as $code => $name) {
            if (strcasecmp($input, (string)$code) === 0 || strcasecmp($input, (string)$name) === 0) return (string)$code;
        }
        return '';
    }

    public static function prepare_quotation() {
        if (!class_exists('WooCommerce') || !WC()->customer) wp_send_json_error(['message'=>'WooCommerce is unavailable.'], 400);
        check_ajax_referer('qmw_frontend_nonce', 'nonce');

        $raw_items = isset($_POST['items']) ? json_decode(wp_unslash($_POST['items']), true) : null;
        if (!is_array($raw_items) || !$raw_items || count($raw_items) > 100) wp_send_json_error(['message'=>'Select between 1 and 100 products.'], 400);

        $customer = [
            'company'=>self::text('company'), 'contact'=>self::text('contact'),
            'email'=>sanitize_email(wp_unslash($_POST['email'] ?? '')), 'phone'=>self::text('phone'),
            'gstin'=>strtoupper(self::text('gstin')), 'billing_address'=>self::textarea('billing_address'),
            'billing_state'=>self::text('billing_state'), 'billing_postcode'=>preg_replace('/\D/','',self::text('billing_postcode')),
        ];
        if (!$customer['company'] || !$customer['contact'] || !is_email($customer['email']) || !$customer['phone'] || !$customer['billing_address']) wp_send_json_error(['message'=>'Complete all required customer and billing fields.'],400);
        if (!preg_match('/^\d{6}$/',$customer['billing_postcode'])) wp_send_json_error(['message'=>'Enter a valid 6-digit billing PIN code.'],400);

        $states = WC()->countries->get_states('IN');
        if (!is_array($states)) $states=[];
        $billing_code = self::state_code($customer['billing_state'],$states);
        if (!$billing_code) wp_send_json_error(['message'=>'Enter a valid Indian billing state, such as Maharashtra.'],400);
        $different = !empty($_POST['different_shipping']);
        $shipping = [
            'address'=>$different ? self::textarea('shipping_address') : $customer['billing_address'],
            'state'=>$different ? self::text('shipping_state') : $customer['billing_state'],
            'postcode'=>preg_replace('/\D/','',$different ? self::text('shipping_postcode') : $customer['billing_postcode']),
        ];
        if (!$shipping['address'] || !preg_match('/^\d{6}$/',$shipping['postcode'])) wp_send_json_error(['message'=>'Complete the shipping address and enter a valid 6-digit PIN code.'],400);
        $shipping_code = self::state_code($shipping['state'],$states);

        // Required fixed shipping methods. Amounts are GST-inclusive.
        $shipping_method = self::text('shipping_method');
        $shipping_options = [
            'express'  => ['label' => 'Express', 'inclusive' => max(0, (float) get_option('qmw_quote_express_shipping', 0))],
            'standard' => ['label' => 'Standard', 'inclusive' => max(0, (float) get_option('qmw_quote_standard_shipping', 0))],
        ];
        if (!isset($shipping_options[$shipping_method])) {
            wp_send_json_error(['message' => 'Please select a valid shipping method.'], 400);
        }
        $shipping_charge_inc_gst = round((float) $shipping_options[$shipping_method]['inclusive'], 2);
        $shipping_charge_ex_gst = round($shipping_charge_inc_gst / 1.18, 2);
        $shipping_gst = round($shipping_charge_inc_gst - $shipping_charge_ex_gst, 2);
        $shipping = array_merge($shipping, [
            'method' => $shipping_method,
            'method_label' => $shipping_options[$shipping_method]['label'],
            'charge_ex_gst' => $shipping_charge_ex_gst,
            'gst' => $shipping_gst,
            'charge_inc_gst' => $shipping_charge_inc_gst,
        ]);
        if (!$shipping_code) wp_send_json_error(['message'=>'Enter a valid Indian shipping state, such as Maharashtra.'],400);

        WC()->customer->set_billing_country('IN');
        WC()->customer->set_billing_state($billing_code);
        WC()->customer->set_billing_postcode($customer['billing_postcode']);
        WC()->customer->set_billing_address($customer['billing_address']);
        WC()->customer->set_shipping_country('IN');
        WC()->customer->set_shipping_state($shipping_code);
        WC()->customer->set_shipping_postcode($shipping['postcode']);
        WC()->customer->set_shipping_address($shipping['address']);
        WC()->customer->set_is_vat_exempt(false);

        $customer_items=[]; $internal_items=[]; $subtotal=0.0; $tax_total=0.0; $total=0.0;
        $tax_location=['country'=>'IN','state'=>$shipping_code,'postcode'=>$shipping['postcode'],'city'=>''];
        foreach ($raw_items as $item) {
            if (!is_array($item)) wp_send_json_error(['message'=>'Invalid product selection.'],400);
            $pid=absint($item['id']??0); $qraw=$item['quantity']??null;
            if (!$pid || !is_scalar($qraw) || !preg_match('/^[1-9]\d*$/',(string)$qraw) || (int)$qraw>100000) wp_send_json_error(['message'=>'A product has an invalid quantity.'],400);
            $qty=(int)$qraw; $p=wc_get_product($pid);
            if (!$p || 'publish'!==$p->get_status() || !$p->is_purchasable() || $p->is_type('variable') || $p->is_type('grouped')) wp_send_json_error(['message'=>'A selected product is not available for quotation. Refresh and try again.'],400);
            if ($p->get_price()==='' || !is_numeric($p->get_price()) || (float)$p->get_price()<0) wp_send_json_error(['message'=>'A selected product has an invalid catalogue price.'],400);
            /*
             * The product catalogue is never modified by quotation price edits.
             * Only users with WooCommerce management permission may submit a
             * custom GST-inclusive unit price for this quotation.
             */
            $decimals = wc_get_price_decimals();
            $catalogue_unit_price = round((float) $p->get_price(), $decimals);
            $unit_inc_tax = $catalogue_unit_price;
            if (current_user_can('manage_woocommerce') && array_key_exists('custom_price', $item) && $item['custom_price'] !== '' && $item['custom_price'] !== null) {
                $custom_raw = $item['custom_price'];
                if (!is_scalar($custom_raw) || !is_numeric((string) $custom_raw) || !is_finite((float) $custom_raw) || (float) $custom_raw < 0) {
                    wp_send_json_error(['message'=>'A custom quotation price is invalid. Enter a price of 0 or more.'],400);
                }
                $unit_inc_tax = round((float) $custom_raw, $decimals);
            }
            /*
             * Quotation Manager quotation prices are GST-inclusive. Extract GST from
             * the selected unit price. Assumes an 18% GST rate, as before.
             */
            $line_gross = round($unit_inc_tax * $qty, $decimals);
            $line_sub = round($line_gross / 1.18, $decimals);
            $line_tax = round($line_gross - $line_sub, $decimals);

            // your company is based in Maharashtra: split GST within Maharashtra;
            // apply IGST when the shipping state is outside Maharashtra.
            if ('MH' === strtoupper($shipping_code)) {
                $half_tax = round($line_tax / 2, $decimals);
                $tax_breakdown = [
                    ['label' => 'CGST', 'rate' => 9, 'amount' => $half_tax],
                    ['label' => 'SGST', 'rate' => 9, 'amount' => round($line_tax - $half_tax, $decimals)],
                ];
            } else {
                $tax_breakdown = [
                    ['label' => 'IGST', 'rate' => 18, 'amount' => $line_tax],
                ];
            }

            $unit_ex_tax = round($line_sub / $qty, $decimals);
            $line_total = $line_gross;
            if ($p->managing_stock()) { $stockq=$p->get_stock_quantity(); $stock=is_null($stockq)?$qty:max(0,(int)$stockq); }
            else $stock=$p->is_in_stock()?$qty:0;
            $available=max(0,min($qty,$stock)); $unavailable=$qty-$available;
            $remark=sanitize_textarea_field(wp_unslash($item['customerRemarks']??''));
            $customer_items[] = [
                'product_id' => $pid,
                'name' => $p->get_name(),
                'sku' => $p->get_sku(),
                'quantity' => $qty,
                'unit_price_ex_tax' => round($unit_ex_tax, $decimals),
                'unit_price_inc_tax' => round($unit_inc_tax, $decimals),
                'catalogue_unit_price_inc_tax' => round($catalogue_unit_price, $decimals),
                'price_was_customized' => abs($unit_inc_tax - $catalogue_unit_price) > 0.0000001,
                'line_subtotal' => $line_sub,
                'line_gross' => $line_gross,
                'tax_breakdown' => $tax_breakdown,
                'line_tax' => $line_tax,
                'line_total' => $line_total,
                'customer_remarks' => $remark,
            ];
            $internal_items[]=$customer_items[count($customer_items)-1]+['available_quantity'=>$available,'unavailable_quantity'=>$unavailable,'availability'=>$unavailable===0?'Available':($available>0?'Partially available':'Unavailable')];
            $subtotal += $line_sub; $tax_total += $line_tax; $total += $line_total;
        }
        $subtotal = round($subtotal, $decimals);
        $tax_total = round($tax_total, $decimals);
        $total = round($total, $decimals);
        $tax_summary = [];
        foreach ($customer_items as $saved_item) {
            foreach (($saved_item['tax_breakdown'] ?? []) as $tax_row) {
                $tax_key = sanitize_text_field(($tax_row['label'] ?? 'Tax') . '|' . ($tax_row['rate'] ?? 0));
                if (!isset($tax_summary[$tax_key])) {
                    $tax_summary[$tax_key] = [
                        'label' => $tax_row['label'] ?? 'Tax',
                        'rate' => (float) ($tax_row['rate'] ?? 0),
                        'amount' => 0.0,
                    ];
                }
                $tax_summary[$tax_key]['amount'] += (float) ($tax_row['amount'] ?? 0);
            }
        }
        // Add shipping GST to the same applicable GST bucket as the products.
        if ('MH' === strtoupper($shipping_code)) {
            $shipping_half_tax = round($shipping_gst / 2, $decimals);
            $shipping_tax_rows = [
                ['label' => 'CGST', 'rate' => 9, 'amount' => $shipping_half_tax],
                ['label' => 'SGST', 'rate' => 9, 'amount' => round($shipping_gst - $shipping_half_tax, $decimals)],
            ];
        } else {
            $shipping_tax_rows = [
                ['label' => 'IGST', 'rate' => 18, 'amount' => $shipping_gst],
            ];
        }
        foreach ($shipping_tax_rows as $tax_row) {
            $tax_key = sanitize_text_field(($tax_row['label'] ?? 'Tax') . '|' . ($tax_row['rate'] ?? 0));
            if (!isset($tax_summary[$tax_key])) {
                $tax_summary[$tax_key] = [
                    'label' => $tax_row['label'],
                    'rate' => (float) $tax_row['rate'],
                    'amount' => 0.0,
                ];
            }
            $tax_summary[$tax_key]['amount'] += (float) $tax_row['amount'];
        }
        foreach ($tax_summary as &$tax_summary_row) {
            $tax_summary_row['amount'] = round($tax_summary_row['amount'], $decimals);
        }
        unset($tax_summary_row);
        $customer['billing_state']=$states[$billing_code];
        $shipping['state']=$states[$shipping_code];
        $company=['name'=>get_option('qmw_quote_company_name','Your Company'),'address'=>get_option('qmw_quote_company_address',''),'gstin'=>get_option('qmw_quote_company_gstin',''),'phone'=>get_option('qmw_quote_company_phone',''),'email'=>get_option('qmw_quote_company_email','')];
        $quote_number='Q-'  . gmdate('Ymd') . '-' . strtoupper(wp_generate_password(6,false,false));
        $token=bin2hex(random_bytes(32)); $token_hash=hash('sha256',$token);
        $customer_data=['company'=>$customer['company'],'contact'=>$customer['contact'],'email'=>$customer['email'],'phone'=>$customer['phone'],'gstin'=>$customer['gstin'],'billing_address'=>$customer['billing_address'],'billing_state'=>$customer['billing_state'],'billing_postcode'=>$customer['billing_postcode']];
        $shipping_data=['address'=>$shipping['address'],'state'=>$shipping['state'],'postcode'=>$shipping['postcode'],'method'=>$shipping_method,'method_label'=>$shipping_options[$shipping_method]['label'],'charge_ex_gst'=>$shipping_charge_ex_gst,'gst'=>$shipping_gst,'charge_inc_gst'=>$shipping_charge_inc_gst];
        $totals = [
            'subtotal' => $subtotal,
            'shipping_ex_gst' => $shipping_charge_ex_gst,
            'shipping_gst' => $shipping_gst,
            'shipping_inc_gst' => $shipping_charge_inc_gst,
            'shipping_method' => $shipping_options[$shipping_method]['label'],
            'tax_total' => round($tax_total + $shipping_gst, $decimals),
            'tax_breakdown' => array_values($tax_summary),
            'total' => round($total + $shipping_charge_inc_gst, $decimals),
            'currency' => get_woocommerce_currency(),
        ];
        global $wpdb;
        $inserted=$wpdb->insert(self::table(),[
            'quote_number'=>$quote_number,'created_at'=>current_time('mysql'),'status'=>'prepared',
            'customer_json'=>wp_json_encode($customer_data),'shipping_json'=>wp_json_encode($shipping_data),'company_json'=>wp_json_encode($company),
            'customer_items_json'=>wp_json_encode($customer_items),'internal_items_json'=>wp_json_encode($internal_items),'totals_json'=>wp_json_encode($totals),'token_hash'=>$token_hash,
        ],['%s','%s','%s','%s','%s','%s','%s','%s','%s','%s']);
        if (!$inserted) wp_send_json_error(['message'=>'The quotation could not be saved. Please try again.'],500);
        $id=(int)$wpdb->insert_id;
        $customer_pdf=add_query_arg(['action'=>'qmw_customer_pdf','id'=>$id,'token'=>$token],admin_url('admin-post.php'));
        $response = [
            'quotation_id' => $id,
            'quotation_number' => $quote_number,
            'customer' => $customer_data,
            'shipping' => $shipping_data,
            'company' => $company,
            'items' => $customer_items,
            'subtotal' => $subtotal,
            'tax_total' => round($tax_total + $shipping_gst, $decimals),
            'tax_breakdown' => array_values($tax_summary),
            'shipping_charge_inc_gst' => $shipping_charge_inc_gst,
            'shipping_charge_ex_gst' => $shipping_charge_ex_gst,
            'shipping_gst' => $shipping_gst,
            'total' => round($total + $shipping_charge_inc_gst, $decimals),
            'currency' => get_woocommerce_currency(),
            'delivery_note' => 'Product availability and delivery timing require confirmation. ',
            'customer_pdf_url' => $customer_pdf,
        ];
        wp_send_json_success($response);
    }

    public static function register_settings() {
        $fields = ['company_name','company_address','company_gstin','company_phone','company_email','standard_shipping','express_shipping'];
        foreach ($fields as $field) register_setting('qmw_settings', 'qmw_quote_' . $field, ['sanitize_callback' => in_array($field, ['standard_shipping','express_shipping'], true) ? 'floatval' : ($field === 'company_email' ? 'sanitize_email' : ($field === 'company_address' ? 'sanitize_textarea_field' : 'sanitize_text_field'))]);
        add_settings_section('qmw_company', 'Business details', function(){ echo '<p>These details appear on generated quotation PDFs.</p>'; }, 'qmw-settings');
        $labels = ['company_name'=>'Business name','company_address'=>'Business address','company_gstin'=>'Tax / registration ID','company_phone'=>'Phone','company_email'=>'Email','standard_shipping'=>'Standard shipping charge (tax-inclusive)','express_shipping'=>'Express shipping charge (tax-inclusive)'];
        foreach ($labels as $key=>$label) add_settings_field('qmw_quote_'.$key, $label, function() use ($key) { $value=get_option('qmw_quote_'.$key,''); $type=$key==='company_address'?'textarea':'input'; if($type==='textarea') echo '<textarea class="large-text" rows="3" name="qmw_quote_'.$key.'">'.esc_textarea($value).'</textarea>'; else echo '<input class="regular-text" type="text" name="qmw_quote_'.$key.'" value="'.esc_attr($value).'">'; }, 'qmw-settings', 'qmw_company');
    }

    public static function render_settings_page() {
        if (!current_user_can('manage_woocommerce')) return;
        echo '<div class="wrap"><h1>Quotation Manager Settings</h1><form method="post" action="options.php">';
        settings_fields('qmw_settings'); do_settings_sections('qmw-settings'); submit_button(); echo '</form></div>';
    }

    public static function search_products() {
        check_ajax_referer('qmw_frontend_nonce', 'nonce');
        if (!class_exists('WooCommerce')) wp_send_json_error(['message'=>'WooCommerce is required.'], 400);
        $term = sanitize_text_field(wp_unslash($_GET['term'] ?? ''));
        if (strlen($term) < 2) wp_send_json_success([]);
        $products = wc_get_products(['status'=>'publish','limit'=>15,'s'=>$term,'orderby'=>'title','order'=>'ASC']);
        $out=[];
        foreach ($products as $product) {
            if (!$product->is_purchasable() || $product->is_type(['variable','grouped','external'])) continue;
            $out[]=['id'=>$product->get_id(),'name'=>$product->get_name(),'sku'=>$product->get_sku(),'price'=>wc_get_price_to_display($product),'price_html'=>wp_strip_all_tags(wc_price(wc_get_price_to_display($product)))];
        }
        wp_send_json_success($out);
    }

    public static function render_shortcode() {
        if (!class_exists('WooCommerce')) return '<p>Quotation Manager requires WooCommerce to be active.</p>';
        $nonce=wp_create_nonce('qmw_frontend_nonce');
        $ajax=admin_url('admin-ajax.php');
        ob_start(); ?>
        <div class="qmw-quotation" data-ajax="<?php echo esc_url($ajax); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
          <style>
            .qmw-quotation{max-width:980px;margin:24px auto;color:#202a35;font:inherit}.qmw-quotation *{box-sizing:border-box}.qmw-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.qmw-field{margin:0 0 14px}.qmw-field label{display:block;font-weight:600;margin-bottom:6px}.qmw-field input,.qmw-field textarea,.qmw-field select{width:100%;padding:10px;border:1px solid #cbd2d9;border-radius:5px;background:#fff}.qmw-products{border:1px solid #d9dee5;border-radius:7px;padding:15px;margin:18px 0}.qmw-results{position:relative;z-index:3;background:#fff;border:1px solid #ddd;max-height:220px;overflow:auto}.qmw-result{display:block;width:100%;padding:9px;text-align:left;background:#fff;border:0;border-bottom:1px solid #eee;cursor:pointer}.qmw-result:hover{background:#f4f7fa}.qmw-cart{width:100%;border-collapse:collapse;margin-top:12px}.qmw-cart th,.qmw-cart td{padding:9px;border-bottom:1px solid #e5e7eb;text-align:left}.qmw-cart input{max-width:100px;padding:7px}.qmw-button{padding:11px 18px;border:0;border-radius:5px;background:#1d4ed8;color:#fff;cursor:pointer}.qmw-button:disabled{opacity:.5;cursor:not-allowed}.qmw-message{margin:12px 0;padding:10px;border-radius:5px}.qmw-error{background:#fff1f2;color:#9f1239}.qmw-success{background:#ecfdf5;color:#065f46}.qmw-result-link{display:inline-block;margin-top:10px}.qmw-hide{display:none}@media(max-width:650px){.qmw-grid{grid-template-columns:1fr}.qmw-cart{font-size:13px}.qmw-cart th,.qmw-cart td{padding:6px}}
          </style>
          <h2><?php esc_html_e('Request a Quotation','quotation-manager'); ?></h2>
          <div class="qmw-grid">
            <div class="qmw-field"><label>Company / Customer name *</label><input name="company" required></div>
            <div class="qmw-field"><label>Contact person *</label><input name="contact" required></div>
            <div class="qmw-field"><label>Email *</label><input name="email" type="email" required></div>
            <div class="qmw-field"><label>Phone *</label><input name="phone" required></div>
            <div class="qmw-field"><label>GSTIN (optional)</label><input name="gstin"></div>
            <div class="qmw-field"><label>Billing PIN code *</label><input name="billing_postcode" inputmode="numeric" maxlength="6" required></div>
          </div>
          <div class="qmw-field"><label>Billing address *</label><textarea name="billing_address" rows="2" required></textarea></div>
          <div class="qmw-field"><label>Billing state *</label><select name="billing_state" required><option value="">Select state</option><?php foreach (WC()->countries->get_states('IN') ?: [] as $code=>$state) echo '<option value="'.esc_attr($code).'">'.esc_html($state).'</option>'; ?></select></div>
          <p><label><input type="checkbox" name="different_shipping" value="1"> Ship to a different address</label></p>
          <div class="qmw-shipping qmw-hide"><div class="qmw-field"><label>Shipping address</label><textarea name="shipping_address" rows="2"></textarea></div><div class="qmw-grid"><div class="qmw-field"><label>Shipping state</label><select name="shipping_state"><option value="">Select state</option><?php foreach (WC()->countries->get_states('IN') ?: [] as $code=>$state) echo '<option value="'.esc_attr($code).'">'.esc_html($state).'</option>'; ?></select></div><div class="qmw-field"><label>Shipping PIN code</label><input name="shipping_postcode" inputmode="numeric" maxlength="6"></div></div></div>
          <div class="qmw-products"><h3>Products</h3><div class="qmw-field"><label>Search products by name or SKU</label><input class="qmw-search" type="search" placeholder="Type at least 2 characters"><div class="qmw-results qmw-hide"></div></div><table class="qmw-cart"><thead><tr><th>Product</th><th>Quantity</th><th>Unit price</th><th></th></tr></thead><tbody><tr class="qmw-empty"><td colspan="4">No products selected.</td></tr></tbody></table></div>
          <div class="qmw-field"><label>Shipping method</label><select name="shipping_method" required><option value="standard">Standard</option><option value="express">Express</option></select><p><small>Shipping charges are configured by the site administrator.</small></p></div>
          <div class="qmw-message qmw-feedback qmw-hide" aria-live="polite"></div><button type="button" class="qmw-button qmw-submit">Generate quotation</button><div class="qmw-result-link qmw-hide"></div>
        </div>
        <script>
        (function(){document.querySelectorAll('.qmw-quotation').forEach(function(root){if(root.dataset.ready)return;root.dataset.ready='1';var ajax=root.dataset.ajax,nonce=root.dataset.nonce,search=root.querySelector('.qmw-search'),results=root.querySelector('.qmw-results'),body=root.querySelector('.qmw-cart tbody'),feedback=root.querySelector('.qmw-feedback'),selected={};
        function msg(t,ok){feedback.textContent=t;feedback.className='qmw-message qmw-feedback '+(ok?'qmw-success':'qmw-error');}
        function draw(){body.innerHTML='';var ids=Object.keys(selected);if(!ids.length){body.innerHTML='<tr><td colspan="4">No products selected.</td></tr>';return;}ids.forEach(function(id){var p=selected[id],tr=document.createElement('tr');tr.innerHTML='<td></td><td><input type="number" min="1" max="100000" value="1" class="qmw-qty"></td><td></td><td><button type="button" class="qmw-remove">Remove</button></td>';tr.children[0].textContent=p.name+(p.sku?' ('+p.sku+')':'');tr.children[2].textContent=p.price_html;tr.querySelector('.qmw-qty').dataset.id=id;tr.querySelector('.qmw-remove').dataset.id=id;body.appendChild(tr);});}
        var timer;search.addEventListener('input',function(){clearTimeout(timer);var term=search.value.trim();if(term.length<2){results.classList.add('qmw-hide');return;}timer=setTimeout(function(){var u=ajax+'?action=qmw_search_products&nonce='+encodeURIComponent(nonce)+'&term='+encodeURIComponent(term);fetch(u,{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){results.innerHTML='';if(!r.success||!r.data.length){results.textContent='No matching products found.';}else{r.data.forEach(function(p){var b=document.createElement('button');b.type='button';b.className='qmw-result';b.textContent=p.name+(p.sku?' · '+p.sku:'')+' — '+p.price_html;b.addEventListener('click',function(){selected[p.id]=p;draw();results.classList.add('qmw-hide');search.value='';});results.appendChild(b);});}results.classList.remove('qmw-hide');}).catch(function(){results.textContent='Could not search products.';results.classList.remove('qmw-hide');});},250);});
        body.addEventListener('click',function(e){if(e.target.classList.contains('qmw-remove')){delete selected[e.target.dataset.id];draw();}});
        root.querySelector('[name="different_shipping"]').addEventListener('change',function(){root.querySelector('.qmw-shipping').classList.toggle('qmw-hide',!this.checked);});
        root.querySelector('.qmw-submit').addEventListener('click',function(){var btn=this,items=[];body.querySelectorAll('.qmw-qty').forEach(function(el){items.push({id:el.dataset.id,quantity:el.value});});if(!items.length){msg('Select at least one product.',false);return;}var data=new FormData();data.append('action','qmw_prepare_quotation');data.append('nonce',nonce);data.append('items',JSON.stringify(items));['company','contact','email','phone','gstin','billing_address','billing_state','billing_postcode','different_shipping','shipping_address','shipping_state','shipping_postcode','shipping_method'].forEach(function(k){var el=root.querySelector('[name="'+k+'"]');if(el)data.append(k,el.type==='checkbox'?(el.checked?'1':''):el.value);});btn.disabled=true;btn.textContent='Generating…';fetch(ajax,{method:'POST',body:data,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){if(!r.success)throw new Error(r.data&&r.data.message?r.data.message:'Unable to generate quotation.');msg('Quotation '+r.data.quotation_number+' has been created.',true);var a=document.createElement('a');a.href=r.data.customer_pdf_url;a.textContent='Download quotation PDF';a.className='qmw-button';a.target='_blank';var holder=root.querySelector('.qmw-result-link');holder.innerHTML='';holder.appendChild(a);holder.classList.remove('qmw-hide');}).catch(function(e){msg(e.message,false);}).finally(function(){btn.disabled=false;btn.textContent='Generate quotation';});});
        });})();
        </script>
        <?php return ob_get_clean();
    }

    public static function admin_menu() {
        add_submenu_page('woocommerce','Quotation Manager','Quotations','manage_woocommerce','qmw-quotations',[__CLASS__,'admin_page']);
        add_submenu_page('woocommerce','Quotation Manager Settings','Settings','manage_woocommerce','qmw-settings',[__CLASS__,'render_settings_page']);
    }
    public static function admin_page() {
        if (!current_user_can('manage_woocommerce')) return;
        global $wpdb; $rows=$wpdb->get_results('SELECT id, quote_number, created_at, status, customer_json, totals_json FROM '.self::table().' ORDER BY id DESC LIMIT 100');
        echo '<div class="wrap"><h1>Quotation Manager Quotations</h1><p>Latest 100 saved quotation records. Internal PDFs are restricted to WooCommerce managers.</p><table class="widefat striped"><thead><tr><th>Quotation</th><th>Date</th><th>Customer</th><th>Total</th><th>Downloads</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="5">No quotations saved yet.</td></tr>';
        foreach ($rows as $r) { $c=json_decode($r->customer_json,true)?:[]; $t=json_decode($r->totals_json,true)?:[]; $url=wp_nonce_url(admin_url('admin-post.php?action=qmw_internal_pdf&id='.(int)$r->id),'qmw_internal_pdf_'.$r->id); echo '<tr><td>'.esc_html($r->quote_number).'</td><td>'.esc_html($r->created_at).'</td><td>'.esc_html($c['company']??'').'<br>'.esc_html($c['contact']??'').'</td><td>'.esc_html(wp_strip_all_tags(wc_price((float)($t['total']??0),['currency'=>$t['currency']??get_woocommerce_currency()]))).'</td><td><a class="button button-primary" href="'.esc_url($url).'">Download internal PDF</a></td></tr>'; }
        echo '</tbody></table></div>';
    }

    private static function get_quote($id) {
        global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%d',(int)$id));
    }
    public static function download_customer_pdf() {
        $id=absint($_GET['id']??0); $token=sanitize_text_field(wp_unslash($_GET['token']??'')); $row=self::get_quote($id);
        if (!$row || !$token || !hash_equals($row->token_hash,hash('sha256',$token))) wp_die('This quotation download link is invalid or expired.', 'Quotation unavailable', ['response'=>403]);
        self::render_pdf($row,false);
    }
    public static function download_internal_pdf() {
        if (!current_user_can('manage_woocommerce')) wp_die('You are not allowed to download internal quotation reports.', 'Forbidden', ['response'=>403]);
        $id=absint($_GET['id']??0); check_admin_referer('qmw_internal_pdf_'.$id); $row=self::get_quote($id);
        if (!$row) wp_die('Quotation not found.', 'Not found', ['response'=>404]);
        self::render_pdf($row,true);
    }
    private static function h($v) { return esc_html((string)$v); }
    private static function render_pdf($row, $internal) {
        if (!self::load_dompdf()) {
            wp_die('The PDF library is unavailable. Reinstall the plugin ZIP.', 'PDF engine unavailable', ['response' => 500]);
        }

        $customer = json_decode($row->customer_json, true) ?: [];
        $shipping = json_decode($row->shipping_json, true) ?: [];
        $company = json_decode($row->company_json, true) ?: [];
        $items = json_decode($internal ? $row->internal_items_json : $row->customer_items_json, true) ?: [];
        $totals = json_decode($row->totals_json, true) ?: [];
        $currency = $totals['currency'] ?? 'INR';
        $money = static function ($amount) use ($currency) {
            return esc_html($currency . ' ' . number_format((float) $amount, 2));
        };

        $title = $internal ? 'INTERNAL QUOTATION REPORT' : 'QUOTATION';
        $date = function_exists('mysql2date') ? mysql2date('d M Y, h:i A', $row->created_at) : $row->created_at;
        $company_name = $company['name'] ?? get_option('qmw_quote_company_name', 'Your Company');
        $company_lines = '<div class="company-line">' . nl2br(self::h($company['address'] ?? '')) . '</div>'
            . (!empty($company['gstin']) ? '<div class="company-line"><b>Tax / Registration ID:</b> ' . self::h($company['gstin']) . '</div>' : '')
            . (!empty($company['email']) ? '<div class="company-line">' . self::h($company['email']) . '</div>' : '')
            . (!empty($company['phone']) ? '<div class="company-line">' . self::h($company['phone']) . '</div>' : '');
        // Use the site's configured WordPress logo if one is available.
        $logo_html = '';
        $logo_id = (int) get_theme_mod('custom_logo');
        if ($logo_id) {
            $logo_path = get_attached_file($logo_id);
            if ($logo_path && is_readable($logo_path)) {
                $logo_mime = function_exists('mime_content_type') ? mime_content_type($logo_path) : '';
                if (is_string($logo_mime) && strpos($logo_mime, 'image/') === 0) {
                    $logo_data = base64_encode(file_get_contents($logo_path));
                    $logo_html = '<img class="company-logo" src="data:' . self::h($logo_mime) . ';base64,' . $logo_data . '" alt="Business logo">';
                }
            }
        }

        $html = '<!doctype html><html><head><meta charset="utf-8"><style>
            @page{margin:28px 30px 42px;}
            body{font-family:DejaVu Sans,sans-serif;color:#23312d;font-size:9px;line-height:1.45}
            table{border-collapse:collapse}
            .top{width:100%;border-bottom:3px solid #23765b;padding:0 0 13px;margin-bottom:15px}
            .brand{font-size:20px;font-weight:bold;letter-spacing:.3px;color:#173f36;margin:0 0 3px}
            .company-logo{max-width:105px;max-height:48px;object-fit:contain;margin:0 0 5px}
            .document-title{font-size:17px;font-weight:bold;color:#173f36;margin:0 0 7px}
            .company-line{font-size:8px;color:#53625c}
            .quote-meta{font-size:8.5px;color:#34443d;margin-top:5px}
            .section-title{font-size:11px;font-weight:bold;color:#173f36;margin:16px 0 6px;padding-bottom:5px;border-bottom:1px solid #d7e1db}
            .meta{width:100%;margin:0 0 5px}
            .meta td{width:50%;vertical-align:top;padding:7px 8px 7px 0;line-height:1.55}
            .label{font-weight:bold;color:#34443d}
            .items{width:100%;margin-top:8px;font-size:8px}
            .items thead{display:table-header-group}
            .items tr{page-break-inside:avoid}
            .items th{background:#173f36;color:#fff;text-align:left;padding:8px 8px;font-size:7.5px;vertical-align:middle}
            .items td{border-bottom:1px solid #dfe7e2;padding:9px 8px;vertical-align:middle;overflow-wrap:break-word}
            .items tbody tr:nth-child(even){background:#f7faf8}
            .items th.num,.items td.num{text-align:right;white-space:nowrap}
            .items th.qty,.items td.qty{text-align:center;white-space:nowrap}
            .terms{margin-top:13px;padding:9px 11px;border:1px solid #d7e1db;background:#f8fbf9;page-break-inside:avoid;font-size:8px;color:#40534a}
            .terms h3{font-size:10px;color:#173f36;margin:0 0 5px}
            .terms ol{margin:0;padding-left:16px}
            .terms li{padding:1px 0}
            .product-name{font-weight:bold;color:#263a32}
            .sku{color:#53625c}
            .remark{font-size:7.5px;color:#596760;margin-top:4px;white-space:normal}
            .totals{width:48%;margin:12px 0 0 auto;font-size:8.5px}
            .totals td{padding:6px 7px;border-bottom:1px solid #e0e7e3}
            .totals .grand td{font-size:11px;font-weight:bold;color:#173f36;border-top:1.5px solid #173f36;background:#f2f7f4}
            .note{margin-top:14px;padding:9px 10px;background:#f0f5f2;border-left:3px solid #23765b;font-size:8px;color:#40534a}
            .bank-details{margin-top:13px;padding:10px 12px;border:1px solid #cbd9d0;background:#f8fbf9;page-break-inside:avoid}
            .bank-details h3{font-size:10px;color:#173f36;margin:0 0 6px}
            .bank-details table{width:100%;font-size:8px}
            .bank-details td{padding:2px 4px;vertical-align:top}
            .bank-details td:first-child{width:115px;font-weight:bold;color:#34443d}
            .advance-note{margin-top:7px;font-weight:bold;font-size:9px;color:#173f36}
            .status{font-weight:bold}
            .signature{height:68px;margin-top:25px;page-break-inside:avoid}
            .signline{border-top:1px solid #65716b;width:155px;padding-top:5px;color:#53625c;font-size:8px}
            .stamp{float:right;border:1px dashed #9aa8a0;width:82px;height:48px;text-align:center;padding-top:22px;color:#87948d;font-size:8px}
            .footer{position:fixed;bottom:-25px;left:0;right:0;border-top:1px solid #dce4df;padding-top:6px;color:#647169;font-size:7.5px}
            .page-number:after{content:counter(page)}
        </style></head><body>';

        $html .= '<table class="top"><tr><td style="width:53%;vertical-align:top">' . $logo_html . '<div class="brand">' . self::h($company_name) . '</div>' . $company_lines . '</td><td style="width:47%;vertical-align:top;text-align:right"><div class="document-title">' . self::h($title) . '</div><div class="quote-meta"><b>Quotation No.:</b> ' . self::h($row->quote_number) . '<br><b>Date:</b> ' . self::h($date) . '</div></td></tr></table>';

        $html .= '<div class="section-title">Customer Details</div><table class="meta"><tr><td><span class="label">Company:</span> ' . self::h($customer['company'] ?? '') . '<br><span class="label">Contact:</span> ' . self::h($customer['contact'] ?? '') . '<br><span class="label">Email:</span> ' . self::h($customer['email'] ?? '') . '<br><span class="label">Phone:</span> ' . self::h($customer['phone'] ?? '') . '<br><span class="label">GSTIN:</span> ' . self::h(($customer['gstin'] ?? '') ?: 'Not provided') . '</td><td><span class="label">Billing Address</span><br>' . nl2br(self::h($customer['billing_address'] ?? '')) . '<br>' . self::h($customer['billing_state'] ?? '') . ' ' . self::h($customer['billing_postcode'] ?? '') . '<br><br><span class="label">Shipping Address</span><br>' . nl2br(self::h($shipping['address'] ?? '')) . '<br>' . self::h($shipping['state'] ?? '') . ' ' . self::h($shipping['postcode'] ?? '') . '</td></tr></table>';

        $html .= '<div class="section-title">Products</div><table class="items"><thead><tr><th style="width:43%">Product</th><th class="qty" style="width:12%">Quantity</th><th class="num" style="width:23%">Price (excluding GST)</th><th class="num" style="width:22%">Total</th></tr></thead><tbody>'; 

        foreach ($items as $item) {
            $remarks = !empty($item['customer_remarks']) ? '<div class="remark"><b>Remark:</b> ' . nl2br(self::h($item['customer_remarks'])) . '</div>' : '';
            // Show the per-unit price before GST in the table. The GST breakdown
            // and inclusive grand total remain in the totals section below.
            $unit_price_ex_gst = (float) ($item['unit_price_ex_tax'] ?? 0);
            $line_total_inc_gst = (float) ($item['line_total'] ?? 0);
            $sku_line = '<div class="sku" style="font-size:7px;margin-top:2px">SKU: ' . self::h(($item['sku'] ?? '') ?: '—') . '</div>';
            $html .= '<tr><td><div class="product-name">' . self::h($item['name'] ?? '') . '</div>' . $sku_line . $remarks . '</td><td class="qty">' . (int) ($item['quantity'] ?? 0) . '</td><td class="num">' . $money($unit_price_ex_gst) . '</td><td class="num">' . $money($line_total_inc_gst) . '</td></tr>'; 
        }

        /*
         * Quotation totals: shipping is currently not collected by this form,
         * so display it as zero. If shipping charges are added later, persist
         * the amount in the quotation totals and read it here.
         */
        $shipping_ex_gst = (float) ($totals['shipping_ex_gst'] ?? $shipping['charge_ex_gst'] ?? 0);
        $shipping_gst = (float) ($totals['shipping_gst'] ?? $shipping['gst'] ?? 0);
        $shipping_inc_gst = (float) ($totals['shipping_inc_gst'] ?? $shipping['charge_inc_gst'] ?? 0);
        $subtotal_ex_gst = (float) ($totals['subtotal'] ?? 0);
        $gst_total = (float) ($totals['tax_total'] ?? 0);
        $grand_total = round($subtotal_ex_gst + $shipping_ex_gst + $gst_total, wc_get_price_decimals());

        $html .= '</tbody></table><table class="totals">';
        $html .= '<tr><td>Shipping Method</td><td class="num">' . self::h($shipping['method_label'] ?? ($totals['shipping_method'] ?? '—')) . '</td></tr>';
        $html .= '<tr><td>Shipping Charges (excluding GST)</td><td class="num">' . $money($shipping_ex_gst) . '</td></tr>';
        $html .= '<tr><td>Shipping GST (18%)</td><td class="num">' . $money($shipping_gst) . '</td></tr>';
        $html .= '<tr><td>Shipping Charges (including GST)</td><td class="num">' . $money($shipping_inc_gst) . '</td></tr>';
        $html .= '<tr><td><b>TOTAL (Excluding GST)</b></td><td class="num"><b>' . $money($subtotal_ex_gst + $shipping_ex_gst) . '</b></td></tr>';
        $html .= '<tr><td colspan="2" style="text-align:center;font-weight:bold;background:#f2f7f4;">Applicable GST</td></tr>';

        $summary_rows = $totals['tax_breakdown'] ?? [];
        if (!empty($summary_rows)) {
            foreach ($summary_rows as $tax_row) {
                $tax_label = sanitize_text_field($tax_row['label'] ?? 'GST');
                $tax_rate = (float) ($tax_row['rate'] ?? 0);
                $tax_amount = (float) ($tax_row['amount'] ?? 0);

                // Preserve tax labels configured in WooCommerce (e.g. IGST, CGST, SGST).
                if (!preg_match('/\\d+(?:\\.\\d+)?\\s*%/', $tax_label)) {
                    $rate_text = rtrim(rtrim(number_format($tax_rate, 2, '.', ''), '0'), '.');
                    $tax_label .= ' (' . $rate_text . '%)';
                }

                $html .= '<tr><td>' . self::h($tax_label) . '</td><td class="num">' . $money($tax_amount) . '</td></tr>';
            }
        } else {
            $html .= '<tr><td>GST / Tax</td><td class="num">' . $money($gst_total) . '</td></tr>';
        }

        $html .= '<tr class="grand"><td>TOTAL (Including GST)</td><td class="num">' . $money($grand_total) . '</td></tr></table>';

        if ($internal) {
            $html .= '<div class="note"><b>INTERNAL USE ONLY.</b> Availability is a snapshot from quotation preparation and must be rechecked before confirming supply. Confirm pricing, stock, and delivery with the customer before processing the order.</div>';
        } else {
            $html .= '<div class="note">Product availability and delivery timing require confirmation. This quotation is for reference and is not an order confirmation.</div>';
        }

        if (!$internal) {

        }

        $html .= '<div class="signature"><div class="stamp">Stamp / Seal</div><div class="signline">Authorized Signatory</div></div><div class="footer">' . ($internal ? 'Confidential internal report — for your company use only.' : 'Thank you for your enquiry.') . '<span style="float:right">Page <span class="page-number"></span></span></div></body></html>';

        $dompdf_class = 'Dompdf\\Dompdf';
        $options_class = 'Dompdf\\Options';
        $options = new $options_class();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $pdf = new $dompdf_class($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        $filename = sanitize_file_name($row->quote_number . ($internal ? '-internal' : '-customer') . '.pdf');
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $pdf->output();
        exit;
    }
}
QMW_Quotation_Manager::boot();
