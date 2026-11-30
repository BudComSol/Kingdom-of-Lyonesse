<?php

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "Email confirmation integration test skipped: pdo_sqlite is unavailable\n";
    exit;
}

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

if (($argv[1] ?? '') === '--child') {
    $db = new PDO('sqlite:' . $argv[2], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $action = $argv[3];
    $uid = $action === 'request' ? 42 : 0;
    $user = $uid ? $db->query('SELECT * FROM users WHERE id = 42')->fetch(PDO::FETCH_ASSOC) : false;
    $_SESSION = ['save_csrf_token' => 'csrf'];
    $_SERVER['REQUEST_METHOD'] = $action === 'preview' ? 'GET' : 'POST';
    $_POST = $action === 'request'
        ? ['csrf_token' => 'csrf', 'email' => 'hero@example.test', 'password' => 'secret']
        : ($_SERVER['REQUEST_METHOD'] === 'POST' ? ['id' => '42', 'token' => $argv[4]] : []);
    $_GET = $action === 'preview' ? ['id' => '42', 'token' => $argv[4]] : [];
    $messages = [];
    $sent = [];
    function checking($value) { return trim(htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8')); }
    function env($name, $default = null, $parse = true) { return 'https://game.example.test'; }
    function hashPassword($password) { return password_hash($password, PASSWORD_BCRYPT); }
    function fch($sql, $params = []) {
        if (str_contains($sql, 'GET_LOCK')) return ['acquired' => 1];
        if (str_contains($sql, 'RELEASE_LOCK')) return ['released' => 1];
        $stmt = $GLOBALS['db']->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    function qry($sql, $params = []) {
        $stmt = $GLOBALS['db']->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
    function err($message) { $GLOBALS['messages'][] = $message; }
    function msg($message) { $GLOBALS['messages'][] = $message; }
    function testMail($to, $subject, $body, $headers) {
        $GLOBALS['sent'][] = $body;
        return true;
    }
    function head($title, $uid) {}
    function foot($uid) {}
    ob_start();
    register_shutdown_function(function () {
        echo json_encode(['html' => ob_get_clean(), 'messages' => $GLOBALS['messages'], 'sent' => $GLOBALS['sent']]);
    });
    $file = $action === 'request' ? 'save.php' : 'confirm-email.php';
    $source = file_get_contents(__DIR__ . '/../' . $file);
    $source = str_replace(['require_once __DIR__ . "/core/func.php";', "require_once __DIR__ . '/core/func.php';"], '', $source);
    $source = str_replace('if (!mail(', 'if (!testMail(', $source);
    eval('?>' . $source);
    exit;
}

function runAction($path, $action, $token = '') {
    $process = proc_open([PHP_BINARY, __FILE__, '--child', $path, $action, $token],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), "Could not start $action");
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, "$action failed: $errors");
    $result = json_decode($output, true);
    check(is_array($result), "$action returned invalid output: $output $errors");
    return $result;
}

function requestToken($path) {
    $result = runAction($path, 'request');
    check(preg_match('/token=([a-f0-9]{64})/', $result['sent'][0] ?? '', $match) === 1, 'Confirmation email was not sent');
    return $match[1];
}

$path = tempnam(sys_get_temp_dir(), 'lyonesse-confirm-');
check($path !== false, 'Could not create test database');
try {
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE users (
        id INTEGER PRIMARY KEY, email TEXT NOT NULL DEFAULT '', password TEXT NOT NULL DEFAULT 'guest',
        hash_password TEXT NOT NULL DEFAULT '', save INTEGER NOT NULL DEFAULT 1,
        pending_email TEXT NOT NULL DEFAULT '', pending_password TEXT NOT NULL DEFAULT '',
        email_confirmation_hash TEXT NOT NULL DEFAULT '', email_confirmation_expires INTEGER NOT NULL DEFAULT 0,
        silver INTEGER NOT NULL DEFAULT 0, gold INTEGER NOT NULL DEFAULT 0,
        premium INTEGER NOT NULL DEFAULT 0, premium_time INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec('INSERT INTO users (id) VALUES (42)');
    $first = requestToken($path);
    $second = requestToken($path);
    $row = $db->query('SELECT * FROM users WHERE id = 42')->fetch(PDO::FETCH_ASSOC);
    check($row['save'] == 1 && $row['email'] === '' && $row['password'] === 'guest' && $row['silver'] == 0, 'Request must not activate credentials or rewards');
    check(str_contains(runAction($path, 'confirm', $first)['html'], 'invalid or has expired'), 'A new request must invalidate the previous link');
    check(str_contains(runAction($path, 'preview', $second)['html'], 'Confirm Email'), 'An unexpired link should show a confirmation form');
    check($db->query('SELECT save FROM users WHERE id = 42')->fetchColumn() == 1, 'Link preview must not save the account');
    $db->exec('UPDATE users SET email_confirmation_expires = 0 WHERE id = 42');
    check(str_contains(runAction($path, 'confirm', $second)['html'], 'invalid or has expired'), 'Expired links must not save an account');
    $third = requestToken($path);
    $db->exec("INSERT INTO users (id, email, save) VALUES (99, 'hero@example.test', 2)");
    check(str_contains(runAction($path, 'confirm', $third)['html'], 'already linked'), 'Confirmation must reject an address claimed since the request');
    $db->exec('DELETE FROM users WHERE id = 99');
    check(str_contains(runAction($path, 'confirm', $third)['html'], 'account is saved'), 'Confirmation should succeed');
    $row = $db->query('SELECT * FROM users WHERE id = 42')->fetch(PDO::FETCH_ASSOC);
    check($row['save'] == 2 && $row['email'] === 'hero@example.test' && password_verify('secret', $row['password']), 'Confirmation must activate the right credentials');
    check($row['silver'] == 20 && $row['gold'] == 10 && $row['premium'] == 2 && $row['pending_password'] === '' && $row['email_confirmation_hash'] === '', 'Confirmation must award once and clear pending secrets');
    check(str_contains(runAction($path, 'confirm', $third)['html'], 'invalid or has expired'), 'A confirmed link cannot be reused');
    check($db->query('SELECT silver FROM users WHERE id = 42')->fetchColumn() == 20, 'Replay must not award again');
} finally {
    unset($db);
    unlink($path);
}

echo "Email confirmation integration test passed\n";
