<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
use App\Core\{Config, DB};

DB::exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$done = DB::col('SELECT name FROM migrations');
$dir = is_dir(BASE . '/../database/migrations') ? BASE . '/../database/migrations' : BASE . '/database/migrations';
foreach (glob("$dir/*.sql") as $f) {
    $n = basename($f);
    if (in_array($n, $done, true)) continue;
    // Migrations are plain statements ending in ";\n"; no procedures or triggers.
    foreach (preg_split('/;\s*\n/', file_get_contents($f)) as $sql) {
        $sql = trim(preg_replace('/^--.*$/m', '', $sql));
        if ($sql !== '') DB::pdo()->exec($sql);
    }
    DB::insert('migrations', ['name' => $n]);
    echo "applied $n\n";
}
echo "up to date\n";
