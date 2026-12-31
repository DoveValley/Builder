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
header('Location: sales_parameters.php?msg=' . ($ok ? 'success:Parameters+saved' : 'error:Save+failed'));
