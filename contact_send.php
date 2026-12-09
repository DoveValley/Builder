<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /');
    exit;
}

// Resolve the return path — must be a relative URL on this server
// Strip query string and fragment; block backslash second char (browser normalises /\host → //host)
$rawReturn  = trim($_POST['return_url'] ?? '/');
$_noFrag    = explode('#', $rawReturn, 2)[0];
$_noQuery   = explode('?', $_noFrag, 2)[0];
$returnPath = preg_match('#^/[^/\\\\]#', $rawReturn) ? $_noQuery : '/';
unset($_noFrag, $_noQuery);

function cf_redirect(string $path, string $msg): void {
    header('Location: ' . $path . '?cf_msg=' . $msg);
    exit;
}

// CSRF — a client that never sends its session cookie back gets a fresh,
// empty session on every request, so an unset session token must NOT be
// treated as a match just because the submitted token is also empty.
$sessionToken = $_SESSION['cf_csrf_token'] ?? '';
$token        = $_POST['cf_csrf'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $token)) {
    cf_redirect($returnPath, 'error');
}
// Rotate token after use
$_SESSION['cf_csrf_token'] = bin2hex(random_bytes(32));

// Honeypot — bots fill this, humans don't
if (($_POST['cf_hp'] ?? '') !== '') {
    cf_redirect($returnPath, 'success'); // silent discard
}

// Rate limit: 5 submissions per IP per hour. Stored in a shared file keyed by
// IP, NOT in $_SESSION — a scripted client that drops its session cookie got
// a brand new, empty counter every single request, making the old
// session-based limit a no-op for exactly the traffic it was meant to catch.
$rateFile = dirname(DATA_FILE) . '/.cf_rate_limit.json';
$ipKey    = md5($_SERVER['REMOTE_ADDR'] ?? '');
$now      = time();
$fh       = fopen($rateFile, 'c+');
flock($fh, LOCK_EX);
$rates = json_decode(stream_get_contents($fh) ?: '', true) ?: [];
foreach ($rates as $k => $v) {
    if ($now - ($v['start'] ?? 0) > 3600) unset($rates[$k]); // drop stale entries
}
$rate = $rates[$ipKey] ?? ['count' => 0, 'start' => $now];
if ($now - $rate['start'] > 3600) {
    $rate = ['count' => 0, 'start' => $now];
}
if ($rate['count'] >= 5) {
    flock($fh, LOCK_UN);
    fclose($fh);
    cf_redirect($returnPath, 'limit');
}
$rate['count']++;
$rates[$ipKey] = $rate;
ftruncate($fh, 0);
rewind($fh);
fwrite($fh, json_encode($rates));
flock($fh, LOCK_UN);
fclose($fh);

// Validate required fields
$name    = trim($_POST['cf_name']    ?? '');
$email   = trim($_POST['cf_email']   ?? '');
$phone   = trim($_POST['cf_phone']   ?? '');
$message = trim($_POST['cf_message'] ?? '');

if ($name === '' || $email === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    cf_redirect($returnPath, 'error');
}

$siteVars    = load_data()['site_vars'] ?? [];
$requireTcpa = !empty($siteVars['tcpa_consent'] ?? null);
if ($requireTcpa && ($_POST['cf_tcpa'] ?? '') !== '1') {
    cf_redirect($returnPath, 'error');
}

// Sanitize for email body
$name    = substr(strip_tags($name),    0, 200);
$email   = substr(strip_tags($email),   0, 200);
$phone   = substr(strip_tags($phone),   0, 50);
$message = substr(strip_tags($message), 0, 5000);

// Recipient resolution (multi-site aware): the ACTIVE site's own configured email
// wins — set via the admin (site_vars.email), so each site's form reaches its own
// inbox. Fall back to the global CONTACT_EMAIL constant only if the site has no valid
// email. This keeps a multi-site factory correct without a per-site config file.
$to = '';
$siteEmail = trim($siteVars['email'] ?? '');
if ($siteEmail !== '' && filter_var($siteEmail, FILTER_VALIDATE_EMAIL)) {
    $to = $siteEmail;
} elseif (defined('CONTACT_EMAIL') && CONTACT_EMAIL !== '') {
    $to = CONTACT_EMAIL;
}
if ($to === '') {
    cf_redirect($returnPath, 'error');
}

// Strip CR/LF from any value that will go into a mail header (prevents header injection)
$safeName  = str_replace(["\r", "\n"], '', $name);
$safeEmail = str_replace(["\r", "\n"], '', $email);

$subject = 'New inquiry from ' . $safeName;
$body    = "Name: $name\nEmail: $email\n";
if ($phone !== '') $body .= "Phone: $phone\n";
if ($requireTcpa) $body .= 'TCPA Consent: yes (recorded ' . date('c') . ")\n";
$body   .= "\nMessage:\n$message\n";

$host    = preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
$headers = implode("\r\n", [
    'From: noreply@' . $host,
    'Reply-To: ' . $safeEmail,
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: PHP/' . PHP_VERSION,
]);

if (!mail($to, $subject, $body, $headers)) {
    cf_redirect($returnPath, 'error');
}

cf_redirect($returnPath, 'success');
