<?php

declare(strict_types=1);

$path = base_path('.complimentary-report-accounts');
$input = is_file($path) ? file_get_contents($path) : '';
$hashes = explode(',', trim(is_string($input) ? $input : ''));
$valid = $hashes !== [''] && array_all($hashes, static fn (string $hash): bool => preg_match('/\A[0-9a-f]{64}\z/D', $hash) === 1);

return [
    'account_email_hashes' => $valid ? array_values(array_unique($hashes)) : [],
];
