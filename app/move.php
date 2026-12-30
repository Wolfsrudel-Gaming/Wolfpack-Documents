<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Umzug in den Betrieb ohne Webseite: Datenbank (MySQL oder SQLite) als SQLite-Datei und die hochgeladenen Dateien
 * in einem Archiv, das in den Ordner document_system/ entpackt wird. Liest nur; das laufende Portal bleibt unverändert.
 */
function export_ingame(string $dir, callable $log): string
{
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('PHP-Erweiterung pdo_sqlite fehlt (z. B. apt install php-sqlite3).');
    }
    if ($p = pending_migrations()) {
        throw new RuntimeException('Zuerst die Datenbank aktualisieren (php bin/sams migrate): ' . implode(', ', $p));
    }
    $dir = $dir !== '' ? rtrim($dir, '/') : storage_path('export', true);
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('Ordner nicht beschreibbar: ' . $dir);
    }
    $base = $dir . '/umzug-ingame-' . date('Ymd-His');
    $file = $base . '.sqlite';
    if (db_driver() === 'sqlite') {
        db()->exec('VACUUM INTO ' . db()->quote($file));
    } else {
        copy_to_sqlite($file, $log);
    }
    $tar = new PharData($base . '.tar');
    $tar->addFile($file, 'data/documents.sqlite');
    $n = 0;
    foreach (['attachments', 'photos'] as $sub) {
        foreach (is_dir(storage_path($sub, true)) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator(storage_path($sub, true), FilesystemIterator::SKIP_DOTS)) : [] as $f) {
            if ($f->isFile()) {
                $tar->addFile($f->getPathname(), 'data/storage/' . $sub . '/' . substr($f->getPathname(), strlen(storage_path($sub, true)) + 1));
                $n++;
            }
        }
    }
    unset($tar);
    unlink($file);
    chmod($base . '.tar', 0600); // enthält alle Akten
    $log($n . ' hochgeladene Datei(en) mitgenommen.');
    return $base . '.tar';
}

/** Leere SQLite-Datenbank mit denselben Migrationen anlegen und alle Tabellen übertragen. */
function copy_to_sqlite(string $file, callable $log): void
{
    $env = ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $file, 'PATH' => (string) getenv('PATH')] + getenv();
    $p = proc_open([PHP_BINARY, SAMS_ROOT . '/bin/sams', 'migrate'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, SAMS_ROOT, $env);
    $text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    if (proc_close($p) !== 0 || !is_file($file)) {
        throw new RuntimeException('Neue Datenbank konnte nicht angelegt werden: ' . trim($text));
    }
    $to = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $to->exec('PRAGMA journal_mode = DELETE');
    $to->exec('PRAGMA foreign_keys = OFF');
    $tables = $to->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    $have = db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    db()->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    db()->beginTransaction(); // einheitlicher Stand, auch wenn gerade jemand arbeitet
    $to->beginTransaction();
    $total = 0;
    foreach ($tables as $t) {
        $to->exec("DELETE FROM \"$t\"");
        if (!in_array($t, $have, true)) {
            continue;
        }
        $cols = array_intersect($to->query("PRAGMA table_info(\"$t\")")->fetchAll(PDO::FETCH_COLUMN, 1), db()->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN));
        $in = $to->prepare("INSERT INTO \"$t\" (\"" . implode('", "', $cols) . '") VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
        foreach (db()->query('SELECT `' . implode('`, `', $cols) . "` FROM `$t`", PDO::FETCH_NUM) as $row) {
            $in->execute($row);
            $total++;
        }
    }
    $to->commit();
    db()->rollBack();
    $bad = $to->query('PRAGMA foreign_key_check')->fetchAll();
    $log(count($tables) . ' Tabellen, ' . $total . ' Zeilen übertragen' . ($bad ? ', ' . count($bad) . ' Verweis(e) ohne Ziel (auch im Original so)' : '') . '.');
}
