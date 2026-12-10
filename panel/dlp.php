<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Data protection (roadmap v0.4: C-01 detectors, C-02 rules GUI, C-03 test a message, C-05 incidents and reports).
 * Rules live in emailpanel.dlp_rules; gencore-ratelimit-sync writes them for the Rspamd plugin gencore_dlp (within a
 * minute); the plugin reports incidents (masked samples only) that gencore-dlp moves into emailpanel.dlp_incidents.
 * Monitor first, then block: a rule in monitor mode only records what it would have stopped.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/controller-lib.php';
require_auth();
require_global();

const DLP_DETECTORS = [
    'card' => ['Payment card numbers', 'Valid card numbers (checked with the Luhn sum), with or without spaces.'],
    'cnic' => ['CNIC numbers', 'Pakistani identity card numbers written as 12345-1234567-1.'],
    'iban' => ['Bank account numbers (IBAN)', 'Valid IBANs (checked with their check digits).'],
    'words' => ['Words and phrases', 'Any of the listed words, whole words only, any capitals.'],
    'regex' => ['Pattern', 'A regular expression (PCRE), for example MRN-[0-9]{6} for record numbers.'],
    'ext' => ['Attachment types', 'Attachments with these file endings, for example xlsx, csv, zip.'],
];
const DLP_FOUND_LABELS = ['attach-type' => 'File type not allowed', 'attach-size' => 'Attachment too large', 'attach-encrypted' => 'Password-protected archive'];
// C-10 medical pack: rules for a clinic, all in monitor mode (a two-week pilot shows what they catch before any blocks)
const DLP_MEDICAL_PACK = [
    ['Medical: patient records sent outside', 1, [['t' => 'words', 'n' => 2, 'w' => ['patient name', 'patient id', 'mrn', 'medical record', 'medical record number', 'date of birth', 'dob', 'admission', 'discharge summary', 'diagnosis', 'diagnosed with', 'history of present illness', 'treatment plan', 'clinical notes', 'case notes']]]],
    ['Medical: lab and imaging results sent outside', 1, [['t' => 'words', 'n' => 2, 'w' => ['lab result', 'lab report', 'test result', 'hba1c', 'cbc', 'complete blood count', 'lipid profile', 'biopsy', 'histopathology', 'pathology report', 'radiology report', 'x-ray', 'mri', 'ct scan', 'ultrasound', 'hiv', 'hepatitis', 'pcr']]]],
    ['Medical: prescriptions sent outside', 1, [['t' => 'words', 'n' => 2, 'w' => ['prescription', 'rx', 'dosage', 'mg twice daily', 'once daily', 'tablet', 'capsule', 'injection', 'refill', 'pharmacy']]]],
    ['Medical: diagnosis codes (ICD-10) sent outside', 0, [['t' => 'words', 'n' => 1, 'w' => ['icd', 'icd-10', 'diagnosis', 'dx']], ['t' => 'regex', 'n' => 1, 're' => '\\b[A-TV-Z][0-9][0-9AB](\\.[0-9A-TV-Z]{1,4})?\\b']]],
    ['Medical: identity numbers with patient words', 0, [['t' => 'cnic', 'n' => 1], ['t' => 'words', 'n' => 1, 'w' => ['patient', 'mrn', 'medical', 'clinic', 'hospital', 'diagnosis']]]],
    ['Medical: spreadsheets and exports sent outside', 1, [['t' => 'ext', 'x' => ['xlsx', 'xls', 'csv', 'ods', 'mdb', 'accdb', 'sql', 'hl7', 'dcm']]]],
];
const DLP_STARTERS = [
    'cards' => ['Card numbers sent outside', 'monitor', [['t' => 'card', 'n' => 1]]],
    'cnic' => ['CNIC numbers sent outside', 'monitor', [['t' => 'cnic', 'n' => 1]]],
    'medical' => ['Patient information sent outside', 'monitor', [['t' => 'words', 'n' => 2, 'w' => ['diagnosis', 'patient', 'mrn', 'medical record', 'prescription', 'lab result', 'discharge summary', 'date of birth']]]],
    'sheets' => ['Spreadsheets sent outside', 'monitor', [['t' => 'ext', 'x' => ['xlsx', 'xls', 'csv', 'ods']]]],
];

// ── the same detectors as the Rspamd plugin, for highlighting in "Test a message" ───────────────────────────────
function dlp_luhn(string $d): bool { $s = 0; $alt = false; for ($i = strlen($d) - 1; $i >= 0; $i--) { $n = (int)$d[$i]; if ($alt) { $n *= 2; if ($n > 9) $n -= 9; } $s += $n; $alt = !$alt; } return $s % 10 === 0; }
function dlp_iban_ok(string $s): bool {
    if (strlen($s) < 15 || strlen($s) > 34) return false;
    $r = substr($s, 4) . substr($s, 0, 4); $rem = 0;
    foreach (str_split($r) as $c) { $v = ctype_digit($c) ? $c : (string)(ord($c) - 55); foreach (str_split($v) as $x) $rem = ($rem * 10 + (int)$x) % 97; }
    return $rem === 1;
}
/** [[start, length, type], ...] for one detector */
function dlp_spans(string $text, array $det): array {
    $out = [];
    switch ($det['t'] ?? '') {
        case 'card':
            preg_match_all('/(?<!\d)\d[\d \-]{11,30}\d(?!\d)/', $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$s, $o]) { $d = preg_replace('/\D/', '', $s); if (strlen($d) >= 13 && strlen($d) <= 19 && dlp_luhn($d) && !preg_match('/^(\d)\1+$/', $d)) $out[] = [$o, strlen($s), 'card']; }
            break;
        case 'cnic':
            preg_match_all('/(?<!\d)\d{5}-\d{7}-\d(?!\d)/', $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$s, $o]) $out[] = [$o, strlen($s), 'cnic'];
            break;
        case 'iban':
            preg_match_all('/(?<![A-Za-z0-9])[A-Za-z]{2}\d{2}[A-Za-z0-9 ]{11,40}/', $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$s, $o]) { $t = rtrim($s); $c = strtoupper(str_replace(' ', '', $t)); if (dlp_iban_ok($c)) $out[] = [$o, strlen($t), 'iban']; }
            break;
        case 'words':
            foreach ($det['w'] ?? [] as $w) { if ($w === '') continue;
                preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/iu', $text, $m, PREG_OFFSET_CAPTURE);
                foreach ($m[0] as [$s, $o]) $out[] = [$o, strlen($s), 'words']; }
            break;
        case 'regex':
            $re = '~' . str_replace('~', '\~', (string)($det['re'] ?? '')) . '~i';
            if (@preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE)) foreach ($m[0] as [$s, $o]) if ($s !== '') $out[] = [$o, strlen($s), 'regex'];
            break;
    }
    return $out;
}
function dlp_highlight(string $text, array $spans): string {
    usort($spans, fn($a, $b) => $a[0] <=> $b[0]);
    $h = ''; $pos = 0;
    foreach ($spans as [$o, $l, $t]) { if ($o < $pos) continue; $h .= h(substr($text, $pos, $o - $pos)) . '<mark title="' . h(DLP_DETECTORS[$t][0] ?? $t) . '">' . h(substr($text, $o, $l)) . '</mark>'; $pos = $o + $l; }
    return $h . h(substr($text, $pos));
}

