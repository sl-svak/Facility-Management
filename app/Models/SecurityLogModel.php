<?php

/**
 * Bezpečnostní deník: zápis podezřelých událostí a vyhodnocení, zda jde o překlep,
 * podezřelé chování, nebo útok. Přihlášení samotná zapisuje Auth::login() do login_logs.
 */
class SecurityLogModel {

    // Závažnost
    const INFO = 1;       // běžná chyba, není potřeba nic dělat
    const SUSPICIOUS = 2; // stojí za ověření
    const ATTACK = 3;     // útok, který neuspěl
    const BREACH = 4;     // po útoku následovalo úspěšné přihlášení

    // Pravidla vyhodnocení
    const GROUP_GAP = 21600;       // pokusy z jedné adresy s menším odstupem (6 h) tvoří jednu událost
    const ATTACK_TRIES = 15;       // tolik chybných pokusů za sebou na jedno jméno už nedělá člověk
    const ATTACK_NAMES = 4;        // zkoušení tolika různých neexistujících jmen
    const BURST_TRIES = 5;         // tolik pokusů...
    const BURST_SECONDS = 10;      // ...během této doby zvládne jen program
    const MAX_ROWS_PER_IP = 100;   // nejvýš tolik řádků událostí z jedné adresy za den

    const TABLE_SQL = "CREATE TABLE IF NOT EXISTS security_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        first_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ip_address VARCHAR(45) NOT NULL,
        event_type VARCHAR(30) NOT NULL,
        username VARCHAR(50) NOT NULL DEFAULT '',
        detail VARCHAR(200) NOT NULL DEFAULT '',
        hits INT NOT NULL DEFAULT 1,
        user_agent VARCHAR(255) NULL,
        INDEX idx_security_events_ip (ip_address, first_at),
        INDEX idx_security_events_last (last_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    // =====================================================================
    // ZÁPIS
    // =====================================================================

    /**
     * Zapíše událost. Opakování téže události během hodiny jen zvýší počítadlo, aby útočník
     * nemohl databázi zahltit. Chyba zápisu nikdy nesmí omezit samotnou aplikaci.
     * Typy: login_blocked, attack_request, odd_request, cross_origin, csrf, forbidden
     */
    public static function record($type, $username = '', $detail = '') {
        try {
            self::withTable(function () use ($type, $username, $detail) {
                $pdo = Database::getConnection();
                $ip = Auth::getClientIp();
                $username = self::clean($username, 50);
                $detail = self::clean($detail, 200);
                $agent = self::clean($_SERVER['HTTP_USER_AGENT'] ?? '', 250);

                $st = $pdo->prepare("SELECT COUNT(*) FROM security_events WHERE ip_address = ? AND first_at > DATE_SUB(NOW(), INTERVAL 1 DAY)");
                $st->execute([$ip]);
                if ((int)$st->fetchColumn() >= self::MAX_ROWS_PER_IP) {
                    $username = '';
                    $detail = '(další pokusy)';
                }

                $st = $pdo->prepare("SELECT id FROM security_events WHERE ip_address = ? AND event_type = ? AND username = ? AND detail = ?
                    AND first_at > DATE_SUB(NOW(), INTERVAL 1 HOUR) ORDER BY id DESC LIMIT 1");
                $st->execute([$ip, $type, $username, $detail]);
                $id = $st->fetchColumn();
                if ($id) {
                    $pdo->prepare("UPDATE security_events SET hits = hits + 1, last_at = NOW() WHERE id = ?")->execute([$id]);
                } else {
                    $pdo->prepare("INSERT INTO security_events (ip_address, event_type, username, detail, user_agent) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$ip, $type, $username, $detail, $agent]);
                }

                if (random_int(1, 100) === 1) {
                    $pdo->exec("DELETE FROM security_events WHERE last_at < DATE_SUB(NOW(), INTERVAL 180 DAY)");
                }
            });
        } catch (Throwable $e) {
            error_log('Bezpečnostní deník: událost se nepodařilo zapsat: ' . $e->getMessage());
        }
    }

    // Tabulka přibyla až po verzi 2.0.1: když chybí, založí se sama a akce se zopakuje
    private static function withTable(callable $action) {
        try {
            return $action();
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
            Database::getConnection()->exec(self::TABLE_SQL);
            return $action();
        }
    }

    // Neplatné UTF-8 a řídicí znaky by zápis shodily nebo rozbily výpis
    private static function clean($value, $length) {
        $value = is_scalar($value) ? (string)$value : '';
        $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        return mb_substr((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value), 0, $length);
    }

    /** Obsahuje text typické znaky útoku (SQL injection, skripty, procházení složek)? */
    public static function looksLikeAttack($text) {
        $text = (string)$text;
        if (strpos($text, "\0") !== false) return true;
        return (bool)preg_match(
            '~[\'"]\s*\)*\s*(or|and)\b.{0,40}(=|--|\#|\blike\b)|[\'"]\s*\)*\s*(--|\#|/\*|;|\|\|)|\bunion\b.{0,40}\bselect\b|\bselect\b.{1,80}\bfrom\b'
            . '|;\s*(drop|delete|insert|update|shutdown)\b|information_schema|\b(sleep|benchmark|extractvalue|updatexml|load_file)\s*\('
            . '|<\s*/?\s*(script|iframe|svg|img)\b|javascript:|\bon(error|load)\s*=|\.\.[/\\\\]|etc/passwd|php://|<\?php|\$\{|\{\{~is',
            $text
        );
    }

    /** Zkontroluje adresu požadavku (jen zapisuje, nic neblokuje). */
    public static function inspectRequest($page) {
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        $decoded = rawurldecode(rawurldecode(str_replace('+', ' ', $query)));
        $name = $_SESSION['username'] ?? '';
        if (self::looksLikeAttack($decoded)) {
            self::record('attack_request', $name, $decoded);
        } elseif (!is_string($page) || !preg_match('/^[a-z0-9_]{1,40}$/i', $page)) {
            self::record('odd_request', $name, $decoded);
        }
    }

    // =====================================================================
    // NAČTENÍ A VYHODNOCENÍ
    // =====================================================================

    /** Data pro stránku deníku: vyhodnocené události a podrobný záznam. */
    public static function getOverview($days = 30, $rawLimit = 200) {
        $pdo = Database::getConnection();
        $days = (int)$days;
        $now = strtotime((string)$pdo->query("SELECT NOW()")->fetchColumn());
        $logins = array_reverse($pdo->query("SELECT * FROM login_logs WHERE attempt_time > DATE_SUB(NOW(), INTERVAL $days DAY)
            ORDER BY attempt_time DESC, id DESC LIMIT 5000")->fetchAll());
        try {
            $events = self::withTable(function () use ($pdo, $days) {
                return array_reverse($pdo->query("SELECT * FROM security_events WHERE last_at > DATE_SUB(NOW(), INTERVAL $days DAY)
                    ORDER BY first_at DESC, id DESC LIMIT 3000")->fetchAll());
            });
        } catch (Throwable $e) {
            error_log('Bezpečnostní deník: události se nepodařilo načíst: ' . $e->getMessage());
            $events = [];
        }
        $users = $pdo->query("SELECT username FROM users")->fetchAll(PDO::FETCH_COLUMN);

        $result = self::analyze($logins, $events, $users);
        $result['now'] = $now;

        // Podrobný záznam: přihlášení i ostatní události, nejnovější nahoře
        $raw = [];
        foreach ($logins as $l) {
            $raw[] = ['time' => $l['attempt_time'], 'ip' => $l['ip_address'], 'name' => $l['username'], 'agent' => (string)$l['user_agent'],
                'type' => $l['status'], 'hits' => 1, 'detail' => '', 'level' => $result['loginLevels'][$l['id']] ?? 0];
        }
        foreach ($events as $e) {
            $raw[] = ['time' => $e['last_at'], 'ip' => $e['ip_address'], 'name' => $e['username'], 'agent' => (string)$e['user_agent'],
                'type' => $e['event_type'], 'hits' => (int)$e['hits'], 'detail' => $e['detail'], 'level' => $result['eventLevels'][$e['id']] ?? 0];
        }
        usort($raw, function ($a, $b) { return strcmp($b['time'], $a['time']); });
        $result['raw'] = array_slice($raw, 0, $rawLimit);
        return $result;
    }

    /**
     * Vyhodnotí záznamy (seřazené od nejstarších). Nepracuje s databází.
     * Vrací incidents (nejnovější první), loginLevels a eventLevels (id záznamu => závažnost).
     */
    public static function analyze(array $logins, array $events, array $usernames) {
        $known = [];
        foreach ($usernames as $u) $known[self::nameKey($u)] = $u;

        $incidents = [];
        $loginLevels = [];
        $eventLevels = [];

        // Neúspěšné a zablokované pokusy podle adresy
        $fails = [];
        $successes = [];
        foreach ($logins as $l) {
            $row = ['time' => strtotime($l['attempt_time']), 'last' => strtotime($l['attempt_time']), 'ip' => $l['ip_address'], 'name' => $l['username'],
                'agent' => (string)$l['user_agent'], 'hits' => 1, 'login' => $l['id'], 'event' => null, 'ok' => $l['status'] === 'success'];
            if ($row['ok']) $successes[self::ipKey($row['ip'])][] = $row;
            else $fails[self::ipKey($row['ip'])][] = $row;
        }
        $others = [];
        foreach ($events as $e) {
            $row = ['time' => strtotime($e['first_at']), 'last' => strtotime($e['last_at']), 'ip' => $e['ip_address'], 'name' => $e['username'],
                'agent' => (string)$e['user_agent'], 'hits' => (int)$e['hits'], 'login' => null, 'event' => $e['id'], 'ok' => false,
                'type' => $e['event_type'], 'detail' => $e['detail']];
            if ($e['event_type'] === 'login_blocked') $fails[self::ipKey($row['ip'])][] = $row;
            else $others[self::ipKey($row['ip']) . '|' . $e['event_type'] . '|' . $e['username']][] = $row;
        }

        foreach ($fails as $ipKey => $rows) {
            foreach (self::split($rows) as $group) {
                $incident = self::judgeLogins($group, $successes[$ipKey] ?? [], $known);
                foreach ($group as $r) {
                    if ($r['login'] !== null) $loginLevels[$r['login']] = $incident['level'];
                    else $eventLevels[$r['event']] = $incident['level'];
                }
                foreach ($incident['breachLogins'] as $id) $loginLevels[$id] = self::BREACH;
                $incidents[] = $incident;
            }
        }
        foreach ($others as $rows) {
            foreach (self::split($rows) as $group) {
                $incident = self::judgeEvents($group);
                foreach ($group as $r) $eventLevels[$r['event']] = $incident['level'];
                $incidents[] = $incident;
            }
        }
        foreach (self::judgeDistributed($fails, $known) as $incident) $incidents[] = $incident;

        usort($incidents, function ($a, $b) { return $b['to'] <=> $a['to'] ?: $b['level'] <=> $a['level']; });
        return ['incidents' => $incidents, 'loginLevels' => $loginLevels, 'eventLevels' => $eventLevels];
    }

    private static function nameKey($name) { return mb_strtolower(trim((string)$name)); }

    // U IPv6 má jeden připojený k dispozici celý rozsah /64, počítá se proto jako jedna adresa
    private static function ipKey($ip) {
        $bin = @inet_pton((string)$ip);
        return $bin !== false && strlen($bin) === 16 ? bin2hex(substr($bin, 0, 8)) . '::/64' : (string)$ip;
    }

    // Rozdělí záznamy na skupiny, mezi kterými je delší přestávka
    private static function split(array $rows) {
        usort($rows, function ($a, $b) { return $a['time'] <=> $b['time']; });
        $groups = [];
        $end = null;
        foreach ($rows as $r) {
            if ($end === null || $r['time'] - $end > self::GROUP_GAP) $groups[] = [];
            $groups[count($groups) - 1][] = $r;
            $end = max((int)$end, $r['last']);
        }
        return $groups;
    }

    // Jméno, které se od existujícího liší nejvýš dvěma znaky (u krátkých jmen jedním), je nejspíš překlep
    private static function similarName($key, array $known) {
        if (strlen($key) < 4) return null;
        foreach ($known as $k => $original) {
            $k = (string)$k;
            if (strlen($k) >= 4 && strlen($key) <= 60 && levenshtein($key, $k) <= (min(strlen($k), strlen($key)) < 6 ? 1 : 2)) return $original;
        }
        return null;
    }

    private static function tool($agent) {
        if (preg_match('~sqlmap|nikto|hydra|nmap|wpscan|acunetix|nessus|masscan|zgrab|gobuster|dirbuster|burp|nuclei~i', $agent)) return self::ATTACK;
        if (trim($agent) === '' || preg_match('~^(curl|wget|python|go-http|java|libwww|php|ruby|perl|okhttp|axios|node)~i', $agent)) return self::SUSPICIOUS;
        return 0;
    }

    private static function judgeLogins(array $group, array $successes, array $known) {
        $from = $group[0]['time'];
        $to = max(array_column($group, 'last'));
        $total = array_sum(array_column($group, 'hits'));

        // Nejdelší řada chybných pokusů na každé jméno; úspěšné přihlášení řadu ukončí
        $during = array_filter($successes, function ($s) use ($from, $to) { return $s['time'] >= $from && $s['time'] <= $to + self::GROUP_GAP; });
        $timeline = array_merge($group, $during);
        usort($timeline, function ($a, $b) { return $a['time'] <=> $b['time'] ?: (int)$a['ok'] <=> (int)$b['ok']; });
        $names = [];
        foreach ($timeline as $r) {
            $key = self::nameKey($r['name']);
            if (!isset($names[$key])) $names[$key] = ['label' => $r['name'], 'streak' => 0, 'max' => 0, 'solved' => false, 'failed' => false];
            if ($r['ok']) {
                $names[$key]['streak'] = 0;
                $names[$key]['solved'] = true;
            } else {
                $names[$key]['streak'] += $r['hits'];
                $names[$key]['max'] = max($names[$key]['max'], $names[$key]['streak']);
                $names[$key]['solved'] = false;
                $names[$key]['failed'] = true;
            }
        }
        $names = array_filter($names, function ($n) { return $n['failed']; });

        $attack = [];
        $suspicious = [];
        $attackFrom = $from;

        $unknown = [];
        $worst = 0;
        foreach ($names as $key => $n) {
            $key = (string)$key;
            $worst = max($worst, $n['max']);
            if (self::looksLikeAttack($n['label'])) {
                $attack['text'] = 'do pole pro jméno byl zadán útočný kód';
            } elseif (!isset($known[$key]) && self::similarName($key, $known) === null) {
                $unknown[] = $n['label'];
                if (preg_match('/^(root|admin|administrator|administrador|test|tester|user|guest|demo|support|webmaster|manager|info|sysadmin|wordpress|wp-?admin|mysql|postgres|oracle|ftp|www|cmms)\d*$/', $key)) {
                    $suspicious['bot'] = 'zkoušelo se obvyklé jméno „' . $n['label'] . '“, které tu neexistuje';
                }
            }
        }
        if (count($unknown) >= self::ATTACK_NAMES) $attack['names'] = 'zkoušelo se ' . count($unknown) . ' různých neexistujících jmen';
        elseif (count($unknown) >= 2) $suspicious['names'] = 'zkoušelo se více neexistujících jmen (' . count($unknown) . ')';
        if ($worst >= self::ATTACK_TRIES) $attack['tries'] = $worst . ' chybných pokusů za sebou na jedno jméno';
        elseif ($worst >= Auth::MAX_FAILED_PER_IP_USER) $suspicious['tries'] = $worst . ' chybných pokusů za sebou na jedno jméno';

        // Rychlost, kterou člověk nezvládne
        $times = [];
        foreach ($group as $r) if ($r['login'] !== null) $times[] = $r['time'];
        for ($i = self::BURST_TRIES - 1; $i < count($times); $i++) {
            if ($times[$i] - $times[$i - self::BURST_TRIES + 1] <= self::BURST_SECONDS) {
                $attack['burst'] = 'pokusy šly za sebou rychlostí, jakou zvládne jen program';
                break;
            }
        }
        foreach (array_unique(array_column($group, 'agent')) as $agent) {
            $tool = self::tool($agent);
            if ($tool === self::ATTACK) $attack['tool'] = 'byl použit známý nástroj na útoky';
            elseif ($tool === self::SUSPICIOUS) $suspicious['tool'] = 'požadavek neposlal běžný prohlížeč';
        }

        // Přihlášení, které přišlo po útoku. Kdo se z této adresy přihlašoval už dřív, je nejspíš zdejší uživatel.
        $breach = [];
        if ($attack) {
            $regular = [];
            foreach ($successes as $s) if ($s['time'] < $from) $regular[self::nameKey($s['name'])] = true;
            foreach ($during as $s) {
                $key = self::nameKey($s['name']);
                if (!isset($regular[$key]) || (isset($names[$key]) && $names[$key]['max'] >= self::ATTACK_TRIES)) $breach[$s['login']] = $s['name'];
            }
        }

        $labels = array_values(array_map(function ($n) { return $n['label']; }, $names));
        $solved = array_filter($names, function ($n) { return $n['solved']; });
        $breachNames = array_values(array_unique($breach));

        if ($breach) {
            $level = self::BREACH;
            $title = 'Možné prolomení účtu';
            $reasons = array_values($attack);
            $reasons[] = 'potom se z této adresy přihlásil účet „' . implode('“, „', $breachNames) . '“';
            $advice = 'Ihned se uživatele zeptejte, zda to byl on. Pokud ne, změňte mu heslo a účet do té doby deaktivujte.';
        } elseif ($attack) {
            $level = self::ATTACK;
            $title = 'Pokus o útok na přihlášení';
            $reasons = array_values(array_merge($attack, $suspicious));
            $advice = 'Přihlásit se nepodařilo. Systém další pokusy omezuje sám, ověřte jen, že zkoušené účty mají silné heslo.';
        } elseif ($suspicious) {
            $level = self::SUSPICIOUS;
            $title = 'Podezřelé přihlašování';
            $reasons = array_values($suspicious);
            $people = [];
            foreach ($names as $key => $n) if (isset($known[$key])) $people[] = $known[$key];
            if (isset($suspicious['tries']) && count($solved) === count($names)) $reasons[] = 'nakonec se přihlášení podařilo, uživatel si nejspíš nemohl vzpomenout na heslo';
            $advice = $people ? 'Zeptejte se uživatele „' . implode('“, „', array_slice($people, 0, 3)) . '“, zda to byl on. Pokud ne, změňte mu heslo.'
                : 'Žádný skutečný účet nebyl zasažen. Sledujte, zda se to opakuje.';
        } else {
            $level = self::INFO;
            $title = 'Chybně zadané údaje';
            $reasons = [];
            if (count($solved) === count($names)) {
                $reasons[] = 'uživatel se spletl a pak se přihlásil správně';
            } else {
                foreach ($names as $key => $n) {
                    if ($n['solved']) continue;
                    $key = (string)$key;
                    $similar = isset($known[$key]) ? null : self::similarName($key, $known);
                    if (isset($known[$key])) $reasons[] = 'špatné heslo k účtu „' . $n['label'] . '“';
                    elseif ($similar !== null) $reasons[] = 'překlep ve jméně „' . $n['label'] . '“, nejspíš účet „' . $similar . '“';
                    else $reasons[] = 'jméno „' . $n['label'] . '“ neexistuje';
                }
            }
            $advice = 'Není potřeba nic dělat.';
        }

        return ['level' => $level, 'title' => $title, 'reasons' => $reasons, 'advice' => $advice, 'from' => $from, 'to' => $to,
            'ip' => $group[0]['ip'], 'ipCount' => 1, 'names' => $labels, 'hits' => $total, 'details' => [], 'breachLogins' => array_keys($breach)];
    }

    private static function judgeEvents(array $group) {
        $hits = array_sum(array_column($group, 'hits'));
        $name = $group[0]['name'];
        $who = $name !== '' ? 'přihlášený uživatel „' . $name . '“' : 'nepřihlášený návštěvník';
        $details = array_values(array_unique(array_filter(array_column($group, 'detail'), 'strlen')));

        switch ($group[0]['type']) {
            case 'attack_request':
                $level = self::ATTACK;
                $title = 'Pokus o útok přes adresu stránky';
                $reasons = [$who . ' poslal adresu s útočným kódem'];
                $advice = 'Aplikace takový obsah nespouští. ' . ($name !== '' ? 'Ověřte u uživatele, co se stalo, a případně mu změňte heslo.' : 'Není potřeba zásah, jen sledujte, zda nepřibývá.');
                break;
            case 'odd_request':
                $level = $hits >= 20 ? self::ATTACK : self::SUSPICIOUS;
                $title = 'Zkoušení neexistujících stránek';
                $reasons = [$who . ' otevíral adresy, které aplikace nepoužívá'];
                $advice = 'Obvykle automat, který hledá slabá místa. Není potřeba zásah.';
                break;
            case 'cross_origin':
                $level = $hits >= 5 ? self::ATTACK : self::SUSPICIOUS;
                $title = 'Formulář odeslaný z cizího webu';
                $reasons = ['cizí stránka se pokusila odeslat data jménem uživatele „' . $name . '“'];
                $advice = 'Požadavek byl odmítnut. Zeptejte se uživatele, zda neotevřel podezřelý odkaz.';
                break;
            case 'csrf':
                $level = $hits >= 20 ? self::SUSPICIOUS : self::INFO;
                $title = 'Vypršelá platnost formuláře';
                $reasons = [$who . ' odeslal formulář, který byl otevřený příliš dlouho'];
                $advice = $level === self::INFO ? 'Není potřeba nic dělat, uživatel formulář odešle znovu.' : 'Opakuje se to neobvykle často, zeptejte se uživatele.';
                break;
            default: // forbidden
                // Obrázky na jedné stránce umí vyvolat desítky odmítnutí najednou, o zkoušení nejde
                $onlyFiles = $details === ['file'];
                $level = $onlyFiles || $hits < 5 ? self::INFO : ($hits >= 20 ? self::ATTACK : self::SUSPICIOUS);
                $title = 'Přístup bez oprávnění';
                $reasons = [$who . ' otevíral stránky nebo zařízení, ke kterým nemá oprávnění'];
                $advice = $level === self::INFO ? 'Přístup byl odmítnut. Nejspíš jen starý odkaz nebo štítek z jiného úseku.'
                    : 'Přístup byl pokaždé odmítnut. Zeptejte se uživatele, co hledal, případně mu upravte úseky nebo roli.';
        }
        return ['level' => $level, 'title' => $title, 'reasons' => $reasons, 'advice' => $advice, 'from' => $group[0]['time'], 'to' => max(array_column($group, 'last')),
            'ip' => $group[0]['ip'], 'ipCount' => 1, 'names' => $name !== '' ? [$name] : [], 'hits' => $hits, 'details' => $details, 'breachLogins' => []];
    }

    // Útok rozložený na mnoho adres: každá sama vypadá nevinně, dohromady ne
    private static function judgeDistributed(array $fails, array $known) {
        $byTarget = [];
        foreach ($fails as $ipKey => $rows) {
            foreach ($rows as $r) {
                $key = self::nameKey($r['name']);
                if (isset($known[$key])) $byTarget['účet: ' . $key][] = $r + ['ipKey' => $ipKey];
                elseif (self::similarName($key, $known) === null) $byTarget['neznámá jména'][] = $r + ['ipKey' => $ipKey];
            }
        }
        $found = [];
        foreach ($byTarget as $target => $rows) {
            $isAccount = $target !== 'neznámá jména';
            foreach (self::split($rows) as $group) {
                $ips = count(array_unique(array_column($group, 'ipKey')));
                if ($ips < ($isAccount ? 4 : 8)) continue;
                $names = array_values(array_unique(array_column($group, 'name')));
                $level = $ips >= 8 ? self::ATTACK : self::SUSPICIOUS;
                $found[] = ['level' => $level, 'title' => $isAccount ? 'Pokusy o jeden účet z mnoha adres' : 'Zkoušení jmen z mnoha adres',
                    'reasons' => [$isAccount ? 'špatné heslo k účtu „' . $names[0] . '“ přišlo z ' . $ips . ' různých adres' : 'neexistující jména přišla z ' . $ips . ' různých adres'],
                    'advice' => $isAccount ? 'Ověřte u uživatele, zda to byl on. Pokud ne, nastavte mu nové silné heslo.' : 'Žádný skutečný účet nebyl zasažen. Není potřeba zásah.',
                    'from' => $group[0]['time'], 'to' => max(array_column($group, 'last')), 'ip' => '', 'ipCount' => $ips, 'names' => $names,
                    'hits' => array_sum(array_column($group, 'hits')), 'details' => [], 'breachLogins' => []];
            }
        }
        return $found;
    }
}
