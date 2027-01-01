<?php
class EvaluationController {

    public static function index() {
        self::ensureEnabled();
        self::show(self::load());
    }

    /** Potvrdí vyhodnocení ukončeného období a uloží jeho výsledek i se závěrem. */
    public static function confirm() {
        self::ensureEnabled();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: index.php?page=evaluation');
            exit;
        }
        $data = self::load($_POST);
        $period = $data['report']['period'];
        $note = is_string($_POST['note'] ?? '') ? trim($_POST['note'] ?? '') : '';
        if (!mb_check_encoding($note, 'UTF-8')) $note = '';

        $error = '';
        if (($_POST['date'] ?? '') !== $period['date'] || !$period['finished']) {
            $error = 'Potvrdit jde jen ukončené období.';
        } elseif (!$data['scope']) {
            $error = 'Nemáte přiřazená žádná zařízení, není co potvrdit.';
        } elseif (mb_strlen($note) > EvaluationReviewModel::MAX_NOTE) {
            $error = 'Závěr je příliš dlouhý, zkraťte ho na ' . EvaluationReviewModel::MAX_NOTE . ' znaků.';
        } elseif ($note === '' && self::needsNote($data['report'])) {
            $error = 'Vyhodnocení obsahuje zjištění označená „Řešit“. Napište, co se s nimi udělá.';
        }
        if ($error !== '') {
            http_response_code(422);
            self::show($data + ['error' => $error, 'note' => $note]);
            return;
        }

        $name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
        $user = UserModel::getById($_SESSION['user_id']);
        if ($user) $name = trim($user['first_name'] . ' ' . $user['last_name']) ?: $user['username'];
        $saved = EvaluationReviewModel::create($period, $data['scope'], EvaluationReviewModel::scopeLabel($data['scope']), $note, $data['report'], $_SESSION['user_id'], $name);
        $review = EvaluationReviewModel::findForScope($period, $data['scope']);
        header('Location: index.php?page=evaluation&review=' . (int)$review['id'] . ($saved ? '&saved=1' : '&already=1'));
        exit;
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
            .ev-review { border: 1px solid #1e7e45; padding: 6px 8px; margin: 6px 0; }
        </style>' . ob_get_clean();

        PdfGenerator::outputHtml($html, 'Vyhodnoceni_' . ($period['mode'] === 'month' ? date('Y_m', $period['from']) : date('o', $period['from']) . '_tyden_' . date('W', $period['from'])) . '.pdf', [
            'title' => 'Vyhodnocení kontrol – ' . $period['label'],
        ]);
    }

    private static function show(array $data) {
        $period = $data['report']['period'];
        renderView('evaluation', $data + [
            'pageTitle' => 'Vyhodnocení kontrol',
            'error' => '',
            'note' => '',
            'needsNote' => self::needsNote($data['report']),
            'confirmed' => $data['review'] ? null : EvaluationReviewModel::findForScope($period, $data['scope']),
            'previous' => EvaluationReviewModel::getPrevious($period),
            'recent' => EvaluationReviewModel::getRecent(),
        ]);
    }

    private static function needsNote(array $report) {
        return in_array(3, array_column($report['focus'], 'level'), true);
    }

    // Období, úsek a výsledek podle adresy; úsek smí být jen z těch, ke kterým má uživatel přístup
    private static function load(?array $input = null) {
        $input = $input ?? $_GET;
        $filter = Auth::getDepartmentSqlFilter('a');
        $departments = Database::getConnection()->query("
            SELECT DISTINCT d.id, d.name FROM departments d JOIN assets a ON a.department_id = d.id
            WHERE a.is_active = 1 AND ($filter) ORDER BY d.name
        ")->fetchAll(PDO::FETCH_KEY_PAIR);

        // Uložené (potvrzené) vyhodnocení se ukazuje přesně tak, jak bylo potvrzeno
        if (!empty($input['review']) && is_scalar($input['review'])) {
            $review = EvaluationReviewModel::getById($input['review']);
            if (!$review) {
                http_response_code(404);
                die('Vyhodnocení neexistuje nebo k němu nemáte přístup.');
            }
            return ['report' => $review['report'], 'review' => $review, 'scope' => [], 'scopeLabel' => $review['scope_label'], 'departments' => $departments, 'departmentId' => isset($departments[$review['scope']]) ? (int)$review['scope'] : 0];
        }

        $departmentId = is_scalar($input['dept'] ?? 0) ? (int)($input['dept'] ?? 0) : 0;
        if (!isset($departments[$departmentId])) $departmentId = 0;
        if ($departmentId) $filter = "($filter) AND a.department_id = $departmentId";

        $shift = max(0, min(23, (int)SettingModel::get('shift_start_hour', 0)));
        $period = EvaluationModel::period($input['mode'] ?? 'week', $input['date'] ?? null, $shift);
        return [
            'report' => EvaluationModel::build($period, $filter, SettingModel::isModuleEnabled('module_tickets')),
            'review' => null,
            'scope' => EvaluationReviewModel::scopeFor($filter),
            'scopeLabel' => $departmentId ? $departments[$departmentId] : '',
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
