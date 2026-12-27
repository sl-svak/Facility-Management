<?php if (!defined('APP_ROOT')) exit; ?>

<div class="card card-primary-top" style="max-width: 600px; margin: 0 auto;">
    <h3 style="margin-top:0;">
        <span class="material-symbols-outlined" style="vertical-align: middle;">settings</span> Globální nastavení systému
    </h3>
    
    <?php if (isset($_GET['success'])): ?>
        <div class="alert alert-success">
            <span class="material-symbols-outlined icon-inline">check_circle</span>
            Uloženo! Nastavení bylo úspěšně aktualizováno.
        </div>
    <?php endif; ?>

    <form method="POST" action="index.php?page=settings_save" enctype="multipart/form-data">
        
        <!-- OCHRANA CSRF -->
        <?= Security::csrfField() ?>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: bold; margin-bottom: 5px; color: var(--text-muted);">Název aplikace (zobrazí se v hlavičce a menu) *</label>
            <input type="text" name="settings[app_name]" value="<?= htmlspecialchars($settings['app_name'] ?? 'CMMS') ?>" required style="width: 100%; padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; box-sizing: border-box; font-size: 1.1em; background: var(--card-bg); color: var(--text-main);">
        </div>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: bold; margin-bottom: 5px; color: var(--text-muted);">Typ písma (Zobrazení na mobilu) *</label>
            <select name="settings[app_font]" required style="width: 100%; padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; box-sizing: border-box; font-size: 1em; background: var(--card-bg); color: var(--text-main);">
                <option value="default" <?= (!isset($settings['app_font']) || $settings['app_font'] === 'default') ? 'selected' : '' ?>>
                    Výchozí (Standardní širší font z CSS)
                </option>
                <option value="condensed" <?= (isset($settings['app_font']) && $settings['app_font'] === 'condensed') ? 'selected' : '' ?>>
                    Úsporný z internetu (Roboto Condensed - užší znaky, více informací na řádku)
                </option>
                <option value="system" <?= (isset($settings['app_font']) && $settings['app_font'] === 'system') ? 'selected' : '' ?>>
                    Nativní systémový (Výchozí font mobilu - nejužší integrace, nenačítá data)
                </option>
            </select>
            <div style="font-size: 0.85em; color: var(--text-muted); margin-top: 5px;">
                Úsporné varianty mírně zmenší základní velikost písma (na 14px) a zlepší čitelnost tabulek na malých displejích.
            </div>
        </div>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: bold; margin-bottom: 5px; color: var(--text-muted);">Režim plánování údržby *</label>
            <select name="settings[workweek_days]" required style="width: 100%; padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; box-sizing: border-box; font-size: 1em; background: var(--card-bg); color: var(--text-main);">
                <option value="5" <?= (!isset($settings['workweek_days']) || $settings['workweek_days'] == 5) ? 'selected' : '' ?>>
                    5denní provoz (Po - Pá, víkendy se přeskakují)
                </option>
                <option value="7" <?= (isset($settings['workweek_days']) && $settings['workweek_days'] == 7) ? 'selected' : '' ?>>
                    7denní provoz (Nepřetržitě včetně víkendů)
                </option>
            </select>
            <div style="font-size: 0.85em; color: var(--text-muted); margin-top: 5px;">
                Při 5denním provozu se denní kontroly z pátku automaticky naplánují až na pondělí, aby o víkendu nepropadly.
            </div>
        </div>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-weight: bold; margin-bottom: 5px; color: var(--text-muted);">Začátek nového dne pro údržbu (Hodina) *</label>
            <input type="number" min="0" max="23" name="settings[shift_start_hour]" value="<?= htmlspecialchars($settings['shift_start_hour'] ?? '0') ?>" required style="width: 100%; padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; box-sizing: border-box; font-size: 1.1em; background: var(--card-bg); color: var(--text-main);">
            <div style="font-size: 0.85em; color: var(--text-muted); margin-top: 5px;">
                Pokud máte noční provoz, zadejte hodinu (např. <strong>6</strong> pro 06:00), od kdy se láme "nový den". Úkony provedené po půlnoci tak stále spadnou do předchozího dne a neposunou nechtěně plány. Výchozí hodnota <strong>0</strong> odpovídá běžné půlnoci.
            </div>
        </div>

        <!-- NOVÉ POLE: ZABEZPEČENÍ HTTPS -->
        <div style="margin-bottom: 20px; padding: 15px; background: var(--background); border: 1px solid var(--border-color); border-radius: 6px;">
            <h4 style="margin-top: 0; color: var(--text-main);">
                <span class="material-symbols-outlined" style="vertical-align: middle; color: var(--info);">lock</span> 
                Zabezpečení spojení
            </h4>
            <label style="display: flex; align-items: center; cursor: pointer; font-weight: bold; color: var(--text-main);">
                <input type="checkbox" name="settings[force_https]" value="1" <?= (isset($settings['force_https']) && $settings['force_https'] === '1') ? 'checked' : '' ?> style="transform: scale(1.3); margin-right: 12px;">
                Vynutit šifrované spojení (HTTPS)
            </label>
            <p style="margin: 5px 0 0 25px; font-size: 0.85em; color: var(--text-muted);">
                Pokud je zapnuto, systém automaticky přesměruje všechny uživatele z nezabezpečeného HTTP na HTTPS. 
                Vyžaduje aktivní SSL certifikát na hostingu.
            </p>
        </div>

        <!-- VOLITELNÉ MODULY (v2.0) -->
        <div style="margin-bottom: 20px; padding: 15px; background: var(--background); border: 1px solid var(--border-color); border-radius: 6px;">
            <h4 style="margin-top: 0; color: var(--text-main);">
                <span class="material-symbols-outlined" style="vertical-align: middle; color: var(--info);">extension</span>
                Aktivní moduly
            </h4>
            <p style="margin: 0 0 10px 0; font-size: 0.85em; color: var(--text-muted);">
                Vypnutý modul zmizí z menu, dashboardu i pracovních stránek. <strong>Data v databázi se nesmažou</strong> a po zapnutí jsou opět k dispozici.
            </p>
