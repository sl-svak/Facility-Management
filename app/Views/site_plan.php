<?php if (!defined('APP_ROOT')) exit; ?>
<link rel="stylesheet" href="assets/css/site-plan.css?v=<?= @filemtime(APP_ROOT . '/assets/css/site-plan.css') ?: time() ?>">

<?php if (!$config): ?>
    <div class="card card-primary-top card-narrow">
        <h3 class="card-title"><span class="material-symbols-outlined">map</span> Situace</h3>
        <?php if (empty($plans)): ?>
            <p class="text-muted">Zatím není nahraná žádná situace<?= $plan === null && isset($_GET['id']) ? ', nebo k vybrané nemáte přístup' : '' ?>.</p>
        <?php else: ?>
            <p class="text-muted">Vybraná situace neexistuje nebo k ní nemáte přístup.</p>
            <a class="btn btn-primary" href="index.php?page=site_plan">Otevřít výchozí situaci</a>
        <?php endif; ?>
        <?php if (Auth::isManager()): ?>
            <div class="form-actions">
                <a href="index.php?page=site_plans_manage" class="btn btn-primary"><span class="material-symbols-outlined">upload_file</span> Nahrát podklad</a>
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>

<div class="splan" id="splan">
    <div class="splan-toolbar">
        <?php if (count($plans) > 1): ?>
            <select class="splan-input" id="splanSelect" title="Vybrat situaci">
                <?php foreach ($plans as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === (int)$config['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <?php if (!empty($config['rooms'])): ?>
            <div class="splan-search">
                <input class="splan-input" id="splanRoom" list="splanRoomList" placeholder="Místnost, např. 07.123" autocomplete="off">
                <datalist id="splanRoomList"></datalist>
                <button type="button" class="splan-btn" id="splanGo"><span class="material-symbols-outlined">search</span><span class="t">Najít</span></button>
            </div>
        <?php endif; ?>
        <div class="splan-spacer"></div>
        <button type="button" class="splan-btn" id="splanFit" title="Výchozí pohled"><span class="material-symbols-outlined">center_focus_strong</span><span class="t">Výchozí pohled</span></button>
        <button type="button" class="splan-btn" id="splanAll" title="Celý výkres"><span class="material-symbols-outlined">zoom_out_map</span><span class="t">Celý výkres</span></button>
        <?php if ($config['kind'] === 'svg'): ?>
            <button type="button" class="splan-btn" id="splanTheme" title="Přepnout pozadí výkresu"><span class="material-symbols-outlined">contrast</span><span class="t">Pozadí</span></button>
        <?php endif; ?>
        <?php if ($config['canManage']): ?>
            <button type="button" class="splan-btn" id="splanSaveView" title="Uložit aktuální pohled jako výchozí pro všechny"><span class="material-symbols-outlined">bookmark</span><span class="t">Uložit pohled</span></button>
            <a class="splan-btn" href="index.php?page=site_plan_edit&id=<?= (int)$config['id'] ?>" title="Správa situace a vrstev"><span class="material-symbols-outlined">tune</span><span class="t">Správa</span></a>
        <?php endif; ?>
        <?php if ($config['layers']): ?>
            <button type="button" class="splan-btn" id="splanToggle" title="Zobrazit/skrýt panel vrstev"><span class="material-symbols-outlined">layers</span><span class="t">Vrstvy</span></button>
        <?php endif; ?>
    </div>

    <div class="splan-main">
        <div class="splan-stage" id="splanStage">
            <svg class="splan-svg" id="splanSvg" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none">
                <g id="splanRoot"></g>
                <circle id="splanHl" class="splan-hl" r="0" cx="0" cy="0" style="display:none"/>
            </svg>
            <div class="splan-status" id="splanStatus"></div>
            <div class="splan-msg" id="splanMsg"></div>
            <div class="splan-loading" id="splanLoading">Načítám výkres…</div>
        </div>

        <?php if ($config['layers']): ?>
        <aside class="splan-panel" id="splanPanel">
            <div class="splan-ptools">
                <input class="splan-input" id="splanFilter" placeholder="Hledat vrstvu…">
                <div class="splan-row">
                    <button type="button" class="splan-btn" id="splanOn">Vše zap.</button>
                    <button type="button" class="splan-btn" id="splanOff">Vše vyp.</button>
                    <button type="button" class="splan-btn" id="splanDef" title="Výchozí nastavení vrstev">Výchozí</button>
                </div>
            </div>
            <div class="splan-layers" id="splanLayers"></div>
        </aside>
        <?php endif; ?>
    </div>
</div>

<?php // Data pro prohlížeč: JSON blok se nespouští (CSP), JS si ho jen přečte. ?>
<script type="application/json" id="splanData"><?= json_encode(
    $config + ['csrf' => Security::getToken()],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
) ?></script>
<script src="assets/js/page-site-plan.js?v=<?= @filemtime(APP_ROOT . '/assets/js/page-site-plan.js') ?: time() ?>"></script>
<?php endif; ?>
