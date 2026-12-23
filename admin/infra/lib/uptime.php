<?php
/**
 * infra/lib/uptime.php — does this website actually answer?
 *
 * Plesk can only tell you a site is configured. This asks the site itself, which is
 * the question you would otherwise open a browser to settle. Nothing here reads or
 * writes fleet state — it takes a domain and reports what came back.
 *
 * Results are cached (same TTL store as the Plesk probes) because a server with 40
 * sites on it means 40 outbound requests, and that should happen when you ask for it,
 * not on every page load.
 */
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/http.php';

/** How long a check stays fresh before the page calls it stale. */
const INFRA_SITE_TTL = 900;   // 15 minutes

/**
 * Resolve a hostname via a fixed external resolver (DNS-over-HTTPS, Cloudflare then
 * Google) instead of this box's own system resolver. Exists because this box's own
 * default resolver (its hosting provider's, ahead of 1.1.1.1/8.8.8.4 in
 * resolv.conf) independently lagged the rest of the internet by hours on a domain
 * whose nameservers had already switched everywhere else
 * (brooklineapplianceservice.com, 2026-11-10) — infra_site_check() kept reaching the
 * OLD host and reporting a site that was actually live as down. The question this
 * check exists to answer is "would a real visitor reach the live site", and a local
 * resolver's own cache is the wrong source of truth for that regardless of whether
 * it is stale — asking the public internet directly is the more correct check, not
 * just a workaround for this one incident.
 *
 * Best-effort: returns [] on any failure (network, timeout, malformed response)
 * rather than throwing, so a failed lookup here just falls back to the system
 * resolver — this is a safety net added on top of existing behavior, never a new
 * way for a check to fail.
 *
 * @return string[] IPv4 addresses, or [] if the external lookup didn't work
 */
/** A-record IPs out of one DNS-over-HTTPS JSON response body, or [] if the
 *  body isn't a successful answer. Shared by infra_dns_resolve_external()
 *  (one domain, serial) and infra_sites_check_concurrent()'s own batched
 *  version of the same lookup (many domains, concurrent) — one real parse,
 *  not two copies that could read the same DoH response differently. */
function infra_dns_parse_answer(string $body): array
{
    $data = json_decode($body, true);
    $ips = [];
    foreach ($data['Answer'] ?? [] as $rec) {
        if (($rec['type'] ?? 0) === 1 && filter_var($rec['data'] ?? '', FILTER_VALIDATE_IP)) $ips[] = $rec['data'];
    }
    return $ips;
}

function infra_dns_resolve_external(string $domain): array
{
    foreach (['https://1.1.1.1/dns-query', 'https://8.8.8.8/resolve'] as $endpoint) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $endpoint . '?name=' . urlencode($domain) . '&type=A',
            CURLOPT_HTTPHEADER     => ['Accept: application/dns-json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $body = curl_exec($ch);
        $ok = $body !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
        if (!$ok) continue;
        $ips = infra_dns_parse_answer((string) $body);
        if ($ips) return $ips;
    }
    return [];
}

/**
 * infra_dns_resolve_external(), for many domains at once, concurrently —
 * same 2-endpoint cascade (1.1.1.1 then 8.8.8.8, only for whatever the first
 * endpoint didn't answer), just batched. Added 2026-12-23, same session as
 * infra_sites_check_concurrent(): a first version of that function left this
 * lookup serial, one domain at a time, and measured against the real fleet
 * (17 domains) that alone cost ~1.5s — most of what should have been a sub-
 * second page load. Returns ONLY the domains that resolved (same "empty
 * means fall back to curl's own system resolver" contract the single-domain
 * version uses), keyed by domain.
 */
function infra_dns_resolve_external_concurrent(array $domains, int $concurrency = 8): array
{
    $domains = array_values(array_unique($domains));
    if (!$domains) return [];
    $out = [];

    $round = function (array $domainList, string $endpoint) use ($concurrency) {
        $jobs = array_map(fn($d) => ['url' => $endpoint . '?name=' . urlencode($d) . '&type=A', 'method' => 'GET',
            'opts' => ['headers' => ['Accept: application/dns-json'], 'timeout' => 5]], $domainList);
        $results = infra_http_multi($jobs, $concurrency);
        $byDomain = [];
        foreach ($domainList as $i => $d) { $byDomain[$d] = $results[$i]; }
        return $byDomain;
    };

    $retry = [];
    foreach ($round($domains, 'https://1.1.1.1/dns-query') as $d => $r) {
        $ips = (int) $r['code'] === 200 ? infra_dns_parse_answer((string) $r['raw']) : [];
        if ($ips) { $out[$d] = $ips; } else { $retry[] = $d; }
    }
    if ($retry) {
        foreach ($round($retry, 'https://8.8.8.8/resolve') as $d => $r) {
            $ips = (int) $r['code'] === 200 ? infra_dns_parse_answer((string) $r['raw']) : [];
            if ($ips) $out[$d] = $ips;
        }
    }
    return $out;
}

