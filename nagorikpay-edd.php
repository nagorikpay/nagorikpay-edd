<?php
/**
 * Plugin Name: NagorikPay for Easy Digital Downloads
 * Plugin URI: https://nagorikpay.com
 * Description: Accept bKash, Nagad, Rocket, Upay and bank payments in Easy Digital Downloads via NagorikPay.
 * Version: 1.0.0
 * Author: NagorikPay
 * Author URI: https://nagorikpay.com
 * Text Domain: nagorikpay-edd
 * Requires PHP: 7.2
 */

if (!defined('ABSPATH')) {
    exit;
}

define('NAGORIKPAY_EDD_CREATE_URL', 'https://secure-pay.nagorikpay.com/api/payment/create');
define('NAGORIKPAY_EDD_VERIFY_URL', 'https://api.nagorikpay.com/api/transaction/verify');

/**
 * Register the gateway.
 */
add_filter('edd_payment_gateways', function ($gateways) {
    $gateways['nagorikpay'] = array(
        'admin_label'    => 'NagorikPay',
        'checkout_label' => __('NagorikPay (bKash, Nagad, Rocket, Upay, Bank)', 'nagorikpay-edd'),
        'supports'       => array('buy_now'),
    );
    return $gateways;
});

/**
 * No extra checkout fields: the customer pays on the NagorikPay page.
 */
add_action('edd_nagorikpay_cc_form', '__return_false');

/**
 * Settings section + fields under Downloads > Settings > Payments.
 */
add_filter('edd_settings_sections_gateways', function ($sections) {
    $sections['nagorikpay'] = __('NagorikPay', 'nagorikpay-edd');
    return $sections;
});

add_filter('edd_settings_gateways', function ($settings) {
    $settings['nagorikpay'] = array(
        array(
            'id'   => 'nagorikpay_api_key',
            'name' => __('API Key', 'nagorikpay-edd'),
            'desc' => __('Your NagorikPay brand API key.', 'nagorikpay-edd'),
            'type' => 'password',
            'size' => 'regular',
        ),
        array(
            'id'   => 'nagorikpay_webhook_secret',
            'name' => __('Webhook Secret', 'nagorikpay-edd'),
            'desc' => __('Webhook signing secret from NagorikPay. Leave empty to sign with the API key.', 'nagorikpay-edd'),
            'type' => 'password',
            'size' => 'regular',
        ),
        array(
            'id'   => 'nagorikpay_currency_rate',
            'name' => __('Currency Rate to BDT', 'nagorikpay-edd'),
            'desc' => __('Conversion rate used when the store currency is not BDT (e.g. 110 for USD).', 'nagorikpay-edd'),
            'type' => 'text',
            'size' => 'small',
        ),
    );
    return $settings;
});

function nagorikpay_edd_api_key()
{
    return edd_get_option('nagorikpay_api_key', '');
}

function nagorikpay_edd_amount_bdt($amount)
{
    if (strtoupper(edd_get_currency()) === 'BDT') {
        return (float)$amount;
    }
    $rate = (float)edd_get_option('nagorikpay_currency_rate', 0);
    return $rate > 0 ? (float)$amount * $rate : (float)$amount;
}

function nagorikpay_edd_api_post($url, $payload)
{
    $response = wp_remote_post($url, array(
        'timeout' => 30,
        'headers' => array(
            'Content-Type' => 'application/json',
            'API-KEY'      => nagorikpay_edd_api_key(),
        ),
        'body' => wp_json_encode($payload),
    ));

    if (is_wp_error($response)) {
        return array();
    }

    $decoded = json_decode(wp_remote_retrieve_body($response), true);
    return is_array($decoded) ? $decoded : array();
}

/**
 * Process checkout: create the EDD payment, create the NagorikPay payment,
 * then redirect the customer to the NagorikPay payment page.
 */
