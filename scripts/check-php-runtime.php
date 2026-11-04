<?php

declare(strict_types=1);
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

// Artisan serve launches a PHP child without the parent's -c argument.
$child = new Process([PHP_BINARY, '-r',
    'echo json_encode(["ini"=>php_ini_loaded_file(),"pdo_pgsql"=>extension_loaded("pdo_pgsql"),"openssl"=>extension_loaded("openssl"),"bcmath"=>extension_loaded("bcmath")]);',
]);
$child->mustRun();
$runtime = json_decode($child->getOutput(), true, flags: JSON_THROW_ON_ERROR);
$passed = $runtime['ini'] === php_ini_loaded_file() && $runtime['pdo_pgsql'] && $runtime['openssl'] && $runtime['bcmath'];
echo json_encode(['child_runtime_matches' => $passed, ...$runtime], JSON_THROW_ON_ERROR).PHP_EOL;
exit($passed ? 0 : 1);
