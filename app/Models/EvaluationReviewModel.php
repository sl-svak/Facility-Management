<?php

/**
 * Potvrzená vyhodnocení. Při potvrzení se uloží celý výsledek, takže ho pozdější změny záznamů,
 * šablon ani plánů nezmění. Uložené vyhodnocení se neupravuje ani nemaže.
 *
 * Rozsah (scope) = seřazená ID úseků, kterých se vyhodnocení týká; 0 = zařízení bez úseku.
 */
class EvaluationReviewModel {
    const MAX_NOTE = 4000;

    const TABLE_SQL = "CREATE TABLE IF NOT EXISTS evaluation_reviews (
        id INT AUTO_INCREMENT PRIMARY KEY,
        period_mode VARCHAR(10) NOT NULL,
        period_from DATE NOT NULL,
        scope TEXT NOT NULL,
        scope_hash CHAR(32) NOT NULL,
        scope_label TEXT NOT NULL,
        note TEXT NOT NULL,
        report_json MEDIUMTEXT NOT NULL,
        reviewer_id INT NULL,
        reviewer_name VARCHAR(200) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_evaluation_review (period_mode, period_from, scope_hash),
        FOREIGN KEY (reviewer_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    const LIST_COLUMNS = 'id, period_mode, period_from, scope, scope_hash, scope_label, note, reviewer_name, created_at';

    // Tabulka vznikne sama při prvním použití, po nahrání nové verze není potřeba zásah do databáze
    private static function run($sql, array $params = []) {
        $pdo = Database::getConnection();
        for ($attempt = 0; ; $attempt++) {
            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                return $stmt;
            } catch (PDOException $e) {
                if ($attempt > 0 || $e->getCode() !== '42S02') throw $e;
                $pdo->exec(self::TABLE_SQL);
            }
        }
    }

    /** ID úseků, jejichž zařízení odpovídají filtru (0 = bez úseku). */
    public static function scopeFor($assetFilter) {
        $ids = Database::getConnection()->query("SELECT DISTINCT COALESCE(a.department_id, 0) FROM assets a WHERE a.is_active = 1 AND ($assetFilter)")->fetchAll(PDO::FETCH_COLUMN);
        $ids = array_map('intval', $ids);
        sort($ids);
        return $ids;
    }

    /** Uloží potvrzení. Vrací false, když už stejné období a rozsah někdo potvrdil. */
    public static function create(array $period, array $scope, $scopeLabel, $note, array $report, $userId, $userName) {
        $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        try {
            self::run("INSERT INTO evaluation_reviews (period_mode, period_from, scope, scope_hash, scope_label, note, report_json, reviewer_id, reviewer_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$period['mode'], $period['date'], implode(',', $scope), self::hash($scope), $scopeLabel, $note, $json, $userId, mb_substr($userName, 0, 200)]);
            return true;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) == 1062) return false;
            throw $e;
        }
    }

    private static function hash(array $scope) {
        return md5(implode(',', $scope));
    }

    // Uživatel smí vidět jen vyhodnocení, které celé patří do jeho úseků
    private static function isVisible(array $review) {
        if (Auth::isAdmin()) return true;
        static $own = null;
        if ($own === null) $own = array_map('intval', UserModel::getById($_SESSION['user_id'] ?? 0)['departments'] ?? []);
        return $own && !array_diff(self::scopeIds($review), array_merge($own, [0]));
    }

    private static function scopeIds(array $review) {
        return $review['scope'] === '' ? [] : array_map('intval', explode(',', $review['scope']));
    }

    /** Uložené vyhodnocení včetně výsledku, nebo null (neexistuje či k němu uživatel nemá přístup). */
    public static function getById($id) {
        $review = self::run("SELECT * FROM evaluation_reviews WHERE id = ?", [(int)$id])->fetch();
        if (!$review || !self::isVisible($review)) return null;
        $review['report'] = json_decode($review['report_json'], true);
        unset($review['report_json']);
        return is_array($review['report']) ? $review : null;
    }

    public static function findForScope(array $period, array $scope) {
        $review = self::run("SELECT " . self::LIST_COLUMNS . " FROM evaluation_reviews WHERE period_mode = ? AND period_from = ? AND scope_hash = ?", [$period['mode'], $period['date'], self::hash($scope)])->fetch();
        return $review ?: null;
    }

    /** Poslední potvrzená vyhodnocení, která uživatel smí vidět. */
    public static function getRecent($limit = 20) {
        $rows = self::run("SELECT " . self::LIST_COLUMNS . " FROM evaluation_reviews ORDER BY period_from DESC, id DESC LIMIT 300")->fetchAll();
        return array_slice(array_values(array_filter($rows, [self::class, 'isVisible'])), 0, $limit);
    }

    /** Závěry z předchozího období, ať se ví, co se mělo mezitím udělat. */
    public static function getPrevious(array $period) {
        $rows = self::run("SELECT " . self::LIST_COLUMNS . " FROM evaluation_reviews WHERE period_mode = ? AND period_from = ? AND note <> '' ORDER BY id", [$period['mode'], $period['prevDate']])->fetchAll();
        return array_values(array_filter($rows, [self::class, 'isVisible']));
    }

    /**
     * Poslední ukončený týden a měsíc, pokud je pro některý úsek uživatele ještě nikdo nepotvrdil.
     * Období bez jediné kontroly i bez plánu se nepřipomíná.
     */
    public static function getPending($assetFilter, $shiftHour) {
        $scope = self::scopeFor($assetFilter);
        if (!$scope) return [];
        $pdo = Database::getConnection();
        $pending = [];
        foreach (['week', 'month'] as $mode) {
            $period = EvaluationModel::period($mode, null, $shiftHour);
            $covered = [];
            foreach (self::run("SELECT scope FROM evaluation_reviews WHERE period_mode = ? AND period_from = ?", [$mode, $period['date']])->fetchAll() as $row) {
                $covered = array_merge($covered, self::scopeIds($row));
            }
            $missing = array_values(array_diff($scope, $covered));
            if (!$missing) continue;

            [$from, $to] = EvaluationModel::sqlBounds($period);
            $in = implode(',', $missing);
            $condition = "a.is_active = 1 AND ($assetFilter) AND COALESCE(a.department_id, 0) IN ($in)";
            $stmt = $pdo->prepare("SELECT EXISTS(SELECT 1 FROM inspections i JOIN assets a ON a.id = i.asset_id WHERE i.created_at >= ? AND i.created_at < ? AND $condition)
                OR EXISTS(SELECT 1 FROM asset_form_rules r JOIN assets a ON a.id = r.asset_id WHERE r.created_at < ? AND $condition)");
            $stmt->execute([$from, $to, $to]);
            if (!$stmt->fetchColumn()) continue;

            $partial = count($missing) < count($scope);
            $pending[] = [
                'mode' => $mode, 'label' => $period['label'], 'range' => $period['range'], 'date' => $period['date'],
                'departmentId' => $partial && count($missing) === 1 ? $missing[0] : 0,
                'missing' => $partial ? self::scopeLabel($missing) : '',
            ];
        }
        return $pending;
    }

    public static function scopeLabel(array $scope) {
        $names = Database::getConnection()->query("SELECT id, name FROM departments ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
        $label = array_values(array_intersect_key($names, array_flip($scope)));
        if (in_array(0, $scope, true)) $label[] = 'zařízení bez úseku';
        return implode(', ', $label);
    }
}
