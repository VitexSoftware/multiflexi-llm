<?php

declare(strict_types=1);

require_once __DIR__.'/../src/autoload.php';
if (!class_exists(\MultiFlexi\CredentialState::class)) {
    require_once '/usr/share/php/MultiFlexi/autoload.php';
}
require_once __DIR__.'/ServerTestCase.php';
