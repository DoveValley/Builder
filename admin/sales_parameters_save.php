<?php
/** admin/sales_parameters_save.php — POST handler for admin/sales_parameters.php. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';

if (empty($_SESSION['admin_logged_in']) || lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: sales_parameters.php'); exit; }

$token = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    header('Location: sales_parameters.php?msg=error:Invalid+request+token'); exit;
}

$settings = sales_crm_settings_get();

foreach ($settings['trades'] as $nicheKey => &$trade) {
    $trade['price'] = max(0, (int) ($_POST['trade_price'][$nicheKey] ?? $trade['price']));
    $trade['setup_fee_waived'] = isset($_POST['trade_setup_fee_waived'][$nicheKey]);
    $trade['stripe_link'] = trim((string) ($_POST['trade_stripe_link'][$nicheKey] ?? ($trade['stripe_link'] ?? '')));
}
unset($trade);

$settings['setup_fee_waived_count'] = max(1, (int) ($_POST['setup_fee_waived_count'] ?? $settings['setup_fee_waived_count']));
$settings['quote_enabled'] = isset($_POST['quote_enabled']);
$settings['quote_text'] = trim((string) ($_POST['quote_text'] ?? ''));
$settings['quote_name'] = trim((string) ($_POST['quote_name'] ?? ''));
$settings['calendar_link'] = trim((string) ($_POST['calendar_link'] ?? ''));
$settings['sender_phone'] = trim((string) ($_POST['sender_phone'] ?? ''));
$settings['terms_version'] = trim((string) ($_POST['terms_version'] ?? ''));
$settings['signup_message'] = (string) ($_POST['signup_message'] ?? $settings['signup_message']);
$settings['thankyou_message'] = (string) ($_POST['thankyou_message'] ?? $settings['thankyou_message']);

$ok = sales_crm_settings_save($settings);

/**
 * Stripe keys never go through sales_crm_settings_save()'s JSON blob — they
 * get written straight to the same chmod-600 dotfiles config.php already
 * reads (same file-then-env pattern as every other API key in this app).
 * A blank field means "leave the saved one alone," never "clear it" — so
 * saving every OTHER parameter on this page can't accidentally wipe a key.
 * Hard-blocks a live key from ever being saved through this form at all —
 * this project's own history is a live Stripe key landing in chat multiple
 * times; the form itself should refuse one, not just warn about it.
 */
$keyError = '';
$secretKey = trim((string) ($_POST['moretowns_stripe_secret_key'] ?? ''));
if ($secretKey !== '') {
    if (strpos($secretKey, 'sk_live_') === 0 || strpos($secretKey, 'rk_live_') === 0) {
        $keyError = 'Refused to save a live Stripe key here — use a sk_test_... key until the Part 1 checkpoint is approved.';
    } else {
        file_put_contents(BASE_DIR . '/.moretowns_stripe_secret_key', $secretKey);
        chmod(BASE_DIR . '/.moretowns_stripe_secret_key', 0600);
    }
}

$webhookSecret = trim((string) ($_POST['moretowns_stripe_webhook_secret'] ?? ''));
if ($webhookSecret !== '' && $keyError === '') {
    file_put_contents(BASE_DIR . '/.moretowns_stripe_webhook_secret', $webhookSecret);
    chmod(BASE_DIR . '/.moretowns_stripe_webhook_secret', 0600);
}

if ($keyError !== '') {
    header('Location: sales_parameters.php?msg=error:' . rawurlencode($keyError));
} else {
    header('Location: sales_parameters.php?msg=' . ($ok ? 'success:Parameters+saved' : 'error:Save+failed'));
}