/** detectors from the editor form; throws on bad input */
function dlp_form_detectors(array $p): array {
    $dets = [];
    foreach (['card', 'cnic', 'iban'] as $t) if (!empty($p["d_$t"])) $dets[] = ['t' => $t, 'n' => max(1, min(1000, (int)($p["n_$t"] ?? 1)))];
    if (!empty($p['d_words'])) {
        $w = array_values(array_unique(array_filter(array_map(fn($x) => mb_strtolower(trim($x)), preg_split('/[\r\n,]+/', (string)($p['words'] ?? ''))))));
        if (!$w) throw new RuntimeException('List at least one word or phrase.');
        $dets[] = ['t' => 'words', 'n' => max(1, min(1000, (int)($p['n_words'] ?? 1))), 'w' => array_slice($w, 0, 500)];
    }
    if (!empty($p['d_regex'])) {
        $re = trim((string)($p['regex'] ?? ''));
        if ($re === '' || strlen($re) > 500 || @preg_match('~' . str_replace('~', '\~', $re) . '~i', '') === false) throw new RuntimeException('The pattern is not a valid regular expression.');
        $dets[] = ['t' => 'regex', 'n' => max(1, min(1000, (int)($p['n_regex'] ?? 1))), 're' => $re];
    }
    if (!empty($p['d_ext'])) {
        $x = array_values(array_unique(array_filter(array_map(fn($v) => strtolower(ltrim(trim($v), '.')), explode(',', (string)($p['exts'] ?? ''))), fn($v) => preg_match('/^[a-z0-9]{1,10}$/', $v))));
        if (!$x) throw new RuntimeException('List at least one file ending, for example xlsx.');
        $dets[] = ['t' => 'ext', 'x' => $x];
    }
    if (!$dets) throw new RuntimeException('Choose at least one thing to look for.');
    return $dets;
}

