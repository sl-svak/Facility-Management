<?php
class EvaluationController {

    public static function index() {
        self::ensureEnabled();
        $data = self::load();
        renderView('evaluation', ['pageTitle' => 'Vyhodnocení kontrol'] + $data);
    }

    public static function pdf() {
        self::ensureEnabled();
        $data = self::load();
        $period = $data['report']['period'];
        $forPdf = true;
        extract($data, EXTR_SKIP);
        ob_start();
        require APP_ROOT . '/app/Views/evaluation_report.php';
        $html = '<style>
            body { font-family: dejavusans, sans-serif; font-size: 8.5pt; color: #222; }
            h1 { font-size: 15pt; margin: 0 0 4px 0; }
            h3 { font-size: 11.5pt; margin: 14px 0 5px 0; color: #1f2d3d; }
            p { margin: 3px 0 6px 0; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
            th, td { border: 1px solid #999; padding: 4px; text-align: left; vertical-align: top; }
            th { background-color: #eef1f3; }
            .text-muted, .card-intro { color: #555; }
            .ev-bad { color: #b03a2e; font-weight: bold; }
            .ev-warn { color: #9a5b00; font-weight: bold; }
        </style>' . ob_get_clean();

        PdfGenerator::outputHtml($html, 'Vyhodnoceni_' . ($period['mode'] === 'month' ? date('Y_m', $period['from']) : date('o', $period['from']) . '_tyden_' . date('W', $period['from'])) . '.pdf', [
            'title' => 'Vyhodnocení kontrol – ' . $period['label'],
        ]);
    }

    // Období, úsek a výsledek podle adresy; úsek smí být jen z těch, ke kterým má uživatel přístup
    private static function load() {
        $filter = Auth::getDepartmentSqlFilter('a');
        $departments = Database::getConnection()->query("
            SELECT DISTINCT d.id, d.name FROM departments d JOIN assets a ON a.department_id = d.id
            WHERE a.is_active = 1 AND ($filter) ORDER BY d.name
        ")->fetchAll(PDO::FETCH_KEY_PAIR);

        $departmentId = is_scalar($_GET['dept'] ?? 0) ? (int)($_GET['dept'] ?? 0) : 0;
        if (!isset($departments[$departmentId])) $departmentId = 0;
        if ($departmentId) $filter = "($filter) AND a.department_id = $departmentId";

        $shift = max(0, min(23, (int)SettingModel::get('shift_start_hour', 0)));
        $period = EvaluationModel::period($_GET['mode'] ?? 'week', $_GET['date'] ?? null, $shift);
        return [
            'report' => EvaluationModel::build($period, $filter, SettingModel::isModuleEnabled('module_tickets')),
            'departments' => $departments,
            'departmentId' => $departmentId,
        ];
    }

    private static function ensureEnabled() {
        if (!SettingModel::isModuleEnabled('module_inspections')) {
            renderView('module_disabled', [
                'pageTitle' => 'Modul vypnut',
                'moduleTitle' => 'Kontroly a plány údržby',
                'settingKey' => 'module_inspections'
            ]);
            exit;
        }
    }
}
