<?php
/**
 * Plugin Name: Creative Connects Cart Recovery
 * Description: Signed cart and order events for classic WooCommerce checkout.
 * Version: 2.0.0
 * Requires Plugins: woocommerce
 */
defined('ABSPATH') || exit;

add_action('admin_menu', function () {
    add_submenu_page('woocommerce', 'Creative Connects', 'Creative Connects', 'manage_woocommerce', 'creative-connects', function () {
        if (!current_user_can('manage_woocommerce')) return;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_admin_referer('cc_recovery_config');
            $endpoint = esc_url_raw(wp_unslash($_POST['cc_endpoint'] ?? ''), ['https']);
            if ($endpoint && !preg_match('~/api/webhooks/commerce/[a-f0-9-]+$~i', $endpoint)) {
                echo '<div class="notice notice-error"><p>Use the endpoint copied from Creative Connects.</p></div>';
            } else {
                update_option('cc_recovery_endpoint', $endpoint, false);
                if (!empty($_POST['cc_secret'])) update_option('cc_recovery_secret', sanitize_text_field(wp_unslash($_POST['cc_secret'])), false);
                echo '<div class="notice notice-success"><p>Connection saved. Test your checkout before enabling recovery.</p></div>';
            }
        }
        echo '<div class="wrap"><h1>Creative Connects cart recovery</h1><p>Classic checkout only. Recovery stays off in Creative Connects until enabled there. Collect phone numbers with + and country code.</p><form method="post">';
        wp_nonce_field('cc_recovery_config');
        echo '<p><label>HTTPS endpoint<br><input class="regular-text" type="url" name="cc_endpoint" value="'.esc_attr(get_option('cc_recovery_endpoint', '')).'"></label></p><p><label>Signing secret (blank keeps current)<br><input class="regular-text" type="password" autocomplete="new-password" name="cc_secret" value=""></label></p>';
        submit_button('Save connection'); echo '</form></div>';
    });
});

function ccr_queue_event($type, $cart_id, $data = []) {
    if (!get_option('cc_recovery_endpoint') || !get_option('cc_recovery_secret') || !function_exists('as_enqueue_async_action')) return;
    $event = array_merge($data, ['event_id'=>wp_generate_uuid4(), 'type'=>$type, 'cart_id'=>$cart_id, 'occurred_at'=>gmdate('c')]);
    as_enqueue_async_action('ccr_deliver', [$event, 0], 'creative-connects');
}
add_action('ccr_deliver', function ($event, $attempt) {
    $body = wp_json_encode($event); $stamp = (string)time();
    $response = wp_safe_remote_post(get_option('cc_recovery_endpoint'), ['timeout'=>15, 'redirection'=>0, 'headers'=>[
        'Content-Type'=>'application/json', 'X-Commerce-Timestamp'=>$stamp,
        'X-Commerce-Signature'=>hash_hmac('sha256', $stamp.'.'.$body, get_option('cc_recovery_secret')),
    ], 'body'=>$body]);
    $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
    if ($code >= 200 && $code < 300) return;
    if (($code === 0 || $code === 429 || $code >= 500) && $attempt < 5) {
        as_schedule_single_action(time() + min(3600, 60 * (2 ** $attempt)), 'ccr_deliver', [$event, $attempt + 1], 'creative-connects');
    } else {
        wc_get_logger()->error('Recovery event delivery failed. Event '.$event['event_id'].' HTTP '.$code.'. Inspect Action Scheduler.', ['source'=>'creative-connects']);
    }
}, 10, 2);

