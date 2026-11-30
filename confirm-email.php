<?php
require_once __DIR__ . '/core/func.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$idInput = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? '');
$token = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
$id = is_string($idInput) && ctype_digit($idInput) ? (int)$idInput : 0;
$validToken = is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token);
$pending = false;
if ($id > 0 && $validToken) {
    $pending = fch("SELECT `pending_email` FROM `users` WHERE `id` = ? AND `save` < 2 AND `email_confirmation_hash` = ? AND `email_confirmation_expires` > ? LIMIT 1",
        array($id, hash('sha256', $token), time()));
}

$message = '';
if (!$pending) {
    $message = 'This confirmation link is invalid or has expired. If you still have access to your guest hero, request a new link on the Save Game page.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Serialize confirmations so two heroes cannot claim the same address concurrently.
    $lock = fch("SELECT GET_LOCK('lyonesse_email_confirmation', 5) AS `acquired`");
    if (!$lock || (int)$lock['acquired'] !== 1) {
        error_log('Unable to acquire the account email confirmation lock.');
        $message = 'Unable to confirm your email right now. Please try again.';
    } else {
        try {
            $existing = fch("SELECT `id` FROM `users` WHERE `email` = ? AND `id` != ? LIMIT 1",
                array($pending['pending_email'], $id));
            if ($existing) {
                $message = 'This email address is already linked to another hero. Return to your guest hero and request a new link with a different address.';
            } else {
                $result = qry("UPDATE `users` SET `email` = `pending_email`, `password` = `pending_password`, `hash_password` = ?, `pending_email` = '', `pending_password` = '', `email_confirmation_hash` = '', `email_confirmation_expires` = 0, `save` = 2, `silver` = `silver` + 20, `gold` = `gold` + 10, `premium` = 2, `premium_time` = ? WHERE `id` = ? AND `save` < 2 AND `email_confirmation_hash` = ? AND `email_confirmation_expires` > ?",
                    array(bin2hex(random_bytes(32)), time() + 3 * 86400, $id, hash('sha256', $token), time()));
                $message = $result->rowCount() === 1
                    ? 'Your email is confirmed and your account is saved. You received 20 Gold Coins, 10 Rubies and 3 VIP Days. You can now sign in with your hero name and password.'
                    : 'This confirmation link is invalid or has expired. Request a new link on the Save Game page.';
            }
        } finally {
            fch("SELECT RELEASE_LOCK('lyonesse_email_confirmation') AS `released`");
        }
    }
}

head('Confirm Email', $uid);
?>
<div class="tophead cntr">
    <div class="title cntr"><span class="color">Confirm Email</span></div>
    <?php if ($message !== '') { ?>
        <p><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></p>
        <a href="/">Return to the game</a>
    <?php } else { ?>
        <p>Confirm your email address to save your hero account and claim your bonus.</p>
        <form method="post" action="/confirm-email.php">
            <input type="hidden" name="id" value="<?php echo $id; ?>">
            <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="submit" value="Confirm Email">
        </form>
    <?php } ?>
</div>
<?php foot($uid); ?>
