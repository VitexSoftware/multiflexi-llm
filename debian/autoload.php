<?php

declare(strict_types=1);

/**
 * Static Debian loader. SPDX-License-Identifier: MIT
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'MultiFlexi\\Llm\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
require_once '/usr/share/php/Opis/JsonSchema/autoload.php';
