<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * Client for gencore-controller (roadmap F-10): root actions without sudo.
 * See config/sbin/gencore-controller for the protocol. Returns ['rc' => int, 'stdout' => string] or ['error' => string].
 */
// paths can be moved by the environment (Docker: shared volumes); PHP-FPM passes it with clear_env = no
define('CONTROLLER_SOCK', getenv('GENCORE_CONTROLLER_SOCK') ?: '/run/gencore/controller.sock');
define('CONTROLLER_KEY', getenv('GENCORE_CONTROLLER_KEY') ?: '/etc/gencore/controller.key');

function controller_call(string $helper, array $args, int $timeout = 300): array {
    static $key = null;
    if ($key === null) $key = is_readable(CONTROLLER_KEY) ? trim((string)file_get_contents(CONTROLLER_KEY)) : '';
    if ($key === '') return ['error' => 'controller key not readable'];
    $args_json = json_encode(array_map('strval', array_values($args)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ts = time(); $nonce = bin2hex(random_bytes(16));
    $req = ['helper' => $helper, 'args' => $args_json, 'ts' => $ts, 'nonce' => $nonce,
            'sig' => hash_hmac('sha256', "$helper\n$ts\n$nonce\n$args_json", $key)];
    $s = @stream_socket_client('unix://' . CONTROLLER_SOCK, $errno, $errstr, 5);
    if (!$s) return ['error' => 'controller not reachable'];
    stream_set_timeout($s, $timeout);
    fwrite($s, json_encode($req) . "\n");
    $line = stream_get_contents($s);
    fclose($s);
    $r = json_decode((string)$line, true);
    return is_array($r) ? $r : ['error' => 'no reply from controller'];
}

/** Run a helper whose stdout is JSON (email-panel-tool, email-panel-f2b). */
function controller_json(string $helper, array $args): array {
    $r = controller_call($helper, $args);
    if (isset($r['error'])) return ['ok' => false, 'error' => 'Helper not available: ' . $r['error']];
    $data = json_decode((string)($r['stdout'] ?? ''), true);
    return is_array($data) ? $data : ['ok' => false, 'error' => 'Helper returned no data (rc=' . ($r['rc'] ?? '?') . ').'];
}

/** Split a string built with escapeshellarg() pieces back into arguments (for the old mlmmj_exec callers). */
function shell_tokens(string $s): array {
    preg_match_all("/(?:'[^']*'|\\\\'|[^\\s'\\\\]+)+/", $s, $m);
    return array_map(fn($t) => preg_replace_callback("/'([^']*)'|\\\\'/", fn($x) => $x[0] === "\\'" ? "'" : $x[1], $t), $m[0]);
}