$tab = in_array($_GET['tab'] ?? '', ['rules', 'held', 'incidents', 'test', 'text', 'attach', 'retention'], true) ? $_GET['tab'] : 'rules';
$test = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
            if ($name === '') throw new RuntimeException('Give the rule a name.');
            $scope = strtolower(trim((string)($_POST['scope'] ?? '*'))) ?: '*';
            if ($scope !== '*' && !preg_match('/^(@[a-z0-9.-]+|[a-z0-9._%+=-]+@[a-z0-9.-]+)$/', $scope)) throw new RuntimeException('"Applies to" must be *, @domain or one address.');
            $row = [$name, !empty($_POST['enabled']) ? 1 : 0, in_array($_POST['mode'] ?? '', ['block', 'hold', 'secure'], true) ? $_POST['mode'] : 'monitor',
                in_array($_POST['direction'] ?? '', ['out', 'in', 'both'], true) ? $_POST['direction'] : 'out', $scope,
                !empty($_POST['external_only']) ? 1 : 0, ($_POST['match'] ?? 'any') === 'all' ? 0 : 1, json_encode(dlp_form_detectors($_POST))];
            if ($id) {
                ep_db()->prepare('UPDATE dlp_rules SET name=?, enabled=?, mode=?, direction=?, scope=?, external_only=?, match_any=?, detectors=?, updated=UNIX_TIMESTAMP() WHERE id=?')->execute([...$row, $id]);
            } else {
                ep_db()->prepare('INSERT INTO dlp_rules (name, enabled, mode, direction, scope, external_only, match_any, detectors, created_by, created, updated) VALUES (?,?,?,?,?,?,?,?,?,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())')->execute([...$row, current_user()]);
                $id = (int)ep_db()->lastInsertId();
            }
            audit('dlp-rule-save', $name, ['id' => $id, 'mode' => $row[2], 'enabled' => $row[1], 'detectors' => json_decode($row[7], true)], 'ok', 'DLP rule saved');
            flash('success', 'Saved. The mail server uses it within a minute.');
        } elseif ($act === 'medical-pack') {
            $have = array_flip(ep_db()->query('SELECT name FROM dlp_rules')->fetchAll(PDO::FETCH_COLUMN));
            $st = ep_db()->prepare("INSERT INTO dlp_rules (name, mode, direction, scope, external_only, match_any, detectors, created_by, created, updated) VALUES (?, 'monitor', 'out', '*', 1, ?, ?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())");
            $n = 0;
            foreach (DLP_MEDICAL_PACK as [$name, $any, $dets]) if (!isset($have[$name])) { $st->execute([$name, $any, json_encode($dets), current_user()]); $n++; }
            audit('dlp-medical-pack', SITE_HOST, ['added' => $n], 'ok', 'Medical rule pack added');
            flash('success', $n ? "Added $n medical rules in monitor mode. Run them for two weeks, look at the incidents, then remove the noisy words and switch the useful rules to Hold or Block." : 'The medical rules are already there.');
        } elseif ($act === 'starter' && isset(DLP_STARTERS[$_POST['k'] ?? ''])) {
            [$name, $mode, $dets] = DLP_STARTERS[$_POST['k']];
            ep_db()->prepare("INSERT INTO dlp_rules (name, mode, direction, scope, external_only, match_any, detectors, created_by, created, updated) VALUES (?, ?, 'out', '*', 1, 1, ?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())")->execute([$name, $mode, json_encode($dets), current_user()]);
            audit('dlp-rule-save', $name, ['starter' => $_POST['k']], 'ok', 'DLP starter rule added');
            flash('success', "Added \"$name\" in monitor mode: it records what it finds and stops nothing. Look at the incidents after a week, then decide.");
        } elseif ($act === 'toggle' || $act === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $n = (string)(ep_db()->query('SELECT name FROM dlp_rules WHERE id = ' . $id)->fetchColumn() ?: '');
            if ($act === 'delete') ep_db()->prepare('DELETE FROM dlp_rules WHERE id = ?')->execute([$id]);
            else ep_db()->prepare('UPDATE dlp_rules SET enabled = 1 - enabled, updated = UNIX_TIMESTAMP() WHERE id = ?')->execute([$id]);
            audit('dlp-rule-' . $act, $n, ['id' => $id], 'ok', $act === 'delete' ? 'DLP rule deleted' : 'DLP rule switched on/off');
        } elseif ($act === 'reviewed') {
            ep_db()->prepare('UPDATE dlp_incidents SET reviewed = 1 - reviewed WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
            header('Location: dlp.php?tab=incidents' . (isset($_POST['rule']) ? '&rule=' . (int)$_POST['rule'] : '')); exit;
        } elseif ($act === 'mailtext') {
            $txt = trim(str_replace("\r\n", "\n", (string)($_POST['disclaimer_text'] ?? '')));
            if (mb_strlen($txt) > 2000) throw new RuntimeException('Keep the disclaimer under 2000 characters.');
            $tag = trim((string)($_POST['external_tag'] ?? '')) ?: '[EXTERNAL]';
            if (mb_strlen($tag) > 40 || preg_match('/[\r\n]/', $tag)) throw new RuntimeException('Keep the tag short, on one line (up to 40 characters).');
            if (!empty($_POST['disclaimer_on']) && $txt === '') throw new RuntimeException('Write the disclaimer text first.');
            $vals = ['disclaimer_on' => !empty($_POST['disclaimer_on']) ? '1' : '0', 'disclaimer_text' => $txt,
                'external_tag_on' => !empty($_POST['external_tag_on']) ? '1' : '0', 'external_tag' => $tag];
            foreach ($vals as $k => $v) ep_setting_set($k, $v);
            audit('dlp-mailtext', SITE_HOST, $vals, 'ok', 'Disclaimer and external tag saved');
            flash('success', 'Saved. The mail server uses it within a minute.');
            header('Location: dlp.php?tab=text'); exit;
        } elseif ($act === 'hold-release' || $act === 'hold-reject') {
            $hid = (int)($_POST['id'] ?? 0);
            $r = controller_json('dlp', [$act, (string)$hid, current_user()]);
            if (empty($r['ok'])) throw new RuntimeException('Could not ' . ($act === 'hold-release' ? 'send' : 'refuse') . ' it: ' . (string)($r['error'] ?? 'unknown error'));
            audit('dlp-' . $act, (string)$hid, ['id' => $hid], 'ok', $act === 'hold-release' ? 'Held message approved and sent' : 'Held message refused');
            flash('success', $act === 'hold-release' ? 'Approved: the message is on its way and the sender is told.' : 'Refused: the message was removed and the sender is told.');
            header('Location: dlp.php?tab=held'); exit;
        } elseif ($act === 'hold-days') {
            $d = max(1, min(30, (int)($_POST['days'] ?? 3)));
            ep_setting_set('dlp_hold_days', (string)$d);
            audit('dlp-hold-days', SITE_HOST, ['days' => $d], 'ok', 'Held messages refused after ' . $d . ' days');
            flash('success', 'Saved.');
            header('Location: dlp.php?tab=held'); exit;
        } elseif ($act === 'ret-add') {   // C-09
            $scope = strtolower(trim((string)($_POST['scope'] ?? '*'))) ?: '*';
            if ($scope !== '*' && !preg_match('/^(@[a-z0-9.-]+|[a-z0-9._%+=-]+@[a-z0-9.-]+)$/', $scope)) throw new RuntimeException('"Mailboxes" must be *, @domain or one address.');
            $folder = trim((string)($_POST['folder'] ?? '*')) === 'other' ? trim((string)($_POST['folder_other'] ?? '')) : trim((string)($_POST['folder'] ?? '*'));
            if ($folder === '' || mb_strlen($folder) > 200 || preg_match('/[\x00-\x1f"\\]/', $folder)) throw new RuntimeException('Give a folder name.');
            $days = (int)($_POST['days'] ?? 0);
            if ($days < 7 || $days > 36500) throw new RuntimeException('Keep mail at least 7 days (and at most 100 years).');
            ep_db()->prepare('INSERT INTO retention_policies (scope, folder, days, created_by, created) VALUES (?, ?, ?, ?, UNIX_TIMESTAMP())')->execute([$scope, $folder, $days, current_user()]);
            audit('retention-add', $scope, ['folder' => $folder, 'days' => $days], 'ok', 'Retention policy added');
            flash('success', 'Added. It runs every night; use Preview to see what it would remove.');
            header('Location: dlp.php?tab=retention'); exit;
        } elseif ($act === 'ret-del' || $act === 'ret-toggle') {
            $id = (int)($_POST['id'] ?? 0);
            if ($act === 'ret-del') ep_db()->prepare('DELETE FROM retention_policies WHERE id = ?')->execute([$id]);
            else ep_db()->prepare('UPDATE retention_policies SET enabled = 1 - enabled WHERE id = ?')->execute([$id]);
            audit('retention-' . ($act === 'ret-del' ? 'delete' : 'toggle'), (string)$id, [], 'ok', 'Retention policy ' . ($act === 'ret-del' ? 'deleted' : 'switched on/off'));
            header('Location: dlp.php?tab=retention'); exit;
        } elseif ($act === 'hold-add') {
            $t = strtolower(trim((string)($_POST['target'] ?? '')));
            if (!preg_match('/^(@[a-z0-9.-]+\.[a-z]{2,}|[a-z0-9._%+=-]+@[a-z0-9.-]+\.[a-z]{2,})$/', $t)) throw new RuntimeException('A legal hold is for one address or @domain.');
            ep_db()->prepare('INSERT INTO legal_holds (target, reason, created_by, created) VALUES (?, ?, ?, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE reason = VALUES(reason)')
                ->execute([$t, mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255), current_user()]);
            audit('legal-hold-add', $t, ['reason' => (string)($_POST['reason'] ?? '')], 'ok', 'Legal hold placed');
            flash('success', "Legal hold on $t: retention skips it and it cannot be deleted.");
            header('Location: dlp.php?tab=retention'); exit;
        } elseif ($act === 'hold-del') {
            $t = (string)($_POST['target'] ?? '');
            ep_db()->prepare('DELETE FROM legal_holds WHERE target = ?')->execute([$t]);
            audit('legal-hold-remove', $t, [], 'ok', 'Legal hold removed');
            flash('success', "Legal hold on $t removed.");
            header('Location: dlp.php?tab=retention'); exit;
        } elseif ($act === 'attach') {
            $exts = array_values(array_unique(array_filter(array_map(fn($v) => strtolower(ltrim(trim($v), '.')), preg_split('/[\s,;]+/', (string)($_POST['attach_block'] ?? ''))), fn($v) => preg_match('/^[a-z0-9]{1,15}$/', $v))));
            $vals = ['attach_on' => !empty($_POST['attach_on']) ? '1' : '0', 'attach_dir' => ($_POST['attach_dir'] ?? '') === 'both' ? 'both' : 'in',
                'attach_block' => implode(',', $exts), 'attach_max_mb' => (string)max(0, min(500, (int)($_POST['attach_max_mb'] ?? 0))),
                'attach_enc' => !empty($_POST['attach_enc']) ? '1' : '0', 'attach_action' => ($_POST['attach_action'] ?? '') === 'junk' ? 'junk' : 'reject'];
            foreach ($vals as $k => $v) ep_setting_set($k, $v);
            audit('dlp-attach', SITE_HOST, $vals, 'ok', 'Attachment policy saved');
            flash('success', 'Saved. The mail server uses it within a minute.');
            header('Location: dlp.php?tab=attach'); exit;
        } elseif ($act === 'keep') {
            $d = max(7, min(3650, (int)($_POST['days'] ?? 180)));
            ep_setting_set('dlp_keep_days', (string)$d);
            audit('dlp-keep', SITE_HOST, ['days' => $d], 'ok', 'DLP incidents kept for ' . $d . ' days');
            flash('success', 'Saved.');
            header('Location: dlp.php?tab=incidents'); exit;
        } elseif ($act === 'test') {
            $tab = 'test';
            $from = strtolower(trim((string)($_POST['from'] ?? ''))); $to = strtolower(trim((string)($_POST['to'] ?? '')));
            $msg = str_replace("\r\n", "\n", (string)($_POST['msg'] ?? ''));
            if (strlen($msg) > 60000) throw new RuntimeException('Keep the test message under 60 KB.');
            $r = controller_json('dlp', ['test', $from, $to, base64_encode(str_replace("\n", "\r\n", $msg))]);
            $spans = []; $why = [];
            foreach (ep_db()->query('SELECT name, detectors FROM dlp_rules WHERE enabled = 1')->fetchAll() as $rule)
                foreach (json_decode($rule['detectors'], true) ?: [] as $det) { $s = dlp_spans($msg, $det); if ($s) { $spans = array_merge($spans, $s); $why[$rule['name']][] = (DLP_DETECTORS[$det['t']][0] ?? $det['t']) . ' ×' . count($s); } }
            $test = ['r' => $r, 'html' => dlp_highlight($msg, $spans), 'why' => $why, 'from' => $from, 'to' => $to, 'msg' => $msg];
            audit('dlp-test', $from, ['to' => $to], 'ok', 'DLP test message scanned');
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
        if ($act === 'test') $tab = 'test';
    } catch (PDOException $e) {
        flash('danger', 'The data protection tables are missing: run the database migrations (0011).');
    }
    if ($act !== 'test') { header('Location: dlp.php?tab=' . ($act === 'save' || $act === 'starter' || $act === 'medical-pack' || $act === 'toggle' || $act === 'delete' ? 'rules' : $tab)); exit; }
}

