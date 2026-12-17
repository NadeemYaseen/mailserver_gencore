<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Staff details + GenCore Mail signatures.
 * Details (full name, title, department, mobile, office number, extension) are kept in the panel's settings store
 * (emailpanel.settings, key "profile:<email>"). The signature is built from the domain's company template and written
 * into GenCore Mail's settings (zcommail.user_settings -> signatures[<email>]); the user can still edit it in GenCore Mail.
 * The vmailadmin DB user has SELECT/INSERT/UPDATE on zcommail.user_settings only.
 */
require_once __DIR__ . '/lib2.php';

const SIG_TEMPLATES = [
    // no company templates on this server: details are saved, signatures are set by each user
];
const PROFILE_FIELDS = ['name' => 'Full name', 'title' => 'Job title', 'dept' => 'Department', 'mobile' => 'Mobile', 'office' => 'Office number', 'ext' => 'Extension'];

function sig_template(string $domain): ?array {
    $d = strtolower($domain);
    return SIG_TEMPLATES[$d] ?? null;
}

function zm_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=zcommail;charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

/** Staff details for a mailbox ([] if none saved). */
function profile_get(string $email): array {
    $p = json_decode(ep_setting('profile:' . strtolower($email), ''), true);
    return is_array($p) ? $p : [];
}

/** Clean the posted detail fields (prefix "p_" in forms). */
function profile_from_post(array $post): array {
    $out = [];
    foreach (PROFILE_FIELDS as $k => $_) {
        $v = trim(preg_replace('/\s+/u', ' ', (string)($post['p_' . $k] ?? '')));
        if ($k === 'mobile' || $k === 'office' || $k === 'ext') $v = preg_replace('/[^0-9+ ()\-]/', '', $v);
        $out[$k] = mb_substr($v, 0, $k === 'ext' ? 10 : 120);
    }
    return $out;
}

