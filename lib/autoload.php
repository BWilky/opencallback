<?php
/**
 * Loads the classes in lib/ (namespace FreePBX\modules\Opencallback).
 */
spl_autoload_register(function ($class) {
    $prefix = 'FreePBX\\modules\\Opencallback\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
