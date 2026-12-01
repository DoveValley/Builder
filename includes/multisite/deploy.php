<?php
/**
 * FTP deploy core (Phase 0c).
 *
 * Extracted from admin/deploy_ftp.php so the same incremental upload can be driven
 * by the admin SSE endpoint and the multisite CLI worker. Behavior is preserved
 * verbatim; the only decoupling is that FTP config + the manifest path are passed
 * in (from a stored deploy.json in the endpoint, or from the params row + the
 * per-domain manifest in the worker), and progress goes through includes/progress.php.
 *
 * Incremental: uploads only files whose md5 differs from the manifest, then rewrites
 * the manifest. For ephemeral multisite builds the manifest must live OUTSIDE the
 * temp build dir (which is deleted each run) — e.g.
 * sites/{master}/multisite/manifests/{domain}.json — or every redeploy re-uploads all.
 */

/** Ensure a remote directory path exists, creating each segment once. */
function ms_ftp_ensure_dir($conn, string $remotePath, array &$createdDirs): void {
    if (isset($createdDirs[$remotePath])) return;
    $parts = explode('/', ltrim($remotePath, '/'));
    $cur   = '';
    foreach ($parts as $part) {
        if ($part === '') continue;
        $cur .= '/' . $part;
        if (!isset($createdDirs[$cur])) {
            @ftp_mkdir($conn, $cur);
            $createdDirs[$cur] = true;
        }
    }
}

/**
 * Upload a set of files over SFTP using the vendored phpseclib (pure PHP).
 *
 * Used when deploy config specifies ftp_protocol=sftp. We deliberately do NOT
 * use curl's sftp:// here: this host's curl (8.5 + libssh) can't accept an SSH
 * host key (no known_hosts, and CURLOPT_SSH_HOSTKEYFUNCTION only works with the
 * libssh backend on curl >= 8.6). phpseclib has no such limitation — it connects
 * trust-on-first-use, the same no-verify posture as the FTP path, and needs no
 * PHP extension. One SFTP session is opened and reused for the whole push.
 *
 * Remote paths are HOME-relative (no leading slash) so a configured path like
 * '/public_html' means the docroot under the login user's home, matching the
 * FTP path field's meaning rather than the server's filesystem root.
 *
 * @return bool  false = fatal (library missing / couldn't connect / auth failed).
 *               Per-file failures increment $failed but do not abort.
 */
function ms_sftp_upload_all(string $host, int $port, string $user, string $pass, string $path,
                            array $toUpload, int $ftpTotal,
                            array &$newManifest, int &$uploaded, int &$failed): bool {
    require_once __DIR__ . '/../vendor/autoload.php';
    if (!class_exists('phpseclib3\\Net\\SFTP')) {
        progress_log('SFTP library (phpseclib) not found in includes/vendor/.', 'fatal');
        return false;
    }

    progress_log("Connecting to sftp://{$host}:{$port}…");
    try {
        $sftp = new \phpseclib3\Net\SFTP($host, $port, 30);
        if (!$sftp->login($user, $pass)) {
            progress_log('SFTP login failed — check credentials.', 'fatal');
            return false;
        }
    } catch (\Throwable $e) {
        progress_log('SFTP connection failed: ' . $e->getMessage(), 'fatal');
        return false;
    }
    progress_log('Connected.');

    // Home-relative base (no leading slash): phpseclib resolves relative paths
    // against the login cwd (the user's home), matching the FTP path semantics.
    $base = trim($path, '/');
    $createdDirs = [];

    foreach ($toUpload as $rel => $info) {
        $remoteFile = ($base !== '' ? $base . '/' : '') . $rel;
        $remoteDir  = dirname($remoteFile);

        // phpseclib throws (not returns false) on protocol errors and mid-transfer
        // disconnects — unlike ftp_put(). Catch so one bad file / a dropped link
        // degrades to a per-file failure + manifest save, the same as the FTP path,
        // instead of a fatal uncaught error that loses all progress.
        try {
            if ($remoteDir !== '.' && !isset($createdDirs[$remoteDir])) {
                $sftp->mkdir($remoteDir, -1, true); // recursive; harmless if it exists
                $createdDirs[$remoteDir] = true;
            }
            $ok = $sftp->put($remoteFile, $info['path'], \phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE);
        } catch (\Throwable $e) {
            $ok = false;
            progress_log("Failed:   {$rel} — {$e->getMessage()}", 'error');
        }

        if ($ok) {
            $newManifest[$rel] = $info['hash'];
            $uploaded++;
            progress_log("Uploaded: {$rel}");
        } else {
            $failed++;
            if (empty($e)) progress_log("Failed:   {$rel}", 'error'); // non-exception put() failure
        }
        unset($e);
        progress_tick($uploaded + $failed, $ftpTotal);

        // A dropped connection makes every remaining put() fail the same way —
        // stop early rather than grind through the whole list. Count the files we
        // never got to as failures so the caller sees an incomplete deploy (a
        // drop right after a successful put would otherwise report 0 failed).
        if (!$sftp->isConnected()) {
            $remaining = $ftpTotal - ($uploaded + $failed);
            if ($remaining > 0) $failed += $remaining;
            progress_log("SFTP connection lost — {$remaining} file(s) not uploaded.", 'error');
            break;
        }
    }

    return true;
}

/**
 * Open + authenticate a phpseclib SFTP session from a deploy config array.
 *
 * Shared by the audit / delete endpoints so they speak SFTP exactly the way
 * ms_sftp_upload_all() does (same host/port normalization, trust-on-first-use).
 * Returns the connected SFTP object, or null with $err set on any failure.
 *
 * @return \phpseclib3\Net\SFTP|null
 */
