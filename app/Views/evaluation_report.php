<?php if (!defined('APP_ROOT')) exit;
// Společný obsah stránky Vyhodnocení i jejího PDF ($forPdf). Data připravuje EvaluationModel::build().
$p = $report['period'];
$h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
$num = function ($v, $d = 2) { return EvaluationModel::number($v, $d); };
$dur = function ($v) { return EvaluationModel::duration($v); };
$date = function ($ts) { return $ts ? date('j. n. Y', $ts) : '–'; };
$pct = function ($part, $all) { return $all ? round(100 * $part / $all) . ' %' : '–'; };
$ratio = function ($v) { return $v === null ? '–' : round($v * 100) . ' %'; };
$open = function ($title, $intro = '') use ($forPdf) {
    echo ($forPdf ? '' : '<div class="card">') . '<h3 class="card-title">' . $title . '</h3>' . ($intro !== '' ? '<p class="card-intro">' . $intro . '</p>' : '');
};
$close = function () use ($forPdf) { if (!$forPdf) echo '</div>'; };
// Buňky předávají už ošetřené HTML
$table = function (array $head, array $rows, $limit = 50) use ($forPdf) {
    $total = count($rows);
    $rows = array_slice($rows, 0, $limit);
    echo '<div class="table-responsive"><table class="table ev-table"><thead><tr><th>' . implode('</th><th>', $head) . '</th></tr></thead><tbody>';
    foreach ($rows as $row) echo '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
    echo '</tbody></table></div>';
    if ($total > count($rows)) echo '<p class="text-muted">Zobrazeno prvních ' . count($rows) . ' z ' . $total . '.</p>';
};
$mark = function ($text, $class) { return $class ? '<span class="' . $class . '">' . $text . '</span>' : $text; };
$now = $report['now'];
$prev = $report['prev'];
$planAll = function ($x) { return $x['ontime'] + $x['late'] + $x['missed']; };
$planDone = function ($x) { return $x['ontime'] + $x['late']; };
$tickets = $report['tickets'];
$weekdays = [1 => 'po', 'út', 'st', 'čt', 'pá', 'so', 'ne'];
?>
<?php if ($forPdf): ?><h1>Vyhodnocení kontrol – <?= $h($p['label']) ?></h1><?php endif; ?>
<?php if ($review): ?>
<div class="ev-review"><strong>Potvrzeno</strong> <?= date('j. n. Y H:i', strtotime($review['created_at'])) ?>, <?= $h($review['reviewer_name']) ?><br>
<strong>Závěr:</strong> <?= $review['note'] !== '' ? nl2br($h($review['note'])) : 'bez poznámky' ?></div>
<?php endif; ?>
<?php $open($forPdf ? 'Souhrn' : 'Vyhodnocení: ' . $h($p['label']), $h($p['range']) . ($scopeLabel !== '' ? ', úsek: ' . $h($scopeLabel) : '') . '. ' . ($p['finished'] ? '' : '<strong>Období ještě neskončilo, čísla nejsou konečná.</strong>')); ?>
<?php
$summary = [
    ['Provedené kontroly', $now['checks'], $prev['checks']],
    ['Kontroly se závadou', $now['ko'] . ' (' . $pct($now['ko'], $now['checks']) . ')', $prev['ko'] . ' (' . $pct($prev['ko'], $prev['checks']) . ')'],
    ['Záznamy o odstávce', $now['stopped'], $prev['stopped']],
    ['Splněno z plánu', $planDone($report['planNow']) . ' z ' . $planAll($report['planNow']) . ' (' . $pct($planDone($report['planNow']), $planAll($report['planNow'])) . ')', $planDone($report['planPrev']) . ' z ' . $planAll($report['planPrev']) . ' (' . $pct($planDone($report['planPrev']), $planAll($report['planPrev'])) . ')'],
    ['Čas strávený kontrolami', $dur($now['seconds']), $dur($prev['seconds'])],
];
if ($tickets !== null) {
    $summary[] = ['Nově založené závady', $tickets['new'], $tickets['newPrev']];
    $summary[] = ['Vyřešené závady', $tickets['closed'], $tickets['closedPrev']];
    $summary[] = ['Průměrná doba do vyřešení', $tickets['hours'] === null ? '–' : $dur($tickets['hours'] * 3600), $tickets['hoursPrev'] === null ? '–' : $dur($tickets['hoursPrev'] * 3600)];
    $summary[] = ['Otevřené úkoly na konci období', $tickets['open'], ''];
}
$table(['Ukazatel', 'Toto období', 'Předchozí období'], $summary);
$close();