add_action('edd_gateway_nagorikpay', function ($purchase_data) {
    if (!wp_verify_nonce($purchase_data['gateway_nonce'], 'edd-gateway')) {
        wp_die(__('Nonce verification has failed', 'nagorikpay-edd'), __('Error', 'nagorikpay-edd'), array('response' => 403));
    }

    if (!nagorikpay_edd_api_key()) {
        edd_set_error('nagorikpay_no_key', __('NagorikPay is not configured. Please contact the store owner.', 'nagorikpay-edd'));
        edd_send_back_to_checkout('?payment-mode=' . $purchase_data['post_data']['edd-gateway']);
    }

    $payment_data = array(
        'price'        => $purchase_data['price'],
        'date'         => $purchase_data['date'],
        'user_email'   => $purchase_data['user_email'],
        'purchase_key' => $purchase_data['purchase_key'],
        'currency'     => edd_get_currency(),
        'downloads'    => $purchase_data['downloads'],
        'cart_details' => $purchase_data['cart_details'],
        'user_info'    => $purchase_data['user_info'],
        'status'       => 'pending',
        'gateway'      => 'nagorikpay',
    );

    $payment_id = edd_insert_payment($payment_data);

    if (!$payment_id) {
        edd_record_gateway_error(__('Payment Error', 'nagorikpay-edd'), sprintf(__('Payment creation failed before sending buyer to NagorikPay. Purchase data: %s', 'nagorikpay-edd'), json_encode($payment_data)), $payment_id);
        edd_send_back_to_checkout('?payment-mode=' . $purchase_data['post_data']['edd-gateway']);
    }

    $amount_bdt = nagorikpay_edd_amount_bdt($purchase_data['price']);
    $user_info  = $purchase_data['user_info'];

    $result = nagorikpay_edd_api_post(NAGORIKPAY_EDD_CREATE_URL, array(
        'cus_name'    => trim(($user_info['first_name'] ?? '') . ' ' . ($user_info['last_name'] ?? '')),
        'cus_email'   => $purchase_data['user_email'],
        'amount'      => round($amount_bdt, 2),
        'success_url' => edd_get_success_page_uri(),
        'cancel_url'  => edd_get_checkout_uri(),
        'webhook_url' => add_query_arg('edd-listener', 'nagorikpay', home_url('/')),
        'metadata'    => array(
            'payment_id' => $payment_id,
            'amount_bdt' => round($amount_bdt, 2),
        ),
    ));

    if (empty($result['payment_url'])) {
        edd_update_payment_status($payment_id, 'failed');
        edd_set_error('nagorikpay_create_failed', __('NagorikPay payment could not be created. Please try again.', 'nagorikpay-edd'));
        edd_send_back_to_checkout('?payment-mode=' . $purchase_data['post_data']['edd-gateway']);
    }

    edd_insert_payment_note($payment_id, __('Customer redirected to NagorikPay to complete payment.', 'nagorikpay-edd'));
    wp_redirect($result['payment_url']);
    exit;
});

/**
 * IPN / webhook listener: /?edd-listener=nagorikpay
 *
 * The payment is only completed after (1) the HMAC signature checks out,
 * (2) the transaction is verified server-to-server, and (3) the metadata
 * payment reference and paid BDT amount match. Already-complete payments
 * are never processed twice.
 */
add_action('init', function () {
    if (!isset($_GET['edd-listener']) || $_GET['edd-listener'] !== 'nagorikpay') {
        return;
    }

    $raw_body = file_get_contents('php://input');

    $secret = edd_get_option('nagorikpay_webhook_secret', '');
    if (!$secret) {
        $secret = nagorikpay_edd_api_key();
    }

    $timestamp = isset($_SERVER['HTTP_X_NAGORIKPAY_TIMESTAMP']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_NAGORIKPAY_TIMESTAMP'])) : '';
    $signature = isset($_SERVER['HTTP_X_NAGORIKPAY_SIGNATURE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_NAGORIKPAY_SIGNATURE'])) : '';

    if (!$secret || $timestamp === '' || $signature === '' || abs(time() - (int)$timestamp) > 300) {
        status_header(401);
        exit('Invalid signature');
    }

    $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $raw_body, $secret);
    if (!hash_equals($expected, $signature)) {
        status_header(401);
        exit('Invalid signature');
    }

    $transaction_id = isset($_POST['transactionId']) ? sanitize_text_field(wp_unslash($_POST['transactionId'])) : '';
    if ($transaction_id === '') {
        status_header(422);
        exit('Missing transactionId');
    }

    $verify = nagorikpay_edd_api_post(NAGORIKPAY_EDD_VERIFY_URL, array('transaction_id' => $transaction_id));
    $data   = isset($verify['data']) && is_array($verify['data']) ? $verify['data'] : array();

    if (($verify['status'] ?? '') !== 'success' || strtolower($data['status'] ?? '') !== 'completed') {
        status_header(200);
        exit('Payment not completed');
    }

    $metadata = array();
    if (isset($data['metadata'])) {
        $metadata = is_array($data['metadata']) ? $data['metadata'] : (array)json_decode($data['metadata'], true);
    }

    $payment_id   = isset($metadata['payment_id']) ? (int)$metadata['payment_id'] : 0;
    $expected_bdt = isset($metadata['amount_bdt']) ? (float)$metadata['amount_bdt'] : 0;
    $paid_bdt     = isset($data['amount']) ? (float)$data['amount'] : 0;

    if ($payment_id <= 0 || $expected_bdt <= 0 || $paid_bdt + 0.01 < $expected_bdt) {
        status_header(200);
        exit('Payment or amount mismatch');
    }

    $payment = edd_get_payment($payment_id);
    if (!$payment) {
        status_header(404);
        exit('Payment not found');
    }

    // Idempotent: do not double-process a completed payment.
    if ($payment->status === 'complete' || $payment->status === 'publish') {
        status_header(200);
        exit('Already processed');
    }

    edd_set_payment_transaction_id($payment_id, $transaction_id);
    edd_insert_payment_note($payment_id, sprintf(
        __('NagorikPay payment completed. Transaction ID: %s, Method: %s, Amount: BDT %s', 'nagorikpay-edd'),
        $transaction_id,
        $data['payment_method'] ?? 'nagorikpay',
        number_format($paid_bdt, 2)
    ));
    edd_update_payment_status($payment_id, 'complete');

    status_header(200);
    exit('OK');
});
