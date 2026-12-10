<?php

declare(strict_types=1);

if ($argc !== 3) {
    throw new InvalidArgumentException('Usage: compare.php <source DB> <restored DB>');
}
$open = static fn (string $name) => new PDO(
    'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . $name . ';charset=utf8mb4',
    getenv('DB_USER'), getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$source = $open($argv[1]);
$restored = $open($argv[2]);
$tables = $source->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$version = $source->query('SELECT MAX(version) FROM migrations')->fetchColumn();
if (! is_string($version) || ! preg_match('/^[0-9-]+$/D', $version)) {
    throw new RuntimeException('Unexpected migration version format.');
}
$rows = 0;
foreach ($tables as $table) {
    $metadata = $source->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
    $columns = implode(', ', array_map(static fn ($c) => '`' . $c['Field'] . '`', $metadata));
    $keys = array_column(array_filter($metadata, static fn ($column) => $column['Key'] === 'PRI'), 'Field');
    $order = implode(', ', array_map(static fn ($key) => '`' . $key . '`', $keys));
    $filter = $table === 'migrations' ? "WHERE version <= '{$version}'" : '';
    $sql = "SELECT {$columns} FROM `{$table}` {$filter} ORDER BY {$order}";
    $before = $source->query($sql);
    $after = $restored->query($sql);
    while (($left = $before->fetch(PDO::FETCH_ASSOC)) !== false) {
        if ($left !== $after->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException("Old data changed in {$table}");
        }
        $rows++;
    }
    if ($after->fetch(PDO::FETCH_ASSOC) !== false) {
        throw new RuntimeException("Unexpected original rows in {$table}");
    }
}
echo 'OK: ' . count($tables) . ' tables, ' . $rows . ' original rows and all original column values preserved' . PHP_EOL;
