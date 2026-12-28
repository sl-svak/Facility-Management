<?php 
if (!defined('APP_ROOT')) exit; 

$pdo = Database::getConnection();
$stmt = $pdo->query("SELECT id, schema_json FROM form_templates");
$allSchemas = [];
$allDefects = []; // šablona => [pole => odpověď znamenající závadu]
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $arr = json_decode($row['schema_json'], true) ?? [];
    $map = [];
    foreach ($arr as $f) {
        $fId = $f['id'] ?? $f['label'];
        $map[$fId] = $f['label'] ?? $fId;
    }
    $allSchemas[$row['id']] = $map;
    $allDefects[$row['id']] = FormModel::defectMap($arr);
}
?>

<div class="card card-primary-top">
    <h3 style="margin-top:0;"><span class="material-symbols-outlined" style="vertical-align: middle;">filter_alt</span> Filtr záznamů</h3>
    <form method="GET" action="index.php" style="display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-end;">
        <input type="hidden" name="page" value="inspections">
        
        <div style="flex: 1; min-width: 200px;">
            <label style="display: block; font-weight: bold; margin-bottom: 5px; color: var(--text-muted);">Zařízení / Stroj</label>
            <select name="asset_id" style="width: 100%; padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; background: var(--card-bg); color: var(--text-main);">
                <option value="0">-- Všechna zařízení --</option>
                <?php foreach($assets as $a): ?>
                    <option value="<?= $a['id'] ?>" <?= ($filter_asset == $a['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($a['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        
        <div style="flex: 1; min-width: 200px;">
            <label style="display: block; font-weight: bold; margin-bottom: 5px; color: var(--text-muted);">Výsledek kontroly</label>
            <select name="status" style="width: 100%; padding: 10px; border: 1px solid var(--border-color); border-radius: 4px; background: var(--card-bg); color: var(--text-main);">
                <option value="">-- Všechny stavy --</option>
                <option value="OK" <?= ($filter_status === 'OK') ? 'selected' : '' ?>>V pořádku (OK)</option>
                <option value="KO" <?= ($filter_status === 'KO') ? 'selected' : '' ?>>Závada (KO)</option>
            </select>
        </div>
        
        <div>
            <button type="submit" class="btn btn-primary">Filtrovat výsledky</button>
            <a href="index.php?page=inspections" class="btn" style="background: #95a5a6; margin-left: 10px;">Zrušit</a>
        </div>
    </form>
</div>

<div class="card">
    <h3 style="margin-top:0;">Historie všech provedených úkonů</h3>
    <?php if (empty($inspections)): ?>
        <p style="color: var(--text-muted); font-style: italic;">Nebyly nalezeny žádné záznamy odpovídající vašemu filtru.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Datum a čas</th>
                        <th>Zařízení</th>
                        <th>Úkon</th>
                        <th>Technik</th>
                        <th>Výsledek</th>
                        <th style="min-width: 250px;">Odpovědi (Detail)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inspections as $insp): ?>
                        <tr style="<?= !empty($insp['ticket_status']) ? 'border-bottom: none;' : '' ?>">
                            <td style="white-space: nowrap; padding-top: 15px;">
                                <span style="font-weight: bold; color: var(--text-main);">
                                    <?= date('d.m.Y H:i', strtotime($insp['created_at'])) ?>
                                </span>
                                <?php if (isset($insp['duration_seconds']) && $insp['duration_seconds'] > 0): ?>
                                    <br>
                                    <span style="font-size: 0.85em; color: var(--text-muted); display: inline-flex; align-items: center; margin-top: 3px;">
                                        <span class="material-symbols-outlined" style="font-size: 1.2em; margin-right: 4px;">timer</span>
                                        <?= floor($insp['duration_seconds'] / 60) ?> min <?= $insp['duration_seconds'] % 60 ?> s
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="font-weight: bold; color: var(--heading); padding-top: 15px;"><?= htmlspecialchars($insp['asset_name']) ?></td>
                            <td style="padding-top: 15px;"><?= htmlspecialchars($insp['template_name']) ?></td>
                            <td style="padding-top: 15px;"><?= htmlspecialchars($insp['first_name'] . ' ' . $insp['last_name']) ?></td>
                            <td style="padding-top: 15px;">
                                <?php if ($insp['status'] === 'OK'): ?>
                                    <span class="badge badge-closed">OK</span>
                                <?php elseif ($insp['status'] === 'Odstaveno'): ?>
                                    <span class="badge" style="background: #7f8c8d; color: #fff;">ODSTÁVKA</span>
                                <?php else: ?>
                                    <span class="badge badge-open">KO</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size: 0.9em; background: var(--background); padding-top: 15px;">
                                <?php 
                                    $data = json_decode($insp['data_json'], true);
                                    $currentMap = $allSchemas[$insp['form_template_id']] ?? [];
                                    $defectMap = $allDefects[$insp['form_template_id']] ?? [];

                                    if (is_array($data)) {
                                        foreach($data as $key => $val) {
                                            $displayLabel = FormModel::dataLabel($key, $currentMap);
                                            
                                            // Detekce Base64, starých cest a nových názvů souborů z ImageProcessor
                                            $isBase64 = is_string($val) && strpos($val, 'data:image/') === 0;
                                            $isFilePath = is_string($val) && (strpos($val, 'assets/uploads/') === 0 || preg_match('/^img_.*?\.(png|jpe?g|gif|webp)$/i', $val));
                                            $isImgArray = is_array($val) && isset($val[0]) && is_string($val[0]) && (strpos($val[0], 'assets/uploads/') === 0 || preg_match('/^img_.*?\.(png|jpe?g|gif|webp)$/i', $val[0]));

                                            if ($isBase64) {
                                                $safeVal = htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
                                                echo "<div style='margin-bottom: 8px;'><strong>" . htmlspecialchars($displayLabel) . ":</strong><br> <img src='{$safeVal}' style='max-height: 40px; mix-blend-mode: multiply; margin-top: 5px;'></div>";
                                            } 
                                            elseif ($isImgArray) {
                                                echo "<div style='margin-bottom: 8px;'><strong>" . htmlspecialchars($displayLabel) . ":</strong><br><div style='display: flex; gap: 8px; flex-wrap: wrap; margin-top: 5px;'>";
                                                foreach($val as $photo) {
                                                    $safePhotoName = basename($photo);
                                                    if ($safePhotoName !== '' && file_exists(APP_ROOT . '/assets/uploads/' . $safePhotoName)) {
                                                        $secureUrl = 'index.php?page=file&name=' . urlencode($safePhotoName);
                                                        $safeSecureUrl = htmlspecialchars($secureUrl, ENT_QUOTES, 'UTF-8');
                                                        echo "<a href='{$safeSecureUrl}' target='_blank'><img src='{$safeSecureUrl}' style='max-height: 80px; border-radius: 4px; border: 1px solid #ccc; box-shadow: 0 2px 4px rgba(0,0,0,0.1); cursor: pointer;'></a>";
                                                    }
                                                }
                                                echo "</div></div>";
                                            }
                                            elseif ($isFilePath) {
                                                $safePhotoName = basename($val);
                                                if ($safePhotoName !== '' && file_exists(APP_ROOT . '/assets/uploads/' . $safePhotoName)) {
                                                    $secureUrl = 'index.php?page=file&name=' . urlencode($safePhotoName);
                                                    $safeSecureUrl = htmlspecialchars($secureUrl, ENT_QUOTES, 'UTF-8');
                                                    echo "<div style='margin-bottom: 8px;'><strong>" . htmlspecialchars($displayLabel) . ":</strong><br> <a href='{$safeSecureUrl}' target='_blank'><img src='{$safeSecureUrl}' style='max-height: 40px; mix-blend-mode: multiply; margin-top: 5px;'></a></div>";
                                                }
                                            }
                                            else {
                                                if (is_array($val)) { $val = json_encode($val, JSON_UNESCAPED_UNICODE); }
                                                // Ano/Ne se barví jen tam, kde šablona určuje, která odpověď je závada
                                                $isDefect = $val === 'KO' || (isset($defectMap[$key]) && $val === $defectMap[$key]);
                                                $isGood = $val === 'OK' || (isset($defectMap[$key]) && ($val === 'Ano' || $val === 'Ne'));
                                                $color = $isDefect ? 'var(--danger)' : ($isGood ? 'var(--success)' : 'var(--text-main)');
                                                if ($val === 'Odstaveno') $color = '#7f8c8d'; 
                                                
                                                echo "<div style='margin-bottom: 3px;'><strong>" . htmlspecialchars($displayLabel) . ":</strong> <span style='color: {$color}; font-weight: bold;'>" . htmlspecialchars((string)$val) . "</span></div>";
                                            }
                                        }
                                    }
                                ?>
                            </td>
                        </tr>
                        
                        <?php if ($insp['ticket_status'] === 'open'): ?>
                            <tr>
                                <td colspan="6" style="padding: 0 15px 15px 15px; background: var(--card-bg); border-top: none;">
                                    <div class="light-box" style="padding: 10px 15px; background: #f8d7da; border-left: 4px solid var(--danger); border-radius: 4px; width: 80%;">
                                        <strong style="color: #721c24; display: flex; align-items: center; gap: 5px;"><span class="material-symbols-outlined">warning</span> Závada je aktuálně v řešení</strong>
                                    </div>
                                </td>
                            </tr>
                        <?php elseif ($insp['ticket_status'] === 'closed'): ?>
                            <tr>
                                <td colspan="6" style="padding: 0 15px 15px 15px; background: var(--card-bg); border-top: none;">
                                    <div class="light-box" style="padding: 15px; background: #e8f5e9; border-left: 4px solid var(--success); border-radius: 4px; width: 80%;">
                                        <strong style="color: #155724; display: flex; align-items: center; gap: 5px; margin-bottom: 5px;"><span class="material-symbols-outlined">verified</span> Závada byla odstraněna</strong>
                                        <div style="color: var(--text-main); margin-bottom: 10px; font-style: italic;">"<?= nl2br(htmlspecialchars($insp['resolution_text'] ?? '')) ?>"</div>
                                        <div style="color: var(--text-muted); font-size: 0.9em; margin-bottom: 10px;"><strong>Technik:</strong> <?= htmlspecialchars($insp['res_first_name'] . ' ' . $insp['res_last_name']) ?></div>
                                        
                                        <?php if (!empty($insp['resolution_photos'])): ?>
                                            <?php $resPhotos = json_decode($insp['resolution_photos'], true); ?>
                                            <?php if (is_array($resPhotos) && count($resPhotos) > 0): ?>
                                                <div style="margin-bottom: 10px;">
                                                    <strong>Fotografie z opravy:</strong><br>
                                                    <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 5px;">
                                                        <?php foreach ($resPhotos as $rp): ?>
                                                            <?php $secureUrl = 'index.php?page=file&name=' . urlencode(basename($rp)); ?>
                                                            <a href="<?= htmlspecialchars($secureUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank"><img src="<?= htmlspecialchars($secureUrl, ENT_QUOTES, 'UTF-8') ?>" style="max-height: 60px; border-radius: 4px; border: 1px solid #ccc;"></a>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <?php if (!empty($insp['resolution_signature'])): ?>
                                            <div>
                                                <strong>Podpis:</strong><br>
                                                <?php 
                                                    $sigVal = $insp['resolution_signature'];
                                                    $sigSrc = (strpos($sigVal, 'data:image/') === 0) 
                                                        ? htmlspecialchars($sigVal, ENT_QUOTES, 'UTF-8') 
                                                        : htmlspecialchars('index.php?page=file&name=' . urlencode(basename($sigVal)), ENT_QUOTES, 'UTF-8');
                                                ?>
                                                <img src="<?= $sigSrc ?>" alt="Podpis technika" style="max-height: 40px; mix-blend-mode: multiply; margin-top: 5px;">
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
            <?php $pageUrl = function ($n) use ($filter_asset, $filter_status) {
                return htmlspecialchars('index.php?' . http_build_query(['page' => 'inspections', 'asset_id' => $filter_asset, 'status' => $filter_status, 'p' => $n]), ENT_QUOTES, 'UTF-8');
            }; ?>
            <div style="display: flex; justify-content: center; align-items: center; gap: 15px; flex-wrap: wrap; margin-top: 15px;">
                <?php if ($currentPageNo > 1): ?><a href="<?= $pageUrl($currentPageNo - 1) ?>" class="btn btn-sm">Novější</a><?php endif; ?>
                <span style="color: var(--text-muted);">Strana <?= $currentPageNo ?> z <?= $totalPages ?> (celkem <?= $totalCount ?> záznamů)</span>
                <?php if ($currentPageNo < $totalPages): ?><a href="<?= $pageUrl($currentPageNo + 1) ?>" class="btn btn-sm">Starší</a><?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
