<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    if (!is_string($context['APP_ENV'] ?? null)) {
        throw new LogicException('APP_ENV must be a string.');
    }

    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
