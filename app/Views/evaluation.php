<?php if (!defined('APP_ROOT')) exit;
$p = $report['period'];
$h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
$periodName = function ($x) { return EvaluationModel::periodLabel($x['period_mode'], strtotime($x['period_from'])); };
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
        <a class="btn" href="<?= $review ? 'index.php?page=evaluation_pdf&amp;review=' . (int)$review['id'] : $url($p['mode'], $p['date'], 'evaluation_pdf') ?>" target="_blank"><span class="material-symbols-outlined icon-inline">picture_as_pdf</span> PDF</a>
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

<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= $h($error) ?></div><?php endif; ?>
<?php if (!empty($_GET['saved'])): ?><div class="alert alert-success" role="status">Vyhodnocení je potvrzené a uložené.</div><?php endif; ?>
<?php if (!empty($_GET['already'])): ?><div class="alert alert-danger" role="alert">Toto období už bylo potvrzeno dříve, nový závěr se neuložil.</div><?php endif; ?>
<?php if ($review): ?>
    <p class="text-muted">Prohlížíte uložené vyhodnocení, čísla odpovídají dni potvrzení. <a href="<?= $url($p['mode'], $p['date']) ?>">Zobrazit současný stav</a></p>
<?php elseif ($confirmed): ?>
    <div class="ev-review"><strong>Potvrzeno</strong> <?= date('j. n. Y H:i', strtotime($confirmed['created_at'])) ?>, <?= $h($confirmed['reviewer_name']) ?>.
        <a href="index.php?page=evaluation&amp;review=<?= (int)$confirmed['id'] ?>">Zobrazit uložené vyhodnocení a závěr</a></div>
<?php endif; ?>
<?php foreach ($previous as $x): ?>
    <div class="ev-focus"><strong>Závěr z minulého období (<?= $h($periodName($x)) ?>, <?= $h($x['reviewer_name']) ?>)</strong><br><?= nl2br($h($x['note'])) ?></div>
<?php endforeach; ?>

<?php $forPdf = false; require APP_ROOT . '/app/Views/evaluation_report.php'; ?>

<?php if (!$review && !$confirmed && $p['finished'] && $scope): ?>
<div class="card card-accent-info" id="potvrzeni">
    <h3 class="card-title">Potvrdit vyhodnocení: <?= $h($p['label']) ?></h3>
    <p class="card-intro">Potvrzením se uloží dnešní výsledek i se závěrem a vaším jménem. Později ho už nejde změnit ani smazat. Platí pro: <?= $h($scopeLabel !== '' ? $scopeLabel : 'všechny vaše úseky') ?>.</p>
    <form method="POST" action="index.php?page=evaluation_confirm" class="form-stack">
        <?= Security::csrfField() ?>
        <input type="hidden" name="mode" value="<?= $p['mode'] ?>">
        <input type="hidden" name="date" value="<?= $p['date'] ?>">
        <input type="hidden" name="dept" value="<?= (int)$departmentId ?>">
        <div class="form-field">
            <label class="form-label" for="ev_note">Závěr a co se má udělat<?= $needsNote ? ' *' : '' ?></label>
            <textarea id="ev_note" name="note" class="form-control" rows="4" maxlength="<?= EvaluationReviewModel::MAX_NOTE ?>" <?= $needsNote ? 'required' : '' ?> placeholder="Například: objednat nové čerpadlo, zkontrolovat ložisko do pátku"><?= $h($note) ?></textarea>
            <?php if ($needsNote): ?><span class="form-hint">Povinné, protože některá zjištění jsou označená „Řešit“.</span><?php endif; ?>
        </div>
        <button type="submit" class="btn">Potvrdit vyhodnocení</button>
    </form>
</div>
<?php endif; ?>

<?php if ($recent): ?>
<div class="card">
    <h3 class="card-title">Potvrzená vyhodnocení</h3>
    <div class="table-responsive"><table class="table ev-table">
        <thead><tr><th>Období</th><th>Úseky</th><th>Potvrdil</th><th>Závěr</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($recent as $x): ?>
            <tr>
                <td><?= $h($periodName($x)) ?></td>
                <td><?= $h($x['scope_label']) ?></td>
                <td><?= $h($x['reviewer_name']) ?><br><span class="text-muted"><?= date('j. n. Y', strtotime($x['created_at'])) ?></span></td>
                <td><?= $h(mb_strimwidth($x['note'], 0, 200, '…')) ?></td>
                <td><a href="index.php?page=evaluation&amp;review=<?= (int)$x['id'] ?>">Zobrazit</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>
