<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Passkeys (WebAuthn) for panel admins, used as the second sign-in step instead of the authenticator code.
 * Self-contained: minimal CBOR + COSE key handling, signatures checked with OpenSSL (ES256, RS256) or Sodium (EdDSA).
 * Attestation is not verified (attestation: "none"): the passkey is trusted because it was added by a signed-in admin
 * who also confirmed with the authenticator code.
 */
require_once __DIR__ . '/functions.php';

const WA_HOSTS = ['mail.azzmedical.info'];

function wa_b64u_enc(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function wa_b64u_dec(string $s): string {
    $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    if ($r === false) throw new RuntimeException('bad base64');
    return $r;
}

/** The relying-party ID is the host the panel is opened on (passkeys are tied to it). */
function wa_rp_id(): string {
    $h = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    return in_array($h, WA_HOSTS, true) ? $h : WA_HOSTS[0];
}

function wa_user_handle(string $user): string { return substr(hash('sha256', 'email-panel:' . strtolower($user), true), 0, 16); }

// ── CBOR (RFC 8949), just what WebAuthn needs ──
function wa_cbor(string $d, int &$o = 0) {
    if ($o >= strlen($d)) throw new RuntimeException('cbor: truncated');
    $ib = ord($d[$o++]); $mt = $ib >> 5; $ai = $ib & 31;
    if ($mt === 7) {
        if ($ai === 20) return false; if ($ai === 21) return true; if ($ai === 22 || $ai === 23) return null;
        if ($ai === 25) { $o += 2; return 0.0; } if ($ai === 26) { $v = unpack('G', substr($d, $o, 4))[1]; $o += 4; return $v; }
        if ($ai === 27) { $v = unpack('E', substr($d, $o, 8))[1]; $o += 8; return $v; }
        throw new RuntimeException('cbor: unsupported simple value');
    }
    if ($ai < 24) $len = $ai;
    elseif ($ai === 24) $len = ord($d[$o++]);
    elseif ($ai === 25) { $len = unpack('n', substr($d, $o, 2))[1]; $o += 2; }
    elseif ($ai === 26) { $len = unpack('N', substr($d, $o, 4))[1]; $o += 4; }
    elseif ($ai === 27) { $len = unpack('J', substr($d, $o, 8))[1]; $o += 8; }
    else throw new RuntimeException('cbor: indefinite lengths not supported');
    switch ($mt) {
        case 0: return $len;
        case 1: return -1 - $len;
        case 2: case 3:
            if ($o + $len > strlen($d)) throw new RuntimeException('cbor: truncated string');
            $v = substr($d, $o, $len); $o += $len; return $v;
        case 4: $a = []; for ($i = 0; $i < $len; $i++) $a[] = wa_cbor($d, $o); return $a;
        case 5: $m = []; for ($i = 0; $i < $len; $i++) { $k = wa_cbor($d, $o); $m[$k] = wa_cbor($d, $o); } return $m;
        default: throw new RuntimeException('cbor: tags not supported');
    }
}

// ── DER helpers to turn COSE keys into PEM ──
function wa_der_len(int $n): string { if ($n < 128) return chr($n); $b = ltrim(pack('N', $n), "\0"); return chr(0x80 | strlen($b)) . $b; }
function wa_der(int $tag, string $v): string { return chr($tag) . wa_der_len(strlen($v)) . $v; }
function wa_der_uint(string $b): string { $b = ltrim($b, "\0"); if ($b === '' || (ord($b[0]) & 0x80)) $b = "\0" . $b; return wa_der(0x02, $b); }

/** COSE_Key -> ['alg' => int, 'pem' => string] (or 'raw' for Ed25519). */
function wa_cose_to_key(array $k): array {
    $kty = $k[1] ?? null; $alg = $k[3] ?? null;
    if ($kty === 2 && $alg === -7 && ($k[-1] ?? null) === 1 && strlen($k[-2] ?? '') === 32 && strlen($k[-3] ?? '') === 32) {
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $k[-2] . $k[-3];
        return ['alg' => -7, 'pem' => "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n"];
    }
    if ($kty === 3 && $alg === -257 && isset($k[-1], $k[-2])) {
        $rsa = wa_der(0x30, wa_der_uint($k[-1]) . wa_der_uint($k[-2]));
        $spki = wa_der(0x30, wa_der(0x30, hex2bin('06092a864886f70d0101010500')) . wa_der(0x03, "\0" . $rsa));
        return ['alg' => -257, 'pem' => "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n"];
    }
    if ($kty === 1 && $alg === -8 && ($k[-1] ?? null) === 6 && strlen($k[-2] ?? '') === 32) return ['alg' => -8, 'pem' => base64_encode($k[-2])];
    throw new RuntimeException('unsupported key type');
}

/** Parse authenticatorData. */
function wa_auth_data(string $ad): array {
    if (strlen($ad) < 37) throw new RuntimeException('authenticator data too short');
    $r = ['rpIdHash' => substr($ad, 0, 32), 'flags' => ord($ad[32]), 'count' => unpack('N', substr($ad, 33, 4))[1]];
    if ($r['flags'] & 0x40) {
        $o = 37 + 16;
        $len = unpack('n', substr($ad, $o, 2))[1]; $o += 2;
        $r['credId'] = substr($ad, $o, $len); $o += $len;
        $r['coseKey'] = wa_cbor($ad, $o);
    }
    return $r;
}

function wa_client_data(string $cdj, string $type, string $challenge): void {
    $c = json_decode($cdj, true);
    if (!is_array($c) || ($c['type'] ?? '') !== $type) throw new RuntimeException('wrong ceremony type');
    if (!hash_equals($challenge, (string)($c['challenge'] ?? ''))) throw new RuntimeException('challenge does not match');
    if (($c['origin'] ?? '') !== 'https://' . wa_rp_id()) throw new RuntimeException('wrong origin ' . ($c['origin'] ?? ''));
}

function wa_challenge(string $purpose): string {
    $c = wa_b64u_enc(random_bytes(32));
    $_SESSION['wa_' . $purpose] = ['c' => $c, 'ts' => time(), 'rp' => wa_rp_id()];
    return $c;
}
function wa_take_challenge(string $purpose): string {
    $x = $_SESSION['wa_' . $purpose] ?? null; unset($_SESSION['wa_' . $purpose]);
    if (!$x || time() - $x['ts'] > 300 || $x['rp'] !== wa_rp_id()) throw new RuntimeException('the passkey request expired, try again');
    return $x['c'];
}

function wa_list(string $user, ?string $rp = null): array {
    $st = ep_db()->prepare('SELECT * FROM admin_passkeys WHERE username = ?' . ($rp ? ' AND rp_id = ?' : '') . ' ORDER BY id');
    $st->execute($rp ? [$user, $rp] : [$user]);
    return $st->fetchAll();
}

/** Options for navigator.credentials.create(). */
function wa_register_options(string $user): array {
    return ['challenge' => wa_challenge('reg'), 'rp' => ['id' => wa_rp_id(), 'name' => 'GenCore Admin'],
        'user' => ['id' => wa_b64u_enc(wa_user_handle($user)), 'name' => $user, 'displayName' => $user],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -8], ['type' => 'public-key', 'alg' => -257]],
        'timeout' => 120000, 'attestation' => 'none',
        'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'preferred'],
        'excludeCredentials' => array_map(fn($p) => ['type' => 'public-key', 'id' => $p['cred_id']], wa_list($user, wa_rp_id()))];
}