$open('Na co se zaměřit');
if (!$report['focus']) {
    echo '<p class="empty-note">' . ($now['checks'] ? 'V tomto období nic nevybočuje.' : 'V tomto období nejsou žádné kontroly.') . '</p>';
} elseif ($forPdf) {
    $table(['Důležitost', 'Zařízení', 'Zjištění'], array_map(function ($f) use ($h, $mark) {
        return [$mark([1 => 'Ke zvážení', 2 => 'Prověřit', 3 => 'Řešit'][$f['level']], [1 => '', 2 => 'ev-warn', 3 => 'ev-bad'][$f['level']]), $h($f['asset']), $h($f['text'])];
    }, $report['focus']), 40);
} else {
    foreach (array_slice($report['focus'], 0, 40) as $i => $f) {
        if ($i === 12) echo '<details><summary class="ev-more">Zobrazit další (' . (min(40, count($report['focus'])) - 12) . ')</summary>';
        echo '<div class="ev-focus ev-l' . $f['level'] . '"><strong>' . [1 => 'Ke zvážení', 2 => 'Prověřit', 3 => 'Řešit'][$f['level']] . ' · ' . $h($f['asset']) . '</strong><br>' . $h($f['text']) . '</div>';
    }
    if (count($report['focus']) > 12) echo '</details>';
    if (count($report['focus']) > 40) echo '<p class="text-muted">Zobrazeno prvních 40 z ' . count($report['focus']) . ', zbytek je v tabulkách níže.</p>';
}
$close();

if ($report['assets']) {
    $open('Přehled zařízení', 'Nahoře jsou zařízení s nejvíce závadami a vynechanými kontrolami. Pracnost 100 % znamená obvyklou délku kontroly za předchozích ' . EvaluationModel::BASELINE_DAYS . ' dní.');
    $table(['Zařízení', 'Kontrol', 'Se závadou', 'Odstávka', 'Vynecháno', 'Pozdě', 'Otevřené úkoly', 'Čas celkem', 'Pracnost'], array_map(function ($a) use ($h, $mark, $dur, $ratio, $tickets) {
        return [$h($a['name']), $a['checks'], $mark($a['ko'], $a['ko'] ? 'ev-bad' : ''), $a['stopped'], $mark($a['missed'], $a['missed'] ? 'ev-bad' : ''), $a['late'], $tickets === null ? '–' : $a['tickets'], $dur($a['seconds']), $mark($ratio($a['ratio']), $a['ratio'] >= 1.5 ? 'ev-warn' : '')];
    }, $report['assets']), 100);
    $close();
}

if ($report['plans']) {
    $open('Plnění plánu', 'Počítá se podle dnešních lhůt plánu. Odstávky se poznají jen ze záznamů kontrol, u starších období proto může jít o odhad.');
    $table(['Zařízení', 'Formulář', 'Lhůta', 'Včas', 'Pozdě', 'Vynecháno', 'Odstávka', 'Ještě zbývá', 'Poslední kontrola'], array_map(function ($x) use ($h, $mark, $date, $weekdays) {
        $days = array_map(function ($d) use ($weekdays) { return $weekdays[(int)date('N', $d)] . ' ' . date('j. n.', $d); }, array_slice($x['missedDays'], 0, 5));
        return [$h($x['asset']), $h($x['template']), $x['period'] . ' d', $x['ontime'], $x['late'] ? $x['late'] . ' (nejvíc o ' . $x['maxLate'] . ' d)' : 0,
            $x['missed'] ? $mark($x['missed'], 'ev-bad') . '<br><span class="text-muted">' . implode(', ', $days) . ($x['missed'] > 5 ? '…' : '') . '</span>' : 0, $x['excused'], $x['pending'], $date($x['last'])];
    }, $report['plans']), 100);
    if ($report['noPlan']) echo '<p class="text-muted">Zařízení bez plánu kontrol (' . count($report['noPlan']) . '): ' . $h(implode(', ', array_slice($report['noPlan'], 0, 20))) . (count($report['noPlan']) > 20 ? '…' : '') . '</p>';
    $close();
}

