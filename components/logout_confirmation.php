<?php
if (defined('FURNISHME_LOGOUT_CONFIRMATION')) {
    return;
}
define('FURNISHME_LOGOUT_CONFIRMATION', true);
?>
<link rel="stylesheet" href="<?= htmlspecialchars(app_url('css/logout-confirmation.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/../public/css/logout-confirmation.css') ?>">
<dialog class="logout-confirmation" id="logout-confirmation" aria-labelledby="logout-confirmation-title" aria-describedby="logout-confirmation-description">
    <svg class="logout-confirmation-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 7V5.5A1.5 1.5 0 0 1 10.5 4h7A1.5 1.5 0 0 1 19 5.5v13a1.5 1.5 0 0 1-1.5 1.5h-7A1.5 1.5 0 0 1 9 18.5V17m-4-5h10m0 0-3.5-3.5M15 12l-3.5 3.5"/></svg>
    <h2 id="logout-confirmation-title">Log Out?</h2>
    <p id="logout-confirmation-description">Are you sure you want to log out of your FurnishMe account?</p>
    <div class="logout-confirmation-actions">
        <button type="button" data-logout-cancel autofocus>Cancel</button>
        <button type="button" data-logout-confirm>Log Out</button>
    </div>
</dialog>
<script src="<?= htmlspecialchars(app_url('js/logout-confirmation.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/../public/js/logout-confirmation.js') ?>" defer></script>