/** Verify a registration and store the passkey. Returns the new row id. */
function wa_register_finish(string $user, array $in, string $name): int {
    $challenge = wa_take_challenge('reg');
    $cdj = wa_b64u_dec((string)($in['clientDataJSON'] ?? ''));
    wa_client_data($cdj, 'webauthn.create', $challenge);
    $o = 0; $att = wa_cbor(wa_b64u_dec((string)($in['attestationObject'] ?? '')), $o);
    if (!is_array($att) || !isset($att['authData'])) throw new RuntimeException('no authenticator data');
    $ad = wa_auth_data($att['authData']);
    if (!hash_equals(hash('sha256', wa_rp_id(), true), $ad['rpIdHash'])) throw new RuntimeException('passkey made for another site');
    if (!($ad['flags'] & 0x01)) throw new RuntimeException('user presence missing');
    if (empty($ad['credId']) || !is_array($ad['coseKey'] ?? null)) throw new RuntimeException('no credential in the response');
    $key = wa_cose_to_key($ad['coseKey']);
    $cid = wa_b64u_enc($ad['credId']);
    $tr = array_values(array_filter((array)($in['transports'] ?? []), fn($t) => is_string($t) && preg_match('/^[a-z-]{2,20}$/', $t)));
    ep_db()->prepare('INSERT INTO admin_passkeys (username, rp_id, cred_id, public_key, alg, sign_count, uv, transports, name, created) VALUES (?,?,?,?,?,?,?,?,?,NOW())')
        ->execute([$user, wa_rp_id(), $cid, $key['pem'], $key['alg'], (int)$ad['count'], ($ad['flags'] & 0x04) ? 1 : 0, implode(',', $tr), mb_substr($name ?: 'Passkey', 0, 60)]);
    return (int)ep_db()->lastInsertId();
}