if ($report['durations']) {
    $open('Délka kontrol', 'Porovnává se střední délka v období s obvyklou délkou za předchozích ' . EvaluationModel::BASELINE_DAYS . ' dní (potřeba jsou aspoň ' . EvaluationModel::MIN_BASELINE . ' starší kontroly). Čas běží od otevření formuláře po odeslání.');
    $table(['Zařízení', 'Formulář', 'Kontrol', 'Obvykle', 'Nyní', 'Pracnost', 'Nejkratší – nejdelší', 'Odhad v šabloně', 'Celkem'], array_map(function ($x) use ($h, $mark, $dur, $ratio) {
        return [$h($x['asset']), $h($x['template']), $x['count'], $dur($x['usual']), $dur($x['median']), $mark($ratio($x['ratio']), $x['flag'] ? 'ev-warn' : ''), $dur($x['min']) . ' – ' . $dur($x['max']), $x['estimate'] ? $x['estimate'] . ' min' : '–', $dur($x['total'])];
    }, $report['durations']), 100);
    if ($report['longChecks']) {
        echo '<p><strong>Kontroly aspoň dvakrát delší než obvykle</strong></p>';
        $table(['Datum', 'Zařízení', 'Formulář', 'Technik', 'Výsledek', 'Trvala', 'Obvykle'], array_map(function ($x) use ($h, $dur) {
            return [date('j. n. Y H:i', strtotime($x['time'])), $h($x['asset']), $h($x['template']), $h($x['tech']), $h($x['status']), $dur($x['seconds']), $dur($x['usual'])];
        }, $report['longChecks']), 20);
    }
    if ($report['skippedDurations']) echo '<p class="text-muted">Nezapočítáno měření delších než 4 hodiny (formulář zůstal otevřený): ' . $report['skippedDurations'] . '.</p>';
    $close();
}

if ($report['defects']) {
    $open('Závady podle položek', 'Limity a pravidla závad se berou z dnešní podoby šablony.');
    $table(['Zařízení', 'Položka', 'Toto období', 'Předchozí', 'Naposledy', 'Zjištění'], array_map(function ($x) use ($h, $mark, $date) {
        return [$h($x['asset']), $h($x['label']) . '<br><span class="text-muted">' . $h($x['template']) . '</span>', $mark($x['now'] . '×', $x['repeated'] ? 'ev-bad' : ''), $x['prev'] . '×', $date($x['last']), $h($x['problem'] . ($x['note'] !== '' ? ': ' . mb_strimwidth($x['note'], 0, 150, '…') : ''))];
    }, $report['defects']), 100);
    $close();
}

if ($report['values']) {
    $open('Měřené hodnoty');
    $table(['Zařízení', 'Položka', 'Měření', 'Nejnižší', 'Průměr', 'Nejvyšší', 'Poslední', 'Průměr minule', 'Limit', 'Hodnocení'], array_map(function ($x) use ($h, $mark, $num) {
        $note = [];
        if ($x['out']) $note[] = $mark('mimo limit ' . $x['out'] . '×', 'ev-bad');
        if ($x['near']) $note[] = $mark('těsně u limitu', 'ev-warn');
        if ($x['daysToLimit']) $note[] = $mark('limit asi za ' . $x['daysToLimit'] . ' d', 'ev-warn');
        if ($x['shifted']) $note[] = $mark('výrazná změna průměru', 'ev-warn');
        $limit = $x['min'] === null && $x['max'] === null ? '–' : ($x['min'] === null ? 'do ' . $num($x['max']) : ($x['max'] === null ? 'od ' . $num($x['min']) : $num($x['min']) . ' – ' . $num($x['max'])));
        return [$h($x['asset']), $h($x['label'] . ($x['unit'] !== '' ? ' (' . $x['unit'] . ')' : '')), $x['count'], $num($x['low']), $num($x['avg']), $num($x['high']), $num($x['lastValue']), $num($x['prevAvg']), $limit, $note ? implode('<br>', $note) : 'v pořádku'];
    }, $report['values']), 100);
    $close();
}

