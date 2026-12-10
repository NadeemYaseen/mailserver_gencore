<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * OpenID Connect for the panel (roadmap I-02): authorization code flow with PKCE, nonce and state in the PHP session.
 * The ID token comes straight from the token endpoint over verified TLS with the client secret (OpenID Connect Core
 * 3.1.3.7), so the claims are checked here: issuer, audience, expiry, nonce, verified email. Same rules as the
 * webmail's zcommail/sso.py; settings are the oidc_* keys in emailpanel.settings.
 */

function oidc_settings(): array {
    $s = [];
    foreach (['oidc_on', 'oidc_panel', 'oidc_provider', 'oidc_issuer', 'oidc_client_id', 'oidc_client_secret', 'oidc_claim',
              'oidc_label', 'oidc_domain_hint', 'oidc_allow_http'] as $k) $s[$k] = ep_setting($k);
    $s['oidc_claim'] = $s['oidc_claim'] ?: 'email';
    return $s;
}

function oidc_panel_on(?array $s = null): bool {
    $s = $s ?? oidc_settings();
    return $s['oidc_panel'] === '1' && $s['oidc_issuer'] !== '' && $s['oidc_client_id'] !== '';
}

function oidc_label(array $s): string {
    return trim($s['oidc_label']) !== '' ? trim($s['oidc_label']) : 'Sign in with your organisation';
}

function oidc_b64url(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }

function oidc_fetch(string $url, ?array $post, array $s): array {
    if (!str_starts_with($url, 'https://') && !($s['oidc_allow_http'] === '1' && str_starts_with($url, 'http://'))) throw new RuntimeException('The identity provider must use https.');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'GenCore-SSO']);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('The identity provider cannot be reached' . ($err ? ": $err" : '') . '.');
    $j = json_decode((string)$body, true);
    if ($code >= 400) throw new RuntimeException('The identity provider refused: ' . mb_substr((string)($j['error_description'] ?? $j['error'] ?? "HTTP $code"), 0, 200));
    if (!is_array($j)) throw new RuntimeException('The identity provider sent an answer that is not JSON.');
    return $j;
}

function oidc_discovery(array $s): array {
    $iss = rtrim(trim($s['oidc_issuer']), '/');
    $m = oidc_fetch($iss . '/.well-known/openid-configuration', null, $s);
    if (rtrim((string)($m['issuer'] ?? ''), '/') !== $iss) throw new RuntimeException("The discovery document names another issuer.");
    foreach (['authorization_endpoint', 'token_endpoint'] as $k) if (!is_string($m[$k] ?? null)) throw new RuntimeException("The discovery document has no $k.");
    return $m;
}

function oidc_panel_redirect_uri(): string { return 'https://' . SITE_HOST . '/admin/sso-login.php'; }

function oidc_start(array $s): string {
    $m = oidc_discovery($s);
    $st = ['state' => oidc_b64url(random_bytes(32)), 'nonce' => oidc_b64url(random_bytes(32)), 'verifier' => oidc_b64url(random_bytes(48)), 'ts' => time()];
    $_SESSION['oidc'] = $st;
    $q = ['response_type' => 'code', 'client_id' => $s['oidc_client_id'], 'redirect_uri' => oidc_panel_redirect_uri(),
          'scope' => 'openid email profile', 'state' => $st['state'], 'nonce' => $st['nonce'], 'prompt' => 'select_account',
          'code_challenge' => oidc_b64url(hash('sha256', $st['verifier'], true)), 'code_challenge_method' => 'S256'];
    if ($s['oidc_domain_hint'] !== '') $q[str_contains($s['oidc_issuer'], 'microsoftonline') ? 'domain_hint' : 'hd'] = $s['oidc_domain_hint'];
    return $m['authorization_endpoint'] . (str_contains($m['authorization_endpoint'], '?') ? '&' : '?') . http_build_query($q);
}

/** Returns the signed-in address (lower case). */
function oidc_finish(array $s, string $code, string $state): string {
    $st = $_SESSION['oidc'] ?? null; unset($_SESSION['oidc']);
    if (!$st || $code === '' || !hash_equals($st['state'], $state) || time() - $st['ts'] > 600) throw new RuntimeException('The sign-in took too long or was started elsewhere. Try again.');
    $m = oidc_discovery($s);
    $t = oidc_fetch($m['token_endpoint'], ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => oidc_panel_redirect_uri(),
        'client_id' => $s['oidc_client_id'], 'client_secret' => $s['oidc_client_secret'], 'code_verifier' => $st['verifier']], $s);
    $parts = explode('.', (string)($t['id_token'] ?? ''));
    $c = count($parts) >= 2 ? json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
    if (!is_array($c)) throw new RuntimeException('The identity provider sent no readable ID token.');
    $aud = is_array($c['aud'] ?? null) ? $c['aud'] : [($c['aud'] ?? '')];
    if (rtrim((string)($c['iss'] ?? ''), '/') !== rtrim((string)$m['issuer'], '/')) throw new RuntimeException('The ID token comes from another issuer.');
    if (!in_array($s['oidc_client_id'], $aud, true) || (count($aud) > 1 && ($c['azp'] ?? '') !== $s['oidc_client_id'])) throw new RuntimeException('The ID token is for another application.');
    if (!is_numeric($c['exp'] ?? null) || $c['exp'] < time() - 60) throw new RuntimeException('The ID token has expired.');
    if (!hash_equals($st['nonce'], (string)($c['nonce'] ?? ''))) throw new RuntimeException('The ID token does not belong to this sign-in.');
    $addr = $c[$s['oidc_claim']] ?? null;
    if (!is_string($addr) || !str_contains($addr, '@')) throw new RuntimeException('Your account at the identity provider has no email address (' . $s['oidc_claim'] . ').');
    if ($s['oidc_claim'] === 'email' && ($c['email_verified'] ?? null) === false) throw new RuntimeException('Your email address is not verified at the identity provider.');
    return strtolower(trim($addr));
}
