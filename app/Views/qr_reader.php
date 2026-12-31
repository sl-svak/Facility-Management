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
        Spusťte kameru, povolte k ní přístup a namiřte telefon na QR kód zařízení.
    </p>
    
    <div id="qr-reader" style="width: 100%; border-radius: 8px; overflow: hidden; border: 2px solid var(--border-color); background: var(--card-bg); color: var(--text-main);"></div>

    <p id="qr-status" role="status" style="text-align: center; font-weight: bold; min-height: 1.5em; margin: 15px 0;"></p>

    <div style="display: flex; gap: 10px; flex-wrap: wrap; justify-content: center;">
        <button type="button" id="qr-start" class="btn btn-primary">Spustit kameru</button>
        <button type="button" id="qr-stop" class="btn" style="background: #5d6d7e; display: none;">Vypnout kameru</button>
        <label class="btn" style="background: #5d6d7e; cursor: pointer;">
            Vybrat obrázek s kódem
            <input type="file" id="qr-file" accept="image/*" class="visually-hidden">
        </label>
    </div>
</div>

<!-- Načtení knihovny pro čtení QR -->
<script src="assets/js/vendor/html5-qrcode.min.js"></script>

<script src="assets/js/page-qr.js?v=<?= filemtime(APP_ROOT . '/assets/js/page-qr.js') ?>"></script>
