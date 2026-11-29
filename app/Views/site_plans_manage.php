<?php if (!defined('APP_ROOT')) exit; ?>
<link rel="stylesheet" href="assets/css/site-plan.css?v=<?= @filemtime(APP_ROOT . '/assets/css/site-plan.css') ?: time() ?>">

<?php if (!empty($flash)): ?>
    <div class="splan-flash <?= $flash['type'] === 'error' ? 'error' : 'success' ?>"><?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<div class="grid-2">
    <div class="card card-primary-top">
        <h3 class="card-title"><span class="material-symbols-outlined">add_location_alt</span> Nová situace</h3>
        <p class="card-intro">
            Nahrajte podklad výkresu. Podporované jsou:
            <strong>HTML export prohlížeče</strong> (z převodníku DXF – převezme vrstvy, skupiny, barvy i čísla místností),
            <strong>SVG</strong> (vrstvy = skupiny &lt;g&gt; s názvem/id) a <strong>obrázek PNG/JPG/WebP</strong> (podklad bez vrstev).
            Pokud je soubor větší než limit hostingu (<?= htmlspecialchars($uploadLimit, ENT_QUOTES, 'UTF-8') ?>), zabalte jej do <strong>.gz</strong>.
        </p>
        <form method="POST" action="index.php?page=site_plan_create" enctype="multipart/form-data" class="form-stack">
            <?= Security::csrfField() ?>
            <div class="form-field">
                <label style="display:block; font-weight:bold; margin-bottom:5px;">Název situace *</label>
                <input type="text" name="name" required maxlength="150" placeholder="např. Brno – Cosmonde – 1. NP" style="width:100%; padding:10px; border:1px solid var(--border-color); border-radius:4px; background:var(--card-bg); color:var(--text-main); box-sizing:border-box;">
            </div>
            <div class="form-field">
                <label style="display:block; font-weight:bold; margin-bottom:5px;">Viditelnost (organizační úsek)</label>
                <select name="department_id" style="width:100%; padding:10px; border:1px solid var(--border-color); border-radius:4px; background:var(--card-bg); color:var(--text-main);">
                    <option value="0">Všichni přihlášení uživatelé</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label style="display:block; font-weight:bold; margin-bottom:5px;">Soubor podkladu *</label>
                <input type="file" name="file" required accept=".html,.htm,.svg,.png,.jpg,.jpeg,.webp,.gz">
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%;"><span class="material-symbols-outlined" style="vertical-align:middle;">upload</span> Nahrát a vytvořit</button>
        </form>
    </div>

    <div class="card">
        <h3 class="card-title"><span class="material-symbols-outlined">map</span> Situace</h3>
        <?php if (empty($plans)): ?>
            <p class="text-muted">Zatím nejsou nahrané žádné situace.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Název</th><th>Podklad</th><th>Úsek</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($plans as $p): ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <?php if (!$p['is_active']): ?><span class="badge" style="background:var(--text-muted);">skrytá</span><?php endif; ?>
                            </td>
                            <td style="font-size:.85em; color:var(--text-muted);">
                                <?= $p['kind'] === 'svg' ? 'výkres, ' . (int)$p['layer_count'] . ' vrstev' : 'obrázek ' . (int)$p['image_width'] . '×' . (int)$p['image_height'] ?>
                                <br><?= htmlspecialchars((string)$p['updated_at'], ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td><?= htmlspecialchars($p['department_name'] ?? 'Všichni', ENT_QUOTES, 'UTF-8') ?></td>
                            <td style="white-space:nowrap;">
                                <a href="index.php?page=site_plan&id=<?= (int)$p['id'] ?>" title="Otevřít"><span class="material-symbols-outlined">visibility</span></a>
                                <a href="index.php?page=site_plan_edit&id=<?= (int)$p['id'] ?>" title="Vrstvy, výměna podkladu"><span class="material-symbols-outlined">tune</span></a>
                                <form method="POST" action="index.php?page=site_plan_delete" style="display:inline;">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" data-confirm="Opravdu smazat situaci „<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>“ včetně podkladu a nastavení vrstev?" style="background:none; border:none; padding:0; cursor:pointer; color:var(--danger);" title="Smazat"><span class="material-symbols-outlined">delete</span></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
