<?php
class Database {
    private static $pdo = null;

    public static function getConnection() {
        if (self::$pdo === null) {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
            self::syncTimezone(self::$pdo);
        }
        return self::$pdo;
    }

    /**
     * Databáze musí vracet časy ve stejném pásmu, v jakém počítá PHP, jinak se termíny kolem půlnoci posunou.
     * Když už pásma souhlasí, nic se nemění. Pojmenované pásmo má přednost před pevným posunem, protože
     * správně převádí i starší záznamy z druhé poloviny roku (letní/zimní čas).
     */
    private static function syncTimezone(PDO $pdo) {
        try {
            $dbOffset = (int)$pdo->query("SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())")->fetchColumn();
            if ($dbOffset * 60 === (int)date('Z')) {
                return;
            }
            try {
                $pdo->exec("SET time_zone = " . $pdo->quote(date_default_timezone_get()));
            } catch (PDOException $e) {
                $pdo->exec("SET time_zone = " . $pdo->quote(date('P'))); // server nemá tabulky pásem
            }
        } catch (PDOException $e) {
            error_log('Nastavení časového pásma databáze selhalo: ' . $e->getMessage());
        }
    }
}
