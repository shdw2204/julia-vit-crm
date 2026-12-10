<?php

declare(strict_types=1);

/** @param iterable<string> $grants */
function stagingGrantsAreScoped(iterable $grants, string $database): bool
{
    // At database level MySQL interprets bare "_" as a wildcard unless partial_revokes is enabled.
    // Always require escaped underscores so the policy also holds on ordinary shared hosting.
    $scope = ' ON `' . str_replace('_', '\_', $database) . '`.* TO ';
    $databaseGrant = '/^GRANT [A-Z_, ]+' . preg_quote($scope, '/') . '/';
    $scoped = false;
    foreach ($grants as $grant) {
        if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ') && ! str_contains($grant, ' WITH ')) {
            continue;
        }
        if (! preg_match($databaseGrant, $grant) || str_contains($grant, ' WITH ')) {
            return false;
        }
        $scoped = true;
    }

    return $scoped;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $database = $argv[1] ?? '';
    $grants = file('php://stdin', FILE_IGNORE_NEW_LINES);
    exit($database === 'kozer1234_julia_crm_test' && $grants !== false && stagingGrantsAreScoped($grants, $database) ? 0 : 1);
}
