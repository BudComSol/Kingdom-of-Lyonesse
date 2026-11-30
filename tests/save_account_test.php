<?php

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

if (($argv[1] ?? '') === '--child') {
    $case = $argv[2];
    $user = ['save' => $case === 'saved' ? 2 : 1];
    $uid = 42;
    $_SERVER['REQUEST_METHOD'] = $case === 'render' ? 'GET' : 'POST';
    $_SESSION = ['u' => 42, 'save_csrf_token' => 'csrf'];
    $_POST = $case === 'render' ? [] : [
        'password' => 'secret',
        'email' => $case === 'invalid' ? 'invalid' : 'hero@example.test',
        'csrf_token' => $case === 'csrf' ? 'wrong' : 'csrf',
    ];
    $queries = [];
    $messages = [];
    $sent = [];
    class TestStatement {
        public function rowCount() { return 1; }
    }
    function checking($value) { return $value; }
    function fch($sql, $params = []) { return $GLOBALS['case'] === 'duplicate' ? ['id' => 99] : false; }
    function err($message) { $GLOBALS['messages'][] = $message; }
    function msg($message) { $GLOBALS['messages'][] = $message; }
    function hashPassword($password) { return 'hashed-password'; }
    function env($name, $default = null, $parse = true) {
        return $GLOBALS['case'] === 'unconfigured' ? 'auto' : 'https://game.example.test';
    }
    function qry($sql, $params) {
        $GLOBALS['queries'][] = [$sql, $params];
        return new TestStatement();
    }
    function testMail($to, $subject, $body, $headers) {
        $GLOBALS['sent'][] = [$to, $subject, $body, $headers];
        return $GLOBALS['case'] !== 'mail-failure';
    }
    function head($title, $uid) {}
    function foot($uid) {}
    ob_start();
    register_shutdown_function(function () {
        $html = ob_get_clean();
        echo json_encode(['html' => $html, 'queries' => $GLOBALS['queries'], 'messages' => $GLOBALS['messages'], 'sent' => $GLOBALS['sent']]);
    });
    $source = file_get_contents(__DIR__ . '/../save.php');
    $source = str_replace('require_once __DIR__ . "/core/func.php";', '', $source);
    $source = str_replace('if (!mail(', 'if (!testMail(', $source);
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

$result = runCase('success');
check(count($result['queries']) === 1 && count($result['sent']) === 1, 'A request should store pending credentials and send a message');
[$sql, $params] = $result['queries'][0];
check(str_contains($sql, '`pending_password`') && !str_contains($sql, '`save` = 2'), 'The account must remain a guest until confirmed');
check($params[0] === 'hero@example.test' && $params[1] === 'hashed-password' && $params[4] === 42, 'Pending credentials should belong to the current hero');
check($params[3] >= time() + 86390 && $params[3] <= time() + 86400, 'Confirmation should expire in 24 hours');
check(preg_match('~https://game\.example\.test/confirm-email\.php\?id=42&token=([a-f0-9]{64})~', $result['sent'][0][2], $match) === 1, 'Mail must contain the confirmation link');
check(hash('sha256', $match[1]) === $params[2] && $match[1] !== $params[2], 'Only a hash of the token should be stored');
check(str_contains($result['messages'][0], 'confirm'), 'The player should be told to confirm');

foreach (['invalid', 'saved', 'csrf', 'duplicate', 'unconfigured'] as $case) {
    $result = runCase($case);
    check($result['queries'] === [] && $result['sent'] === [], "$case must not start confirmation");
}
$result = runCase('mail-failure');
check(count($result['queries']) === 2 && str_contains($result['queries'][1][0], '`email_confirmation_hash` = ?'), 'Mail failure must invalidate only the failed request');
check(str_contains($result['messages'][0], 'Unable to send'), 'Mail failure must be reported');
$result = runCase('render');
check(str_contains($result['html'], 'csrf_token') && str_contains($result['html'], 'Confirm your email'), 'Save page should explain confirmation and protect the form');

echo "Save account tests passed\n";
