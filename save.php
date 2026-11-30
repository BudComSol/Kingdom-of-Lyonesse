<?php
$location = true;
require_once __DIR__ . "/core/func.php";

if (($user['save'] ?? 0) >= 2) {
    header('Location: /');
    exit();
}

if (empty($_SESSION['save_csrf_token'])) {
    $_SESSION['save_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['form'])) {
    if (!empty($_POST)) {
        $csrf = $_POST['csrf_token'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['save_csrf_token'], $csrf)) {
            http_response_code(403);
            exit('Unable to verify the request. Please reload the page and try again.');
        }
        $password = checking($_POST['password'] ?? '');
        $email    = checking($_POST['email'] ?? '');
        $err      = false;

        if (mb_strlen($password) < 3 || mb_strlen($password) > 32) {
            err("Password must be between 3 and 32 characters");
            $err = true;
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            err("Please enter a valid email address");
            $err = true;
        } else {
            $search4 = fch("SELECT * FROM `users` WHERE `email` = ? AND `id` != ? LIMIT 1", array($email, $uid));
            if ($search4) {
                err("<p>This email address is already registered to another hero</p>");
                $err = true;
            }
        }

        $baseUrl = env('BASE_URL', '', false);
        $urlParts = is_string($baseUrl) ? parse_url($baseUrl) : false;
        if ($err === false && (!$urlParts || !in_array($urlParts['scheme'] ?? '', ['http', 'https'], true)
            || empty($urlParts['host']) || isset($urlParts['user']) || isset($urlParts['pass'])
            || isset($urlParts['query']) || isset($urlParts['fragment'])
            || !filter_var('admin@' . $urlParts['host'], FILTER_VALIDATE_EMAIL))) {
            error_log('Account confirmation requires an explicit valid BASE_URL.');
            err('Email confirmation is not configured. Please contact the game administration.');
            $err = true;
        }

        if ($err === false) {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $result = qry("UPDATE `users` SET `pending_email` = ?, `pending_password` = ?, `email_confirmation_hash` = ?, `email_confirmation_expires` = ? WHERE `id` = ? AND `save` < 2",
                array($email, hashPassword($password), $tokenHash, time() + 86400, $uid));
            if ($result->rowCount() !== 1) {
                err('Unable to start email confirmation. Please try again.');
                header('Location: /save.php');
                exit();
            }

            $link = rtrim($baseUrl, '/') . '/confirm-email.php?id=' . $uid . '&token=' . $token;
            $body = "Confirm your Kingdom of Lyonesse account by visiting this link:\n\n" . $link
                . "\n\nThe link expires in 24 hours. If you did not request this, ignore this email.";
            if (!mail($email, 'Confirm your Kingdom of Lyonesse account', $body, 'From: admin@' . $urlParts['host'])) {
                qry("UPDATE `users` SET `pending_email` = '', `pending_password` = '', `email_confirmation_hash` = '', `email_confirmation_expires` = 0 WHERE `id` = ? AND `email_confirmation_hash` = ?",
                    array($uid, $tokenHash));
                error_log('Unable to send account confirmation email.');
                err('Unable to send the confirmation email. Please try again later.');
                header('Location: /save.php');
                exit();
            }
            msg('Check your email and confirm your address to save your account and claim your bonus. The link expires in 24 hours.');
            header('Location: /save.php');
            exit();
        }

        header("Location: /save.php");
        exit();
    }
}

head("Save Hero Account", $uid);
?>

<div class="tophead cntr">
    <div class="title cntr"><span class="color">Link & Protect Hero Account</span></div>
    <small><font color="#a4b0be"><p>Confirm your email to save your progress and receive <b>+20 Gold Coins</b>, <b>10 Rubies</b>, and <b>3 VIP Days</b>!</p></font></small>
    <p>Open the confirmation email within 24 hours to finish saving your account. You can submit this form again to request a new link.</p>
    <p>Not saving here means should you return it will be as a GUEST.</p>
    <div class="hrs"></div>

    <form method="post" action="?form">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['save_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
        Password:<br>
        <input class="cntr" type="password" name="password" required minlength="3" maxlength="32" placeholder="Choose a password">
        <br><br>
        E-mail:<br>
        <input class="cntr" type="email" name="email" required placeholder="your.email@domain.com">
        <br>
        <div class="hrs"></div>
        <input type="submit" value="Send Confirmation Email">
    </form>
    <a href="/index.php?exit=1" class="button">No Thanks - Log Me Out</a>
    <br><small><p>Without saving, you may not be able to recover this hero.</p></small>
</div>

<?php
foot($uid);
?>