// CSV export of incidents (C-05 reports)
if (($_GET['export'] ?? '') === 'csv') {
    $since = time() - max(1, min(3650, (int)($_GET['days'] ?? 30))) * 86400;
    $st = ep_db()->prepare('SELECT ts, rule_name, mode, direction, sender, rcpts, subject, matches, reviewed FROM dlp_incidents WHERE ts >= ? ORDER BY ts DESC');
    $st->execute([$since]);
    audit('dlp-export', SITE_HOST, ['days' => (int)($_GET['days'] ?? 30)], 'ok', 'DLP incidents exported');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dlp-incidents-' . date('Y-m-d') . '.csv"');
    $f = fopen('php://output', 'w');
    fputcsv($f, ['time', 'rule', 'action', 'direction', 'sender', 'recipients', 'subject', 'found', 'reviewed']);
    while ($r = $st->fetch()) {
        $found = implode('; ', array_map(fn($m) => ($m['t'] ?? '') . ' x' . ($m['count'] ?? 0), json_decode($r['matches'], true) ?: []));
        // a leading = + - @ would make a spreadsheet run it as a formula
        $row = array_map(fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : $v, [date('Y-m-d H:i', (int)$r['ts']), $r['rule_name'], $r['mode'], $r['direction'], $r['sender'], $r['rcpts'], $r['subject'], $found, $r['reviewed'] ? 'yes' : 'no']);
        fputcsv($f, $row);
    }
    exit;
}

try {
    $rules = ep_db()->query('SELECT * FROM dlp_rules ORDER BY id')->fetchAll();
    $stats = ep_db()->query('SELECT COUNT(*) n, SUM(mode = "block") b, SUM(reviewed = 0) open FROM dlp_incidents WHERE ts >= UNIX_TIMESTAMP() - 7 * 86400')->fetch();
    try { $stats['held'] = (int)ep_db()->query("SELECT COUNT(*) FROM dlp_holds WHERE state = 'held'")->fetchColumn(); } catch (PDOException $e) { $stats['held'] = 0; }
} catch (PDOException $e) { $rules = null; $stats = []; }
$edit = null;
if ($rules !== null && isset($_GET['edit'])) { foreach ($rules as $r) if ((int)$r['id'] === (int)$_GET['edit']) $edit = $r; if ($_GET['edit'] === 'new') $edit = ['id' => 0, 'name' => '', 'enabled' => 1, 'mode' => 'monitor', 'direction' => 'out', 'scope' => '*', 'external_only' => 1, 'match_any' => 1, 'detectors' => '[]']; }
$mailboxes = db()->query('SELECT username FROM mailbox WHERE active = 1 ORDER BY username')->fetchAll(PDO::FETCH_COLUMN);

layout_start('Data protection', 'dlp', ['crumbs' => [['Mail flow', null]],
    'sub' => 'Find card numbers, ID numbers, patient data and other sensitive content in mail, and record or stop it.']);
?>
<?php if ($rules === null): ?><div class="alert alert-danger">The data protection tables are missing: run the database migrations (0011).</div><?php layout_end(); exit; endif; ?>
<div class="g-kpi">
  <div class="card kpi"><div class="l">Rules on</div><div class="v"><?= count(array_filter($rules, fn($r) => $r['enabled'])) ?></div><div class="s"><?= count(array_filter($rules, fn($r) => $r['enabled'] && $r['mode'] === 'block')) ?> blocking</div></div>
  <div class="card kpi"><div class="l">Incidents, 7 days</div><div class="v"><?= (int)($stats['n'] ?? 0) ?></div><div class="s"><?= (int)($stats['b'] ?? 0) ?> blocked</div></div>
  <div class="card kpi"><div class="l">Not reviewed</div><div class="v"><?= (int)($stats['open'] ?? 0) ?></div><div class="s">last 7 days</div></div>
</div>
<div class="tabs mt-3" role="tablist">
  <?php foreach (['rules' => 'Rules', 'held' => 'Held' . (!empty($stats['held']) ? ' (' . (int)$stats['held'] . ')' : ''), 'incidents' => 'Incidents', 'test' => 'Test a message', 'text' => 'Disclaimer & tag', 'attach' => 'Attachments', 'retention' => 'Retention'] as $k => $l): ?><a role="tab" class="tab<?= $tab === $k ? ' on' : '' ?>" href="dlp.php?tab=<?= $k ?>" <?= $tab === $k ? 'aria-selected="true"' : '' ?>><?= h($l) ?></a><?php endforeach; ?>
</div>