function ms_sftp_open(array $cfg, int $timeout = 20, ?string &$err = null) {
    $err = null;
    require_once __DIR__ . '/../vendor/autoload.php';
    if (!class_exists('phpseclib3\\Net\\SFTP')) {
        $err = 'SFTP library (phpseclib) not found in includes/vendor/.';
        return null;
    }
    $host = preg_replace('#^s?ftps?://#i', '', trim($cfg['ftp_host'] ?? ''));
    $port = (int)($cfg['ftp_port'] ?? 0) ?: 22;
    $user = $cfg['ftp_user'] ?? '';
    $pass = $cfg['ftp_pass'] ?? '';
    if ($host === '' || $user === '' || $pass === '') { $err = 'SFTP credentials incomplete.'; return null; }
    try {
        $sftp = new \phpseclib3\Net\SFTP($host, $port, $timeout);
        if (!$sftp->login($user, $pass)) { $err = 'SFTP login failed — check credentials.'; return null; }
    } catch (\Throwable $e) {
        $err = 'SFTP connection failed: ' . $e->getMessage();
        return null;
    }
    return $sftp;
}

/**
 * Recursively list a remote SFTP tree for the audit. Fills $files[relPath]=size
 * and $dirs[]=relPath, both relative to $base (the home-relative deploy root),
 * so the result reconciles 1:1 with what ms_sftp_upload_all() pushed. rawlist()
 * type codes: 2 = NET_SFTP_TYPE_DIRECTORY, 1 = NET_SFTP_TYPE_REGULAR.
 */
function ms_sftp_walk($sftp, string $base, string $sub, array &$files, array &$dirs): void {
    $dir = $sub === '' ? ($base === '' ? '.' : $base) : (($base === '' ? '' : $base . '/') . $sub);
    $list = @$sftp->rawlist($dir);
    if (!is_array($list)) return;
    foreach ($list as $name => $attrs) {
        if ($name === '.' || $name === '..') continue;
        $rel  = $sub === '' ? $name : $sub . '/' . $name;
        $type = (int)($attrs['type'] ?? 0);
        if ($type === 2) {
            $dirs[] = $rel;
            ms_sftp_walk($sftp, $base, $rel, $files, $dirs);
        } elseif ($type === 1) {
            $files[$rel] = (int)($attrs['size'] ?? 0);
        }
    }
}

/**
 * Recursively delete everything UNDER $dir (but not $dir itself) over SFTP.
 * Mirrors the FTP force-delete: files are removed individually and counted,
 * emptied directories are rmdir'd. $log is called as $log(string $msg, string
 * $type) for progress ('log') and per-item failures ('warn'). Per-item errors
 * are caught so one bad entry never aborts the whole sweep.
 */
function ms_sftp_delete_tree($sftp, string $dir, callable $log, int &$deleted, int &$failed): void {
    try {
        $list = $sftp->rawlist($dir === '' ? '.' : $dir);
    } catch (\Throwable $e) {
        // e.g. the SFTP subsystem never started (restricted shell) or the path is
        // unreadable — report the real reason instead of letting it kill the stream.
        $failed++;
        $log('Failed to list ' . ($dir !== '' ? $dir : '~') . ' — ' . $e->getMessage(), 'warn');
        return;
    }
    if (!is_array($list)) return;
    foreach ($list as $name => $attrs) {
        if ($name === '.' || $name === '..') continue;
        $full = ($dir === '' || $dir === '.') ? $name : $dir . '/' . $name;
        $type = (int)($attrs['type'] ?? 0);
        try {
            if ($type === 2) {
                ms_sftp_delete_tree($sftp, $full, $log, $deleted, $failed);
                if (!$sftp->rmdir($full)) { $failed++; $log("Failed to remove dir: {$full}", 'warn'); }
            } else {
                if ($sftp->delete($full, false)) {
                    $deleted++;
                    if ($deleted % 20 === 0) $log("Deleted {$deleted} files…", 'log');
                } else {
                    $failed++; $log("Failed: {$full}", 'warn');
                }
            }
        } catch (\Throwable $e) {
            $failed++; $log("Failed: {$full} — {$e->getMessage()}", 'warn');
        }
    }
}

/**
 * Parse one line of an FTP LIST/rawlist response into ['type'=>'-'|'d'|'l', 'name'=>string],
 * or null if the line doesn't match a known format. Shared by ms_ftp_delete_tree() —
 * extracted rather than duplicated between the single-site force-delete endpoint and the
 * per-batch-domain wipe below, both of which need to walk a raw FTP listing the same way.
 */
function ms_ftp_parse_list_entry(string $item): ?array {
    $item = rtrim($item, "\r\n ");
    if ($item === '') return null;

    // UNIX: -rw-r--r-- 1 user group 12345 Jun 27 10:00 name
    if (preg_match('/^([-dl])\S*\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\w+\s+[\d:]+\s+[\d:]+\s+(.+)$/', $item, $m)) {
        return ['type' => $m[1], 'name' => trim($m[3])];
    }
    // UNIX variant (fewer columns, e.g. some shared hosts):
    if (preg_match('/^([-dl])\S*\s+\d+\s+\S+\s+\S+\s+(\d+)\s+.{6,15}\s+(.+)$/', $item, $m)) {
        return ['type' => $m[1], 'name' => trim($m[3])];
    }
    // Windows/IIS: 06-27-26  10:00AM  <DIR>  name
    if (preg_match('/^\d{2}-\d{2}-\d{2,4}\s+\d+:\d+[AP]M\s+(<DIR>|\d+)\s+(.+)$/', $item, $m)) {
        return ['type' => $m[1] === '<DIR>' ? 'd' : '-', 'name' => trim($m[2])];
    }
    return null;
}

