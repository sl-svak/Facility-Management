<?php

/**
 * Situace (výkresy areálu/budov) a jejich vrstvy.
 *
 * Soubory podkladů leží v assets/uploads/site_plans/ (přímý přístup zakázán .htaccess),
 * ven jdou jen přes SitePlanController::file() s kontrolou oprávnění.
 * Nastavení vrstev (název, skupina, barva, výchozí viditelnost, pořadí) je uložené
 * v DB odděleně od výkresu a při výměně podkladu se páruje podle původního názvu
 * hladiny – úpravy tak výměnou podkladu nezmizí.
 */
class SitePlanModel {

    const STORAGE_DIR = '/assets/uploads/site_plans/';

    public static function storageDir() {
        $dir = APP_ROOT . self::STORAGE_DIR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Situace bez úseku vidí všichni přihlášení, situace s úsekem jen admin a členové úseku.
     * (Na rozdíl od zařízení zde "bez úseku" znamená "pro všechny" i pro uživatele bez úseku.)
     */
    private static function departmentFilter() {
        if (Auth::isAdmin()) return '1=1';
        $user = UserModel::getById($_SESSION['user_id'] ?? 0);
        $depts = array_map('intval', $user['departments'] ?? []);
        if (!$depts) return 'p.department_id IS NULL';
        return '(p.department_id IS NULL OR p.department_id IN (' . implode(',', $depts) . '))';
    }

    /** Seznam situací, které smí aktuální uživatel vidět. */
    public static function getAccessible($includeInactive = false) {
        $pdo = Database::getConnection();
        $filter = self::departmentFilter();
        $active = $includeInactive ? '1=1' : 'p.is_active = 1';
        $stmt = $pdo->query("
            SELECT p.*, d.name AS department_name,
                   (SELECT COUNT(*) FROM site_plan_layers l WHERE l.plan_id = p.id AND l.is_present = 1) AS layer_count
            FROM site_plans p
            LEFT JOIN departments d ON d.id = p.department_id
            WHERE $active AND ($filter)
            ORDER BY p.sort_order ASC, p.name ASC
        ");
        return $stmt->fetchAll();
    }

    /** Vrátí situaci jen tehdy, pokud k ní má aktuální uživatel přístup (ochrana IDOR). */
    public static function getAccessibleById($id, $includeInactive = false) {
        $pdo = Database::getConnection();
        $filter = self::departmentFilter();
        $active = $includeInactive ? '1=1' : 'p.is_active = 1';
        $stmt = $pdo->prepare("SELECT p.* FROM site_plans p WHERE p.id = ? AND $active AND ($filter)");
        $stmt->execute([(int)$id]);
        return $stmt->fetch() ?: null;
    }

    public static function create($name, $departmentId, $userId) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("INSERT INTO site_plans (name, department_id, created_by, is_active) VALUES (?, ?, ?, 0)");
        $stmt->execute([$name, $departmentId, $userId]);
        return (int)$pdo->lastInsertId();
    }

    public static function updateMeta($id, $name, $departmentId, $isActive, $sortOrder, $roomLayer) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE site_plans SET name = ?, department_id = ?, is_active = ?, sort_order = ?, room_layer = ? WHERE id = ?");
        $stmt->execute([$name, $departmentId, $isActive ? 1 : 0, (int)$sortOrder, $roomLayer, (int)$id]);
    }