<?php if ($tab === 'rules'): ?>
<?php if ($edit !== null): $dets = []; foreach (json_decode($edit['detectors'], true) ?: [] as $d) $dets[$d['t']] = $d; ?>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
  <h3><?= $edit['id'] ? 'Edit rule' : 'New rule' ?></h3>
  <div class="grid g-2e">
    <div class="field"><label for="rn">Name</label><input id="rn" name="name" required maxlength="120" value="<?= h($edit['name']) ?>" placeholder="Patient data sent outside"></div>
    <div class="field"><label for="rm">When it matches</label><select id="rm" name="mode"><option value="monitor" <?= $edit['mode'] === 'monitor' ? 'selected' : '' ?>>Monitor: record it, deliver the message</option><option value="secure" <?= $edit['mode'] === 'secure' ? 'selected' : '' ?>>Send securely: outside recipients get a link to the secure portal</option><option value="hold" <?= $edit['mode'] === 'hold' ? 'selected' : '' ?>>Hold: an administrator approves or refuses it</option><option value="block" <?= $edit['mode'] === 'block' ? 'selected' : '' ?>>Block: refuse the message, the sender is told</option></select></div>
  </div>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="rd">Mail</label><select id="rd" name="direction"><?php foreach (['out' => 'Sent by our users', 'in' => 'Arriving from outside', 'both' => 'Both'] as $v => $l): ?><option value="<?= $v ?>" <?= $edit['direction'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="rs">Applies to</label><input id="rs" name="scope" value="<?= h($edit['scope']) ?>" placeholder="* for everyone, @domain or one address"><small class="note">The sender for sent mail, a recipient for arriving mail.</small></div>
  </div>
  <label class="small mt-2"><input type="checkbox" name="external_only" value="1" <?= $edit['external_only'] ? 'checked' : '' ?>> Only when a recipient is outside this server</label>
  <label class="small"><input type="checkbox" name="enabled" value="1" <?= $edit['enabled'] ? 'checked' : '' ?>> Rule is on</label>
  <h4 class="mt-3" style="font-size:14px">Look for <select name="match" style="width:auto;display:inline-block;padding:2px 6px;margin-left:6px"><option value="any" <?= $edit['match_any'] ? 'selected' : '' ?>>any of these</option><option value="all" <?= !$edit['match_any'] ? 'selected' : '' ?>>all of these</option></select></h4>
  <?php foreach (DLP_DETECTORS as $t => [$l, $help]): $d = $dets[$t] ?? null; ?>
  <div class="row" style="display:flex;gap:10px;align-items:flex-start;padding:8px 0;border-top:1px solid var(--tblr-border-color)">
    <label style="min-width:230px"><input type="checkbox" name="d_<?= $t ?>" value="1" <?= $d ? 'checked' : '' ?>> <b><?= h($l) ?></b><div class="note"><?= h($help) ?></div></label>
    <div style="flex:1;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <?php if ($t === 'words'): ?><textarea name="words" rows="2" placeholder="diagnosis, patient, medical record" style="flex:1;min-width:220px"><?= h(implode(', ', $d['w'] ?? [])) ?></textarea><?php endif; ?>
      <?php if ($t === 'regex'): ?><input name="regex" class="mono" value="<?= h($d['re'] ?? '') ?>" placeholder="MRN-[0-9]{6}" style="flex:1;min-width:220px"><?php endif; ?>
      <?php if ($t === 'ext'): ?><input name="exts" value="<?= h(implode(', ', $d['x'] ?? [])) ?>" placeholder="xlsx, csv" style="flex:1;min-width:220px"><?php endif; ?>
      <?php if ($t !== 'ext'): ?><span class="small">at least <input name="n_<?= $t ?>" type="number" min="1" max="1000" value="<?= (int)($d['n'] ?? 1) ?>" style="width:70px;padding:2px 6px"> found</span><?php endif; ?>
    </div></div>
  <?php endforeach; ?>
  <div class="actions"><button class="btn p" type="submit">Save</button><a class="btn" href="dlp.php">Cancel</a></div>
</form>
<?php else: ?>
<div class="card mt-3"><h3>Rules<span class="grow"></span><a class="btn p btn-xs" href="dlp.php?edit=new">New rule</a></h3>
  <?php if (!$rules): ?>
  <p class="small">No rules yet. Start with one of these; they only record what they find (monitor mode) until you switch them to hold or block.</p>
  <form method="post" class="mb-2"><?= csrf_field() ?><input type="hidden" name="action" value="medical-pack"><button class="btn p btn-xs" type="submit">+ Medical pack (<?= count(DLP_MEDICAL_PACK) ?> rules for a clinic)</button> <span class="note">patient records, lab results, prescriptions, ICD-10 codes, CNIC with patient words, data exports</span></form>
  <div style="display:flex;gap:8px;flex-wrap:wrap"><?php foreach (DLP_STARTERS as $k => [$l]): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="starter"><input type="hidden" name="k" value="<?= h($k) ?>"><button class="btn btn-xs" type="submit">+ <?= h($l) ?></button></form><?php endforeach; ?></div>
  <?php else: ?>
  <div class="tablewrap"><table class="t"><thead><tr><th>Rule</th><th>Looks for</th><th>Action</th><th>Hits</th><th></th></tr></thead><tbody>
  <?php foreach ($rules as $r): $ds = json_decode($r['detectors'], true) ?: []; ?>
    <tr class="<?= $r['enabled'] ? '' : 'muted' ?>"><td><b><?= h($r['name']) ?></b><div class="note"><?= ['out' => 'sent mail', 'in' => 'arriving mail', 'both' => 'all mail'][$r['direction']] ?>, <?= $r['scope'] === '*' ? 'everyone' : h($r['scope']) ?><?= $r['external_only'] ? ', outside recipients' : '' ?></div></td>
      <td class="small"><?= h(implode($r['match_any'] ? ' or ' : ' and ', array_map(fn($d) => (DLP_DETECTORS[$d['t']][0] ?? $d['t']) . (!empty($d['n']) && $d['n'] > 1 ? ' (' . $d['n'] . '+)' : ''), $ds))) ?></td>
      <td><?= !$r['enabled'] ? pill('off', 'n') : ($r['mode'] === 'block' ? pill('block', 'b') : ($r['mode'] === 'hold' ? pill('hold', 'w') : ($r['mode'] === 'secure' ? pill('send securely', 'ok') : pill('monitor', 'i')))) ?></td>
      <td><?= (int)$r['hits'] ?><div class="note"><?= $r['last_hit'] ? h(ago2((int)$r['last_hit'])) : '' ?></div></td>
      <td class="actions-cell"><a class="btn btn-xs btn-ghost" href="dlp.php?edit=<?= (int)$r['id'] ?>">Edit</a>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-xs btn-ghost" type="submit"><?= $r['enabled'] ? 'Turn off' : 'Turn on' ?></button></form>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Delete the rule &quot;<?= h($r['name']) ?>&quot;? Its incidents stay.">Delete</button></form></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <details class="mt-2"><summary class="small">Add a ready-made rule</summary><div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="medical-pack"><button class="btn btn-xs" type="submit">+ Medical pack (<?= count(DLP_MEDICAL_PACK) ?> rules)</button></form><?php foreach (DLP_STARTERS as $k => [$l]): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="starter"><input type="hidden" name="k" value="<?= h($k) ?>"><button class="btn btn-xs" type="submit">+ <?= h($l) ?></button></form><?php endforeach; ?></div></details>
  <?php endif; ?></div>
<?php endif; ?>

<?php elseif ($tab === 'held'):
    $show = null;
    if (isset($_GET['show'])) { $show = controller_json('dlp', ['hold-show', (string)(int)$_GET['show']]); audit('dlp-hold-show', (string)(int)$_GET['show'], [], 'ok', 'Held message opened'); }
    try { $holds = ep_db()->query("SELECT * FROM dlp_holds ORDER BY state = 'held' DESC, id DESC LIMIT 200")->fetchAll(); } catch (PDOException $e) { $holds = null; } ?>
<?php if ($holds === null): ?><div class="alert alert-danger mt-3">The table for held messages is missing: run the database migrations (0012).</div><?php else: ?>
<?php if ($show !== null): ?>
<div class="card mt-3"><h3>Held message<span class="grow"></span><a class="btn btn-xs" href="dlp.php?tab=held">Close</a></h3>
  <?php if (empty($show['ok'])): ?><div class="alert alert-warning small"><?= h((string)($show['error'] ?? 'Could not open it.')) ?></div>
  <?php else: ?><pre style="white-space:pre-wrap;font-size:12.5px;max-height:480px;overflow:auto;padding:12px;border:1px solid var(--tblr-border-color);border-radius:8px"><?= h((string)$show['text']) ?></pre><?php if (!empty($show['truncated'])): ?><p class="note">Only the first 60 KB is shown.</p><?php endif; ?><?php endif; ?>
</div>
<?php endif; ?>
<div class="card mt-3"><h3>Waiting for approval</h3>
  <p class="small">Messages a rule in <b>hold</b> mode stopped. They wait on the mail server until someone here approves them (they are sent, still signed) or refuses them. The sender gets a note either way.</p>
  <div class="tablewrap"><table class="t"><thead><tr><th>When</th><th>From → to</th><th>Rule</th><th>State</th><th></th></tr></thead><tbody>
  <?php foreach ($holds as $x): ?>
    <tr class="<?= $x['state'] === 'held' ? '' : 'muted' ?>"><td class="small"><?= h(date('d M H:i', (int)$x['ts'])) ?></td>
      <td class="small"><?= h($x['sender']) ?> → <?= h(mb_strimwidth((string)$x['rcpts'], 0, 80, '…')) ?><div class="note"><?= h($x['subject']) ?> · <?= h(fmt_size((int)$x['size'])) ?></div></td>
      <td class="small"><?= h($x['rule_name']) ?></td>
      <td><?= $x['state'] === 'held' ? pill('waiting', 'w') : ($x['state'] === 'released' ? pill('sent', 'ok') : pill($x['state'], 'n')) ?><?php if ($x['acted_by']): ?><div class="note"><?= h($x['acted_by']) ?>, <?= h(ago2((int)$x['acted_ts'])) ?></div><?php endif; ?></td>
      <td class="actions-cell"><?php if ($x['state'] === 'held'): ?><a class="btn btn-xs btn-ghost" href="dlp.php?tab=held&amp;show=<?= (int)$x['id'] ?>">View</a>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="hold-release"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button class="btn btn-xs" type="submit" data-confirm="Send this message to <?= h(mb_strimwidth((string)$x['rcpts'], 0, 80, '…')) ?>?">Approve</button></form>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="hold-reject"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Refuse and remove this message? The sender is told.">Refuse</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$holds): ?><tr><td colspan="5" class="text-muted">Nothing is waiting. Set a rule to "Hold" to have messages approved before they leave.</td></tr><?php endif; ?></tbody></table></div>
  <form method="post" class="mt-2 small"><?= csrf_field() ?><input type="hidden" name="action" value="hold-days">Refuse messages nobody decides on after <input name="days" type="number" min="1" max="30" value="<?= (int)ep_setting('dlp_hold_days', '3') ?>" style="width:70px;padding:2px 6px"> days <button class="btn btn-xs" type="submit">Save</button></form>
</div>
<?php endif; ?>

<?php elseif ($tab === 'incidents'):
    $rf = (int)($_GET['rule'] ?? 0);
    $st = ep_db()->prepare('SELECT * FROM dlp_incidents' . ($rf ? ' WHERE rule_id = ?' : '') . ' ORDER BY id DESC LIMIT 300');
    $st->execute($rf ? [$rf] : []);
    $inc = $st->fetchAll(); ?>
<div class="card mt-3"><h3>Incidents<span class="grow"></span>
  <form method="get" style="display:inline-flex;gap:6px"><input type="hidden" name="tab" value="incidents"><select name="rule" onchange="this.form.submit()" aria-label="Rule"><option value="0">All rules</option><?php foreach ($rules as $r): ?><option value="<?= (int)$r['id'] ?>" <?= $rf === (int)$r['id'] ? 'selected' : '' ?>><?= h($r['name']) ?></option><?php endforeach; ?></select></form>
  <a class="btn btn-xs" href="dlp.php?export=csv&amp;days=30">Export 30 days (CSV)</a></h3>
  <p class="note">Found values are stored masked (only their last characters), never in full.</p>
  <div class="tablewrap"><table class="t"><thead><tr><th>When</th><th>Rule</th><th>From → to</th><th>Found</th><th></th></tr></thead><tbody>
  <?php foreach ($inc as $i): $ms = json_decode($i['matches'], true) ?: []; ?>
    <tr class="<?= $i['reviewed'] ? 'muted' : '' ?>"><td class="small"><?= h(date('d M H:i', (int)$i['ts'])) ?></td>
      <td><?= h($i['rule_name']) ?><div><?= $i['mode'] === 'block' ? pill('blocked', 'b') : ($i['mode'] === 'junk' ? pill('to Junk', 'w') : ($i['mode'] === 'hold' ? pill('held', 'w') : pill('recorded', 'i'))) ?></div></td>
      <td class="small"><?= h($i['sender']) ?> → <?= h(mb_strimwidth($i['rcpts'], 0, 80, '…')) ?><div class="note"><?= h($i['subject']) ?></div></td>
      <td class="small"><?php foreach ($ms as $m): ?><div><b><?= h(DLP_DETECTORS[$m['t'] ?? '']['0'] ?? DLP_FOUND_LABELS[$m['t'] ?? ''] ?? ($m['t'] ?? '')) ?></b> ×<?= (int)($m['count'] ?? 0) ?> <span class="mono note"><?= h(implode(', ', (array)($m['sample'] ?? []))) ?></span></div><?php endforeach; ?></td>
      <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reviewed"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><?php if ($rf): ?><input type="hidden" name="rule" value="<?= $rf ?>"><?php endif; ?><button class="btn btn-xs btn-ghost" type="submit"><?= $i['reviewed'] ? 'Reopen' : 'Reviewed' ?></button></form></td></tr>
  <?php endforeach; ?>
  <?php if (!$inc): ?><tr><td colspan="5" class="text-muted">Nothing found yet.</td></tr><?php endif; ?></tbody></table></div>
  <form method="post" class="mt-2 small"><?= csrf_field() ?><input type="hidden" name="action" value="keep">Keep incidents for <input name="days" type="number" min="7" max="3650" value="<?= (int)ep_setting('dlp_keep_days', '180') ?>" style="width:80px;padding:2px 6px"> days <button class="btn btn-xs" type="submit">Save</button></form>
</div>

<?php elseif ($tab === 'text'): ?>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mailtext">
  <h3>Disclaimer on mail sent outside</h3>
  <p class="small">Added at the end of every message a mailbox here sends to someone outside this server (plain and HTML). Mail between your own mailboxes, and signed or encrypted mail, is left alone. The DKIM signature covers it.</p>
  <label class="small"><input type="checkbox" name="disclaimer_on" value="1" <?= ep_setting('disclaimer_on', '0') === '1' ? 'checked' : '' ?>> Add the disclaimer</label>
  <div class="field mt-2"><label for="dt">Text</label><textarea id="dt" name="disclaimer_text" rows="4" maxlength="2000" placeholder="This message may contain confidential patient information. If you received it by mistake, tell the sender and delete it."><?= h(ep_setting('disclaimer_text', '')) ?></textarea></div>
  <h3 class="mt-3">Tag on mail from outside</h3>
  <p class="small">Puts a tag in front of the subject of mail that comes from outside this server, so staff notice possible phishing. It also adds the header X-GenCore-External.</p>
  <label class="small"><input type="checkbox" name="external_tag_on" value="1" <?= ep_setting('external_tag_on', '0') === '1' ? 'checked' : '' ?>> Tag mail from outside</label>
  <div class="field mt-2" style="max-width:280px"><label for="et">Tag</label><input id="et" name="external_tag" maxlength="40" value="<?= h(ep_setting('external_tag', '[EXTERNAL]')) ?>"></div>
  <?php if (!is_file('/etc/rspamd/lua.local.d/gencore_mailtext.lua') && (string)getenv('GENCORE_SERVICE') === ''): ?><div class="alert alert-warning small mt-2">Not switched on in this server's spam filter yet (Rspamd plugin gencore_mailtext). The settings are saved and used once it is.</div><?php endif; ?>
  <div class="actions"><button class="btn p" type="submit">Save</button></div>
</form>

<?php elseif ($tab === 'retention'):
    try { $pols = ep_db()->query('SELECT * FROM retention_policies ORDER BY id')->fetchAll(); $lholds = ep_db()->query('SELECT * FROM legal_holds ORDER BY target')->fetchAll(); }
    catch (PDOException $e) { $pols = null; }
    $prev = null;
    if ($pols !== null && isset($_GET['preview'])) { $prev = controller_json('retention', ['preview', (string)(int)$_GET['preview']]); $prev['id'] = (int)$_GET['preview']; } ?>
<?php if ($pols === null): ?><div class="alert alert-danger mt-3">The retention tables are missing: run the database migrations (0014).</div><?php else: ?>
<div class="card mt-3"><h3>Retention policies</h3>
  <p class="small">Remove mail after a time, every night. Mail counts from the day it was saved in the mailbox. Mailboxes under legal hold are skipped. With no policy, mail is kept until people delete it.</p>
  <?php if ($prev): ?><div class="alert <?= empty($prev['ok']) ? 'alert-warning' : 'alert-info' ?> small"><?php if (empty($prev['ok'])): ?>Preview failed: <?= h((string)($prev['error'] ?? '')) ?><?php else: ?>Policy <?= (int)$prev['id'] ?> would remove <b><?= number_format((int)$prev['total']) ?></b> message(s) now, in <?= count($prev['mailboxes']) ?> of <?= (int)$prev['checked'] ?> mailboxes<?= $prev['mailboxes'] ? ': ' . h(implode(', ', array_map(fn($u, $n) => "$u $n", array_keys($prev['mailboxes']), $prev['mailboxes']))) : '' ?>.<?php endif; ?></div><?php endif; ?>
  <div class="tablewrap"><table class="t"><thead><tr><th>Mailboxes</th><th>Folder</th><th>Keep</th><th>Last night</th><th></th></tr></thead><tbody>
  <?php foreach ($pols as $p): ?><tr class="<?= $p['enabled'] ? '' : 'muted' ?>"><td><?= $p['scope'] === '*' ? 'everyone' : h($p['scope']) ?></td><td><?= $p['folder'] === '*' ? 'every folder' : h($p['folder']) ?></td><td><?= (int)$p['days'] ?> days</td>
    <td class="small"><?= $p['last_run'] ? number_format((int)$p['last_removed']) . ' removed · ' . h(ago2((int)$p['last_run'])) : '—' ?></td>
    <td class="actions-cell"><a class="btn btn-xs btn-ghost" href="dlp.php?tab=retention&amp;preview=<?= (int)$p['id'] ?>">Preview</a>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="ret-toggle"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn btn-xs btn-ghost" type="submit"><?= $p['enabled'] ? 'Turn off' : 'Turn on' ?></button></form>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="ret-del"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Delete this policy?">Delete</button></form></td></tr><?php endforeach; ?>
  <?php if (!$pols): ?><tr><td colspan="5" class="text-muted">No policies: nothing is removed automatically.</td></tr><?php endif; ?></tbody></table></div>
  <form method="post" class="mt-2" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end"><?= csrf_field() ?><input type="hidden" name="action" value="ret-add">
    <div class="field"><label for="rsc">Mailboxes</label><input id="rsc" name="scope" value="*" placeholder="*, @domain or an address"></div>
    <div class="field"><label for="rfo">Folder</label><select id="rfo" name="folder"><?php foreach (['Junk' => 'Junk', 'Trash' => 'Trash', 'Sent' => 'Sent', 'INBOX' => 'Inbox', '*' => 'Every folder', 'other' => 'Other…'] as $v => $l): ?><option value="<?= h($v) ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="rot">Other folder</label><input id="rot" name="folder_other" placeholder="Archive/2019"></div>
    <div class="field" style="max-width:130px"><label for="rdy">Keep (days)</label><input id="rdy" name="days" type="number" min="7" max="36500" value="30"></div>
    <button class="btn p" type="submit">Add</button></form>
  <p class="note mt-2">Medical records often have to be kept for years: check your local rules before removing mail from every folder.</p>
</div>
<div class="card mt-3"><h3>Legal hold</h3>
  <p class="small">For an investigation or a court case: the mail of these mailboxes (or whole domains) is not removed by retention, the mailbox cannot be deleted, and the files of a mailbox deleted earlier are kept. People can still delete their own messages; to keep every copy, use the archive.</p>
  <div class="tablewrap"><table class="t"><thead><tr><th>Mailbox or domain</th><th>Reason</th><th>Since</th><th></th></tr></thead><tbody>
  <?php foreach ($lholds as $x): ?><tr><td><b><?= h($x['target']) ?></b></td><td class="small"><?= h($x['reason']) ?></td><td class="small"><?= h(date('d M Y', (int)$x['created'])) ?> · <?= h($x['created_by']) ?></td>
    <td class="actions-cell"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="hold-del"><input type="hidden" name="target" value="<?= h($x['target']) ?>"><button class="btn btn-xs btn-danger-ghost" type="submit" data-confirm="Remove the legal hold on <?= h($x['target']) ?>?">Remove</button></form></td></tr><?php endforeach; ?>
  <?php if (!$lholds): ?><tr><td colspan="4" class="text-muted">No legal holds.</td></tr><?php endif; ?></tbody></table></div>
  <form method="post" class="mt-2" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end"><?= csrf_field() ?><input type="hidden" name="action" value="hold-add">
    <div class="field"><label for="lht">Mailbox or @domain</label><input id="lht" name="target" list="dlp-mb2" required><datalist id="dlp-mb2"><?php foreach ($mailboxes as $m): ?><option value="<?= h($m) ?>"><?php endforeach; ?></datalist></div>
    <div class="field" style="flex:1;min-width:200px"><label for="lhr">Reason</label><input id="lhr" name="reason" maxlength="255" placeholder="case number, request from…"></div>
    <button class="btn p" type="submit">Place hold</button></form>
</div>
<?php endif; ?>

<?php elseif ($tab === 'attach'): $ATT_DEF = 'exe, scr, com, pif, bat, cmd, vbs, vbe, js, jse, wsf, wsh, hta, msi, msp, cpl, jar, ps1, lnk, iso, img, vhd, vhdx, reg, scf, chm, application, gadget, inf, msc'; ?>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="attach">
  <h3>Attachment policy</h3>
  <p class="small">Stops attachments that are often used to spread malware. A file type is recognised by its name, by what the file really is (a program renamed to .pdf is still caught), and inside zip, rar and 7z archives.</p>
  <label class="small"><input type="checkbox" name="attach_on" value="1" <?= ep_setting('attach_on', '1') === '1' ? 'checked' : '' ?>> Use the attachment policy</label>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="ad">Check</label><select id="ad" name="attach_dir"><option value="in">Mail from outside</option><option value="both" <?= ep_setting('attach_dir', 'in') === 'both' ? 'selected' : '' ?>>Mail from outside and mail our users send</option></select></div>
    <div class="field"><label for="aa">When something is found</label><select id="aa" name="attach_action"><option value="reject">Refuse the message (the sender is told)</option><option value="junk" <?= ep_setting('attach_action', 'reject') === 'junk' ? 'selected' : '' ?>>Deliver it to the Junk folder</option></select></div>
  </div>
  <div class="field mt-2"><label for="ab">File types to stop</label><textarea id="ab" name="attach_block" rows="3" class="mono"><?= h(str_replace(',', ', ', ep_setting('attach_block', str_replace(' ', '', $ATT_DEF)))) ?></textarea><small class="note">File endings, separated by commas. Default: <?= h($ATT_DEF) ?>.</small></div>
  <div class="grid g-2e mt-2">
    <div class="field"><label for="am">Largest attachment (MB)</label><input id="am" name="attach_max_mb" type="number" min="0" max="500" value="<?= (int)ep_setting('attach_max_mb', '0') ?>"><small class="note">0 = no limit beyond the server's message size limit.</small></div>
    <div class="field"><label>&nbsp;</label><label class="small"><input type="checkbox" name="attach_enc" value="1" <?= ep_setting('attach_enc', '0') === '1' ? 'checked' : '' ?>> Also stop password-protected archives (they cannot be checked for viruses)</label></div>
  </div>
  <p class="note">Each stopped message appears under Incidents as "Attachment policy".</p>
  <?php if (!is_file('/etc/rspamd/lua.local.d/gencore_attach.lua') && (string)getenv('GENCORE_SERVICE') === ''): ?><div class="alert alert-warning small mt-2">Not switched on in this server's spam filter yet (Rspamd plugin gencore_attach). The settings are saved and used once it is.</div><?php endif; ?>
  <div class="actions"><button class="btn p" type="submit">Save</button></div>
</form>

<?php else: ?>
<form class="card mt-3" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="test">
  <h3>Test a message</h3>
  <p class="small">Paste text as if someone here sent it. The mail server checks it against the rules that are on (nothing is sent), and what the rules look for is highlighted.</p>
  <div class="grid g-2e"><div class="field"><label for="tf">From (a mailbox here)</label><input id="tf" name="from" list="dlp-mb" required value="<?= h($test['from'] ?? (current_user())) ?>"><datalist id="dlp-mb"><?php foreach ($mailboxes as $m): ?><option value="<?= h($m) ?>"><?php endforeach; ?></datalist></div>
    <div class="field"><label for="tt">To</label><input id="tt" name="to" required value="<?= h($test['to'] ?? 'someone@example.com') ?>"></div></div>
  <div class="field mt-2"><label for="tm">Message</label><textarea id="tm" name="msg" rows="8" required><?= h($test['msg'] ?? "Hello,\n\nthe patient's diagnosis is attached. MRN-123456, CNIC 35202-1234567-1.\nCard: 4111 1111 1111 1111") ?></textarea></div>
  <div class="actions"><button class="btn p" type="submit">Check</button></div>
</form>
<?php if ($test): $r = $test['r']; ?>
<div class="card mt-3"><h3>Result<span class="grow"></span><?= empty($r['ok']) ? pill('not checked', 'w') : (empty($r['active']) ? pill('filter not on', 'w') : (!empty($r['blocked']) ? pill('would be blocked', 'b') : (!empty($r['held']) ? pill('would be held', 'w') : (!empty($r['rules']) ? pill('would be recorded', 'i') : pill('no rule matches', 'ok'))))) ?></h3>
  <?php if (empty($r['ok'])): ?><div class="alert alert-warning small">The mail server could not check it: <?= h((string)($r['error'] ?? 'unknown error')) ?></div>
  <?php elseif (empty($r['active'])): ?><div class="alert alert-warning small">Data protection is not switched on in this server's spam filter yet (Rspamd plugin gencore_dlp). The highlights below show what the rules would find.</div>
  <?php else: ?><p class="small">Rules that matched: <b><?= h(implode(', ', $r['rules']) ?: 'none') ?></b><?= !empty($r['message']) ? ' · the sender would see: <span class="mono">' . h($r['message']) . '</span>' : '' ?></p><?php endif; ?>
  <?php if ($test['why']): ?><ul class="small"><?php foreach ($test['why'] as $rn => $w): ?><li><b><?= h($rn) ?></b>: <?= h(implode(', ', $w)) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <pre class="dlp-text" style="white-space:pre-wrap;font-size:13px;padding:12px;border:1px solid var(--tblr-border-color);border-radius:8px"><?= $test['html'] ?></pre>
</div>
<?php endif; ?>
<?php endif; ?>
<?php layout_end(); ?>
