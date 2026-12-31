<?php
/**
 * admin/sales_parameters.php — the mailer letter's business settings
 * (price per trade, setup-fee waiver, the Midway Press quote, calendar link,
 * sender phone), each trade's Stripe payment link, the Terms version in
 * force, and the sign-up/thank-you message templates — all editable here
 * instead of a code file. Backed by sales_crm_settings_get()/_save()
 * (includes/sales_crm.php), one JSON blob in the sales_settings table.
 *
 * The Stripe secret key / webhook signing secret fields on this page are a
 * different, file-based mechanism (admin/sales_parameters_save.php writes
 * them straight to chmod-600 dotfiles, never into this JSON blob) — see that
 * file's own docblock.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sales_prospecting.php';
require_once __DIR__ . '/../includes/sales_crm.php';
require_once __DIR__ . '/lpc_admin_layout.php';

if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit; }
if (lpc_current_actor_role() !== 'super_admin') {
    header('Location: pluscities_clients.php?msg=error:Sales+prospecting+is+managed+by+the+platform+only');
    exit;
}
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

$alert = null;
if (!empty($_GET['msg'])) {
    $raw = $_GET['msg'];
    if (strpos($raw, ':') !== false) {
        [$type, $text] = explode(':', $raw, 2);
        if (in_array($type, ['success', 'error'], true)) $alert = ['type' => $type, 'text' => $text];
    }
}

$settings = sales_crm_settings_get();

// Never read the actual secret values into this page — only whether a
// non-empty one is currently on disk, so the form can say "already set"
// without ever putting the real value back into the HTML it renders.
$mtStripeKeySet = MORETOWNS_STRIPE_SECRET_KEY !== '';
$mtStripeWhSecSet = MORETOWNS_STRIPE_WEBHOOK_SECRET !== '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Parameters — Sales — PlusCities</title>
<link rel="stylesheet" href="../assets/css/style.css">
<?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
<?php lpc_admin_head_assets(); ?>
<style>
.scrm-params-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:14px;}
.scrm-params-field label{display:block;font-size:.78rem;font-weight:600;margin-bottom:4px;color:var(--pc-muted,#52607a);}
.scrm-params-field input[type=text],.scrm-params-field input[type=number]{width:100%;padding:6px 8px;border:1px solid var(--pc-line,#e2e8f2);border-radius:6px;font-size:.85rem;}
.scrm-trade-row{display:grid;grid-template-columns:1.4fr 1fr 1fr auto;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid var(--pc-line,#e2e8f2);}
.scrm-trade-row:last-child{border-bottom:none;}
</style>
</head>
<?php lpc_admin_open('sales', 'Sales'); ?>
<?php pluscities_sales_subtabs('parameters'); ?>

<?php if ($alert): ?>
<div class="alert alert-<?= h($alert['type']) ?>"><?= h($alert['text']) ?></div>
<?php endif; ?>

<form method="post" action="sales_parameters_save.php">
<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

<div class="pc-card" style="margin-bottom:14px;">
    <h3 style="margin-top:0;">Price per trade</h3>
    <p style="font-size:.82rem;color:var(--pc-muted,#52607a);margin-top:0;">What the letter's "What it costs" line shows, by lead niche. The waiver count below applies to every trade with its box checked.</p>
    <?php foreach ($settings['trades'] as $nicheKey => $trade): ?>
    <div class="scrm-trade-row">
        <div><strong><?= h($trade['label']) ?></strong><div style="font-size:.72rem;color:var(--pc-muted,#52607a);"><?= h($nicheKey) ?></div></div>
        <div class="scrm-params-field"><label>Price / month ($)</label>
            <input type="number" min="0" step="1" name="trade_price[<?= h($nicheKey) ?>]" value="<?= (int) $trade['price'] ?>">
        </div>
        <div class="scrm-params-field"><label>&nbsp;</label>
            <label style="display:flex;align-items:center;gap:6px;font-weight:400;font-size:.82rem;">
                <input type="checkbox" name="trade_setup_fee_waived[<?= h($nicheKey) ?>]" value="1" <?= !empty($trade['setup_fee_waived']) ? 'checked' : '' ?>>
                Waive setup fee
            </label>
        </div>
        <div></div>
    </div>
    <div class="scrm-params-field" style="margin:-4px 0 10px;">
        <label>Stripe payment link for this price (made in Stripe's dashboard, pasted here)</label>
        <input type="text" name="trade_stripe_link[<?= h($nicheKey) ?>]" value="<?= h($trade['stripe_link'] ?? '') ?>" placeholder="https://buy.stripe.com/...">
    </div>
    <?php endforeach; ?>
    <div class="scrm-params-field" style="max-width:220px;margin-top:10px;">
        <label>Setup fee waived for the first N companies</label>
        <input type="number" min="1" step="1" name="setup_fee_waived_count" value="<?= (int) $settings['setup_fee_waived_count'] ?>">
    </div>
</div>

<div class="pc-card" style="margin-bottom:14px;">
    <h3 style="margin-top:0;">Quote</h3>
    <label style="display:flex;align-items:center;gap:6px;font-size:.84rem;margin-bottom:10px;">
        <input type="checkbox" name="quote_enabled" value="1" <?= !empty($settings['quote_enabled']) ? 'checked' : '' ?>>
        Show the quote on the letter
    </label>
    <div class="scrm-params-grid">
        <div class="scrm-params-field"><label>Quote text</label><input type="text" name="quote_text" value="<?= h($settings['quote_text']) ?>"></div>
        <div class="scrm-params-field"><label>Attributed to</label><input type="text" name="quote_name" value="<?= h($settings['quote_name']) ?>"></div>
    </div>
</div>

<div class="pc-card" style="margin-bottom:14px;">
    <h3 style="margin-top:0;">Calendar &amp; phone</h3>
    <div class="scrm-params-grid">
        <div class="scrm-params-field"><label>Calendar link</label><input type="text" name="calendar_link" value="<?= h($settings['calendar_link']) ?>" placeholder="calendly.com/moretowns"></div>
        <div class="scrm-params-field"><label>Sender phone</label><input type="text" name="sender_phone" value="<?= h($settings['sender_phone']) ?>" placeholder="214-663-3693"></div>
    </div>
    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);">The calendar QR code on the letter is generated fresh from this link every time a letter is printed — change the link here and the QR updates automatically, nothing to regenerate by hand.</p>
</div>

<div class="pc-card" style="margin-bottom:14px;">
    <h3 style="margin-top:0;">Sign-up &amp; Terms</h3>
    <div class="scrm-params-field" style="max-width:260px;">
        <label>Terms version in force (the effective date on the live Terms page)</label>
        <input type="text" name="terms_version" value="<?= h($settings['terms_version']) ?>" placeholder="e.g. 2027-01-05">
    </div>
    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:4px 0 14px;">Stamped onto every customer's record the day they pay, so it stays correct for them even after this changes. Only update this once a new Terms version is approved — SIGNUP_TRACKING_SPEC.md's own checkpoint.</p>
    <div class="scrm-params-field" style="margin-bottom:12px;">
        <label>Sign-up text (Copy message on a lead's company page fills in {first name}/{town}/{link}/{price})</label>
        <textarea name="signup_message" rows="7" style="width:100%;padding:8px;border:1px solid var(--pc-line,#e2e8f2);border-radius:6px;font-size:.85rem;"><?= h($settings['signup_message']) ?></textarea>
    </div>
    <div class="scrm-params-field">
        <label>Thank-you text (fills in {first name}/{day})</label>
        <textarea name="thankyou_message" rows="3" style="width:100%;padding:8px;border:1px solid var(--pc-line,#e2e8f2);border-radius:6px;font-size:.85rem;"><?= h($settings['thankyou_message']) ?></textarea>
    </div>
</div>

<div class="pc-card" style="margin-bottom:14px;">
    <h3 style="margin-top:0;">Stripe keys (MoreTowns customer billing)</h3>
    <p style="font-size:.82rem;color:var(--pc-muted,#52607a);margin-top:0;">
        A separate Stripe account from the one PlusCities agencies pay through — this one is for
        MoreTowns customers paying for their pages. These fields never show a saved value back to
        you; they only say whether one is currently on file. Leave a field blank and save to keep
        whatever's already set — nothing is cleared unless you type a new value.
    </p>
    <div class="scrm-params-grid">
        <div class="scrm-params-field">
            <label>Secret key (<?= $mtStripeKeySet ? 'a key is currently saved' : 'not set yet' ?>)</label>
            <input type="password" name="moretowns_stripe_secret_key" autocomplete="off" placeholder="<?= $mtStripeKeySet ? 'Leave blank to keep the saved key' : 'sk_test_...' ?>">
        </div>
        <div class="scrm-params-field">
            <label>Webhook signing secret (<?= $mtStripeWhSecSet ? 'a secret is currently saved' : 'not set yet' ?>)</label>
            <input type="password" name="moretowns_stripe_webhook_secret" autocomplete="off" placeholder="<?= $mtStripeWhSecSet ? 'Leave blank to keep the saved secret' : 'whsec_...' ?>">
        </div>
    </div>
    <p style="font-size:.78rem;color:var(--pc-muted,#52607a);margin:4px 0 0;">
        Use a <strong>test-mode</strong> key (<code>sk_test_...</code>) until the Part 1 checkpoint is
        approved — never a live key (<code>sk_live_...</code>/<code>rk_live_...</code>) this early.
    </p>
</div>

<button type="submit" class="pc-btn pc-btn-lime">Save parameters</button>
</form>
</body>
</html>
