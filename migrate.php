<?php
declare(strict_types=1);

// Never expose schema changes as an HTTP endpoint.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this migration from the PHP command line.');
}

$config = require __DIR__.'/config.php';
try {
    $pdo = new PDO(
        'mysql:host='.$config['db_host'].';port='.$config['db_port'].';dbname='.$config['db_name'].';charset=utf8mb4',
        $config['db_user'],
        $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
    foreach (glob(__DIR__.'/migrations/*.sql') as $migrationFile) {
    $source = file_get_contents($migrationFile);
    if ($source === false) {
        throw new RuntimeException('Migration SQL file could not be read.');
    }
    $source = preg_replace('/^--.*$/m', '', $source);
    $columnCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?');
    foreach (explode(';', $source) as $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }
        if (preg_match('/^ALTER TABLE ([a-z_]+) ADD COLUMN ([a-z_]+)/i', $statement, $match)) {
            $columnCheck->execute([$config['db_name'], $match[1], $match[2]]);
            if ((int)$columnCheck->fetchColumn() > 0) {
                echo 'Already present: '.$match[1].'.'.$match[2].PHP_EOL;
                continue;
            }
            $pdo->exec($statement);
            echo 'Added: '.$match[1].'.'.$match[2].PHP_EOL;
        } elseif (preg_match('/^ALTER TABLE ([a-z_]+) ADD (?:UNIQUE )?KEY ([a-z_]+)/i',$statement,$match)) {
            $index=$pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME=?');
            $index->execute([$config['db_name'],$match[1],$match[2]]);
            if(!(int)$index->fetchColumn())$pdo->exec($statement);
        } elseif (preg_match('/^ALTER TABLE ([a-z_]+) ADD CONSTRAINT ([a-z_]+)/i',$statement,$match)) {
            $constraint=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME=? AND CONSTRAINT_NAME=?');
            $constraint->execute([$config['db_name'],$match[1],$match[2]]);
            if(!(int)$constraint->fetchColumn())$pdo->exec($statement);
        } elseif (preg_match('/^(UPDATE attendance |CREATE TABLE IF NOT EXISTS |INSERT INTO event_categories|ALTER TABLE scan_logs MODIFY COLUMN )/',$statement)) {
            $pdo->exec($statement);
        } else {
            throw new RuntimeException('Unsupported migration statement.');
        }
    }
    }
    echo 'Massify migration complete. Existing users, passwords, sessions, and attendance records are preserved.'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Migration failed: '.$error->getMessage().PHP_EOL);
    fwrite(STDERR, 'Check MySQL and config.php. MySQL DDL commits independently; fix the error and rerun this idempotent command.'.PHP_EOL);
    exit(1);
}
