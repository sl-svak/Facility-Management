<?php

/**
 * Modul "Situace" – interaktivní prohlížeč výkresů s vrstvami.
 *
 * Prohlížení: všichni přihlášení (s ohledem na organizační úsek situace).
 * Správa (nahrání/výměna podkladu, úprava vrstev): admin a manager.
 */
class SitePlanController {

    const MODULE_KEY = 'module_site_plans';

    private static function requireModule() {
        if (!SettingModel::isModuleEnabled(self::MODULE_KEY)) {
            renderView('module_disabled', [
                'pageTitle' => 'Situace',
                'moduleTitle' => 'Modul Situace je vypnutý',
                'settingKey' => self::MODULE_KEY,
            ]);
            exit;
        }
    }

    private static function flash($type, $msg) {
        $_SESSION['site_plan_flash'] = ['type' => $type, 'msg' => $msg];
    }

    private static function takeFlash() {
        $f = $_SESSION['site_plan_flash'] ?? null;
        unset($_SESSION['site_plan_flash']);
        return $f;
    }

    private static function redirect($url) {
        header('Location: ' . $url);
        exit;
    }

    private static function deny() {
        http_response_code(403);
        die('Bezpečnostní chyba: K této situaci nemáte oprávnění.');
    }

    /** Úsek, který smí aktuální uživatel situaci přiřadit (null = všichni). */
    private static function allowedDepartmentId($raw) {
        $id = (int)$raw;
        if ($id <= 0) return null;
        if (!DepartmentModel::getById($id)) return null;
        if (Auth::isAdmin()) return $id;
        $user = UserModel::getById($_SESSION['user_id'] ?? 0);
        if (!in_array($id, array_map('intval', $user['departments'] ?? []), true)) {
            self::deny();
        }
        return $id;
    }

    private static function departmentsForUser() {
        $all = DepartmentModel::getAll();
        if (Auth::isAdmin()) return $all;
        $user = UserModel::getById($_SESSION['user_id'] ?? 0);
        $mine = array_map('intval', $user['departments'] ?? []);
        return array_values(array_filter($all, function ($d) use ($mine) { return in_array((int)$d['id'], $mine, true); }));
    }

    // ------------------------------------------------------------------
    // Prohlížeč
    // ------------------------------------------------------------------
    public static function view() {
        self::requireModule();
        $plans = array_values(array_filter(SitePlanModel::getAccessible(false), function ($p) { return !empty($p['file_name']); }));

        $id = (int)($_GET['id'] ?? 0);
        $plan = null;
        if ($id > 0) {
            $plan = SitePlanModel::getAccessibleById($id, false);
            if (!$plan || empty($plan['file_name'])) {
                http_response_code(404);
            }
        } elseif ($plans) {
            $plan = SitePlanModel::getAccessibleById($plans[0]['id'], false);
        }

        $config = null;
        if ($plan && !empty($plan['file_name'])) {
            $layers = [];
            foreach (SitePlanModel::getLayers($plan['id'], true) as $l) {
                $layers[] = [
                    'key' => $l['layer_key'],
                    'name' => $l['name'],
                    'group' => $l['group_name'],
                    'color' => $l['color'],
                    'visible' => (bool)$l['default_visible'],
                    'panel' => (bool)$l['show_in_panel'],
                    'count' => (int)$l['element_count'],
                    'rooms' => $plan['room_layer'] !== null && $l['source_name'] === $plan['room_layer'],
                ];
            }
            $config = [
                'id' => (int)$plan['id'],
                'name' => $plan['name'],
                'kind' => $plan['kind'],
                'src' => 'index.php?page=site_plan_file&id=' . (int)$plan['id'] . '&v=' . (int)$plan['file_version'],
                'width' => $plan['image_width'] !== null ? (int)$plan['image_width'] : null,
                'height' => $plan['image_height'] !== null ? (int)$plan['image_height'] : null,
                'init' => json_decode((string)$plan['view_init'], true),
                'full' => json_decode((string)$plan['view_full'], true),
                'rooms' => json_decode((string)$plan['rooms_json'], true) ?: [],
                'layers' => $layers,
                'version' => (int)$plan['file_version'],
                'canManage' => Auth::isManager(),
                'saveViewUrl' => 'index.php?page=site_plan_save_view',
            ];
        }

        renderView('site_plan', [
            'pageTitle' => $plan ? 'Situace – ' . $plan['name'] : 'Situace',
            'plans' => $plans,
            'plan' => $plan,
            'config' => $config,
        ]);
    }

