<?php if (!defined('APP_ROOT')) exit;

$levels = [
    1 => ['Běžná chyba', 'sec-info'],
    2 => ['Podezřelé', 'sec-suspicious'],
    3 => ['Útok', 'sec-attack'],
    4 => ['Ověřte ihned', 'sec-breach'],
];
$types = [
    'success' => 'Přihlášení', 'failed' => 'Chybné přihlášení', 'login_blocked' => 'Pokus při zablokování', 'attack_request' => 'Útočný kód v adrese',
    'odd_request' => 'Neznámá stránka', 'cross_origin' => 'Formulář z cizího webu', 'csrf' => 'Vypršelý formulář', 'forbidden' => 'Bez oprávnění',
];
$badge = function ($level) use ($levels) {
    return isset($levels[$level]) ? '<span class="sec-badge ' . $levels[$level][1] . '">' . $levels[$level][0] . '</span>' : '';
};
$h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
$short = function ($text, $max) use ($h) { return $h(mb_strlen((string)$text) > $max ? mb_substr((string)$text, 0, $max) . '…' : $text); };
$range = function ($from, $to) {
    if ($to - $from < 60) return date('d.m.Y H:i', $from);
    return date('d.m.Y H:i', $from) . ' – ' . date(date('Ymd', $from) === date('Ymd', $to) ? 'H:i' : 'd.m.Y H:i', $to);
};

// Souhrn za 7 dní rozhoduje o hlavní hlášce
$counts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
foreach ($incidents as $i) if ($i['to'] > $now - 7 * 86400) $counts[$i['level']]++;
$worst = $counts[4] ? 4 : ($counts[3] ? 3 : ($counts[2] ? 2 : 1));
$summary = [
    1 => 'Za posledních 7 dní nic podezřelého. Případné neúspěchy jsou běžné překlepy.',
    2 => 'Za posledních 7 dní se objevilo něco, co stojí za ověření.',
    3 => 'Za posledních 7 dní se někdo pokusil o útok. Podle záznamů neuspěl.',
    4 => 'Po útoku se někdo úspěšně přihlásil. Ověřte to co nejdřív.',
];
$shown = array_values(array_filter($incidents, function ($i) use ($minLevel) { return $i['level'] >= $minLevel; }));
$total = count($shown);
$shown = array_slice($shown, 0, 100);
?>

<div class="card card-primary-top">
    <h3 style="margin-top:0;"><span class="material-symbols-outlined" style="vertical-align: middle; color: var(--danger);">security</span> Bezpečnostní deník</h3>

    <div class="sec-summary <?= $levels[$worst][1] ?>" role="status"><?= $summary[$worst] ?></div>
    <p style="color: var(--text-muted);">
        Za 7 dní: běžné chyby <strong><?= $counts[1] ?></strong>, podezřelé <strong><?= $counts[2] ?></strong>, útoky <strong><?= $counts[3] ?></strong>, k okamžitému ověření <strong><?= $counts[4] ?></strong>.
        Vaše současná adresa je <code><?= $h($myIp) ?></code>.
    </p>

    <details>
        <summary style="cursor: pointer; font-weight: bold;">Jak se to pozná</summary>
        <ul style="line-height: 1.6;">
            <li><?= $badge(1) ?> Pár chybných pokusů, překlep ve jméně nebo formulář otevřený příliš dlouho.</li>
            <li><?= $badge(2) ?> 5 a více chybných pokusů za sebou na jedno jméno, zkoušení více neexistujících jmen, jméno typické pro automaty (root, test…) nebo jiný program než prohlížeč.</li>
            <li><?= $badge(3) ?> 15 a více chybných pokusů za sebou, 4 a více neexistujících jmen, rychlost, kterou zvládne jen program, útočný kód ve jméně nebo v adrese, pokusy z mnoha adres najednou.</li>
            <li><?= $badge(4) ?> Po útoku se ze stejné adresy někdo přihlásil.</li>
        </ul>
        <p>Je to odhad podle chování, ne důkaz. Po 5 chybných pokusech na jedno jméno (nebo 30 celkem) se přihlášení z dané adresy na 15 minut zablokuje. Pokusy o soubory mimo aplikaci (například <code>/wp-login.php</code>) odmítá přímo server a deník je nevidí, najdete je v záznamech hostingu.</p>
    </details>