/**
 * Ask one website whether it is up. Read-only; makes up to three requests, stopping
 * as soon as it has an answer.
 *
 * @return array{up:bool,code:int,scheme:string,cert_ok:bool,final:string,ms:int,error:string,at:string}
 */
function infra_site_check(string $domain): array
{
    $domain = strtolower(trim(preg_replace('#^https?://#i', '', $domain), " \t/"));
    $out = ['up' => false, 'code' => 0, 'scheme' => '', 'cert_ok' => false,
            'final' => '', 'ms' => 0, 'error' => '', 'at' => gmdate('c')];
    if ($domain === '') { $out['error'] = 'no domain'; return $out; }

    // Resolved once per check, reused by every request below (HEAD/GET, cert
    // verified/not, https/http) — see infra_dns_resolve_external()'s docblock for why
    // this exists. Empty means the external lookup didn't work; curl just falls back
    // to the system resolver exactly as before this existed.
    $externalIps = infra_dns_resolve_external($domain);

    // A HEAD is enough and avoids pulling every page down. Some hosts refuse it, so a
    // 405/501 falls back to a GET rather than being reported as a broken site.
    $ask = function (string $url, bool $verify, bool $head) use ($domain, $externalIps) {
        $ch = curl_init();
        $opts = [
            CURLOPT_URL            => $url,
            CURLOPT_NOBODY         => $head,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => 'SiteFactory-InfraCheck/1.0',
        ];
        if ($externalIps) {
            $port = parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80;
            $opts[CURLOPT_RESOLVE] = array_map(fn($ip) => $domain . ':' . $port . ':' . $ip, $externalIps);
        }
        curl_setopt_array($ch, $opts);
        curl_exec($ch);
        $r = [
            'code'  => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'final' => (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'ms'    => (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
            'error' => curl_error($ch),
        ];
        curl_close($ch);
        return $r;
    };

    // 1. HTTPS with the certificate checked — the normal, healthy case.
    $r = $ask('https://' . $domain . '/', true, true);
    if (in_array($r['code'], [405, 501], true)) $r = $ask('https://' . $domain . '/', true, false);
    if ($r['code'] > 0) {
        return array_merge($out, ['up' => $r['code'] < 400, 'code' => $r['code'], 'scheme' => 'https',
                                  'cert_ok' => true, 'final' => $r['final'], 'ms' => $r['ms']]);
    }

    // 2. Same again without checking the certificate. If this works, the site is alive
    //    and the certificate is the problem — worth saying, since the two look identical
    //    from a browser tab that just shows a warning.
    $r2 = $ask('https://' . $domain . '/', false, true);
    if ($r2['code'] > 0) {
        return array_merge($out, ['up' => $r2['code'] < 400, 'code' => $r2['code'], 'scheme' => 'https',
                                  'cert_ok' => false, 'final' => $r2['final'], 'ms' => $r2['ms'],
                                  'error' => 'certificate problem: ' . $r['error']]);
    }

    // 3. Plain HTTP. Answering here but not on HTTPS is its own diagnosis.
    $r3 = $ask('http://' . $domain . '/', false, true);
    if ($r3['code'] > 0) {
        return array_merge($out, ['up' => $r3['code'] < 400, 'code' => $r3['code'], 'scheme' => 'http',
                                  'cert_ok' => false, 'final' => $r3['final'], 'ms' => $r3['ms'],
                                  'error' => 'answers on http but not https']);
    }

    return array_merge($out, ['error' => $r['error'] ?: 'no reply']);
}

/**
 * infra_site_check(), for a whole list of domains at once, run concurrently
 * instead of one full domain at a time — built on infra_http_multi(), the
 * same primitive that fixed an identical serial-checking slowness in the
 * Sales tool (sales_check_businesses_concurrent(), ~4.8x speedup there).
 * Added 2026-12-23: admin/pluscities_clients.php was calling
 * infra_site_check() in a straight per-client loop; measured against the
 * real fleet (17 clients), that loop was ~3.9s out of a ~3.9s total page
 * load — everything else on the page together was ~12ms. Scales linearly
 * with client count; this instead scales with the slowest domain in each
 * round (at most 3 rounds: verified HTTPS, unverified HTTPS, plain HTTP —
 * same cascade infra_site_check() itself uses, each round run for only the
 * domains still unresolved after the previous one).
 *
 * Two deliberate, disclosed differences from infra_site_check() given this
 * is a bulk list-badge check, not a single-domain diagnostic:
 *   - Always GET, never HEAD. infra_http_multi() has no HEAD/GET fallback
 *     built in; GET is simply correct everywhere HEAD is, at the cost of
 *     downloading a homepage's body instead of just headers — negligible
 *     next to the latency this exists to cut.
 *   - No CURLOPT_FOLLOWLOCATION (infra_http_multi() doesn't set it). Doesn't
 *     change the 'up' verdict (a redirect's 3xx code is still < 400, same as
 *     infra_site_check()'s own result), only which exact URL 'final' would
 *     have named — 'final' isn't returned here for that reason.
 *
 * External DNS resolution (infra_dns_resolve_external(), the fix for the
 * brooklineapplianceservice.com stale-resolver incident this file's own
 * docblock describes) still runs per domain before dispatch — silently
 * skipping that for a "faster" version would have quietly reintroduced the
 * exact bug it was built to prevent.
 *
 * @param array<mixed, string> $domains domain strings, as either a plain
 *   list or an associative array (e.g. client_id => domain) — array keys
 *   are preserved into the return value untouched either way.
 * @return array<mixed, array{up:bool,code:int,scheme:string,cert_ok:bool,error:string,at:string}>
 *   same keys as $domains, so a caller can look results up however it
 *   already indexes its own list — including two different keys that
 *   happen to share the same real domain, each getting their own entry.
 */
function infra_sites_check_concurrent(array $domains, int $concurrency = 8): array
{
    $norm = fn($d) => strtolower(trim(preg_replace('#^https?://#i', '', (string) $d), " \t/"));
    $out = [];
    $byNormalized = []; // normalized domain => [original array key, ...]
    foreach ($domains as $key => $orig) {
        $n = $norm($orig);
        $out[$key] = ['up' => false, 'code' => 0, 'scheme' => '', 'cert_ok' => false,
                      'error' => $n === '' ? 'no domain' : '', 'at' => gmdate('c')];
        if ($n !== '') $byNormalized[$n][] = $key;
    }
    $pending = array_keys($byNormalized);
    if (!$pending) return $out;

    $resolveByDomain = infra_dns_resolve_external_concurrent($pending, $concurrency);

    $round = function (array $domainList, string $scheme, bool $verify) use ($concurrency, $resolveByDomain) {
        $port = $scheme === 'https' ? 443 : 80;
        $jobs = array_map(function ($d) use ($scheme, $verify, $port, $resolveByDomain) {
            $opts = ['verify' => $verify, 'timeout' => 15];
            if (!empty($resolveByDomain[$d])) {
                $opts['resolve'] = array_map(fn($ip) => $d . ':' . $port . ':' . $ip, $resolveByDomain[$d]);
            }
            return ['url' => $scheme . '://' . $d . '/', 'method' => 'GET', 'opts' => $opts];
        }, $domainList);
        $results = infra_http_multi($jobs, $concurrency);
        $byDomain = [];
        foreach ($domainList as $i => $d) { $byDomain[$d] = $results[$i]; }
        return $byDomain;
    };

    $resolved = [];
    // 1. HTTPS, certificate verified — the normal, healthy case.
    foreach ($round($pending, 'https', true) as $d => $r) {
        if ((int) $r['code'] > 0) $resolved[$d] = ['up' => $r['code'] < 400, 'code' => (int) $r['code'], 'scheme' => 'https', 'cert_ok' => true, 'error' => ''];
    }
    $stillPending = array_values(array_diff($pending, array_keys($resolved)));

    // 2. Same, without checking the certificate — alive, but the cert's the problem.
    if ($stillPending) {
        foreach ($round($stillPending, 'https', false) as $d => $r) {
            if ((int) $r['code'] > 0) $resolved[$d] = ['up' => $r['code'] < 400, 'code' => (int) $r['code'], 'scheme' => 'https', 'cert_ok' => false, 'error' => 'certificate problem'];
        }
        $stillPending = array_values(array_diff($stillPending, array_keys($resolved)));
    }

    // 3. Plain HTTP — answering here but not on HTTPS is its own diagnosis.
    if ($stillPending) {
        foreach ($round($stillPending, 'http', false) as $d => $r) {
            $resolved[$d] = (int) $r['code'] > 0
                ? ['up' => $r['code'] < 400, 'code' => (int) $r['code'], 'scheme' => 'http', 'cert_ok' => false, 'error' => 'answers on http but not https']
                : ['up' => false, 'code' => 0, 'scheme' => '', 'cert_ok' => false, 'error' => $r['error'] ?: 'no reply'];
        }
    }

    foreach ($byNormalized as $n => $origKeys) {
        $res = $resolved[$n] ?? ['up' => false, 'code' => 0, 'scheme' => '', 'cert_ok' => false, 'error' => 'no reply'];
        foreach ($origKeys as $orig) $out[$orig] = array_merge($out[$orig], $res, ['at' => gmdate('c')]);
    }
    return $out;
}

/** A previous check for this domain, or null if it has never been checked (or went stale). */
function infra_site_check_cached(string $domain, int $ttl = INFRA_SITE_TTL): ?array
{
    return infra_cache_get('site:' . strtolower($domain), $ttl);
}

/** Check a domain now and remember the answer. */
function infra_site_check_run(string $domain): array
{
    $res = infra_site_check($domain);
    infra_cache_put('site:' . strtolower($domain), $res);
    return $res;
}

/** One short phrase for a result, in words rather than status codes. */
function infra_site_verdict(array $c): string
{
    if (!empty($c['up']) && !empty($c['cert_ok'])) return 'working';
    if (!empty($c['up']))                          return 'working, but ' . ($c['error'] ?: 'not properly secured');
    if (($c['code'] ?? 0) >= 400)                  return 'answering with an error';
    return 'not answering';
}
