<?php if (!defined('APP_ROOT')) exit;
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$groups = [];
foreach ($layers as $l) { $groups[$l['group_name']] = true; }
$missing = array_filter($layers, function ($l) { return !$l['is_present']; });
?>
<link rel="stylesheet" href="assets/css/site-plan.css?v=<?= @filemtime(APP_ROOT . '/assets/css/site-plan.css') ?: time() ?>">

<?php if (!empty($flash)): ?>
    <div class="splan-flash <?= $flash['type'] === 'error' ? 'error' : 'success' ?>"><?= $h($flash['msg']) ?></div>
<?php endif; ?>

<p style="margin-top:0;">
    <a href="index.php?page=site_plans_manage" class="btn btn-muted"><span class="material-symbols-outlined" style="vertical-align:middle;">arrow_back</span> Seznam situací</a>
    <a href="index.php?page=site_plan&id=<?= (int)$plan['id'] ?>" class="btn btn-primary"><span class="material-symbols-outlined" style="vertical-align:middle;">visibility</span> Otevřít prohlížeč</a>
</p>

<div class="grid-2">
    <div class="card card-accent-warning">
        <h3 class="card-title"><span class="material-symbols-outlined">swap_horiz</span> Vyměnit podklad</h3>
        <p class="card-intro">
            Nahrajte novou verzi výkresu (HTML export, SVG nebo obrázek). Vrstvy se párují podle <strong>původního názvu hladiny</strong> –
            vaše přejmenování, skupiny, barvy a výchozí viditelnost zůstanou zachované. Nové hladiny se přidají na konec.
            Limit hostingu: <?= $h($uploadLimit) ?> (větší soubor zabalte do .gz).
        </p>
        <p class="text-muted" style="font-size:.85em;">Aktuální podklad: <?= $h($plan['source_file_name'] ?: '—') ?> (verze <?= (int)$plan['file_version'] ?>, <?= $plan['kind'] === 'svg' ? 'výkres' : 'obrázek' ?>), místností: <?= (int)$roomCount ?></p>
        <form method="POST" action="index.php?page=site_plan_replace" enctype="multipart/form-data">
            <?= Security::csrfField() ?>
            <input type="hidden" name="id" value="<?= (int)$plan['id'] ?>">
            <input type="file" name="file" required accept=".html,.htm,.svg,.png,.jpg,.jpeg,.webp,.gz" style="margin-bottom:10px;">
            <button type="submit" class="btn btn-warning" data-confirm="Nahradit podklad situace novým souborem?"><span class="material-symbols-outlined" style="vertical-align:middle;">upload</span> Nahrát nový podklad</button>
        </form>
    </div>

    <div class="card card-primary-top">
        <h3 class="card-title"><span class="material-symbols-outlined">settings</span> Nastavení situace</h3>
        <form method="POST" action="index.php?page=site_plan_update" id="splanEditForm" class="form-stack" data-submit="splanCollectLayers">
            <?= Security::csrfField() ?>
            <input type="hidden" name="id" value="<?= (int)$plan['id'] ?>">
            <input type="hidden" name="layers_json" id="splanLayersJson" value="">
            <div class="form-field">
                <label style="display:block; font-weight:bold; margin-bottom:5px;">Název *</label>
                <input type="text" name="name" required maxlength="150" value="<?= $h($plan['name']) ?>" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; background:var(--card-bg); color:var(--text-main); box-sizing:border-box;">
            </div>
            <div class="form-row">
                <div class="form-field">
                    <label style="display:block; font-weight:bold; margin-bottom:5px;">Viditelnost</label>
                    <select name="department_id" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; background:var(--card-bg); color:var(--text-main);">
                        <option value="0">Všichni přihlášení</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= (int)$d['id'] ?>" <?= (int)$plan['department_id'] === (int)$d['id'] ? 'selected' : '' ?>><?= $h($d['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field-sm">
                    <label style="display:block; font-weight:bold; margin-bottom:5px;">Pořadí</label>
                    <input type="number" name="sort_order" value="<?= (int)$plan['sort_order'] ?>" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; background:var(--card-bg); color:var(--text-main); box-sizing:border-box;">
                </div>
            </div>
            <?php if ($plan['kind'] === 'svg'): ?>
            <div class="form-field" style="margin-top:10px;">
                <label style="display:block; font-weight:bold; margin-bottom:5px;">Vrstva s čísly místností (pro vyhledávání)</label>
                <select name="room_layer_id" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:4px; background:var(--card-bg); color:var(--text-main);">
                    <option value="0">— nevybráno —</option>
                    <?php foreach ($layers as $l): if (!$l['is_present']) continue; ?>
                        <option value="<?= (int)$l['id'] ?>" <?= $plan['room_layer'] === $l['source_name'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label style="display:block; margin-top:6px; font-size:.9em;"><input type="checkbox" name="rebuild_rooms" value="1"> Znovu načíst seznam místností z textů této vrstvy</label>
            </div>
            <?php endif; ?>
            <label style="display:block; margin-top:10px; font-weight:bold;"><input type="checkbox" name="is_active" value="1" <?= $plan['is_active'] ? 'checked' : '' ?>> Zobrazovat situaci uživatelům</label>
            <?php if ($missing): ?>
                <label style="display:block; margin-top:6px; font-size:.9em;"><input type="checkbox" name="purge_missing" value="1"> Smazat nastavení <?= count($missing) ?> vrstev, které v podkladu už nejsou</label>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary" style="width:100%; margin-top:15px;"><span class="material-symbols-outlined" style="vertical-align:middle;">save</span> Uložit nastavení i vrstvy</button>
        </form>
    </div>
</div>

<?php if ($layers): ?>
<div class="card">
    <div class="card-header-row">
        <h3 class="card-title"><span class="material-symbols-outlined">layers</span> Vrstvy (<?= count($layers) - count($missing) ?>)</h3>
        <input type="text" id="splanLayerFilter" placeholder="Filtrovat vrstvy…" style="padding:6px 8px; border:1px solid var(--border-color); border-radius:4px; background:var(--card-bg); color:var(--text-main);">
    </div>
    <p class="card-intro">
        <strong>Zobrazovaný název</strong> a <strong>skupina</strong> určují, jak se vrstva ukáže v panelu prohlížeče (skupiny se řadí podle nejnižšího pořadí svých vrstev).
        <strong>Výchozí</strong> = zapnutá po otevření. <strong>V panelu</strong> = uživatel ji může přepínat (vypnutá vrstva mimo panel je trvale skrytá).
        Změny se uloží tlačítkem „Uložit nastavení i vrstvy“.
    </p>
    <datalist id="splanGroups"><?php foreach (array_keys($groups) as $g): ?><option value="<?= $h($g) ?>"><?php endforeach; ?></datalist>
    <div class="table-responsive">
        <table class="table splan-admin-table" id="splanLayerTable">
            <thead><tr><th>Pořadí</th><th>Zobrazovaný název</th><th>Skupina</th><th>Barva</th><th class="c">Výchozí</th><th class="c">V panelu</th><th>Prvků</th></tr></thead>
            <tbody>
            <?php foreach ($layers as $l): ?>
                <tr data-id="<?= (int)$l['id'] ?>" class="<?= $l['is_present'] ? '' : 'missing' ?>" data-filter="<?= $h(mb_strtolower($l['name'] . ' ' . $l['source_name'] . ' ' . $l['group_name'])) ?>">
                    <td><input type="number" data-f="sort" value="<?= (int)$l['sort_order'] ?>"></td>
                    <td>
                        <input type="text" data-f="name" maxlength="190" value="<?= $h($l['name']) ?>">
                        <?php if ($l['name'] !== $l['source_name'] || !$l['is_present']): ?>
                            <div class="src">hladina: <?= $h($l['source_name']) ?><?= $l['is_present'] ? '' : ' – v aktuálním podkladu chybí' ?></div>
                        <?php endif; ?>
                    </td>
                    <td><input type="text" data-f="group" maxlength="100" list="splanGroups" value="<?= $h($l['group_name']) ?>"></td>
                    <td>
                        <input type="color" data-f="color" value="<?= $h($l['color'] ?: '#808080') ?>" <?= $l['color'] ? '' : 'data-empty="1"' ?> title="Barva značky v panelu">
                    </td>
                    <td class="c"><input type="checkbox" data-f="visible" <?= $l['default_visible'] ? 'checked' : '' ?>></td>
                    <td class="c"><input type="checkbox" data-f="panel" <?= $l['show_in_panel'] ? 'checked' : '' ?>></td>
                    <td><?= (int)$l['element_count'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<script src="assets/js/page-site-plan-admin.js?v=<?= @filemtime(APP_ROOT . '/assets/js/page-site-plan-admin.js') ?: time() ?>"></script>
