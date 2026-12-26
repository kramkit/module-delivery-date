<?php

declare(strict_types=1);

$root = getenv('MAGENTO_ROOT') ?: getcwd();
if (!is_file($root . '/app/bootstrap.php')) {
    throw new RuntimeException('Set MAGENTO_ROOT to a Magento installation or run from the Magento root.');
}
require_once $root . '/app/bootstrap.php';
spl_autoload_register(static function (string $name): void {
    $prefix = 'KramKit\\DeliveryDate\\';
    if (str_starts_with($name, $prefix)) {
        $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($name, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
}, true, true);
