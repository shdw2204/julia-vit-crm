<?php

declare(strict_types=1);

require __DIR__ . '/../../scripts/deploy/staging-grants.php';

$database = 'kozer1234_julia_crm_test';
$accepted = [
    [
        'GRANT USAGE ON *.* TO `kozer1234_julia_crm_test`@`localhost`',
        'GRANT ALL PRIVILEGES ON `kozer1234_julia_crm_test`.* TO `kozer1234_julia_crm_test`@`localhost`',
    ],
    [
        'GRANT USAGE ON *.* TO `kozer1234_julia_crm_test`@`localhost`',
        'GRANT ALL PRIVILEGES ON `kozer1234\\_julia\\_crm\\_test`.* TO `kozer1234_julia_crm_test`@`localhost`',
    ],
];
foreach ($accepted as $grants) {
    if (! stagingGrantsAreScoped($grants, $database)) {
        fwrite(STDERR, "FAIL: expected staging grant format was rejected.\n");
        exit(1);
    }
}
$rejected = [
    ['GRANT ALL PRIVILEGES ON *.* TO `staging`@`localhost`'],
    ['GRANT ALL PRIVILEGES ON `kozer1234_julia_crm`.* TO `staging`@`localhost`'],
    [
        'GRANT USAGE ON *.* TO `staging`@`localhost`',
        'GRANT ALL PRIVILEGES ON `kozer1234_julia_crm_test`.* TO `staging`@`localhost` WITH GRANT OPTION',
    ],
    [
        'GRANT USAGE ON *.* TO `staging`@`localhost`',
        'GRANT ALL PRIVILEGES ON `kozer1234_julia_crm_test`.* TO `staging`@`localhost`',
        'GRANT SELECT ON `other_schema`.* TO `staging`@`localhost`',
    ],
];
foreach ($rejected as $grants) {
    if (stagingGrantsAreScoped($grants, $database)) {
        fwrite(STDERR, "FAIL: unsafe grant set was accepted.\n");
        exit(1);
    }
}
echo "OK: Sprinthost and escaped grants accepted; broad grants rejected.\n";
