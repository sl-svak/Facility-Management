<?php

class FormModel {

    /** Sjednotí zápis čísla: odstraní mezery (i pevné) a desetinnou čárku převede na tečku. Nečíselný text jen očistí. */
    public static function normalizeNumber($value) {
        $clean = preg_replace('/\s+/u', '', (string)$value);
        if ($clean === null) return (string)$value; // neplatné UTF-8, odmítne ho následná kontrola
        $clean = str_replace("\u{2212}", '-', $clean);
        if (!preg_match('/^[+-]?(\d+([.,]\d*)?|[.,]\d+)$/', $clean)) return $clean;
        $clean = rtrim(str_replace(',', '.', ltrim($clean, '+')), '.');
        return preg_replace('/^(-?)\./', '${1}0.', $clean);
    }

    /**
     * Klíč pole pro atribut name="data[...]". Starší šablony mají jako ID pole jeho název a znak "]"
     * (např. "Tlak [bar]") by PHP při čtení formuláře uříznulo, proto se takové ID zakóduje.
     */
    public static function encodeFieldKey($id) {
        $id = (string)$id;
        return strpos($id, ']') === false ? $id : 'hex:' . bin2hex($id);
    }

    // Vrátí odeslanému poli původní ID polí (opak encodeFieldKey)
    public static function decodeFieldKeys($values) {
        $result = [];
        foreach (is_array($values) ? $values : [] as $key => $value) {
            if (preg_match('/^hex:((?:[0-9a-f]{2})+)$/', (string)$key, $m)) {
                $key = hex2bin($m[1]);
            }
            $result[$key] = $value;
        }
        return $result;
    }
    
    // Získá pouze aktivní (nesmazané) šablony pro zakládání nových plánů a revizí
    public static function getAll() {
        $pdo = Database::getConnection();
        return $pdo->query("SELECT * FROM form_templates WHERE is_active = 1 ORDER BY id DESC")->fetchAll();
    }

    // Získá i smazané šablony (užitečné např. pro kompletní výpis v administraci)
    public static function getAllIncludingDeleted() {
        $pdo = Database::getConnection();
        return $pdo->query("SELECT * FROM form_templates ORDER BY id DESC")->fetchAll();
    }

    // Získá šablonu podle ID (včetně deaktivovaných, kvůli historii provedených kontrol)
    public static function getById($id) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM form_templates WHERE id = ?");
        $stmt->execute([(int)$id]);
        return $stmt->fetch();
    }

    public static function create($title, $schemaJson, $estimatedMinutes = 15) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("INSERT INTO form_templates (title, schema_json, estimated_minutes, is_active) VALUES (?, ?, ?, 1)");
        return $stmt->execute([$title, $schemaJson, (int)$estimatedMinutes]);
    }

    public static function update($id, $title, $schemaJson, $estimatedMinutes = 15) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE form_templates SET title = ?, schema_json = ?, estimated_minutes = ? WHERE id = ? AND is_active = 1");
        return $stmt->execute([$title, $schemaJson, (int)$estimatedMinutes, (int)$id]);
    }

    /**
     * Kde všude je šablona použita v plánech údržby (aktivní zařízení).
     * Vrací pole [template_id => [ ['rule_id'=>, 'asset_id'=>, 'asset_name'=>], ... ]].
     * $assetFilter = SQL podmínka na tabulku assets (alias a), např. omezení na úseky uživatele.
     */
    public static function getUsageMap($assetFilter = '1=1') {
        $pdo = Database::getConnection();
        $rows = $pdo->query("
            SELECT r.form_template_id, r.id AS rule_id, a.id AS asset_id, a.name AS asset_name
            FROM asset_form_rules r
            JOIN assets a ON r.asset_id = a.id
            WHERE a.is_active = 1 AND ($assetFilter)
            ORDER BY a.name ASC
        ")->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['form_template_id']][] = $row;
        }
        return $map;
    }

    // SOFT DELETE: Místo fyzického smazání pouze skryjeme šablonu (historické záznamy zůstanou)
    public static function delete($id) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE form_templates SET is_active = 0 WHERE id = ?");
        return $stmt->execute([(int)$id]);
    }
}