add_action('woocommerce_review_order_before_submit', function () {
    woocommerce_form_field('cc_recovery_consent', ['type'=>'checkbox', 'class'=>['form-row-wide'], 'label'=>'Send me a WhatsApp reminder if I leave items in my cart. I can reply STOP to opt out.', 'required'=>false], WC()->session->get('cc_recovery_consent') ? 1 : 0);
});
add_action('wp_enqueue_scripts', function () {
    if (function_exists('is_checkout') && is_checkout()) {
        wp_add_inline_script('wc-checkout', 'jQuery(function($){$("form.checkout").on("change", "#cc_recovery_consent", function(){$(document.body).trigger("update_checkout");});});');
    }
});
add_action('woocommerce_checkout_update_order_review', function ($posted) {
    parse_str($posted, $fields);
    if (!WC()->session || !WC()->cart) return;
    $previous = (bool)WC()->session->get('cc_recovery_consent'); $consent = !empty($fields['cc_recovery_consent']);
    WC()->session->set('cc_recovery_consent', $consent);
    $id = WC()->session->get('cc_recovery_cart_id');
    if (!$id) { $id = wp_generate_uuid4(); WC()->session->set('cc_recovery_cart_id', $id); }
    $phone = preg_replace('/[\s().-]/', '', sanitize_text_field($fields['billing_phone'] ?? ''));
    if (!$consent) { if ($previous) ccr_queue_event('consent.revoked', $id); return; }
    if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) return;
    $items = []; $snapshot = []; $decimals = wc_get_price_decimals();
    foreach (WC()->cart->get_cart() as $line) {
        $items[] = ['name'=>$line['data']->get_name(), 'quantity'=>(int)$line['quantity'], 'unit_price'=>(int)round((float)$line['data']->get_price() * (10 ** $decimals))];
        $snapshot[] = ['product_id'=>$line['product_id'], 'variation_id'=>$line['variation_id'], 'variation'=>$line['variation'], 'quantity'=>$line['quantity']];
    }
    $token = WC()->session->get('cc_recovery_token');
    if (!$token) { $token = bin2hex(random_bytes(24)); WC()->session->set('cc_recovery_token', $token); }
    set_transient('ccr_'.hash('sha256',$token), ['items'=>$snapshot,'cart_id'=>$id], 7 * DAY_IN_SECONDS);
    ccr_queue_event('cart.updated', $id, ['phone'=>$phone, 'customer_name'=>sanitize_text_field($fields['billing_first_name'] ?? ''), 'items'=>$items,
        'total'=>(int)round((float)WC()->cart->get_total('edit') * (10 ** $decimals)), 'currency'=>get_woocommerce_currency(),
        'checkout_url'=>add_query_arg('cc_restore',$token,wc_get_checkout_url()), 'whatsapp_consent'=>true]);
});
add_action('woocommerce_checkout_create_order', function ($order) {
    $id = WC()->session?->get('cc_recovery_cart_id'); if ($id) $order->update_meta_data('_cc_recovery_cart_id',$id);
    $click = WC()->session?->get('cc_attribution_click');
    if (is_array($click) && ($click['until'] ?? 0) > time()) $order->update_meta_data('_cc_click', $click['id']);
}, 10, 1);
add_action('woocommerce_checkout_order_created', function ($order) {
    $id = $order->get_meta('_cc_recovery_cart_id'); if ($id) ccr_queue_event('checkout.completed',$id);
    $token = WC()->session?->get('cc_recovery_token'); if ($token) delete_transient('ccr_'.hash('sha256',$token));
    WC()->session?->set('cc_recovery_cart_id',null); WC()->session?->set('cc_recovery_token',null);
});
add_action('woocommerce_payment_complete', function ($order_id) {
    $order = wc_get_order($order_id); $id = $order ? $order->get_meta('_cc_recovery_cart_id') : null;
    if ($order) ccr_paid_event($order, $id ?: 'order-'.$order->get_id());
});
function ccr_paid_event($order, $cart_id) {
    ccr_queue_event('order.paid', $cart_id, ['order_id'=>(string)$order->get_id(), 'total'=>(int)round((float)$order->get_total() * (10 ** wc_get_price_decimals())),
        'refunded_total'=>(int)round((float)$order->get_total_refunded() * (10 ** wc_get_price_decimals())),
        'currency'=>$order->get_currency(), 'click_id'=>$order->get_meta('_cc_click') ?: null]);
}
add_action('woocommerce_order_refunded', function ($order_id) {
    $order = wc_get_order($order_id); if ($order) ccr_paid_event($order, $order->get_meta('_cc_recovery_cart_id') ?: 'order-'.$order_id);
}, 10, 1);
add_action('template_redirect', function () {
    if (!function_exists('WC') || !WC()->session) return;
    $click = sanitize_text_field(wp_unslash($_GET['cc_click'] ?? ''));
    if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $click)) {
        WC()->session->set_customer_session_cookie(true);
        WC()->session->set('cc_attribution_click', ['id'=>$click, 'until'=>time()+30*DAY_IN_SECONDS]);
    }
}, 5);
add_action('woocommerce_store_api_checkout_update_order_from_request', function ($order) {
    $click = WC()->session?->get('cc_attribution_click');
    if (is_array($click) && ($click['until'] ?? 0) > time()) $order->update_meta_data('_cc_click', $click['id']);
}, 10, 1);
add_action('template_redirect', function () {
    if (empty($_GET['cc_restore']) || !function_exists('WC') || !WC()->cart) return;
    $token = sanitize_text_field(wp_unslash($_GET['cc_restore'])); if (!preg_match('/^[a-f0-9]{48}$/',$token)) return;
    $saved = get_transient('ccr_'.hash('sha256',$token));
    if (!$saved) { wc_add_notice('This cart link has expired. Please start a new cart.','notice'); wp_safe_redirect(wc_get_cart_url()); exit; }
    if (!WC()->cart->is_empty()) { wc_add_notice('Your current cart is ready to review.','notice'); wp_safe_redirect(wc_get_cart_url()); exit; }
    foreach ($saved['items'] as $line) WC()->cart->add_to_cart($line['product_id'], $line['quantity'], $line['variation_id'], $line['variation']);
    WC()->session->set('cc_recovery_cart_id',$saved['cart_id']); WC()->cart->calculate_totals();
    wc_add_notice('Review your cart. Current prices, availability and shipping apply.','notice');
    wp_safe_redirect(wc_get_checkout_url()); exit;
});
