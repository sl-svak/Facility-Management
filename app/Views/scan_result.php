<?php if (!defined('APP_ROOT')) exit; ?>

<?php if (!empty($departmentWarning)): ?>
    <div class="light-box" style="background-color: #fff3cd; color: #856404; padding: 15px; border-radius: 6px; margin-bottom: 20px; border: 2px solid #ffeeba; display: flex; align-items: center; gap: 15px;">
        <span class="material-symbols-outlined" style="font-size: 2em;">warning</span>
        <div>
            <strong style="display: block; font-size: 1.1em; margin-bottom: 5px;">Mimo váš úsek</strong>
            Toto zařízení organizačně nespadá pod úseky, do kterých jste přiřazen. Můžete nahlásit závadu nebo provést mimořádný úkon, dbejte však zvýšené opatrnosti.
        </div>
    </div>
<?php endif; ?>

<div class="card card-primary-top">
    <?php if (empty($asset)): ?>
        <div class="light-box" style="padding: 25px; background: #fdeeed; color: #c0392b; border-radius: 6px; border: 1px solid #f5c6cb; text-align: center;">
            <span class="material-symbols-outlined" style="font-size: 3em; margin-bottom: 10px;">qr_code_2</span><br>
            <strong>Naskenovaný kód neodpovídá žádnému zařízení.</strong><br>
            Zkontrolujte správnost QR kódu nebo zaregistrujte zařízení v sekci <em>Správa zařízení</em>.
            <div style="margin-top: 15px;">
                <a href="index.php?page=assets" class="btn btn-primary">Přejít na seznam zařízení</a>
            </div>
        </div>
    <?php else: ?>
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 20px;">
            <div>
                <h3 style="margin: 0; color: var(--heading);">
                    <span class="material-symbols-outlined" style="vertical-align: middle; color: var(--heading);">precision_manufacturing</span> 
                    <?= htmlspecialchars($asset['name']) ?>
                </h3>
                <span style="color: var(--text-muted); font-size: 0.9em;"><?= htmlspecialchars($asset['description'] ?? 'Bez popisu') ?></span>
            </div>
            <div style="display: flex; gap: 10px;">
                <a href="index.php?page=asset_stats&id=<?= $asset['id'] ?>" class="btn" style="background: #e67e22; text-decoration: none;">
                    <span class="material-symbols-outlined" style="vertical-align: middle;">monitoring</span> Grafy & Analytika
                </a>
                <a href="index.php?page=assets" class="btn" style="background: #95a5a6; text-decoration: none;">
                    <span class="material-symbols-outlined" style="vertical-align: middle;">arrow_back</span> Zpět
                </a>
            </div>
        </div>

        <?php if (!empty($openTickets)): ?>
            <div class="light-box" style="margin-bottom: 25px; padding: 15px; background: #fdeeed; border-left: 4px solid #e74c3c; border-radius: 4px;">
                <h4 style="margin-top: 0; color: #c0392b;">
                    <span class="material-symbols-outlined" style="vertical-align: middle;">warning</span> 
                    Otevřené závady na tomto zařízení (<?= count($openTickets) ?>)
                </h4>
                <ul style="margin: 0; padding-left: 20px; color: var(--text-muted);">
                    <?php foreach ($openTickets as $t): ?>
                        <li style="margin-bottom: 5px;">
                            <strong><?= htmlspecialchars($t['title']) ?></strong> (z <?= date('d.m.Y H:i', strtotime($t['created_at'])) ?>)
                            - <a href="index.php?page=ticket_detail&id=<?= $t['id'] ?>" style="color: #c0392b; font-weight: bold;">Vyřešit</a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <h4 style="color: var(--heading); margin-bottom: 10px;">Dostupné kontrolní formuláře a revize</h4>

        <?php if (empty($forms) && empty($completedTodayForms) && empty($futureForms)): ?>
            <!-- ZCELA PRÁZDNÝ STROJ (Žádné plány údržby) -->
            <div class="light-box" style="padding: 25px; background: #e8f4f8; color: #2980b9; border-radius: 6px; border: 1px solid #bce8f1; text-align: center;">
                <span class="material-symbols-outlined" style="font-size: 3em; margin-bottom: 10px;">assignment_late</span><br>
                <strong>K tomuto zařízení zatím není přiřazen žádný kontrolní formulář.</strong><br>
                Přiřazení šablony a nastavení periody provádí dispečer v sekci <em>Plánování údržby</em>.
            </div>
        <?php else: ?>
            
            <!-- ÚSPĚŠNÁ HLÁŠKA (Pro dnešek není nic nového k provedení) -->
            <?php if (empty($forms) && (!empty($completedTodayForms) || !empty($futureForms))): ?>
                <div class="light-box" style="padding: 20px; background: #eafaf1; color: #27ae60; border-radius: 6px; border: 1px solid #c3e6cb; text-align: center; margin-bottom: 20px;">
                    <span class="material-symbols-outlined" style="font-size: 2.5em; margin-bottom: 5px;">task_alt</span><br>
                    <strong>Všechny úkony pro aktuální směnu jsou hotové!</strong><br>
                    Zařízení bylo úspěšně zkontrolováno a nečeká na něj žádný další plánovaný formulář.
                </div>
            <?php endif; ?>

            <!-- KATEGORIE 1: BĚŽNÉ (NEVYPLNĚNÉ) FORMULÁŘE -->
            <?php if (!empty($forms)): ?>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px; margin-bottom: 20px;">
                    <?php foreach ($forms as $f): ?>
                        <div style="background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 15px; display: flex; flex-direction: column; justify-content: space-between; box-shadow: 0 2px 4px rgba(0,0,0,0.03);">
                            <div>
                                <h4 style="margin: 0 0 5px 0; color: var(--heading);"><?= htmlspecialchars($f['title']) ?></h4>
                                <div style="font-size: 0.85em; color: var(--text-muted); margin-bottom: 15px;">
                                    Perioda: <strong>každých <?= (int)$f['period_days'] ?> dní</strong>
                                </div>
                            </div>
                            <a href="index.php?page=inspection_fill&asset_id=<?= $asset['id'] ?>&form_id=<?= $f['id'] ?>" class="btn btn-primary" style="text-align: center; text-decoration: none; display: block; padding: 10px;">
                                <span class="material-symbols-outlined" style="vertical-align: middle;">edit_note</span> Vyplnit kontrolu
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- KATEGORIE 2: HOTOVO V TÉTO SMĚNĚ -->
            <?php if (!empty($completedTodayForms)): ?>
                <h4 style="color: var(--text-muted); margin-top: 15px; margin-bottom: 10px; border-top: 1px solid var(--border-color); padding-top: 15px;">
                    <span class="material-symbols-outlined" style="vertical-align: middle; font-size: 1.2em;">done_all</span> Již splněno pro aktuální směnu
                </h4>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px; margin-bottom: 20px;">
                    <?php foreach ($completedTodayForms as $f): ?>
                        <div style="background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 15px; display: flex; flex-direction: column; justify-content: space-between;">
                            <div>
                                <h4 style="margin: 0 0 5px 0; color: var(--text-muted);"><?= htmlspecialchars($f['title']) ?></h4>
                                <div style="font-size: 0.85em; color: var(--text-muted); margin-bottom: 15px;">
                                    Dnes naposledy provedeno: <strong style="color: #27ae60;"><?= date('H:i', strtotime($f['last_inspection'])) ?></strong>
                                </div>
                            </div>
                            <a href="index.php?page=inspection_fill&asset_id=<?= $asset['id'] ?>&form_id=<?= $f['id'] ?>" class="btn" style="background: #5d6d7e; color: #fff; text-align: center; text-decoration: none; display: block; padding: 10px;">
                                <span class="material-symbols-outlined" style="vertical-align: middle;">add_circle</span> Mimořádně vyplnit
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- KATEGORIE 3: NAPLÁNOVÁNO NA POZDĚJI (Dřívější kontroly) -->
            <?php if (!empty($futureForms)): ?>
                <h4 style="color: var(--text-muted); margin-top: 15px; margin-bottom: 10px; border-top: 1px solid var(--border-color); padding-top: 15px;">
                    <span class="material-symbols-outlined" style="vertical-align: middle; font-size: 1.2em;">update</span> Naplánováno na později
                </h4>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px;">
                    <?php foreach ($futureForms as $f): ?>
                        <div style="background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 15px; display: flex; flex-direction: column; justify-content: space-between;">
                            <div>
                                <h4 style="margin: 0 0 5px 0; color: var(--text-muted);"><?= htmlspecialchars($f['title']) ?></h4>
                                <div style="font-size: 0.85em; color: var(--text-muted); margin-bottom: 15px;">
                                    Naposledy provedeno: <strong><?= date('d.m.Y H:i', strtotime($f['last_inspection'])) ?></strong><br>
                                    Další termín za: <strong><?= $f['days_remaining'] ?> dní</strong>
                                </div>
                            </div>
                            <a href="index.php?page=inspection_fill&asset_id=<?= $asset['id'] ?>&form_id=<?= $f['id'] ?>" class="btn" style="background: #5d6d7e; color: #fff; text-align: center; text-decoration: none; display: block; padding: 10px;">
                                <span class="material-symbols-outlined" style="vertical-align: middle;">add_circle</span> Mimořádně vyplnit
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        <?php endif; ?>
    <?php endif; ?>
</div>
