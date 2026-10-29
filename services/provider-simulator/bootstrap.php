<?php

/**
 * Registers the provider simulator classes without Composer.
 *
 * The simulator runs in its own container and must not depend on the Laravel application.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'ProviderSimulator\\';

    if (! str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__.'/src/'.str_replace('\\', '/', $relative).'.php';

    if (is_file($path)) {
        require $path;
    }
});
