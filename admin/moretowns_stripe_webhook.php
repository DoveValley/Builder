<?php
/**
 * admin/moretowns_stripe_webhook.php — Stripe webhook for MoreTowns customer
 * payments (SIGNUP_TRACKING_SPEC.md). Deliberately separate from
 * admin/stripe_webhook.php: that one is agencies paying for the PlusCities
 * platform; this one is a MoreTowns customer paying for their town pages —
 * a different Stripe account (MORETOWNS_STRIPE_WEBHOOK_SECRET, not
 * STRIPE_WEBHOOK_SECRET) and different consequences on a mismatch, so no
 * event-handling code is shared between the two — only the generic
 * signature-verification function (includes/stripe_client.php) is reused.
 *
 * Public, unauthenticated by session — validated by signature instead, same
 * shape as the agency webhook. Unlike that one, this module's side effects
 * (logging activity, moving a customer's stage) are not safe to replay, so
 * every event is claimed via sales_stripe_event_claim() before anything
 * else happens — "ignore repeats of the same event" per the spec.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/../includes/sales_customers.php';

$payload   = file_get_contents('php://input');
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

if (!stripe_verify_webhook_signature($payload, $sigHeader, MORETOWNS_STRIPE_WEBHOOK_SECRET)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_signature']);
    exit;
}

$event = json_decode($payload, true);
if (!is_array($event) || empty($event['type']) || empty($event['id'])) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_payload']);
    exit;
}

$claim = sales_stripe_event_claim($event['id'], $event['type']);
if (!$claim['processed']) {
    // Already handled this exact event before — 200 it anyway so Stripe stops retrying.
    http_response_code(200);
    echo json_encode(['ok' => true, 'already_processed' => true]);
    exit;
}

$type = $event['type'];
$obj  = $event['data']['object'] ?? [];

if ($type === 'checkout.session.completed') {
    $rawReference = (string) ($obj['client_reference_id'] ?? '');
    $leadId = sales_crm_parse_reference($rawReference);
    $lead = $leadId ? sales_get_prospect($leadId) : null;

    $amount = isset($obj['amount_total']) ? ((int) $obj['amount_total']) / 100 : 0.0;
    $payerEmail = (string) ($obj['customer_details']['email'] ?? $obj['customer_email'] ?? '');

    if (!$lead) {
        sales_customer_log_unmatched_payment((string) ($obj['id'] ?? ''), $rawReference, $amount, $payerEmail);
    } else {
        $payment = [
            'stripe_checkout_session_id' => (string) ($obj['id'] ?? ''),
            'stripe_customer_id'         => (string) ($obj['customer'] ?? ''),
            'upfront_paid_at'            => gmdate('Y-m-d H:i:s'),
            // Whatever Stripe actually collected — not assumed to be any fixed
            // amount, since the upfront price can change over time (see
            // Parameters' trade list) or even be $0 for some future offer.
            'upfront_amount'             => $amount,
            'payer_name'                 => (string) ($obj['customer_details']['name'] ?? ''),
            'payer_email'                => $payerEmail,
            'terms_accepted'             => (($obj['consent']['terms_of_service'] ?? '') === 'accepted'),
            // The version in force the day of payment, not whatever's live when
            // someone later reads this record — set by Scott in Parameters once a
            // Terms version is approved (SIGNUP_TRACKING_SPEC.md's own CHECKPOINT).
            'terms_version'              => (string) (sales_crm_settings_get()['terms_version'] ?? ''),
        ];
        sales_customer_ensure_exists($leadId, $payment);
        sales_crm_change_status($leadId, 'won', 'Call to set up towns and services', sales_customer_next_business_day());

        if (!$payment['terms_accepted']) {
            sales_crm_log_activity($leadId, 'customer', '', 'Paid, but Stripe shows the terms were not accepted — needs a manual check.');
        }
    }
} elseif ($type === 'invoice.paid' || $type === 'invoice.payment_failed'
    || $type === 'customer.subscription.created' || $type === 'customer.subscription.deleted') {
    // Part 2 of CUSTOMERS_TAB_SPEC.md (monthly billing events) — not built yet.
    // Claimed and acknowledged so Stripe doesn't retry, but no side effect yet.
}

http_response_code(200);
echo json_encode(['ok' => true]);
