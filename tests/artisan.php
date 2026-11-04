<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput()));
