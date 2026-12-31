<?php
/**
 * admin/client_login.php — a real, independent login for the `end_client`
 * role (SIGNUP_TRACKING_SPEC.md / CUSTOMERS_TAB_SPEC.md's "client call
 * dashboard"). Every prior use of `end_client` was a super_admin/agency_admin
 * impersonating a client from inside the admin panel — nobody has ever
 * typed in their own client password before, because nothing set one. This
 * is that missing piece, built against lpc_actor_is_authenticated()'s own
 * `client_logged_in` flag, which already existed with nothing wired to it.
 *
 * Mirrors admin/agency_login.php's security shape exactly: CSRF token,
 * 10-attempts/15-min brute-force lock, Cloudflare Turnstile.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

if (lpc_actor_is_authenticated()) {
    header('Location: client_portal.php');
    exit;
}

$error = '';

if (empty($_SESSION['client_login_csrf_token'])) {
    $_SESSION['client_login_csrf_token'] = bin2hex(random_bytes(32));
}
$loginCsrfToken = $_SESSION['client_login_csrf_token'];

$ipKey    = 'client_login_attempts_' . md5($_SERVER['REMOTE_ADDR'] ?? '');
$attempts = $_SESSION[$ipKey] ?? ['count' => 0, 'first' => time()];
if (time() - $attempts['first'] > 900) {
    $attempts = ['count' => 0, 'first' => time()];
}
$locked = $attempts['count'] >= 10;
$turnstileSiteKey = lpc_turnstile_keys()['site_key'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['client_login_csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired — please try again.';
        $_SESSION['client_login_csrf_token'] = bin2hex(random_bytes(32));
        $loginCsrfToken = $_SESSION['client_login_csrf_token'];
    } elseif ($locked) {
        $error = 'Too many failed attempts. Please wait 15 minutes before trying again.';
    } elseif (!lpc_verify_turnstile((string) ($_POST['cf-turnstile-response'] ?? ''))) {
        $error = 'Verification failed — please try again.';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $client   = pluscities_client_find_by_username($username);

        if ($client && pluscities_client_verify_password((string) $client['client_id'], $password)) {
            if (($client['status'] ?? 'active') !== 'active') {
                $error = 'This account is not currently active.';
            } else {
                session_regenerate_id(true);
                $_SESSION[$ipKey] = ['count' => 0, 'first' => time()];
                $_SESSION['client_logged_in'] = true;
                $_SESSION['actor_role']       = 'end_client';
                $_SESSION['agency_id']        = $client['agency_id'] ?? null;
                $_SESSION['client_id']        = $client['client_id'];
                $_SESSION['csrf_token']       = bin2hex(random_bytes(32));
                header('Location: client_portal.php');
                exit;
            }
        } else {
            $attempts['count']++;
            $_SESSION[$ipKey] = $attempts;
            $remaining = 10 - $attempts['count'];
            $error = $remaining > 0
                ? 'Invalid username or password. (' . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' remaining)'
                : 'Too many failed attempts. Please wait 15 minutes.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Client Login - <?= h(SITE_TITLE) ?></title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <?php $_adminCssMtime = css_minify_to(__DIR__ . '/../assets/css/admin.src.css', __DIR__ . '/../assets/css/admin.css'); ?>
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int) $_adminCssMtime ?>">
    <?php if ($turnstileSiteKey !== ''): ?>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <?php endif; ?>
</head>
<body class="admin-body">
    <div class="login-wrapper">
        <div class="card login-card">
            <h1>Client Login</h1>

            <?php if ($error): ?>
                <div class="alert alert-error"><?= h($error) ?></div>
            <?php endif; ?>

            <?php if ($locked): ?>
                <p style="text-align:center;color:#888;font-size:0.9rem;">Login is temporarily locked.</p>
            <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h($loginCsrfToken) ?>">
                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" required autofocus autocomplete="username">
                </div>
                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" required autocomplete="current-password">
                </div>
                <?php if ($turnstileSiteKey !== ''): ?>
                <div class="cf-turnstile" data-sitekey="<?= h($turnstileSiteKey) ?>" style="margin-bottom:14px;"></div>
                <?php endif; ?>
                <button type="submit" class="btn" style="width:100%;">Log In</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