<?php foreach ([
    'module_inspections'      => ['Kontroly a plány údržby', 'pravidelné kontroly strojů, formuláře a semafor termínů'],
    'module_tickets'          => ['Správa závad (tikety)', 'sledování a uzavírání závad zjištěných při kontrolách'],
    'module_external_audits'  => ['Externí revize a dodavatelé', 'revize externími firmami, termíny a PDF protokoly'],
    'module_output_templates' => ['Výstupní šablony', 'vlastní tiskové sestavy z vybraných parametrů zařízení'],
    'module_site_plans'       => ['Situace (výkresy s vrstvami)', 'interaktivní prohlížeč výkresů areálu, vyhledání místností, zapínání vrstev'],
] as $modKey => $modInfo): ?>
            <label style="display: flex; align-items: center; cursor: pointer; font-weight: bold; color: var(--text-main); margin-top: 8px;">
                <input type="checkbox" name="settings[<?= $modKey ?>]" value="1" <?= (($settings[$modKey] ?? '1') === '1') ? 'checked' : '' ?> style="transform: scale(1.3); margin-right: 12px;">
                <?= htmlspecialchars($modInfo[0], ENT_QUOTES, 'UTF-8') ?>
            </label>
            <p style="margin: 0 0 0 25px; font-size: 0.85em; color: var(--text-muted);"><?= htmlspecialchars($modInfo[1], ENT_QUOTES, 'UTF-8') ?></p>
<?php endforeach; ?>
        </div>

        <div style="margin-bottom: 25px;">
            <label style="display: block; font-weight: bold; margin-bottom: 5px; color: var(--text-muted);">Favicona (Ikonka v záložce prohlížeče)</label>
            
            <?php if (!empty($settings['favicon_path'])): ?>
                <div style="margin-bottom: 10px; display: flex; align-items: center; gap: 10px;">
                    <img src="<?= htmlspecialchars($settings['favicon_path']) ?>" alt="Favicon" style="max-height: 32px; border-radius: 4px; border: 1px solid var(--border-color); padding: 2px; background: #fff;">
                    <span style="font-size: 0.9em; color: var(--success);">Aktuální ikonka</span>
                </div>
            <?php endif; ?>
            
            <input type="file" name="favicon" accept=".png,.ico,.jpg,.jpeg" style="width: 100%; padding: 10px; background: var(--background); color: var(--text-main); border: 1px dashed var(--border-color); border-radius: 4px; box-sizing: border-box;">
            <div style="font-size: 0.85em; color: var(--text-muted); margin-top: 5px;">Podporované formáty: PNG, ICO, JPG (max. 2 MB). Doporučený rozměr 32x32 nebo 64x64 px.</div>
        </div>

        <button type="submit" class="btn btn-primary" style="width: 100%; font-size: 1.1em; padding: 12px;">
            <span class="material-symbols-outlined" style="vertical-align: middle;">save</span> Uložit nastavení
        </button>
    </form>
</div>