/** Options for navigator.credentials.get() during sign-in. */
function wa_login_options(string $user): array {
    return ['challenge' => wa_challenge('login'), 'rpId' => wa_rp_id(), 'timeout' => 120000, 'userVerification' => 'preferred',
        'allowCredentials' => array_map(fn($p) => ['type' => 'public-key', 'id' => $p['cred_id'], 'transports' => array_values(array_filter(explode(',', (string)$p['transports'])))], wa_list($user, wa_rp_id()))];
}

/** Verify a sign-in assertion for $user. Returns the passkey row (name) on success, throws otherwise. */
function wa_login_finish(string $user, array $in): array {
    $challenge = wa_take_challenge('login');
    $st = ep_db()->prepare('SELECT * FROM admin_passkeys WHERE username = ? AND rp_id = ? AND cred_id = ?');
    $st->execute([$user, wa_rp_id(), (string)($in['id'] ?? '')]); $pk = $st->fetch();
    if (!$pk) throw new RuntimeException('this passkey is not registered for this account');
    $cdj = wa_b64u_dec((string)($in['clientDataJSON'] ?? ''));
    wa_client_data($cdj, 'webauthn.get', $challenge);
    $adRaw = wa_b64u_dec((string)($in['authenticatorData'] ?? ''));
    $ad = wa_auth_data($adRaw);
    if (!hash_equals(hash('sha256', wa_rp_id(), true), $ad['rpIdHash'])) throw new RuntimeException('passkey made for another site');
    if (!($ad['flags'] & 0x01)) throw new RuntimeException('user presence missing');
    if (isset($in['userHandle']) && $in['userHandle'] !== '' && !hash_equals(wa_user_handle($user), wa_b64u_dec((string)$in['userHandle']))) throw new RuntimeException('passkey belongs to another account');
    $sig = wa_b64u_dec((string)($in['signature'] ?? ''));
    $data = $adRaw . hash('sha256', $cdj, true);
    $ok = (int)$pk['alg'] === -8
        ? sodium_crypto_sign_verify_detached($sig, $data, base64_decode($pk['public_key']))
        : openssl_verify($data, $sig, $pk['public_key'], OPENSSL_ALGO_SHA256) === 1;
    if (!$ok) throw new RuntimeException('signature check failed');
    if ((int)$pk['sign_count'] > 0 && $ad['count'] <= (int)$pk['sign_count']) throw new RuntimeException('counter went backwards: possible cloned passkey');
    ep_db()->prepare('UPDATE admin_passkeys SET sign_count = ?, last_used = NOW() WHERE id = ?')->execute([(int)$ad['count'], $pk['id']]);
    return $pk;
}
