<?php if (!defined('APP_ROOT')) exit; ?>

<div class="card card-primary-top" style="max-width: 600px; margin: 0 auto;">
    
    <?php if (isset($_GET['saved'])): ?>
        <div class="light-box" style="background: #d4edda; color: #155724; padding: 12px; border-radius: 4px; margin-bottom: 20px; border: 1px solid #c3e6cb; text-align: center; font-weight: bold;">
            <span class="material-symbols-outlined" style="vertical-align: middle;">check_circle</span> 
            Data uložena. Můžete skenovat další zařízení.
        </div>
    <?php endif; ?>

    <h3 style="margin-top: 0; color: var(--heading); text-align: center;">
        <span class="material-symbols-outlined" style="vertical-align: middle; font-size: 1.2em;">qr_code_scanner</span> 
        Skener zařízení
    </h3>
    <p style="color: var(--text-muted); font-size: 0.9em; text-align: center; margin-bottom: 20px;">
        Povolte přístup ke kameře a namiřte telefon na QR kód zařízení.
    </p>
    
    <div id="qr-reader" style="width: 100%; border-radius: 8px; overflow: hidden; border: 2px solid var(--border-color); background: var(--card-bg); color: var(--text-main);"></div>
</div>

<style>
    /* Stylování prvků knihovny, aby zapadly do našeho designu */
    #qr-reader button {
        background: var(--primary);
        color: white;
        border: none;
        padding: 10px 15px;
        border-radius: 4px;
        cursor: pointer;
        margin-top: 15px;
        font-family: inherit;
        font-weight: bold;
    }
    #qr-reader a { color: var(--info); display: none; }
    #qr-reader__scan_region { min-height: 250px; }
</style>

<!-- Načtení knihovny pro čtení QR -->
<script src="assets/js/vendor/html5-qrcode.min.js"></script>

<script src="assets/js/page-qr.js?v=<?= filemtime(APP_ROOT . '/assets/js/page-qr.js') ?>"></script>
