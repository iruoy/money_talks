<?php

use App\Kernel;

require __DIR__.'/bootstrap.php';

$kernel = new Kernel('dev', true);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
