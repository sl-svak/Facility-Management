<?php if (!defined('APP_ROOT')) exit; ?>

<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
    <h2><?= htmlspecialchars($pageTitle) ?></h2>
    <a href="index.php?page=tickets" class="btn" style="background: #7f8c8d;">Zpět na seznam</a>
</div>

<div class="card">
    <div style="display: flex; gap: 20px; flex-wrap: wrap;">
        
        <!-- Levý sloupec: Informace o závadě -->
        <div style="flex: 1; min-width: 300px;">
            <h3 style="margin-top: 0; color: var(--heading);">Informace o hlášení</h3>
            <table class="table">
                <tr>
                    <td style="width: 150px; color: var(--text-muted);">Založeno:</td>
                    <td><strong><?= date('d.m.Y H:i', strtotime($ticket['created_at'])) ?></strong></td>
                </tr>
                <tr>
                    <td style="color: var(--text-muted);">Zařízení:</td>
                    <td><strong><?= htmlspecialchars($ticket['asset_name']) ?></strong></td>
                </tr>
                <tr>
                    <td style="color: var(--text-muted);">Popis závady:</td>
                    <td style="color: var(--danger); font-weight: bold;"><?= htmlspecialchars($ticket['title']) ?></td>
                </tr>
                <tr>
                    <td style="color: var(--text-muted);">Stav:</td>
                    <td>
                        <?php if ($ticket['status'] === 'open'): ?>
                            <span class="badge badge-open">K ŘEŠENÍ (Otevřeno)</span>
                        <?php else: ?>
                            <span class="badge badge-closed">VYŘEŠENO (Uzavřeno)</span>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <?php if (!empty($ticket['inspection_id'])): ?>
                <h4 style="margin-top: 25px;">Údaje z revize, která závadu odhalila</h4>
                <div style="background: var(--background); padding: 15px; border-radius: 4px; border: 1px solid var(--border-color); font-size: 0.9em;">
                    <div style="margin-bottom: 10px;">
                        <strong>Kontroloval:</strong> <?= htmlspecialchars($ticket['first_name'] . ' ' .$ticket['last_name']) ?> <br>
                        <strong>Kdy:</strong> <?= date('d.m.Y H:i', strtotime($ticket['inspection_date'])) ?>
                    </div>
                    <?php 
                        $data = json_decode($ticket['data_json'], true);
                        
                        // --- MAPOVÁNÍ KÓDŮ NA HEZKÉ NÁZVY ---
                        $schema = json_decode($ticket['schema_json'] ?? '[]', true);
                        $labelMap = [];
                        $defectMap = FormModel::defectMap($schema);
                        if (is_array($schema)) {
                            foreach ($schema as $field) {
                                $fId = $field['id'] ?? $field['label'];
                                $labelMap[$fId] = $field['label'] ?? $fId;
                            }
                        }
                        // ------------------------------------

                        if (is_array($data)) {
                            foreach($data as $key => $val) {
                                // Překlad klíče přes mapu, pokud neexistuje, použije se původní klíč
                                $displayLabel = FormModel::dataLabel($key, $labelMap);
                                $safeKey = htmlspecialchars($displayLabel, ENT_QUOTES, 'UTF-8');
                                
                                // Detekce Base64, starých cest a nových názvů souborů z ImageProcessor
                                $isBase64 = is_string($val) && strpos($val, 'data:image/') === 0;
                                $isFilePath = is_string($val) && (strpos($val, 'assets/uploads/') === 0 || preg_match('/^img_.*?\.(png|jpe?g|gif|webp)$/i', $val));
                                $isImgArray = is_array($val) && isset($val[0]) && is_string($val[0]) && (strpos($val[0], 'assets/uploads/') === 0 || preg_match('/^img_.*?\.(png|jpe?g|gif|webp)$/i', $val[0]));

                                if ($isBase64) {
                                    $safeVal = htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
                                    echo "<div style='margin-bottom: 5px;'><strong>{$safeKey}:</strong><br> <img src='{$safeVal}' style='max-height: 40px; mix-blend-mode: multiply;'></div>";
                                } 
                                elseif ($isImgArray) {
                                    echo "<div style='margin-bottom: 5px;'><strong>{$safeKey}:</strong><br>";
                                    foreach($val as $photo) {
                                        $safePhotoName = basename($photo);
                                        if ($safePhotoName !== '' && file_exists(APP_ROOT . '/assets/uploads/' . $safePhotoName)) {
                                            $secureUrl = 'index.php?page=file&name=' . urlencode($safePhotoName);
                                            $safeSecureUrl = htmlspecialchars($secureUrl, ENT_QUOTES, 'UTF-8');
                                            echo "<a href='{$safeSecureUrl}' target='_blank'><img src='{$safeSecureUrl}' style='max-height: 60px; margin-right: 5px; border-radius: 4px; border: 1px solid #ccc;'></a>";
                                        }
                                    }
                                    echo "</div>";
                                }
                                elseif ($isFilePath) {
                                    $safePhotoName = basename($val);
                                    if ($safePhotoName !== '' && file_exists(APP_ROOT . '/assets/uploads/' . $safePhotoName)) {
                                        $secureUrl = 'index.php?page=file&name=' . urlencode($safePhotoName);
                                        $safeSecureUrl = htmlspecialchars($secureUrl, ENT_QUOTES, 'UTF-8');
                                        echo "<div style='margin-bottom: 5px;'><strong>{$safeKey}:</strong><br> <a href='{$safeSecureUrl}' target='_blank'><img src='{$safeSecureUrl}' style='max-height: 40px; mix-blend-mode: multiply;'></a></div>";
                                    }
                                }
                                else {
                                    if (is_array($val)) $val = json_encode($val, JSON_UNESCAPED_UNICODE);
                                    $color = ($val === 'KO' || (isset($defectMap[$key]) && $val === $defectMap[$key])) ? 'var(--danger)' : 'var(--text-main)';
                                    echo "<div style='margin-bottom: 3px;'><strong>{$safeKey}:</strong> <span style='color: {$color};'>" . htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8') . "</span></div>";
                                }
                            }
                        }
                    ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Pravý sloupec: Řešení / Formulář -->
        <div style="flex: 1; min-width: 300px;">
            <?php if ($ticket['status'] === 'open'): ?>
                <div class="light-box" style="background: #e8f4f8; padding: 20px; border-radius: 8px; border: 1px solid #bce0ee;">
                    <h3 style="margin-top: 0; color: #2980b9;">Vyřešit závadu</h3>
                    
                    <form method="POST" action="index.php?page=ticket_resolve" id="resolveForm" data-submit="validateResolution">
                        <?= Security::csrfField() ?>
                        <input type="hidden" name="ticket_id" value="<?= htmlspecialchars($ticket['id'], ENT_QUOTES, 'UTF-8') ?>">
                        
                        <label style="display: block; font-weight: bold; margin-bottom: 5px;">Způsob opravy (Poznámka)</label>
                        <textarea name="resolution_text" rows="4" style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; margin-bottom: 15px;" required placeholder="Popište, jak byla závada odstraněna..."></textarea>
                        
                        <label style="display: block; font-weight: bold; margin-bottom: 5px;">Fotografie opravy (Volitelné)</label>
                        
                        <div style="background: #fff; border: 1px dashed #ccc; border-radius: 4px; padding: 10px; text-align: center; margin-bottom: 15px;">
                            <div id="photoPreview" style="display: flex; gap: 10px; flex-wrap: wrap; justify-content: center; margin-bottom: 10px;"></div>
                            
                            <div style="display: flex; gap: 10px;">
                                <button type="button" class="btn btn-warning" style="flex: 1; padding: 12px 10px; font-weight: bold; border-radius: 6px;" data-action="addResolutionPhoto" data-args='["camera"]'>
                                    <span class="material-symbols-outlined" style="vertical-align: middle;">photo_camera</span> Vyfotit
                                </button>
                                <button type="button" class="btn btn-info" style="flex: 1; padding: 12px 10px; font-weight: bold; border-radius: 6px;" data-action="addResolutionPhoto" data-args='["gallery"]'>
                                    <span class="material-symbols-outlined" style="vertical-align: middle;">photo_library</span> Z galerie
                                </button>
                            </div>
                            
                            <div id="hiddenPhotoInputs"></div>
                        </div>

                        <label style="display: block; font-weight: bold; margin-bottom: 5px;">Podpis technika</label>
                        <div style="border: 1px solid #ccc; background: #fff; border-radius: 4px; margin-bottom: 10px;">
                            <canvas id="signatureCanvas" width="350" height="150" style="width: 100%; touch-action: none; cursor: crosshair;"></canvas>
                        </div>
                        <button type="button" class="btn" data-action="clearSignature" style="background: #95a5a6; padding: 6px 12px; font-size: 0.9em; margin-bottom: 15px;">Vymazat podpis</button>
                        
                        <input type="hidden" name="resolution_signature" id="signatureInput">

                        <?php if (($ticket['operational_status'] ?? 'running') === 'stopped'): ?>
                            <div style="background: #fff; border: 1px solid #ccc; border-radius: 4px; padding: 10px; margin-bottom: 15px;">
                                <strong>Zařízení je odstavené.</strong>
                                <?php if ((int)$ticket['other_open_tickets'] > 0): ?>
                                    <br>Zůstane odstavené, protože má další otevřené závady (<?= (int)$ticket['other_open_tickets'] ?>).
                                <?php else: ?>
                                    <label style="display: block; margin-top: 8px; cursor: pointer;">
                                        <input type="checkbox" name="return_to_service" value="1"> Po uložení opravy vrátit zařízení do provozu
                                    </label>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        
                        <button type="submit" class="btn btn-primary" style="width: 100%; font-size: 1.1em; padding: 12px; background: #27ae60;">Uložit opravu a uzavřít tiket</button>
                    </form>
                </div>
            <?php else: ?>
                <div class="light-box" style="background: #e8f5e9; padding: 20px; border-radius: 8px; border: 1px solid #c3e6cb;">
                    <h3 style="margin-top: 0; color: #155724; display: flex; align-items: center; gap: 8px;">
                        <span class="material-symbols-outlined">check_circle</span> Údaje o vyřešení
                    </h3>
                    
                    <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 5px;">Způsob opravy:</p>
                    <div style="font-size: 1.1em; margin-bottom: 20px; font-style: italic;">
                        "<?= nl2br(htmlspecialchars($ticket['resolution_text'], ENT_QUOTES, 'UTF-8')) ?>"
                    </div>
                    
                    <?php if (!empty($ticket['resolution_photos'])): ?>
                        <p style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 5px;">Fotografie z opravy:</p>
                        <?php $resPhotos = json_decode($ticket['resolution_photos'], true); ?>
                        <?php if (is_array($resPhotos) && count($resPhotos) > 0): ?>
                            <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 20px;">
                                <?php foreach ($resPhotos as $rp): ?>
                                    <?php 
                                        $secureUrl = 'index.php?page=file&name=' . urlencode(basename($rp)); 
                                        $safeSecureUrl = htmlspecialchars($secureUrl, ENT_QUOTES, 'UTF-8');
                                    ?>
                                    <a href="<?= $safeSecureUrl ?>" target="_blank"><img src="<?= $safeSecureUrl ?>" style="max-height: 100px; border-radius: 4px; border: 1px solid #ccc; box-shadow: 0 2px 4px rgba(0,0,0,0.1);"></a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div style="display: flex; gap: 20px; border-top: 1px solid #c3e6cb; padding-top: 15px; align-items: center;">
                        <div>
                            <p style="color: var(--text-muted); font-size: 0.9em; margin: 0 0 5px 0;">Odpovědný technik:</p>
                            <strong><?= htmlspecialchars($ticket['res_first_name'] . ' ' .$ticket['res_last_name']) ?></strong><br>
                            <span style="font-size: 0.85em; color: var(--text-muted);"><?= date('d.m.Y H:i', strtotime($ticket['resolved_at'])) ?></span>
                        </div>
                        <?php if (!empty($ticket['resolution_signature'])): ?>
                            <div style="text-align: right; flex-grow: 1;">
                                <p style="color: var(--text-muted); font-size: 0.8em; margin: 0 0 2px 0;">Podpis:</p>
                                <?php 
                                    $sigVal = $ticket['resolution_signature'];
                                    $sigSrc = (strpos($sigVal, 'data:image/') === 0) 
                                        ? htmlspecialchars($sigVal, ENT_QUOTES, 'UTF-8') 
                                        : htmlspecialchars('index.php?page=file&name=' . urlencode(basename($sigVal)), ENT_QUOTES, 'UTF-8');
                                ?>
                                <img src="<?= $sigSrc ?>" alt="Podpis technika" style="max-height: 50px; mix-blend-mode: multiply;">
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