/**
 * Recursively list everything under the FTP connection's CURRENT working
 * directory — the SFTP walk above's counterpart, same chdir-based approach as
 * ms_ftp_delete_tree() (non-destructive here) for the same chroot reason: some
 * hosts reject an absolute-path listing but accept one built from relative
 * chdir's. Fills $files[relPath] = true.
 */
function ms_ftp_walk($conn, string $sub, array &$files): void {
    $raw = @ftp_rawlist($conn, '.');
    if (!is_array($raw)) return;
    foreach ($raw as $item) {
        $e = ms_ftp_parse_list_entry($item);
        if (!$e || $e['name'] === '.' || $e['name'] === '..') continue;
        $rel = $sub === '' ? $e['name'] : $sub . '/' . $e['name'];
        if ($e['type'] === 'd') {
            if (@ftp_chdir($conn, $e['name'])) {
                ms_ftp_walk($conn, $rel, $files);
                @ftp_chdir($conn, '..');
            }
        } else {
            $files[$rel] = true;
        }
    }
}

/**
 * Independent, read-only confirmation of what actually landed remotely after
 * deploy_site() — over a FRESH connection, since deploy_site()'s own connection
 * may already be dead by the time this runs (exactly the case this exists to
 * catch: an FTP drop mid-upload). Lists the real remote tree and compares it
 * against every file the LOCAL build has — not just what this run attempted to
 * send, so a file that was already correctly on the server from an earlier run
 * is covered too, not only this run's own targets.
 *
 * Found needed 2026-10-28: a connection dropped mid-upload, deploy_site()
 * correctly counted the failure, but nothing after it ever independently
 * confirmed the SITE was actually complete — 16 files stayed missing on a live
 * box while every later status check read the domain as fully uploaded.
 *
 * `ok` is null, not false, when verification itself could not run (e.g. the
 * second connection also failed) — that means "unknown", never "confirmed
 * broken". A check that can't run must not read as a worse result than one
 * that ran and found nothing wrong.
 *
 * @param array    $ftp   same shape as deploy_site()'s
 * @param string   $path  the resolved remote base path deploy_site() just used
 * @param string[] $local every relative path the local build has
 * @return array{ok:?bool, missing:string[], remote_count:int, error?:string}
 */
function ms_verify_deploy(array $ftp, string $path, array $local): array {
    $protocol = strtolower(trim($ftp['ftp_protocol'] ?? 'ftp')) === 'sftp' ? 'sftp' : 'ftp';
    $remote = [];

    if ($protocol === 'sftp') {
        $err = null;
        $sftp = ms_sftp_open($ftp, 20, $err);
        if (!$sftp) return ['ok' => null, 'missing' => [], 'remote_count' => 0, 'error' => $err];
        $dirs = [];
        ms_sftp_walk($sftp, $path === '' ? '/public_html' : $path, '', $remote, $dirs);
    } else {
        if (!function_exists('ftp_connect')) {
            return ['ok' => null, 'missing' => [], 'remote_count' => 0, 'error' => 'No FTP extension.'];
        }
        $host = preg_replace('#^s?ftps?://#i', '', trim($ftp['ftp_host'] ?? ''));
        $port = (int) ($ftp['ftp_port'] ?? 0) ?: 21;
        $conn = @ftp_connect($host, $port, 20);
        if (!$conn || !@ftp_login($conn, $ftp['ftp_user'] ?? '', $ftp['ftp_pass'] ?? '')) {
            return ['ok' => null, 'missing' => [], 'remote_count' => 0, 'error' => 'Could not reconnect to verify.'];
        }
        @ftp_pasv($conn, true);
        if ($path !== '' && !@ftp_chdir($conn, $path)) {
            @ftp_close($conn);
            return ['ok' => null, 'missing' => [], 'remote_count' => 0, 'error' => "Could not enter {$path} to verify."];
        }
        ms_ftp_walk($conn, '', $remote);
        @ftp_close($conn);
    }

    $missing = [];
    foreach ($local as $rel) if (!isset($remote[$rel])) $missing[] = $rel;
    return ['ok' => empty($missing), 'missing' => $missing, 'remote_count' => count($remote)];
}

/**
 * Recursively delete everything under the FTP connection's CURRENT working directory
 * (not the directory itself). Mirrors ms_sftp_delete_tree() exactly — same $log(msg,
 * type) callback shape ('log' for progress, 'warn' for per-item failures) — so a caller
 * can wipe either protocol through the same interface.
 *
 * Chdir-based rather than path-based: on a chrooted FTP server (e.g. Hostinger
 * Pure-FTPd) DELE/RMD/CWD reject an absolute path built from the configured remote
 * path, but accept a bare name once you're actually inside the directory — the same
 * reason ms_detect_remote_path() exists. The caller chdirs into the target once, this
 * walks down from there using only relative names.
 */