if ($report['meters']) {
    $open('Měřidla a spotřeba', 'Spotřeba se počítá od posledního odečtu před obdobím.');
    $table(['Zařízení', 'Měřidlo', 'Odečtů', 'Poslední stav', 'Spotřeba', 'Denně', 'Denně minule', 'Změna'], array_map(function ($x) use ($h, $mark, $num) {
        $unit = $x['unit'] !== '' ? ' ' . $h($x['unit']) : '';
        $change = $x['change'] === null ? '–' : $mark(sprintf('%+d', round($x['change'] * 100)) . ' %', $x['flag'] ? 'ev-warn' : '');
        return [$h($x['asset']), $h($x['label']), $x['count'], $num($x['lastValue']) . $unit, $x['used'] === null ? '–' : $num($x['used']) . $unit, $num($x['perDay']), $num($x['prevPerDay']), $change . ($x['drops'] ? '<br>' . $mark('stav klesl ' . $x['drops'] . '×', 'ev-bad') : '')];
    }, $report['meters']), 100);
    $close();
}

if ($tickets !== null && $tickets['openList']) {
    $open('Otevřené úkoly na konci období', 'Od nejstaršího. Za období přibylo úkolů za vynechanou kontrolu: ' . $tickets['missed'] . '.');
    $table(['Úkol', 'Zařízení', 'Popis', 'Založen', 'Otevřený'], array_map(function ($x) use ($h, $mark, $date, $forPdf) {
        return [$forPdf ? '#' . $x['id'] : '<a href="index.php?page=ticket_detail&amp;id=' . $x['id'] . '">#' . $x['id'] . '</a>', $h($x['asset']), $h(mb_strimwidth($x['title'], 0, 160, '…')), $date($x['created']), $mark($x['days'] . ' d', $x['days'] >= EvaluationModel::OLD_TICKET_DAYS ? 'ev-warn' : '')];
    }, $tickets['openList']), 50);
    $close();
}

if ($report['technicians']) {
    $open('Technici', 'Pracnost se porovnává s obvyklou délkou stejné kontroly na stejném zařízení, takže nezáleží na tom, kdo má delší formuláře. Více závad může znamenat i důkladnější kontrolu.');
    $table(['Technik', 'Kontrol', 'Zařízení', 'Nalezené závady', 'Čas celkem', 'Pracnost', 'Nezvykle rychlé'], array_map(function ($x) use ($h, $mark, $dur, $ratio) {
        return [$h($x['name']), $x['checks'], $x['assets'], $x['ko'], $dur($x['seconds']), $ratio($x['ratio']), $mark($x['fast'], $x['fast'] ? 'ev-warn' : '')];
    }, $report['technicians']));
    echo '<p class="text-muted">Nezvykle rychlá je kontrola kratší než 30 % obvyklé doby.</p>';
    $close();
}

if (array_sum(array_column($report['trend'], 'checks'))) {
    $open('Vývoj');
    $table([$p['mode'] === 'month' ? 'Měsíc' : 'Týden', 'Kontrol', 'Se závadou', 'Podíl závad', 'Průměrná délka', 'Čas celkem'], array_map(function ($x) use ($h, $pct, $dur) {
        return [$h($x['label']), $x['checks'], $x['ko'], $pct($x['ko'], $x['checks']), $x['timed'] ? $dur($x['seconds'] / $x['timed']) : '–', $dur($x['seconds'])];
    }, $report['trend']));
    $close();
}