    public static function saveView($id, array $init) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE site_plans SET view_init = ? WHERE id = ?");
        $stmt->execute([json_encode($init), (int)$id]);
    }

    public static function setRooms($id, array $rooms) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE site_plans SET rooms_json = ? WHERE id = ?");
        $stmt->execute([json_encode($rooms, JSON_UNESCAPED_UNICODE), (int)$id]);
    }

    public static function getLayers($planId, $onlyPresent = false) {
        $pdo = Database::getConnection();
        $sql = "SELECT * FROM site_plan_layers WHERE plan_id = ?" . ($onlyPresent ? " AND is_present = 1" : "") . " ORDER BY is_present DESC, sort_order ASC, id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([(int)$planId]);
        return $stmt->fetchAll();
    }

    /**
     * Uloží úpravy vrstev. $rows = [layerId => [name, group_name, color, default_visible, show_in_panel, sort_order]]
     * Aktualizují se jen vrstvy patřící dané situaci.
     */
    public static function saveLayers($planId, array $rows) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            UPDATE site_plan_layers
            SET name = ?, group_name = ?, color = ?, default_visible = ?, show_in_panel = ?, sort_order = ?
            WHERE id = ? AND plan_id = ?
        ");
        $pdo->beginTransaction();
        try {
            foreach ($rows as $id => $r) {
                $stmt->execute([$r['name'], $r['group_name'], $r['color'], $r['default_visible'], $r['show_in_panel'], $r['sort_order'], (int)$id, (int)$planId]);
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Smaže vrstvy, které v aktuálním podkladu už nejsou (jen nastavení, výkres se nemění). */
    public static function purgeMissingLayers($planId) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("DELETE FROM site_plan_layers WHERE plan_id = ? AND is_present = 0");
        $stmt->execute([(int)$planId]);
    }

    /**
     * Uloží nový podklad (výsledek SitePlanImporter::import) a sloučí vrstvy.
     * Starý soubor se smaže až po úspěšném zápisu nového i DB.
     */
    public static function applyImport(array $plan, array $import, $originalName) {
        $pdo = Database::getConnection();
        $dir = self::storageDir();
        $planId = (int)$plan['id'];

        $ext = $import['kind'] === 'svg' ? 'svg' : $import['ext'];
        $fileName = 'plan_' . $planId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $content = $import['kind'] === 'svg' ? $import['svg'] : $import['raster'];

        if (@file_put_contents($dir . $fileName, $content, LOCK_EX) === false) {
            throw new RuntimeException('Soubor se nepodařilo uložit na server (zkontrolujte práva zápisu do assets/uploads).');
        }
        if ($import['kind'] === 'svg' && function_exists('gzencode')) {
            // předkomprimovaná kopie => rychlejší načítání výkresu (hlavně na mobilu)
            @file_put_contents($dir . $fileName . '.gz', gzencode($content, 9), LOCK_EX);
        }

        $pdo->beginTransaction();
        try {
            // Rozhodnutí o místnostech: z exportu, jinak ze zvolené vrstvy (doplní se níže)
            $stmt = $pdo->prepare("
                UPDATE site_plans
                SET kind = ?, file_name = ?, file_version = file_version + 1, source_file_name = ?,
                    image_width = ?, image_height = ?, view_full = ?, view_init = ?, rooms_json = ?,
                    is_active = 1
                WHERE id = ?
            ");
            $stmt->execute([
                $import['kind'],
                $fileName,
                mb_substr(basename((string)$originalName), 0, 255),
                $import['width'],
                $import['height'],
                $import['full'] ? json_encode($import['full']) : null,
                $import['init'] ? json_encode($import['init']) : null,
                json_encode($import['rooms'], JSON_UNESCAPED_UNICODE),
                $planId,
            ]);

            // Sloučení vrstev podle původního názvu hladiny
            $existing = [];
            $st = $pdo->prepare("SELECT * FROM site_plan_layers WHERE plan_id = ?");
            $st->execute([$planId]);
            foreach ($st->fetchAll() as $row) {
                $existing[mb_strtolower($row['source_name'])] = $row;
            }

            $pdo->prepare("UPDATE site_plan_layers SET is_present = 0, layer_key = CONCAT('x', id) WHERE plan_id = ?")->execute([$planId]);

            $upd = $pdo->prepare("UPDATE site_plan_layers SET layer_key = ?, element_count = ?, is_present = 1 WHERE id = ?");
            $ins = $pdo->prepare("
                INSERT INTO site_plan_layers
                    (plan_id, layer_key, source_name, name, group_name, color, default_visible, show_in_panel, sort_order, element_count, is_present)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, 1)
            ");
            foreach ($import['layers'] as $l) {
                $k = mb_strtolower($l['source_name']);
                if (isset($existing[$k])) {
                    $upd->execute([$l['layer_key'], $l['element_count'], $existing[$k]['id']]);
                } else {
                    $ins->execute([$planId, $l['layer_key'], $l['source_name'], $l['source_name'], $l['group_name'],
                        $l['color'], $l['default_visible'], $l['sort_order'], $l['element_count']]);
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            @unlink($dir . $fileName);
            @unlink($dir . $fileName . '.gz');
            throw $e;
        }

        // Místnosti ze zvolené vrstvy, pokud je export sám nenese
        if ($import['kind'] === 'svg' && empty($import['rooms']) && !empty($plan['room_layer'])) {
            self::refreshRoomsFromLayer($planId);
        }

        self::deleteFile($plan['file_name'] ?? '');
    }

    /** Pokud situace nemá určenou vrstvu s čísly místností, zkusí ji najít podle názvu. */
    public static function autoDetectRoomLayer($planId) {
        $pdo = Database::getConnection();
        $st = $pdo->prepare("SELECT room_layer FROM site_plans WHERE id = ?");
        $st->execute([(int)$planId]);
        if ($st->fetchColumn()) return;
        foreach (self::getLayers($planId, true) as $l) {
            if (preg_match('/m[ií]stnost|^rooms?$/iu', $l['source_name'])) {
                $pdo->prepare("UPDATE site_plans SET room_layer = ? WHERE id = ?")->execute([$l['source_name'], (int)$planId]);
                return;
            }
        }
    }

    /** Přepočítá místnosti z textů vrstvy nastavené jako "čísla místností". */
    public static function refreshRoomsFromLayer($planId) {
        $pdo = Database::getConnection();
        $st = $pdo->prepare("SELECT p.file_name, p.kind, l.layer_key FROM site_plans p
            JOIN site_plan_layers l ON l.plan_id = p.id AND l.is_present = 1 AND l.source_name = p.room_layer
            WHERE p.id = ?");
        $st->execute([(int)$planId]);
        $row = $st->fetch();
        if (!$row || $row['kind'] !== 'svg') return false;
        $path = self::filePath($row['file_name']);
        if (!$path) return false;
        $rooms = SitePlanImporter::extractRooms(file_get_contents($path), $row['layer_key']);
        self::setRooms($planId, $rooms);
        return count($rooms);
    }

    public static function delete($id) {
        $pdo = Database::getConnection();
        $st = $pdo->prepare("SELECT file_name FROM site_plans WHERE id = ?");
        $st->execute([(int)$id]);
        $file = $st->fetchColumn();
        $pdo->prepare("DELETE FROM site_plans WHERE id = ?")->execute([(int)$id]);
        self::deleteFile((string)$file);
    }

    /** Bezpečné sestavení cesty k uloženému souboru (jen názvy, které generuje aplikace). */
    public static function filePath($fileName) {
        $fileName = (string)$fileName;
        if (!preg_match('/^plan_\d+_[a-f0-9]{16}\.(svg|png|jpg)$/', $fileName)) return null;
        $path = self::storageDir() . $fileName;
        return is_file($path) ? $path : null;
    }

    private static function deleteFile($fileName) {
        $path = self::filePath($fileName);
        if ($path) {
            @unlink($path);
            @unlink($path . '.gz');
        }
    }
}