function ms_ftp_delete_tree($conn, callable $log, int &$deleted, int &$failed): void {
    $raw = @ftp_rawlist($conn, '.');
    if (!is_array($raw)) {
        // ms_sftp_delete_tree()'s twin counts this as a failure and logs it — this one
        // silently returned, under-reporting $failed back to the caller (ms_wipe_remote(),
        // and from there the "did the wipe actually succeed" gate in upload_sites.php).
        $failed++;
        $log('Failed to list ' . (@ftp_pwd($conn) ?: '.') . ' — rawlist failed.', 'warn');
        return;
    }

    $entries = [];
    foreach ($raw as $item) {
        $e = ms_ftp_parse_list_entry($item);
        if (!$e) continue;
        if ($e['name'] === '.' || $e['name'] === '..') continue;
        $entries[] = $e;
    }

    foreach ($entries as $e) {
        $name = $e['name'];
        if ($e['type'] === 'd') {
            if (@ftp_chdir($conn, $name)) {
                ms_ftp_delete_tree($conn, $log, $deleted, $failed);
                @ftp_chdir($conn, '..');
                // The SFTP twin counts+logs a failed rmdir; this one silently dropped it.
                if (!@ftp_rmdir($conn, $name)) {
                    $failed++;
                    $log('Failed to remove dir: ' . (@ftp_pwd($conn) ?: '') . "/{$name}", 'warn');
                }
            } else {
                $failed++;
                $log('Failed to enter dir: ' . (@ftp_pwd($conn) ?: '') . "/{$name}", 'warn');
            }
        } else {
            if (@ftp_delete($conn, $name)) {
                $deleted++;
                if ($deleted % 20 === 0) $log("Deleted {$deleted} files…", 'log');
            } else {
                $failed++;
                $log('Failed: ' . (@ftp_pwd($conn) ?: '') . "/{$name}", 'warn');
            }
        }
    }
}

/**
 * Delete every file under a site's remote deploy path, over whichever protocol its
 * $ftp config specifies — same host/port/path resolution as deploy_site(), so a wipe
 * always targets exactly the directory a matching upload would use.
 *
 * Deliberately does NOT touch the local manifest — deleting the remote files and
 * forgetting what was uploaded are two separate facts, and a caller that wipes without
 * also clearing the manifest would have deploy_site() wrongly skip re-sending files it
 * thinks are already there. Callers that want "wipe, then re-upload everything" must
 * clear the manifest themselves as a second, explicit step.
 *
 * @param array $ftp  Same shape as deploy_site()'s $ftp: ftp_host/protocol/port/user/pass/path/passive.
 * @return array ['status'=>'done'|'fatal', 'deleted'=>int, 'failed'=>int, 'msg'=>string]
 */
function ms_wipe_remote(array $ftp): array {
    $host     = preg_replace('#^s?ftps?://#i', '', trim($ftp['ftp_host'] ?? ''));
    $protocol = strtolower(trim($ftp['ftp_protocol'] ?? 'ftp')) === 'sftp' ? 'sftp' : 'ftp';
    $port     = (int) ($ftp['ftp_port'] ?? 0);
    if ($port < 1) $port = ($protocol === 'sftp' ? 22 : 21);
    $user      = $ftp['ftp_user'] ?? '';
    $pass      = $ftp['ftp_pass'] ?? '';
    $pathGiven = trim((string) ($ftp['ftp_path'] ?? ''));
    $path      = $pathGiven !== '' ? rtrim($pathGiven, '/') : null;
    $pasvRaw   = strtolower(trim((string) ($ftp['ftp_passive'] ?? '')));
    $passive   = !in_array($pasvRaw, ['0', 'no', 'false', 'off', 'active'], true);

    $protoLabel = strtoupper($protocol);
    if ($host === '' || $user === '' || $pass === '') {
        progress_log("{$protoLabel} credentials incomplete.", 'fatal');
        return ['status' => 'fatal', 'deleted' => 0, 'failed' => 0, 'msg' => "{$protoLabel} credentials incomplete."];
    }

    $log = fn(string $m, string $t = 'log') => progress_log($m, $t);
    $deleted = 0; $failed = 0;

    if ($protocol === 'sftp') {
        $err  = null;
        $sftp = ms_sftp_open($ftp, 20, $err);
        if (!$sftp) {
            progress_log($err ?: 'SFTP connection failed.', 'fatal');
            return ['status' => 'fatal', 'deleted' => 0, 'failed' => 0, 'msg' => $err ?: 'SFTP connection failed.'];
        }
        $base = $path !== null ? trim($path, '/') : '';
        progress_log('Wiping all files under ' . ($base !== '' ? $base : '~') . ' …', 'warn');
        ms_sftp_delete_tree($sftp, $base, $log, $deleted, $failed);
    } else {
        if (!function_exists('ftp_connect')) {
            progress_log('PHP FTP extension not available on this server.', 'fatal');
            return ['status' => 'fatal', 'deleted' => 0, 'failed' => 0, 'msg' => 'No FTP extension.'];
        }
        $conn = @ftp_connect($host, $port, 15);
        if (!$conn) {
            progress_log("Could not connect to {$host}:{$port}.", 'fatal');
            return ['status' => 'fatal', 'deleted' => 0, 'failed' => 0, 'msg' => 'Connect failed.'];
        }
        if (!@ftp_login($conn, $user, $pass)) {
            ftp_close($conn);
            progress_log('FTP login failed — check credentials.', 'fatal');
            return ['status' => 'fatal', 'deleted' => 0, 'failed' => 0, 'msg' => 'Login failed.'];
        }
        if ($passive) @ftp_pasv($conn, true);

        $target = $path !== null ? $path : ms_detect_remote_path($conn, $user);
        if ($target !== '' && !@ftp_chdir($conn, $target)) {
            ftp_close($conn);
            progress_log("Could not change to remote path '{$target}'.", 'fatal');
            return ['status' => 'fatal', 'deleted' => 0, 'failed' => 0, 'msg' => "Could not change to '{$target}'."];
        }
        progress_log('Wiping all files under ' . ($target !== '' ? $target : '/') . ' …', 'warn');
        ms_ftp_delete_tree($conn, $log, $deleted, $failed);
        ftp_close($conn);
    }

    $msg = "Wiped {$deleted} file" . ($deleted !== 1 ? 's' : '');
    if ($failed) $msg .= ", {$failed} failed";
    $msg .= '.';
    progress_log($msg, $failed > 0 ? 'warn' : 'done');
    return ['status' => 'done', 'deleted' => $deleted, 'failed' => $failed, 'msg' => $msg];
}