function profile_save(string $email, array $p): void {
    $p['updated'] = time();
    ep_setting_set('profile:' . strtolower($email), json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * Signature HTML. $p values are plain text and escaped here. With $tokens = true the result holds %%name%% style
 * placeholders and <!--L:x-->…<!--/L--> line markers for the live preview in the panel (never stored).
 */
function sig_build(array $t, array $p, string $email, bool $tokens = false): string {
    static $logo = [];
    $lf = $t['logo'];
    $mime = ['gif' => 'image/gif', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'][strtolower(pathinfo($lf, PATHINFO_EXTENSION))] ?? 'image/png';
    if (!isset($logo[$lf])) $logo[$lf] = is_readable($lf) ? 'data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($lf)) : '';
    $v = fn(string $k) => $tokens ? '%%' . $k . '%%' : h((string)($p[$k] ?? ''));
    $has = fn(string $k) => $tokens || trim((string)($p[$k] ?? '')) !== '';
    $line = function (string $key, string $html) use ($tokens, $has) {
        if (!$has($key)) return '';
        $d = '<div style="margin:0">' . $html . '</div>';
        return $tokens ? "<!--L:$key-->$d<!--/L-->" : $d;
    };
    $name = $tokens ? '%%NAME%%' : h(mb_strtoupper((string)($p['name'] ?? '')));
    $role = $tokens ? '%%role%%' : h(sig_role($p, $t));
    $office = $has('office') ? $v('office') : h($t['office']);
    $ext = $tokens ? '<!--L:ext--> Ext. %%ext%%<!--/L-->' : (trim((string)($p['ext'] ?? '')) !== '' ? ' Ext. ' . $v('ext') : '');
    $mail = $tokens ? '%%email%%' : h($email);
    $web = h($t['web']);
    $img = $logo[$lf] !== '' ? '<img src="' . $logo[$lf] . '" width="' . (int)$t['logo_w'] . '" height="' . (int)$t['logo_h'] . '" alt="' . h($t['logo_alt']) . '" style="width:' . (int)$t['logo_w'] . 'px;height:' . (int)$t['logo_h'] . 'px">' : '';
    return '<table style="border-collapse:collapse;border-spacing:0;font-family:Helvetica,Arial,sans-serif;color:#000000;background-color:#ffffff"><tbody><tr>'
        . '<td style="padding-right:15pt;vertical-align:middle">' . $img . '</td>'
        . '<td style="border-left:1.5pt solid ' . $t['rule'] . ';padding-left:15pt;vertical-align:middle;font-size:9pt;line-height:1.5">'
        . '<div style="margin:0"><b style="color:' . $t['accent'] . '">' . $name . '</b></div>'
        . '<div style="margin:0"><b>' . $role . '</b></div>'
        . $line('mobile', "\u{1F4F1} " . $v('mobile') . ' (Mobile)')
        . '<div style="margin:0">' . "\u{2709}\u{FE0F} " . '<a href="mailto:' . $mail . '" style="color:#000000;text-decoration:none">' . $mail . '</a></div>'
        . '<div style="margin:0">' . "\u{1F4DE} " . $office . $ext . ' (Office)</div>'
        . '<div style="margin:0">' . "\u{1F310} " . '<a href="' . $web . '/" style="color:#0000ee">' . $web . '</a></div>'
        . '<div style="margin:0">' . "\u{1F3E2} " . h($t['address']) . '</div>'
        . '</td></tr></tbody></table>';
}

/** "Title | Department | Company"; the department is left out when the title already names it. */
function sig_role(array $p, array $t): string {
    $title = trim((string)($p['title'] ?? '')); $dept = trim((string)($p['dept'] ?? ''));
    if ($dept !== '' && $title !== '' && stripos($title, $dept) !== false) $dept = '';
    $r = implode(' | ', array_filter([$title, $dept, ($t['role_company'] ?? true) ? $t['company'] : ''], fn($x) => $x !== ''));
    return !empty($t['role_upper']) ? mb_strtoupper($r) : $r;
}

/** The user's current GenCore Mail signature for this address (or null). */
function sig_current(string $email): ?array {
    $st = zm_db()->prepare('SELECT data FROM user_settings WHERE email = ?');
    $st->execute([strtolower($email)]);
    $d = json_decode((string)$st->fetchColumn(), true);
    $s = is_array($d) ? ($d['signatures'][strtolower($email)] ?? null) : null;
    return is_array($s) && trim(strip_tags((string)($s['html'] ?? ''), '<img>')) !== '' ? $s : null;
}

/** Write the signature into the user's GenCore Mail settings, keeping every other setting. */
function sig_store(string $email, string $html, ?string $login = null): void {
    // $login: the GenCore Mail sign-in whose settings hold it (default: the mailbox itself). A mailbox added as an extra
    // account inside someone's GenCore Mail keeps its signature in that person's settings.
    $email = strtolower($email);
    $row = strtolower($login ?? $email);
    $pdo = zm_db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT data FROM user_settings WHERE email = ? FOR UPDATE');
        $st->execute([$row]);
        $raw = $st->fetchColumn();
        $data = $raw !== false ? json_decode((string)$raw, true) : [];
        if (!is_array($data)) throw new RuntimeException(brand_app() . ' settings for ' . $email . ' are not readable');
        $old = is_array($data['signatures'][$email] ?? null) ? $data['signatures'][$email] : [];
        if (!isset($data['signatures']) || !is_array($data['signatures'])) $data['signatures'] = [];
        $data['signatures'][$email] = ['html' => $html, 'onNew' => $old['onNew'] ?? true, 'onReply' => $old['onReply'] ?? true];
        // GenCore Mail keeps IT's signature if a window opened before this change sends the replaced one back (see put_settings)
        if (!empty($old['html']) && $old['html'] !== $html) {
            if (!isset($data['sigPrev']) || !is_array($data['sigPrev'])) $data['sigPrev'] = [];
            $data['sigPrev'][$email] = hash('sha256', (string)$old['html']);
        }
        $pdo->prepare('INSERT INTO user_settings (email, data, updated) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), updated = VALUES(updated)')
            ->execute([$row, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Save details and (for domains with a template) the GenCore Mail signature. Returns a short result message. */
function profile_apply(string $email, string $domain, array $p, bool $writeSig): string {
    profile_save($email, $p);
    $t = sig_template($domain);
    if (!$writeSig || !$t) return 'Details saved.';
    try {
        sig_store($email, sig_build($t, $p, $email));
        return 'Details and ' . brand_app() . ' signature saved.';
    } catch (Throwable $e) {
        error_log('email-panel signature: ' . $e->getMessage());
        return 'Details saved, but the ' . brand_app() . ' signature could not be written.';
    }
}

/** The detail fields for a form ($p = current values). */
function profile_fields_html(array $p, string $idp = 'pf'): string {
    $ph = ['name' => 'First Last', 'title' => 'e.g. Head of Business Operations', 'dept' => 'e.g. Sales (optional)', 'mobile' => '+92 300 1234567', 'office' => '+92 42 345 11111', 'ext' => 'e.g. 204'];
    $o = '';
    foreach (PROFILE_FIELDS as $k => $l) {
        $type = in_array($k, ['mobile', 'office', 'ext'], true) ? 'tel' : 'text';
        $o .= '<div class="field"><label for="' . $idp . '_' . $k . '">' . h($l) . '</label><input id="' . $idp . '_' . $k . '" name="p_' . $k . '" type="' . $type . '" data-sig="' . $k . '"'
            . ' value="' . h((string)($p[$k] ?? '')) . '" placeholder="' . h($ph[$k]) . '"' . ($k === 'ext' ? ' maxlength="10"' : '') . ($k === 'name' ? ' autocomplete="off"' : '') . '></div>';
    }
    return $o;
}

/** Live preview box + script: fills the token template from the inputs with data-sig inside $formSel. */
function sig_preview_html(array $t, string $email, string $formSel): string {
    $tpl = sig_build($t, [], $email, true);
    $def = json_encode(['office' => $t['office'], 'company' => ($t['role_company'] ?? true) ? $t['company'] : '', 'upper' => !empty($t['role_upper']), 'email' => $email, 'dom' => substr(strrchr($email, '@') ?: '', 1)]);
    return '<div class="sig-preview" style="border:1px solid var(--border,#ddd);border-radius:8px;padding:14px;background:#fff;overflow:auto"><div data-sig-out></div></div>'
        . '<template data-sig-tpl>' . $tpl . '</template>'
        . '<script>(function(){var f=document.querySelector(' . json_encode($formSel) . ');if(!f)return;var box=f.querySelector("[data-sig-out]"),tpl=f.querySelector("[data-sig-tpl]").innerHTML,D=' . $def . ';'
        . 'function e(s){return String(s).replace(/[&<>"]/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\\"":"&quot;"}[c]})}'
        . 'function g(k){var i=f.querySelector("[data-sig="+k+"]");return i?i.value.trim():""}'
        . 'function r(){var lp=f.querySelector("[name=local_part]"),em=lp?(lp.value.trim().toLowerCase()||"first.last")+"@"+D.dom:D.email;'
        . 'var v={name:g("name"),title:g("title"),dept:g("dept"),mobile:g("mobile"),office:g("office")||D.office,ext:g("ext"),email:em};'
        . 'var h=tpl.replace(/<!--L:(\\w+)-->([\\s\\S]*?)<!--\\/L-->/g,function(m,k,x){return v[k]?x:""});'
        . 'var dp=(v.dept&&v.title&&v.title.toLowerCase().indexOf(v.dept.toLowerCase())>=0)?"":v.dept;h=h.replace("%%NAME%%",e(v.name.toUpperCase()||"FULL NAME")).replace("%%role%%",e((function(r){return D.upper?r.toUpperCase():r})([v.title,dp,D.company].filter(Boolean).join(" | "))));'
        . 'h=h.replace(/%%(\\w+)%%/g,function(m,k){return e(v[k]||"")});box.innerHTML=h}'
        . 'f.addEventListener("input",r);r()})();</script>';
}
