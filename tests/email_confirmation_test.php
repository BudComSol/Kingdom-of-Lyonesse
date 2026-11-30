<?php

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

if (($argv[1] ?? '') === '--child') {
    $case = $argv[2];
    $token = str_repeat('a', 64);
    $uid = 0;
    $_SERVER['REQUEST_METHOD'] = in_array($case, ['preview', 'expired', 'invalid'], true) ? 'GET' : 'POST';
    $input = ['id' => '42', 'token' => $case === 'invalid' ? 'not-a-token' : $token];
    $_GET = $_SERVER['REQUEST_METHOD'] === 'GET' ? $input : [];
    $_POST = $_SERVER['REQUEST_METHOD'] === 'POST' ? $input : [];
    $queries = [];
    $lookups = [];
    class TestStatement {
        public function rowCount() { return $GLOBALS['case'] === 'replayed' ? 0 : 1; }
    }
    function fch($sql, $params = []) {
        $GLOBALS['lookups'][] = [$sql, $params];
        if (str_contains($sql, 'GET_LOCK')) return ['acquired' => $GLOBALS['case'] === 'lock-failure' ? 0 : 1];
        if (str_contains($sql, 'RELEASE_LOCK')) return ['released' => 1];
        if (str_contains($sql, '`pending_email`')) {
            return $GLOBALS['case'] === 'expired' ? false : ['pending_email' => 'hero@example.test'];
        }
        return $GLOBALS['case'] === 'duplicate' ? ['id' => 99] : false;
    }
    function qry($sql, $params) {
        $GLOBALS['queries'][] = [$sql, $params];
        return new TestStatement();
    }
    function head($title, $uid) {}
    function foot($uid) {}
    ob_start();
    register_shutdown_function(function () {
        echo json_encode(['html' => ob_get_clean(), 'queries' => $GLOBALS['queries'], 'lookups' => $GLOBALS['lookups']]);
    });
    $source = file_get_contents(__DIR__ . '/../confirm-email.php');
    $source = str_replace("require_once __DIR__ . '/core/func.php';", '', $source);
    eval('?>' . $source);
    exit;
}

function runCase($case) {
    $process = proc_open([PHP_BINARY, __FILE__, '--child', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), "Could not start $case");
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, "$case failed: $errors");
    $result = json_decode($output, true);
    check(is_array($result), "$case returned invalid result: $output $errors");
    return $result;
}

$result = runCase('preview');
check($result['queries'] === [] && str_contains($result['html'], 'Confirm Email'), 'Opening a link must not activate the account');
check(str_contains($result['lookups'][0][0], '`email_confirmation_expires` > ?')
    && $result['lookups'][0][1][1] === hash('sha256', str_repeat('a', 64)), 'The pending token and expiry must be checked');

$result = runCase('success');
check(count($result['queries']) === 1 && str_contains($result['html'], 'account is saved'), 'Confirmation must activate the account without an existing session');
[$sql, $params] = $result['queries'][0];
check(str_contains($sql, '`email` = `pending_email`') && str_contains($sql, '`password` = `pending_password`'), 'Confirmation must activate the pending credentials');
check(str_contains($sql, '`email_confirmation_hash` = \'\'') && str_contains($sql, '`email_confirmation_hash` = ?') && str_contains($sql, '`email_confirmation_expires` > ?'), 'Confirmation must atomically consume an unexpired token');
check(str_contains($sql, '`silver` = `silver` + 20') && str_contains($sql, '`gold` = `gold` + 10') && str_contains($sql, '`premium` = 2'), 'Confirmation must grant the save bonus');
check($params[1] >= time() + 3 * 86400 - 10 && $params[1] <= time() + 3 * 86400 && $params[2] === 42, 'VIP must begin at confirmation for the correct hero');
check(str_contains(end($result['lookups'])[0], 'RELEASE_LOCK'), 'Confirmation must release the email lock');

foreach (['invalid', 'expired', 'duplicate', 'lock-failure'] as $case) {
    $result = runCase($case);
    check($result['queries'] === [] && !str_contains($result['html'], 'account is saved'), "$case must not activate an account");
}
$result = runCase('replayed');
check(str_contains($result['html'], 'invalid or has expired') && !str_contains($result['html'], 'account is saved'), 'A consumed token must not grant rewards again');

echo "Email confirmation tests passed\n";