/**
 * The absolute remote directory this login should upload into.
 *
 * Asked, not assumed, because the two hosts in this estate disagree and both
 * failure modes are silent:
 *
 *   shared hosting — the login STARTS in the docroot (pwd = /public_html), so
 *     the answer is simply where you landed
 *   HestiaCP       — the login starts at / with the docroot one level down at
 *     /home/<ftp_user>, because the per-domain FTP account is jailed to a root
 *     that merely contains it
 *
 * Uploading to '/' on the first scatters the site above the docroot; uploading
 * to '/public_html' on the second creates a directory nginx never reads. Both
 * transfer every file and report a clean deploy.
 *
 * Returns an absolute path with no trailing slash.
 */
function ms_detect_remote_path($conn, string $user = ''): string
{
    $pwd = (string) @ftp_pwd($conn);
    if ($pwd !== '' && $pwd !== '/') return rtrim($pwd, '/');   // already in the docroot

    // Landed at the jail root. Prefer the login's own directory under /home,
    // which is what Hestia's per-domain FTP accounts give you.
    foreach ([$user, ''] as $candidate) {
        if ($candidate === '') break;
        if (@ftp_chdir($conn, '/home/' . $candidate)) {
            $p = rtrim((string) @ftp_pwd($conn), '/');
            @ftp_chdir($conn, '/');
            if ($p !== '' && $p !== '/') return $p;
        }
    }
    // Otherwise fall back to the classic docroot names one level down.
    foreach (['public_html', 'httpdocs'] as $d) {
        if (@ftp_chdir($conn, '/' . $d)) { @ftp_chdir($conn, '/'); return '/' . $d; }
    }
    return '';   // nothing better to say: upload where you landed
}

/**
 * True if any current-build file still lives at or under $dir — i.e. the remote
 * directory must be kept. Linear scan over $currentFiles is fine at per-domain
 * build sizes (hundreds of files, not millions).
 */
function ms_dir_still_wanted(string $dir, array $currentFiles): bool {
    $prefix = $dir . '/';
    foreach ($currentFiles as $rel) {
        if ($rel === $dir || strpos($rel, $prefix) === 0) return true;
    }
    return false;
}

/**
 * Delete files from the remote deploy target that the manifest previously
 * uploaded but the current local build no longer has — e.g. a stale AI photo
 * from before --force-photos regenerated it under a new filename, or a page
 * whose slug changed. Opens its own connection: deploy_site()'s may already be
 * closed (FTP) or was never returned to the caller (SFTP, scoped inside
 * ms_sftp_upload_all).
 *
 * Deliberately narrow — only deletes paths THIS manifest once uploaded and no
 * longer wants, never a blind remote-vs-local diff. A blind diff would also
 * catch anything manually placed on the server, or anything that predates
 * manifest tracking being turned on for this domain; neither is this
 * function's to remove. (Clearing an existing backlog like that is a separate,
 * one-time audit — not something a routine deploy should do on its own.)
 *
 * Also removes any directory left fully empty as a result (deepest first, via
 * ms_dir_still_wanted), so a retired page's whole folder goes, not just its
 * index.html.
 *
 * @param array    $ftp          Same shape as deploy_site()'s.
 * @param string   $path         Resolved remote base path deploy_site() just used.
 * @param string[] $removedRel   Relative paths to delete (manifest had them, build doesn't).
 * @param string[] $currentFiles Every relative path the CURRENT local build has.
 * @return array{deleted:int, failed:int, dirs_removed:int}
 */
