<?php
class PlanController {
    
    public static function index() {
        $deptFilter = Auth::getDepartmentSqlFilter('a');
        $assets = PlanModel::getAssets($deptFilter);
        $templates = FormModel::getAll();
        $rules = PlanModel::getAll($deptFilter);
        
        $pdo = Database::getConnection();
        $stmt = $pdo->query("
            SELECT l.*, u.first_name, u.last_name, a.name as asset_name, t.title as template_name
            FROM plan_changes_log l
            LEFT JOIN users u ON l.user_id = u.id
            JOIN asset_form_rules r ON l.rule_id = r.id
            JOIN assets a ON r.asset_id = a.id
            JOIN form_templates t ON r.form_template_id = t.id
            WHERE a.is_active = 1 AND t.is_active = 1 AND ($deptFilter)
            ORDER BY l.created_at DESC
        ");
        $history = $stmt->fetchAll();
        
        renderView('plans', [
            'pageTitle' => 'Plánování údržby',
            'assets' => $assets,
            'templates' => $templates,
            'rules' => $rules,
            'history' => $history
        ]);
    }

    // Založí plán pro jedno nebo více zařízení najednou
    public static function create() {
        $result = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $asset_ids = array_unique(array_filter(array_map('intval', array_filter((array)($_POST['asset_ids'] ?? []), 'is_scalar'))));
            $form_template_id = (int)($_POST['form_template_id'] ?? 0);
            $period_days = (int)($_POST['period_days'] ?? 0);
            $warning_days = (int)($_POST['warning_days'] ?? 0);

            // BEZPEČNOSTNÍ OPRAVA (IDOR): Nelze naplánovat kontrolu na cizí nebo smazané zařízení
            $allowed = array_map('intval', array_column(PlanModel::getAssets(Auth::getDepartmentSqlFilter('a')), 'id'));
            if (array_diff($asset_ids, $allowed)) {
                http_response_code(403);
                die("Bezpečnostní chyba: K některému z vybraných zařízení nemáte oprávnění, nebo už neexistuje.");
            }

            $templateIds = array_map('intval', array_column(FormModel::getAll(), 'id'));
            if ($asset_ids && in_array($form_template_id, $templateIds, true) && $period_days > 0 && $warning_days > 0) {
                try {
                    $created = PlanModel::createForAssets($asset_ids, $form_template_id, $period_days, $warning_days);
                } catch (Throwable $e) {
                    error_log("Hromadné založení plánů selhalo: " . $e->getMessage());
                    http_response_code(500);
                    die("Chyba při ukládání plánů, žádný nebyl vytvořen. Zkuste to prosím znovu.");
                }
                $result = '&created=' . $created . '&skipped=' . (count($asset_ids) - $created);
            } else {
                $result = '&error=1';
            }
        }
        header('Location: index.php?page=plans' . $result);
        exit;
    }
    
    public static function update() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $id = (int)$_POST['id'];
            $new_period = (int)$_POST['period_days'];
            $new_warning = (int)$_POST['warning_days'];
            $reason = trim($_POST['reason']);
            $user_id = $_SESSION['user_id'] ?? null;

            $pdo = Database::getConnection();
            
            // BEZPEČNOSTNÍ OPRAVA: Vyzvedneme i asset_id pro kontrolu oprávnění
            $stmt = $pdo->prepare("SELECT asset_id, period_days FROM asset_form_rules WHERE id = ?");
            $stmt->execute([$id]);
            $old = $stmt->fetch();

            if ($old && !empty($reason)) {
                if (!Auth::canAccessAsset($old['asset_id'])) {
                    http_response_code(403);
                    die("Bezpečnostní chyba: Nemáte oprávnění k tomuto zařízení.");
                }

                $old_period = $old['period_days'];
                
                try {
                    $pdo->beginTransaction();
                    
                    $upd = $pdo->prepare("UPDATE asset_form_rules SET period_days = ?, warning_days = ? WHERE id = ?");
                    $upd->execute([$new_period, $new_warning, $id]);
                    
                    $log = $pdo->prepare("INSERT INTO plan_changes_log (rule_id, user_id, old_period, new_period, reason) VALUES (?, ?, ?, ?, ?)");
                    $log->execute([$id, $user_id, $old_period, $new_period, $reason]);
                    
                    $pdo->commit();
                } catch (Exception $e) {
                    $pdo->rollBack();
                    error_log("Transakce úpravy plánu selhala: " . $e->getMessage());
                    die("Chyba při ukládání plánu. Zkuste to prosím znovu.");
                }
            }
        }
        header('Location: index.php?page=plans');
        exit;
    }

    public static function delete() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id'])) {
            $id = (int)$_POST['id'];
            
            // BEZPEČNOSTNÍ OPRAVA (IDOR): Manažer nesmí smazat plán cizího zařízení
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT asset_id FROM asset_form_rules WHERE id = ?");
            $stmt->execute([$id]);
            $asset_id = $stmt->fetchColumn();

            if ($asset_id && !Auth::canAccessAsset($asset_id)) {
                http_response_code(403);
                die("Bezpečnostní chyba: Nemáte oprávnění k tomuto zařízení.");
            }

            PlanModel::delete($id);
        }
        header('Location: index.php?page=plans');
        exit;
    }
}
