<?php

class InspectionController {

    private static function ensureInspectionsEnabled() {
        if (!SettingModel::isModuleEnabled('module_inspections')) {
            renderView('module_disabled', [
                'pageTitle' => 'Modul vypnut',
                'moduleTitle' => 'Kontroly a plány údržby',
                'settingKey' => 'module_inspections'
            ]);
            exit;
        }
    }

    public static function scan() {
        self::ensureInspectionsEnabled();

        $hash = trim($_GET['hash'] ?? '');
        $asset = AssetModel::getByHash($hash);

        if (!$asset) {
            renderView('scan_result', [
                'pageTitle' => 'Zařízení nenalezeno',
                'asset' => null, 'forms' => [], 'completedTodayForms' => [],
                'futureForms' => [], 'openTickets' => [], 'departmentWarning' => false
            ]);
            return;
        }

        if (!Auth::canAccessAsset($asset['id'])) {
            http_response_code(403);
            die('
                <div style="font-family: sans-serif; text-align: center; margin-top: 50px; color: #e74c3c;">
                    <h2>Přístup odepřen</h2>
                    <p>Toto zařízení spadá pod úsek, ke kterému nemáte oprávnění.</p>
                    <a href="index.php?page=dashboard" style="padding: 10px 20px; background: #34495e; color: #fff; text-decoration: none; border-radius: 4px;">Zpět na panel</a>
                </div>
            ');
        }

        $workweek_days = SettingModel::get('workweek_days', 5);
        $shift_start_hour = (int)SettingModel::get('shift_start_hour', 0);
        $offset_seconds = $shift_start_hour * 3600;
        $logical_now = time() - $offset_seconds;
        $today_logical_midnight = strtotime(date('Y-m-d', $logical_now));

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT ft.*, afr.period_days,
                   (SELECT MAX(created_at) FROM inspections i WHERE i.asset_id = afr.asset_id AND i.form_template_id = ft.id) as last_inspection
            FROM form_templates ft
            JOIN asset_form_rules afr ON afr.form_template_id = ft.id
            WHERE afr.asset_id = ? AND ft.is_active = 1
        ");
        $stmt->execute([$asset['id']]);
        $allForms = $stmt->fetchAll();

        $openTickets = [];
        if (SettingModel::isModuleEnabled('module_tickets')) {
            $stmtTickets = $pdo->prepare("SELECT * FROM tickets WHERE asset_id = ? AND status = 'open' ORDER BY created_at DESC");
            $stmtTickets->execute([$asset['id']]);
            $openTickets = $stmtTickets->fetchAll();
        }

        $forms = [];
        $completedTodayForms = [];
        $futureForms = [];

        foreach ($allForms as $f) {
            if (!$f['last_inspection']) {
                $forms[] = $f;
                continue;
            }
            $last_real_time = strtotime((string)$f['last_inspection']);
            $last_logical_time = $last_real_time - $offset_seconds;
            $last_logical_date = strtotime(date('Y-m-d', $last_logical_time));

            $next_due_logical = strtotime("+{$f['period_days']} days", $last_logical_date);

            if ((int)$workweek_days === 5) {
                $day_of_week = date('N', $next_due_logical);
                if ($day_of_week == 6) {
                    $next_due_logical = strtotime("+2 days", $next_due_logical);
                } elseif ($day_of_week == 7) {
                    $next_due_logical = strtotime("+1 day", $next_due_logical);
                }
            }

            $diff_seconds = $next_due_logical - $today_logical_midnight;
            $days_remaining = (int)round($diff_seconds / 86400);

            $f['days_remaining'] = $days_remaining;

            if ($days_remaining <= 0) {
                $forms[] = $f;
            } else {
                if ($last_logical_date == $today_logical_midnight) {
                    $completedTodayForms[] = $f;
                } else {
                    $futureForms[] = $f;
                }
            }
        }

        renderView('scan_result', [
            'pageTitle' => 'Rozcestník: ' . $asset['name'],
            'asset' => $asset,
            'forms' => $forms,
            'completedTodayForms' => $completedTodayForms,
            'futureForms' => $futureForms,
            'openTickets' => $openTickets,
            'departmentWarning' => false
        ]);
    }

    public static function fill() {
        self::ensureInspectionsEnabled();

        $asset_id = (int)($_GET['asset_id'] ?? 0);
        $form_id  = (int)($_GET['form_id'] ?? 0);

        if (!Auth::canAccessAsset($asset_id)) {
            http_response_code(403);
            die("Přístup odepřen.");
        }

        $asset = AssetModel::getById($asset_id);
        $template = FormModel::getById($form_id);

        if (!$asset || !$template) {
            header('Location: index.php?page=assets');
            exit;
        }

        // Kontext posledního záznamu pro dané zařízení a formulář (pro lepší orientaci technika v terénu)
        $pdo = Database::getConnection();
        $stmtLast = $pdo->prepare("
            SELECT data_json, status, created_at
            FROM inspections
            WHERE asset_id = ? AND form_template_id = ?
            ORDER BY created_at DESC LIMIT 1
        ");
        $stmtLast->execute([$asset_id, $form_id]);
        $lastInspection = $stmtLast->fetch();

        $lastValues = [];
        $lastInspectionMeta = null;
        if ($lastInspection) {
            $lastInspectionMeta = [
                'created_at' => (string)$lastInspection['created_at'],
                'status' => (string)$lastInspection['status'],
            ];
            $decodedLast = json_decode((string)$lastInspection['data_json'], true);
            if (is_array($decodedLast)) {
                $lastValues = $decodedLast;
            }

            // U měřidel se porovnává s posledním skutečným odečtem (poslední kontrola mohla být odstávka bez hodnot)
            $meters = [];
            foreach (json_decode((string)$template['schema_json'], true) ?: [] as $f) {
                if (is_array($f) && ($f['type'] ?? '') === 'meter_reading') {
                    $meters[(string)($f['id'] ?? ($f['label'] ?? ''))] = true;
                }
            }
            if ($meters) {
                $stmtMeters = $pdo->prepare("SELECT data_json FROM inspections WHERE asset_id = ? AND form_template_id = ? ORDER BY created_at DESC, id DESC LIMIT 50");
                $stmtMeters->execute([$asset_id, $form_id]);
                while ($meters && ($json = $stmtMeters->fetchColumn()) !== false) {
                    $older = json_decode((string)$json, true);
                    foreach (array_keys($meters) as $mId) {
                        if (is_array($older) && is_numeric($older[$mId] ?? null)) {
                            $lastValues[$mId] = $older[$mId];
                            unset($meters[$mId]);
                        }
                    }
                }
            }
        }

        renderView('inspection_fill', [
            'pageTitle' => 'Kontrola: ' . $asset['name'],
            'asset' => $asset,
            'template' => $template,
            'lastValues' => $lastValues,
            'lastInspectionMeta' => $lastInspectionMeta,
        ]);
    }

    public static function save() {
        self::ensureInspectionsEnabled();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $asset_id         = (int)($_POST['asset_id'] ?? 0);
            $form_template_id = (int)($_POST['form_template_id'] ?? 0);
            $duration_seconds = max(0, min(86400, (int)($_POST['duration_seconds'] ?? 0)));
            $technician_id    = $_SESSION['user_id'] ?? null;

            if (!Auth::canAccessAsset($asset_id)) {
                http_response_code(403);
                die("Bezpečnostní chyba: Nemáte oprávnění k tomuto zařízení.");
            }

            $pdo = Database::getConnection();
            $stmtAsset = $pdo->prepare("SELECT department_id FROM assets WHERE id = ? AND is_active = 1");
            $stmtAsset->execute([$asset_id]);
            $asset = $stmtAsset->fetch();

            if (!$asset) {
                http_response_code(404);
                die("Bezpečnostní chyba: Zařízení neexistuje nebo bylo deaktivováno.");
            }

            $stmtRule = $pdo->prepare("
                SELECT ft.id, ft.schema_json
                FROM form_templates ft JOIN asset_form_rules afr ON afr.form_template_id = ft.id
                WHERE afr.asset_id = ? AND ft.id = ? AND ft.is_active = 1
            ");
            $stmtRule->execute([$asset_id, $form_template_id]);
            $template = $stmtRule->fetch();

            if (!$template) {
                http_response_code(403);
                die("Bezpečnostní chyba: Zvolený formulář není k tomuto zařízení přiřazen.");
            }

            // BEZPEČNOSTNÍ OPRAVA: ukládají se jen pole definovaná ve schématu formuláře.
            // Jinak by šlo podstrčit např. pole s hodnotou "Odstaveno" (odstavení zařízení bez pole
            // provozního stavu) nebo cesty k cizím souborům v data_json.
            $schema = json_decode($template['schema_json'] ?? '[]', true);
            if (!is_array($schema)) {
                $schema = [];
            }
            $allowedFields = []; // id pole => typ (ID se tvoří stejně jako v inspection_fill.php)
            foreach ($schema as $index => $f) {
                if (!is_array($f)) {
                    continue;
                }
                $fId = (string)($f['id'] ?? ($f['label'] ?? ('Položka #' . ((int)$index + 1))));
                if ($fId !== '') {
                    $allowedFields[$fId] = (string)($f['type'] ?? 'text');
                }
            }
            $defectMap = FormModel::defectMap($schema); // id pole => odpověď, která znamená závadu
            foreach (array_keys($defectMap) as $fId) {
                $allowedFields[$fId . FormModel::NOTE_SUFFIX] = 'defect_note';
                $allowedFields[$fId . FormModel::PHOTO_SUFFIX] = 'photo';
            }

            $formData = FormModel::decodeFieldKeys($_POST['data'] ?? []);
            $formData = array_intersect_key($formData, $allowedFields);
            foreach ($formData as $key => $val) {
                // Fotografie se přijímají jen jako data v photos_base64, ne jako cesta k souboru
                if ($allowedFields[$key] === 'photo') {
                    unset($formData[$key]);
                    continue;
                }
                if (is_string($val) && in_array($allowedFields[$key], ['number', 'numeric_limit', 'meter_reading'], true)) {
                    $formData[$key] = FormModel::normalizeNumber($val);
                }
            }
            $uploadDir = APP_ROOT . '/assets/uploads/';

            if (isset($_POST['photos_base64']) && is_array($_POST['photos_base64'])) {
                @ini_set('memory_limit', '256M');
                @ini_set('max_execution_time', '60');

                if (count($_POST['photos_base64']) > 40) {
                    http_response_code(400);
                    die("Bezpečnostní chyba: Překročen limit počtu fotografických sekcí.");
                }

                foreach (FormModel::decodeFieldKeys($_POST['photos_base64']) as $key => $base64Array) {
                    if (($allowedFields[(string)$key] ?? '') !== 'photo' || !is_array($base64Array)) {
                        continue;
                    }
                    if (count($base64Array) > 5) {
                        $base64Array = array_slice($base64Array, 0, 5);
                    }
                    $uploadedPaths = [];
                    foreach ($base64Array as $i => $base64String) {
                        $savedPath = ImageProcessor::processBase64($base64String, $uploadDir);
                        if ($savedPath) {
                            $uploadedPaths[] = 'assets/uploads/' . basename($savedPath);
                        }
                    }
                    $formData[$key] = !empty($uploadedPaths) ? $uploadedPaths : '[Chyba zpracování obrázků nebo žádná platná data]';
                }
            }

            $hasDefect = false;
            $defectNote = '';
            $setToStopped = false;
            $setToRunning = false;

            $labelMap = [];
            $signatureFields = [];

            // Při odstavení zařízení klient ostatní pole skrývá a nevyžaduje (toggleFormFields v app.js),
            // proto se povinnost vyplnění v tom případě nevynucuje ani na serveru.
            $isStoppedSubmit = false;
            foreach ($schema as $sf) {
                if (is_array($sf) && ($sf['type'] ?? '') === 'asset_status') {
                    $sfId = $sf['id'] ?? ($sf['label'] ?? '');
                    if ($sfId !== '' && ($formData[$sfId] ?? '') === 'Odstaveno') {
                        $isStoppedSubmit = true;
                    }
                }
            }

            foreach ($schema as $f) {
                if (!is_array($f)) {
                    continue;
                }
                $fId = $f['id'] ?? ($f['label'] ?? '');
                if ($fId === '') {
                    continue;
                }
                $labelMap[$fId] = $f['label'] ?? $fId;
                $fieldType = $f['type'] ?? 'text';
                // Provozní stav je povinný vždy, i když to starší šablona nemá nastavené
                $isRequired = $fieldType === 'asset_status' || (!empty($f['required']) && !$isStoppedSubmit);

                if ($fieldType === 'signature') {
                    $signatureFields[] = $fId;
                }

                if ($isRequired) {
                    $val = $formData[$fId] ?? null;
                    $empty = ($val === null || $val === '' || $val === []);
                    if ($empty) {
                        http_response_code(400);
                        die('Bezpečnostní chyba: Povinné pole [' . htmlspecialchars((string)$labelMap[$fId], ENT_QUOTES, 'UTF-8') . '] nebylo vyplněno.');
                    }
                }

                if (in_array($fieldType, ['number', 'numeric_limit', 'meter_reading'], true)
                    && isset($formData[$fId]) && $formData[$fId] !== '' && !is_array($formData[$fId])) {

                    if (!is_numeric($formData[$fId])) {
                        http_response_code(400);
                        die('Bezpečnostní chyba: Pole [' . htmlspecialchars((string)$labelMap[$fId], ENT_QUOTES, 'UTF-8') . '] musí být číslo.');
                    }

                    $numVal = (float)$formData[$fId];
                    $displayLabel = $labelMap[$fId];

                    if (isset($f['min']) && $f['min'] !== '' && $numVal < (float)$f['min']) {
                        $hasDefect = true;
                        $defectNote .= "Položka [{$displayLabel}]: naměřeno {$numVal} (pod limitem {$f['min']}). ";
                    }
                    if (isset($f['max']) && $f['max'] !== '' && $numVal > (float)$f['max']) {
                        $hasDefect = true;
                        $defectNote .= "Položka [{$displayLabel}]: naměřeno {$numVal} (nad limitem {$f['max']}). ";
                    }
                }
            }

            // Závada u OK/KO a Ano/Ne musí mít poznámku nebo fotografii. Podrobnosti se ukládají hned za svou položku.
            $ordered = [];
            $defectNotes = [];
            foreach ($formData as $key => $val) {
                if (FormModel::isDetailKey($key) && !isset($labelMap[$key])) {
                    continue;
                }
                $ordered[$key] = $val;
                if (!isset($defectMap[$key]) || $val !== $defectMap[$key]) {
                    continue;
                }
                $note = $formData[$key . FormModel::NOTE_SUFFIX] ?? '';
                $note = is_string($note) ? trim($note) : '';
                $photos = $formData[$key . FormModel::PHOTO_SUFFIX] ?? [];
                if ($note === '' && empty($photos) && !$isStoppedSubmit) {
                    http_response_code(400);
                    die('U závady v poli [' . htmlspecialchars((string)$labelMap[$key], ENT_QUOTES, 'UTF-8') . '] chybí poznámka nebo fotografie.');
                }
                if ($note !== '') {
                    $ordered[$key . FormModel::NOTE_SUFFIX] = mb_substr($note, 0, 2000);
                    $defectNotes[$key] = ' (' . mb_substr(preg_replace('/\s+/u', ' ', $note), 0, 80) . ')';
                }
                if (!empty($photos)) {
                    $ordered[$key . FormModel::PHOTO_SUFFIX] = $photos;
                }
            }
            $formData = $ordered;

            foreach ($signatureFields as $sigField) {
                if (!empty($formData[$sigField]) && strpos((string)$formData[$sigField], 'data:image/') === 0) {
                    $savedSig = ImageProcessor::processBase64($formData[$sigField], $uploadDir, true);
                    if ($savedSig) {
                        $formData[$sigField] = 'assets/uploads/' . basename($savedSig);
                    } else {
                        $formData[$sigField] = '[Chyba zpracování podpisu]';
                    }
                }
            }

            foreach ($formData as $key => $val) {
                if (FormModel::isDetailKey($key) && !isset($labelMap[$key])) {
                    continue; // text poznámky se nevyhodnocuje jako stav
                }
                if ($val === 'Odstaveno') {
                    $setToStopped = true;
                } elseif ($val === 'V provozu') {
                    $setToRunning = true;
                }

                if (is_array($val)) {
                    if (isset($val['status']) && $val['status'] === 'KO') {
                        $hasDefect = true;
                        $displayLabel = $labelMap[$key] ?? $key;
                        $defectNote .= "Položka [{$displayLabel}]: stav KO. ";
                    }
                } elseif ($val === 'KO' || $val === 'ko') {
                    $hasDefect = true;
                    $displayLabel = $labelMap[$key] ?? $key;
                    $defectNote .= "Položka [{$displayLabel}]: stav KO" . ($defectNotes[$key] ?? '') . ". ";
                } elseif (isset($defectMap[$key]) && $val === $defectMap[$key]) {
                    $hasDefect = true;
                    $defectNote .= "Položka [{$labelMap[$key]}]: odpověď {$val}" . ($defectNotes[$key] ?? '') . ". ";
                }
            }

            $dataJson = json_encode($formData, JSON_UNESCAPED_UNICODE);

            try {
                $pdo->beginTransaction();

                if ($setToStopped) {
                    $overallStatus = 'Odstaveno';
                    $pdo->prepare("UPDATE assets SET operational_status = 'stopped' WHERE id = ?")->execute([$asset_id]);
                } else {
                    if ($setToRunning) {
                        $pdo->prepare("UPDATE assets SET operational_status = 'running' WHERE id = ?")->execute([$asset_id]);
                    }
                    $overallStatus = $hasDefect ? 'KO' : 'OK';
                }

                $stmt = $pdo->prepare("INSERT INTO inspections (asset_id, form_template_id, technician_id, status, data_json, duration_seconds) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$asset_id, $form_template_id, $technician_id, $overallStatus, $dataJson, $duration_seconds]);
                $inspectionId = $pdo->lastInsertId();

                if ($hasDefect && !$setToStopped && SettingModel::isModuleEnabled('module_tickets')) {
                    $stmtTicket = $pdo->prepare("INSERT INTO tickets (inspection_id, asset_id, title, status) VALUES (?, ?, ?, 'open')");
                    $ticketTitle = mb_substr("Automatická závada z kontroly #" . $inspectionId . " (" . ($defectNote ?: 'Zjištěn stav KO') . ")", 0, 250);
                    $stmtTicket->execute([$inspectionId, $asset_id, $ticketTitle]);
                }

                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                error_log("Transakce uložení inspekce selhala: " . $e->getMessage());
                die("Chyba při ukládání záznamu do databáze. Zkuste to prosím znovu.");
            }

            header('Location: index.php?page=qr_reader&saved=1');
            exit;
        }
    }

    public static function stats() {
        $asset_id = (int)($_GET['id'] ?? 0);
        if (!Auth::canAccessAsset($asset_id)) {
            http_response_code(403);
            die("Přístup odepřen: Statistiky pro zařízení z jiného úseku nejsou dostupné.");
        }
        $asset = AssetModel::getById($asset_id);
        if (!$asset) {
            renderView('asset_stats', [
                'pageTitle' => 'Statistiky zařízení', 'asset' => ['name' => 'Neznámé zařízení', 'id' => 0],
                'chartData' => [], 'errorMessage' => 'Zařízení nebylo nalezeno.'
            ]);
            return;
        }

        $pdo = Database::getConnection();
        $stmtForms = $pdo->prepare("SELECT schema_json FROM form_templates WHERE id IN (SELECT DISTINCT form_template_id FROM inspections WHERE asset_id = ?)");
        $stmtForms->execute([$asset_id]);
        $templates = $stmtForms->fetchAll();

        $fieldTypes = [];
        $labelMap = [];
        foreach ($templates as $tpl) {
            $schema = json_decode($tpl['schema_json'], true);
            if (is_array($schema)) {
                foreach ($schema as $field) {
                    $fId = $field['id'] ?? $field['label'];
                    $fieldTypes[$fId] = $field['type'] ?? 'number';
                    $labelMap[$fId] = $field['label'] ?? $fId;
                }
            }
        }

        $stmt = $pdo->prepare("SELECT created_at, data_json FROM inspections WHERE asset_id = ? ORDER BY created_at DESC, id DESC LIMIT 100");
        $stmt->execute([$asset_id]);
        $inspections = array_reverse($stmt->fetchAll()); // posledních 100 kontrol, v grafu od nejstarší
        $rawSeries = [];
        foreach ($inspections as $insp) {
            $timestamp = strtotime((string)$insp['created_at']) * 1000;
            $data = json_decode((string)$insp['data_json'], true);
            if (is_array($data)) {
                foreach ($data as $key => $value) {
                    if (is_numeric($value) && !FormModel::isDetailKey($key)) {
                        if ($value > 1000000000) {
                            continue;
                        }
                        if (!isset($rawSeries[$key])) {
                            $rawSeries[$key] = [];
                        }
                        $rawSeries[$key][] = ['x' => $timestamp, 'val' => (float)$value];
                    }
                }
            }
        }

        $chartData = [];
        foreach ($rawSeries as $key => $points) {
            $isCounter = isset($fieldTypes[$key]) && $fieldTypes[$key] === 'meter_reading';
            $displayTitle = $labelMap[$key] ?? $key;
            if ($isCounter) {
                $deltaPoints = [];
                $prevVal = null;
                foreach ($points as $p) {
                    if ($prevVal !== null) {
                        $diff = round($p['val'] - $prevVal, 2);
                        if ($diff < 0) {
                            $diff = $p['val'];
                        }
                        $deltaPoints[] = ['x' => $p['x'], 'y' => $diff, 'total' => $p['val']];
                    }
                    $prevVal = $p['val'];
                }
                if (!empty($deltaPoints)) {
                    $chartData[$key] = ['type' => 'bar', 'title' => $displayTitle . ' (Spotřeba)', 'points' => $deltaPoints, 'unit_prefix' => '+'];
                }
            } else {
                $areaPoints = [];
                foreach ($points as $p) {
                    $areaPoints[] = ['x' => $p['x'], 'y' => $p['val']];
                }
                $chartData[$key] = ['type' => 'area', 'title' => $displayTitle, 'points' => $areaPoints, 'unit_prefix' => ''];
            }
        }

        renderView('asset_stats', [
            'pageTitle' => 'Statistiky a grafy: ' . $asset['name'], 'asset' => $asset, 'chartData' => $chartData
        ]);
    }
}