function ms_delete_removed_files(array $ftp, string $path, array $removedRel, array $currentFiles): array {
    $deleted = 0; $failed = 0; $dirsRemoved = 0; $deletedRels = [];
    if (empty($removedRel)) return ['deleted' => 0, 'failed' => 0, 'dirs_removed' => 0, 'deleted_rels' => []];

    $protocol = strtolower(trim($ftp['ftp_protocol'] ?? 'ftp')) === 'sftp' ? 'sftp' : 'ftp';

    // Every ancestor directory of every removed file, deepest (most slashes)
    // first, so a child directory empties out before its parent is tried.
    $dirCandidates = [];
    foreach ($removedRel as $rel) {
        $d = dirname($rel);
        while ($d !== '.' && $d !== '') {
            $dirCandidates[$d] = true;
            $d = dirname($d);
        }
    }
    $dirList = array_keys($dirCandidates);
    usort($dirList, fn($a, $b) => substr_count($b, '/') <=> substr_count($a, '/'));

    if ($protocol === 'sftp') {
        $err = null;
        $sftp = ms_sftp_open($ftp, 20, $err);
        if (!$sftp) {
            progress_log('Cleanup skipped — could not reconnect to remove stale files: ' . ($err ?: 'unknown error'), 'warn');
            return ['deleted' => 0, 'failed' => count($removedRel), 'dirs_removed' => 0, 'deleted_rels' => []];
        }
        $base = trim($path, '/');
        foreach ($removedRel as $rel) {
            $remoteFile = ($base !== '' ? $base . '/' : '') . $rel;
            try {
                if ($sftp->delete($remoteFile, false)) {
                    $deleted++;
                    $deletedRels[] = $rel;
                    progress_log("Removed (no longer in build): {$rel}");
                } else {
                    $failed++;
                    progress_log("Cleanup failed: {$rel}", 'warn');
                }
            } catch (\Throwable $e) {
                $failed++;
                progress_log("Cleanup failed: {$rel} — {$e->getMessage()}", 'warn');
            }
        }
        foreach ($dirList as $dir) {
            if (ms_dir_still_wanted($dir, $currentFiles)) continue;
            $remoteDir = ($base !== '' ? $base . '/' : '') . $dir;
            try {
                if ($sftp->rmdir($remoteDir)) $dirsRemoved++;
            } catch (\Throwable $e) {
                // Not empty, or already gone — leave it, not worth failing the run over.
            }
        }
    } else {
        if (!function_exists('ftp_connect')) {
            progress_log('Cleanup skipped — PHP FTP extension not available.', 'warn');
            return ['deleted' => 0, 'failed' => count($removedRel), 'dirs_removed' => 0, 'deleted_rels' => []];
        }
        $host = preg_replace('#^s?ftps?://#i', '', trim($ftp['ftp_host'] ?? ''));
        $port = (int)($ftp['ftp_port'] ?? 0) ?: 21;
        $conn = @ftp_connect($host, $port, 20);
        if (!$conn || !@ftp_login($conn, $ftp['ftp_user'] ?? '', $ftp['ftp_pass'] ?? '')) {
            progress_log('Cleanup skipped — could not reconnect to remove stale files.', 'warn');
            return ['deleted' => 0, 'failed' => count($removedRel), 'dirs_removed' => 0, 'deleted_rels' => []];
        }
        $pasvRaw = strtolower(trim((string)($ftp['ftp_passive'] ?? '')));
        if (!in_array($pasvRaw, ['0', 'no', 'false', 'off', 'active'], true)) @ftp_pasv($conn, true);

        foreach ($removedRel as $rel) {
            $remoteFile = rtrim($path, '/') . '/' . $rel;
            if (@ftp_delete($conn, $remoteFile)) {
                $deleted++;
                $deletedRels[] = $rel;
                progress_log("Removed (no longer in build): {$rel}");
            } else {
                $failed++;
                progress_log("Cleanup failed: {$rel}", 'warn');
            }
        }
        foreach ($dirList as $dir) {
            if (ms_dir_still_wanted($dir, $currentFiles)) continue;
            $remoteDir = rtrim($path, '/') . '/' . $dir;
            if (@ftp_rmdir($conn, $remoteDir)) $dirsRemoved++;
        }
        ftp_close($conn);
    }

    return ['deleted' => $deleted, 'failed' => $failed, 'dirs_removed' => $dirsRemoved, 'deleted_rels' => $deletedRels];
}

/**
 * Deploy a built static site over FTP or SFTP.
 *
 * @param array  $ftp          host, port, user, pass, path, passive, protocol ('ftp'|'sftp').
 * @param string $outputBase   Built site dir (must end in '/').
 * @param string $manifestFile Path to the incremental-upload manifest (persisted across runs).
 * @param bool   $forceAll     Ignore the manifest and upload everything.
 * @return array  ['status' => 'done'|'fatal', 'uploaded' => int, 'failed' => int, 'msg' => string]
 */