</div>

<div class="card">
    <h3 style="margin-top:0;">Vyhodnocení za posledních 30 dní</h3>
    <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 15px;">
        <?php foreach ([1 => 'Vše', 2 => 'Jen podezřelé a útoky', 3 => 'Jen útoky'] as $value => $label): ?>
            <a class="btn" href="index.php?page=security_logs&amp;level=<?= $value ?>" <?= $minLevel === $value ? 'aria-current="true"' : '' ?> style="background: <?= $minLevel === $value ? 'var(--primary)' : '#5d6d7e' ?>; color: #fff;"><?= $label ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (!$shown): ?>
        <p style="color: var(--text-muted); font-style: italic;">Žádné takové události.</p>
    <?php endif; ?>
    <?php foreach ($shown as $i): ?>
        <div class="sec-incident <?= $levels[$i['level']][1] ?>">
            <div class="sec-head">
                <?= $badge($i['level']) ?>
                <strong><?= $h($i['title']) ?></strong>
                <span class="sec-time"><?= $range($i['from'], $i['to']) ?></span>
            </div>
            <div><?= $h(mb_strtoupper(mb_substr(implode('; ', $i['reasons']), 0, 1)) . mb_substr(implode('; ', $i['reasons']), 1)) ?>.</div>
            <div class="sec-meta">
                Počet: <strong><?= (int)$i['hits'] ?></strong>
                · Adresa: <?php if ($i['ipCount'] > 1): ?><strong><?= (int)$i['ipCount'] ?> různých</strong><?php else: ?><code><?= $h($i['ip']) ?></code><?= $i['ip'] === $myIp ? ' (vaše současná adresa)' : '' ?><?php endif; ?>
                <?php if ($i['names']): ?>· Jméno: <?= $short(implode(', ', array_slice($i['names'], 0, 5)), 160) ?><?= count($i['names']) > 5 ? ' a další' : '' ?><?php endif; ?>
            </div>
            <?php if ($i['details']): ?><div class="sec-meta">Stránka: <code><?= $short(implode(' | ', array_slice($i['details'], 0, 3)), 200) ?></code></div><?php endif; ?>
            <div><strong>Co s tím:</strong> <?= $h($i['advice']) ?></div>
        </div>
    <?php endforeach; ?>
    <?php if ($total > count($shown)): ?><p style="color: var(--text-muted);">Zobrazeno nejnovějších <?= count($shown) ?> z <?= $total ?>.</p><?php endif; ?>
</div>

<div class="card">
    <h3 style="margin-top:0;">Podrobný záznam</h3>
    <p style="color: var(--text-muted); font-size: 0.9em;">Posledních 200 přihlášení a událostí bez vyhodnocení souvislostí.</p>
    <?php if (empty($raw)): ?>
        <p style="color: var(--text-muted); font-style: italic;">Zatím nejsou k dispozici žádné záznamy.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Datum a čas</th><th>Co se stalo</th><th>Zadané jméno</th><th>IP adresa</th><th>Hodnocení</th><th>Zařízení / Prohlížeč</th></tr></thead>
                <tbody>
                    <?php foreach ($raw as $r): ?>
                        <tr>
                            <td style="white-space: nowrap;"><?= date('d.m.Y H:i:s', strtotime($r['time'])) ?></td>
                            <td><?= $h($types[$r['type']] ?? $r['type']) ?><?= $r['hits'] > 1 ? ' (' . (int)$r['hits'] . '×)' : '' ?>
                                <?php if ($r['detail'] !== ''): ?><br><code style="font-size: 0.85em; overflow-wrap: anywhere;"><?= $short($r['detail'], 80) ?></code><?php endif; ?></td>
                            <td style="font-weight: bold; overflow-wrap: anywhere;"><?= $h($r['name']) ?></td>
                            <td><code><?= $h($r['ip']) ?></code></td>
                            <td><?= $r['level'] ? $badge($r['level']) : ($r['type'] === 'success' ? '<span class="sec-badge sec-ok">V pořádku</span>' : '') ?></td>
                            <td style="font-size: 0.85em; color: var(--text-muted);" title="<?= $h($r['agent']) ?>"><?= $r['agent'] === '' ? 'neuvedeno' : $short($r['agent'], 50) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
