<?php
class PlanModel {
    
    // Načte všechna aktivní pravidla pro údržbu včetně názvů zařízení a šablon
    // $deptFilter: SQL podmínka z Auth::getDepartmentSqlFilter('a') (omezení na úseky uživatele)
    public static function getAll($deptFilter = '1=1') {
        $pdo = Database::getConnection();
        $sql = "
            SELECT r.id, r.asset_id, r.form_template_id, a.name as asset_name, t.title as template_name, r.period_days, r.warning_days 
            FROM asset_form_rules r
            JOIN assets a ON r.asset_id = a.id
            JOIN form_templates t ON r.form_template_id = t.id
            WHERE a.is_active = 1 AND t.is_active = 1 AND ($deptFilter)
            ORDER BY a.name ASC
        ";
        return $pdo->query($sql)->fetchAll();
    }

    // Aktivní zařízení, kterým smí uživatel plánovat údržbu, seřazená podle úseku a názvu
    // $deptFilter: SQL podmínka z Auth::getDepartmentSqlFilter('a')
    public static function getAssets($deptFilter = '1=0') {
        $pdo = Database::getConnection();
        return $pdo->query("
            SELECT a.id, a.name, d.name AS department_name
            FROM assets a
            LEFT JOIN departments d ON a.department_id = d.id
            WHERE a.is_active = 1 AND ($deptFilter)
            ORDER BY d.name IS NULL, d.name, a.name, a.id
        ")->fetchAll();
    }

    // Přiřadí šablonu více zařízením najednou. Zařízení, která plán s touto šablonou už mají,
    // se přeskočí (jejich lhůta se nemění). Vrací počet nově vytvořených plánů.
    public static function createForAssets(array $assetIds, $form_template_id, $period_days, $warning_days) {
        $pdo = Database::getConnection();
        $exists = $pdo->prepare("SELECT 1 FROM asset_form_rules WHERE asset_id = ? AND form_template_id = ? LIMIT 1");
        $insert = $pdo->prepare("INSERT INTO asset_form_rules (asset_id, form_template_id, period_days, warning_days) VALUES (?, ?, ?, ?)");
        $created = 0;
        $pdo->beginTransaction();
        try {
            foreach ($assetIds as $assetId) {
                $exists->execute([$assetId, $form_template_id]);
                $hasPlan = $exists->fetchColumn();
                $exists->closeCursor();
                if ($hasPlan) continue;
                $insert->execute([$assetId, $form_template_id, $period_days, $warning_days]);
                $created++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $created;
    }

    // Trvale smaže plán údržby
    public static function delete($id) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("DELETE FROM asset_form_rules WHERE id = ?");
        return $stmt->execute([$id]);
    }
}
