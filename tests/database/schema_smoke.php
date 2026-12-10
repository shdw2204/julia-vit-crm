<?php
declare(strict_types=1);

$required = ['DB_HOST', 'DB_NAME', 'DB_USER'];
foreach ($required as $key) {
    if (getenv($key) === false || getenv($key) === '') {
        fwrite(STDERR, "Missing environment variable: {$key}\n");
        exit(2);
    }
}
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    getenv('DB_HOST'), getenv('DB_PORT') ?: '3306', getenv('DB_NAME'));
$pdo = new PDO($dsn, getenv('DB_USER'), getenv('DB_PASS') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$tables = ['users','students','student_contacts','student_notes','student_profile_history',
    'subjects','directions','subject_direction_rules','preparations','student_groups','group_memberships'];
$found = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$missing = array_values(array_diff($tables, $found));
if ($missing) {
    fwrite(STDERR, 'Missing tables: ' . implode(', ', $missing) . "\n");
    exit(1);
}
echo "OK: all 11 base tables exist.\n";