function deploy_site(array $ftp, string $outputBase, string $manifestFile, bool $forceAll = false): array {
    $host     = preg_replace('#^s?ftps?://#i', '', trim($ftp['ftp_host'] ?? ''));
    $protocol = strtolower(trim($ftp['ftp_protocol'] ?? 'ftp')) === 'sftp' ? 'sftp' : 'ftp';
    $port     = (int)($ftp['ftp_port'] ?? 0);
    if ($port < 1) $port = ($protocol === 'sftp' ? 22 : 21);
    $user     = $ftp['ftp_user'] ?? '';
    $pass     = $ftp['ftp_pass'] ?? '';
    // An explicit path is obeyed exactly. Left unset, it is DETECTED after login
    // rather than guessed, because the right answer differs per panel and being
    // wrong is silent in both directions:
    //   shared hosting / Plesk — the login lands ABOVE the docroot, so uploading
    //     to '/' scatters the site next to it and serves nothing
    //   HestiaCP — the login lands IN the docroot, so uploading to '/public_html'
    //     creates a folder nginx never reads. Every file transfers, nothing serves.
    // Both report a clean, successful deploy. See ms_detect_remote_path().
    $pathGiven = trim((string) ($ftp['ftp_path'] ?? ''));
    $path      = $pathGiven !== '' ? rtrim($pathGiven, '/') : null;
    /* Passive unless explicitly told otherwise.
     *
     * It used to be !empty(), which made a BLANK ftp_passive column mean ACTIVE — and
     * a blank column is what every target list has unless someone types in it. Active
     * FTP asks the SERVER to dial back to us, which a factory behind NAT never
     * receives: the transfer times out per file after the login and the listing have
     * both succeeded, so it reads as a mysterious hang rather than a mode problem.
     * ("PORT command successful. Consider using PASV." is the only clue, and it is a
     * PHP warning rather than an error.)
     *
     * Only an explicit no turns it off. */
    $pasvRaw  = strtolower(trim((string) ($ftp['ftp_passive'] ?? '')));
    $passive  = !in_array($pasvRaw, ['0', 'no', 'false', 'off', 'active'], true);

    $protoLabel = strtoupper($protocol);
    if ($host === '' || $user === '' || $pass === '') {
        progress_log("{$protoLabel} credentials incomplete.", 'fatal');
        return ['status' => 'fatal', 'uploaded' => 0, 'failed' => 0, 'msg' => "{$protoLabel} credentials incomplete."];
    }
    if (!is_dir($outputBase)) {
        progress_log('No output directory found — build first.', 'fatal');
        return ['status' => 'fatal', 'uploaded' => 0, 'failed' => 0, 'msg' => 'No output directory.'];
    }

    // ── Load manifest ─────────────────────────────────────────────────────────
    $manifest = (!$forceAll && file_exists($manifestFile)) ? (json_decode(file_get_contents($manifestFile), true) ?: []) : [];
    if ($forceAll) progress_log('Force push — uploading all files regardless of manifest.', 'warn');

    // ── Build file list ─────────────────────────────────────────────────────────
    $files = [];
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($outputBase, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iter as $item) {
        if ($item->isFile()) {
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($outputBase)));
            $files[$rel] = $item->getPathname();
        }
    }
    progress_log('Found ' . count($files) . ' files in output/.');

    // ── Determine what needs uploading ──────────────────────────────────────────
    $toUpload = [];
    foreach ($files as $rel => $absPath) {
        $hash = md5_file($absPath);
        if (($manifest[$rel] ?? '') !== $hash) {
            $toUpload[$rel] = ['path' => $absPath, 'hash' => $hash];
        }
    }

    // Files the manifest previously uploaded that this build no longer has —
    // a stale AI photo replaced by a freshly-regenerated one under a new name,
    // a page whose slug changed, etc. Computed from the manifest as LOADED
    // (never touched by $forceAll, which empties it above), so a force-push
    // never attempts cleanup — it has no manifest baseline to diff against.
    $removedRel = array_values(array_diff(array_keys($manifest), array_keys($files)));

    if (empty($toUpload) && empty($removedRel)) {
        progress_log('Nothing to upload — all files are up to date.', 'done');
        return ['status' => 'done', 'uploaded' => 0, 'failed' => 0, 'msg' => 'Up to date.'];
    }

    $ftpTotal = count($toUpload);
    if ($ftpTotal > 0) {
        progress_log($ftpTotal . ' file' . ($ftpTotal !== 1 ? 's' : '') . ' to upload.');
    } else {
        progress_log('Nothing to upload — ' . count($removedRel) . ' stale file(s) to remove.');
    }
    progress_tick(0, $ftpTotal);

    $uploaded    = 0;
    $failed      = 0;
    $newManifest = $manifest;

    if ($protocol === 'sftp') {
        // ── Upload over SFTP (phpseclib) ────────────────────────────────────────
        // SFTP has no cheap pre-login probe here, so fall back to the historic
        // default rather than inventing a second detection path. Set ftp_path
        // explicitly for SFTP endpoints.
        if ($path === null) {
            $path = '/public_html';
            progress_log("Upload path not set — using '/public_html' (SFTP does not auto-detect; set ftp_path if this host differs).", 'warn');
        }
        $ok = ms_sftp_upload_all($host, $port, $user, $pass, $path, $toUpload, $ftpTotal, $newManifest, $uploaded, $failed);
        if (!$ok) {
            return ['status' => 'fatal', 'uploaded' => $uploaded, 'failed' => $failed, 'msg' => 'SFTP connection failed.'];
        }
    } else {
        // ── Connect FTP ─────────────────────────────────────────────────────────
        if (!function_exists('ftp_connect')) {
            progress_log('PHP FTP extension not available on this server.', 'fatal');
            return ['status' => 'fatal', 'uploaded' => 0, 'failed' => 0, 'msg' => 'No FTP extension.'];
        }

        progress_log("Connecting to {$host}:{$port}…");
        $conn = ftp_connect($host, $port, 30);
        if (!$conn) {
            progress_log("Could not connect to {$host}:{$port}.", 'fatal');
            return ['status' => 'fatal', 'uploaded' => 0, 'failed' => 0, 'msg' => 'Connect failed.'];
        }

        if (!ftp_login($conn, $user, $pass)) {
            ftp_close($conn);
            progress_log('FTP login failed — check credentials.', 'fatal');
            return ['status' => 'fatal', 'uploaded' => 0, 'failed' => 0, 'msg' => 'Login failed.'];
        }

        if ($passive && !ftp_pasv($conn, true)) {
            progress_log('Warning: could not enable passive mode — uploads may fail behind NAT/firewall.', 'warn');
        }

        progress_log('Connected.');

        if ($path === null) {
            $path = ms_detect_remote_path($conn, $user);
            progress_log("Upload path not set — detected '" . ($path === '' ? '/' : $path) . "'.");
        }

        // ── Upload files ────────────────────────────────────────────────────────
        $createdDirs = [];

        foreach ($toUpload as $rel => $info) {
            $remoteDir  = rtrim($path . '/' . (dirname($rel) !== '.' ? dirname($rel) : ''), '/');
            $remoteFile = $path . '/' . $rel;

            ms_ftp_ensure_dir($conn, $remoteDir, $createdDirs);

            $mode = FTP_BINARY;
            $ext  = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (in_array($ext, ['html', 'htm', 'txt', 'xml', 'css', 'js', 'json', 'htaccess'], true)) {
                $mode = FTP_ASCII;
            }

            if (ftp_put($conn, $remoteFile, $info['path'], $mode)) {
                $newManifest[$rel] = $info['hash'];
                $uploaded++;
                progress_log("Uploaded: {$rel}");
            } else {
                $failed++;
                progress_log("Failed:   {$rel}", 'error');
                // A dropped connection makes every remaining put() fail the same way —
                // stop early rather than grind through the whole list, same reasoning as
                // the SFTP branch above. Classic FTP has no isConnected(); ftp_pwd() is a
                // cheap round-trip that fails the same way a put() would once the link is
                // actually gone, without touching any file.
                if (@ftp_pwd($conn) === false) {
                    $remaining = $ftpTotal - ($uploaded + $failed);
                    if ($remaining > 0) $failed += $remaining;
                    progress_log("FTP connection lost — {$remaining} file(s) not uploaded.", 'error');
                    progress_tick($uploaded + $failed, $ftpTotal);
                    break;
                }
            }
            progress_tick($uploaded + $failed, $ftpTotal);
        }

        ftp_close($conn);
    }

    // Independent re-check, ONLY when this run actually reported a failure — a
    // clean run has nothing to doubt, and a full remote listing costs roughly as
    // much as the upload itself, not worth paying on every routine success.
    // Found needed 2026-10-28: deploy_site() correctly counted an FTP drop's
    // failures, but nothing downstream ever confirmed the site was STILL
    // incomplete — the pipeline's later status check read it as fully uploaded
    // regardless, because the folders a dropped connection leaves behind still
    // exist, just empty inside.
    $verifyMissing = [];
    if ($failed > 0) {
        $verify = ms_verify_deploy($ftp, $path ?? '', array_keys($files));
        if ($verify['ok'] === false) {
            $verifyMissing = $verify['missing'];
            progress_log('Verified against the live server: ' . count($verifyMissing)
                . ' file(s) genuinely missing — ' . implode(', ', array_slice($verifyMissing, 0, 5))
                . (count($verifyMissing) > 5 ? ', +' . (count($verifyMissing) - 5) . ' more' : ''), 'error');
        } elseif ($verify['ok'] === null) {
            progress_log('Could not independently verify the upload (' . ($verify['error'] ?? 'reconnect failed')
                . ') — treat the failure count above as the only confirmed fact.', 'warn');
        }
        // $verify['ok'] === true here means every reported failure got through on
        // a later retry within this same run (deploy_site() has no such retry
        // today, but ftp_put succeeding against a since-recovered connection
        // before the hard break above is possible) — nothing left to report.
    }

    // ── Remove what the manifest tracked but this build no longer has ──────────
    // Gated on $failed === 0: if any upload failed, this build itself isn't
    // confirmed fully live yet, so this is not the run to start deleting the
    // previous one's files. It'll be retried the next clean run — $removedRel
    // is re-derived from the manifest every time, not consumed once and lost.
    $cleanupDeleted = 0; $cleanupFailed = 0; $dirsRemoved = 0; $removedOk = [];
    if ($failed === 0 && !empty($removedRel)) {
        progress_log(count($removedRel) . ' file(s) no longer in the build — removing from the live server…');
        $cleanup = ms_delete_removed_files($ftp, $path, $removedRel, array_keys($files));
        $cleanupDeleted = $cleanup['deleted'];
        $cleanupFailed  = $cleanup['failed'];
        $dirsRemoved    = $cleanup['dirs_removed'];
        $removedOk      = $cleanup['deleted_rels'];
        if ($cleanupFailed > 0) {
            progress_log("Cleanup: {$cleanupDeleted} removed, {$cleanupFailed} failed.", 'warn');
        } elseif ($cleanupDeleted > 0) {
            progress_log('Cleanup: removed ' . $cleanupDeleted . ' stale file(s)'
                . ($dirsRemoved > 0 ? " and {$dirsRemoved} now-empty folder(s)" : '') . '.');
        }
    }

    // Remove entries for files that no longer exist locally — but ONLY the ones
    // cleanup just confirmed are actually gone from the remote server. A file
    // whose delete failed (or that cleanup skipped entirely, e.g. $failed > 0
    // above) must keep its manifest entry, or the next run would stop knowing
    // it still needs removing and it would silently become permanent.
    foreach (array_keys($newManifest) as $rel) {
        if (!isset($files[$rel]) && in_array($rel, $removedOk, true)) {
            unset($newManifest[$rel]);
        }
    }
    // Also drop anything the independent re-check just proved isn't really there —
    // covers the rare case ftp_put() itself reported success for a file that never
    // actually landed, not just the already-excluded, already-counted failures.
    // Without this the manifest would keep thinking it's done, and every future
    // run would keep skipping it as "unchanged".
    foreach ($verifyMissing as $rel) unset($newManifest[$rel]);

    // Persist the manifest (create parent dir — for multisite it lives under multisite/manifests/).
    $manifestDir = dirname($manifestFile);
    if (!is_dir($manifestDir)) @mkdir($manifestDir, 0775, true);
    $manifestJson = json_encode($newManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $manifestTmp  = $manifestFile . '.tmp.' . getmypid();
    if (file_put_contents($manifestTmp, $manifestJson) !== false) {
        rename($manifestTmp, $manifestFile);
    } else {
        @unlink($manifestTmp);
        progress_log('Warning: could not save deploy manifest — next push will re-upload all files.', 'warn');
    }

    $summary = "Deploy complete — {$uploaded} uploaded";
    if ($failed > 0) $summary .= ", {$failed} failed";
    if ($cleanupDeleted > 0) $summary .= ", {$cleanupDeleted} stale removed";
    if ($cleanupFailed > 0) $summary .= ", {$cleanupFailed} cleanup failed";
    $summary .= '.';
    progress_log($summary, ($failed > 0 || $cleanupFailed > 0) ? 'warn' : 'done');

    return ['status' => 'done', 'uploaded' => $uploaded, 'failed' => $failed, 'msg' => $summary,
            'verify_missing' => $verifyMissing,
            'cleanup_deleted' => $cleanupDeleted, 'cleanup_failed' => $cleanupFailed, 'dirs_removed' => $dirsRemoved];
}
