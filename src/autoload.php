<?php

declare(strict_types=1);

// Development entry point. Debian installs its own static dependency loader.
$composer = __DIR__.'/../vendor/autoload.php';
if (is_file($composer)) {
    require_once $composer;
} else {
    require_once '/usr/share/php/Opis/JsonSchema/autoload.php';
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'MultiFlexi\\')) {
            $file = __DIR__.'/'.str_replace('\\', '/', $class).'.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
}
