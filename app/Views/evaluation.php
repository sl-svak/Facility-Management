<?php if (!defined('APP_ROOT')) exit;
$p = $report['period'];
$url = function ($mode, $date, $page = 'evaluation') use ($departmentId) {
    return 'index.php?' . htmlspecialchars(http_build_query(array_filter(['page' => $page, 'mode' => $mode, 'date' => $date, 'dept' => $departmentId ?: null])), ENT_QUOTES, 'UTF-8');
};
?>
<div class="card card-primary-top">
    <div class="ev-nav">
        <a class="btn <?= $p['mode'] === 'week' ? '' : 'ev-off' ?>" href="<?= $url('week', null) ?>" <?= $p['mode'] === 'week' ? 'aria-current="true"' : '' ?>>Týden</a>
        <a class="btn <?= $p['mode'] === 'month' ? '' : 'ev-off' ?>" href="<?= $url('month', null) ?>" <?= $p['mode'] === 'month' ? 'aria-current="true"' : '' ?>>Měsíc</a>
        <span class="ev-gap"></span>
        <a class="btn ev-off" href="<?= $url($p['mode'], $p['prevDate']) ?>">← Předchozí</a>
        <?php if ($p['nextDate']): ?><a class="btn ev-off" href="<?= $url($p['mode'], $p['nextDate']) ?>">Následující →</a><?php endif; ?>
        <a class="btn" href="<?= $url($p['mode'], $p['date'], 'evaluation_pdf') ?>" target="_blank"><span class="material-symbols-outlined icon-inline">picture_as_pdf</span> PDF</a>
    </div>
    <form method="GET" action="index.php" class="form-row mt-15">
        <input type="hidden" name="page" value="evaluation">
        <input type="hidden" name="mode" value="<?= $p['mode'] ?>">
        <div class="form-field">
            <label class="form-label" for="ev_date">Období obsahující den</label>
            <input type="date" id="ev_date" name="date" class="form-control" value="<?= $p['date'] ?>" max="<?= date('Y-m-d', $p['today']) ?>">
        </div>
        <?php if ($departments): ?>
        <div class="form-field">
            <label class="form-label" for="ev_dept">Úsek</label>
            <select id="ev_dept" name="dept" class="form-control">
                <option value="0">Všechny moje úseky</option>
                <?php foreach ($departments as $id => $name): ?>
                    <option value="<?= (int)$id ?>" <?= $departmentId === (int)$id ? 'selected' : '' ?>><?= htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <button type="submit" class="btn">Zobrazit</button>
    </form>
</div>

<?php $forPdf = false; require APP_ROOT . '/app/Views/evaluation_report.php'; ?>