    /** Výdej podkladu (SVG/obrázek) s kontrolou oprávnění a bezpečnostními hlavičkami. */
    public static function file() {
        if (!SettingModel::isModuleEnabled(self::MODULE_KEY)) {
            http_response_code(404);
            exit;
        }
        $plan = SitePlanModel::getAccessibleById((int)($_GET['id'] ?? 0), Auth::isManager());
        $path = $plan ? SitePlanModel::filePath($plan['file_name']) : null;
        if (!$path) {
            http_response_code(404);
            die('Soubor nenalezen.');
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg'][$ext];

        while (ob_get_level()) ob_end_clean();

        $etag = '"sp' . (int)$plan['id'] . '-' . (int)$plan['file_version'] . '"';
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        // Kdyby někdo SVG otevřel přímo, nesmí v něm nic běžet
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; sandbox");
        header('Content-Disposition: inline; filename="situace-' . (int)$plan['id'] . '.' . $ext . '"');
        header('Cache-Control: private, max-age=604800');
        header('ETag: ' . $etag);
        header('Vary: Accept-Encoding');
        if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }

        $gz = $path . '.gz';
        if ($ext === 'svg' && is_file($gz) && strpos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false
            && !ini_get('zlib.output_compression')) {
            header('Content-Encoding: gzip');
            header('Content-Length: ' . filesize($gz));
            readfile($gz);
            exit;
        }
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    /** Uložení aktuálního pohledu jako výchozího (tlačítko v prohlížeči, jen manager/admin). */
    public static function saveView() {
        self::requireModule();
        header('Content-Type: application/json; charset=utf-8');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false]);
            exit;
        }
        $plan = SitePlanModel::getAccessibleById((int)($_POST['id'] ?? 0), true);
        $view = SitePlanImporter::cleanViewBox(explode(',', (string)($_POST['view'] ?? '')));
        if (!$plan || !$view) {
            http_response_code(400);
            echo json_encode(['ok' => false]);
            exit;
        }
        SitePlanModel::saveView($plan['id'], $view);
        echo json_encode(['ok' => true]);
        exit;
    }

    // ------------------------------------------------------------------
    // Správa
    // ------------------------------------------------------------------
    public static function manage() {
        self::requireModule();
        renderView('site_plans_manage', [
            'pageTitle' => 'Správa situací',
            'plans' => SitePlanModel::getAccessible(true),
            'departments' => self::departmentsForUser(),
            'flash' => self::takeFlash(),
            'uploadLimit' => self::uploadLimitText(),
        ]);
    }

    public static function create() {
        self::requireModule();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') self::redirect('index.php?page=site_plans_manage');

        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            self::flash('error', 'Zadejte název situace (max. 150 znaků).');
            self::redirect('index.php?page=site_plans_manage');
        }
        $dept = self::allowedDepartmentId($_POST['department_id'] ?? 0);

        $file = self::uploadedFile('file');
        if (is_string($file)) {
            self::flash('error', $file);
            self::redirect('index.php?page=site_plans_manage');
        }

        try {
            $import = SitePlanImporter::import($file['tmp_name'], $file['name']);
        } catch (RuntimeException $e) {
            self::flash('error', 'Podklad nelze použít: ' . $e->getMessage());
            self::redirect('index.php?page=site_plans_manage');
        }

        $id = SitePlanModel::create($name, $dept, $_SESSION['user_id'] ?? null);
        try {
            SitePlanModel::applyImport(SitePlanModel::getAccessibleById($id, true), $import, $file['name']);
        } catch (Exception $e) {
            SitePlanModel::delete($id);
            error_log('Situace – import selhal: ' . $e->getMessage());
            self::flash('error', $e instanceof RuntimeException ? $e->getMessage() : 'Podklad se nepodařilo uložit.');
            self::redirect('index.php?page=site_plans_manage');
        }

        SitePlanModel::autoDetectRoomLayer($id);
        if (empty($import['rooms'])) {
            SitePlanModel::refreshRoomsFromLayer($id);
        }
        self::flash('success', 'Situace byla vytvořena (' . count($import['layers']) . ' vrstev, ' . count($import['rooms']) . ' místností).');
        self::redirect('index.php?page=site_plan_edit&id=' . $id);
    }

    public static function edit() {
        self::requireModule();
        $plan = SitePlanModel::getAccessibleById((int)($_GET['id'] ?? 0), true);
        if (!$plan) self::deny();

        $layers = SitePlanModel::getLayers($plan['id'], false);
        $rooms = json_decode((string)$plan['rooms_json'], true) ?: [];

        renderView('site_plan_edit', [
            'pageTitle' => 'Situace – ' . $plan['name'],
            'plan' => $plan,
            'layers' => $layers,
            'roomCount' => count($rooms),
            'departments' => self::departmentsForUser(),
            'flash' => self::takeFlash(),
            'uploadLimit' => self::uploadLimitText(),
        ]);
    }

    public static function update() {
        self::requireModule();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') self::redirect('index.php?page=site_plans_manage');
        $plan = SitePlanModel::getAccessibleById((int)($_POST['id'] ?? 0), true);
        if (!$plan) self::deny();
        $back = 'index.php?page=site_plan_edit&id=' . (int)$plan['id'];

        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            self::flash('error', 'Zadejte název situace (max. 150 znaků).');
            self::redirect($back);
        }
        $dept = self::allowedDepartmentId($_POST['department_id'] ?? 0);

        // Vrstvy přicházejí jako jeden JSON (obchází limit max_input_vars u velkých výkresů)
        $known = [];
        foreach (SitePlanModel::getLayers($plan['id'], false) as $l) {
            $known[(int)$l['id']] = $l;
        }
        $rows = [];
        $incoming = json_decode((string)($_POST['layers_json'] ?? '[]'), true);
        if (is_array($incoming)) {
            foreach ($incoming as $r) {
                $lid = (int)($r['id'] ?? 0);
                if (!is_array($r) || !isset($known[$lid])) continue;
                $lname = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($r['name'] ?? '')));
                $group = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($r['group'] ?? '')));
                $color = strtolower(trim((string)($r['color'] ?? '')));
                $rows[$lid] = [
                    'name' => mb_substr($lname !== '' ? $lname : $known[$lid]['source_name'], 0, 190),
                    'group_name' => mb_substr($group !== '' ? $group : 'Ostatní', 0, 100),
                    'color' => preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : null,
                    'default_visible' => !empty($r['visible']) ? 1 : 0,
                    'show_in_panel' => !empty($r['panel']) ? 1 : 0,
                    'sort_order' => max(-1000000, min(1000000, (int)($r['sort'] ?? 0))),
                ];
            }
        }

        $roomLayer = null;
        $roomLayerId = (int)($_POST['room_layer_id'] ?? 0);
        if ($roomLayerId > 0 && isset($known[$roomLayerId])) {
            $roomLayer = $known[$roomLayerId]['source_name'];
        }

        SitePlanModel::updateMeta($plan['id'], $name, $dept, !empty($_POST['is_active']), (int)($_POST['sort_order'] ?? 0), $roomLayer);
        if ($rows) {
            SitePlanModel::saveLayers($plan['id'], $rows);
        }
        if (!empty($_POST['purge_missing'])) {
            SitePlanModel::purgeMissingLayers($plan['id']);
        }

        $msg = 'Nastavení situace bylo uloženo.';
        if (!empty($_POST['rebuild_rooms']) && $roomLayer !== null) {
            $n = SitePlanModel::refreshRoomsFromLayer($plan['id']);
            if ($n !== false) $msg .= ' Načteno ' . $n . ' místností z vrstvy „' . $roomLayer . '“.';
        }
        self::flash('success', $msg);
        self::redirect($back);
    }

    public static function replace() {
        self::requireModule();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') self::redirect('index.php?page=site_plans_manage');
        $plan = SitePlanModel::getAccessibleById((int)($_POST['id'] ?? 0), true);
        if (!$plan) self::deny();
        $back = 'index.php?page=site_plan_edit&id=' . (int)$plan['id'];

        $file = self::uploadedFile('file');
        if (is_string($file)) {
            self::flash('error', $file);
            self::redirect($back);
        }
        try {
            $import = SitePlanImporter::import($file['tmp_name'], $file['name']);
            $wasActive = (int)$plan['is_active'];
            SitePlanModel::applyImport($plan, $import, $file['name']);
            if (!$wasActive && !empty($plan['file_name'])) {
                // výměna podkladu nemá skrytou situaci sama zveřejnit
                Database::getConnection()->prepare("UPDATE site_plans SET is_active = 0 WHERE id = ?")->execute([(int)$plan['id']]);
            }
        } catch (Exception $e) {
            error_log('Situace – výměna podkladu selhala: ' . $e->getMessage());
            self::flash('error', 'Podklad nelze použít: ' . ($e instanceof RuntimeException ? $e->getMessage() : 'chyba při ukládání.'));
            self::redirect($back);
        }

        $missing = 0;
        foreach (SitePlanModel::getLayers($plan['id'], false) as $l) {
            if (!$l['is_present']) $missing++;
        }
        $msg = 'Podklad byl vyměněn (' . count($import['layers']) . ' vrstev). Nastavení vrstev se stejným názvem zůstalo zachováno.';
        if ($missing) $msg .= ' ' . $missing . ' dříve nastavených vrstev v novém podkladu chybí – jsou označené šedě.';
        self::flash('success', $msg);
        self::redirect($back);
    }

    public static function delete() {
        self::requireModule();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') self::redirect('index.php?page=site_plans_manage');
        $plan = SitePlanModel::getAccessibleById((int)($_POST['id'] ?? 0), true);
        if (!$plan) self::deny();
        SitePlanModel::delete($plan['id']);
        self::flash('success', 'Situace „' . $plan['name'] . '“ byla smazána.');
        self::redirect('index.php?page=site_plans_manage');
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------
    /** @return array|string  $_FILES záznam, nebo text chyby */
    private static function uploadedFile($field) {
        $f = $_FILES[$field] ?? null;
        if (!$f || !is_array($f) || is_array($f['error'])) {
            return 'Vyberte soubor s podkladem.';
        }
        switch ($f['error']) {
            case UPLOAD_ERR_OK: break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'Soubor je větší, než dovoluje hosting (' . self::uploadLimitText() . '). Zkomprimujte jej do .gz (např. 7-Zip → formát gzip) a nahrajte znovu.';
            case UPLOAD_ERR_NO_FILE:
                return 'Vyberte soubor s podkladem.';
            default:
                return 'Nahrání souboru selhalo (kód ' . (int)$f['error'] . ').';
        }
        if (!is_uploaded_file($f['tmp_name'])) {
            return 'Neplatný upload.';
        }
        if (filesize($f['tmp_name']) > SitePlanImporter::MAX_UPLOAD_BYTES) {
            return 'Soubor je příliš velký (max. ' . (SitePlanImporter::MAX_UPLOAD_BYTES >> 20) . ' MB).';
        }
        $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['html', 'htm', 'svg', 'png', 'jpg', 'jpeg', 'webp', 'gz'], true)) {
            return 'Nepovolená přípona. Povoleno: HTML export, SVG, PNG, JPG, WebP (případně zabalené v .gz).';
        }
        return $f;
    }

    public static function uploadLimitText() {
        $toBytes = function ($v) {
            $v = trim((string)$v);
            $n = (float)$v;
            switch (strtolower(substr($v, -1))) {
                case 'g': $n *= 1024;
                case 'm': $n *= 1024;
                case 'k': $n *= 1024;
            }
            return (int)$n;
        };
        $limit = min($toBytes(ini_get('upload_max_filesize')) ?: PHP_INT_MAX, $toBytes(ini_get('post_max_size')) ?: PHP_INT_MAX);
        return $limit >= PHP_INT_MAX ? 'bez omezení' : round($limit / 1048576, 1) . ' MB';
    }
}
