<?php

declare(strict_types=1);

// Loads the extension's classes without OpenCart's autoloader (OpenCart 4 maps class names to
// snake_case files and OpenCart 3 has none for namespaces). Same file in both builds:
//   VexPay\OpenCart\Core\*  → ../Core/   (the shared PHP core, copied by copy-core.mjs; never edit)
//   VexPay\OpenCart\Shell\* → ../Shell/  (what differs between OpenCart 3 and 4)
//   VexPay\OpenCart\*       → ./         (the shell logic both builds share)
if (!defined('VEXPAY_OPENCART_AUTOLOAD')) {
    define('VEXPAY_OPENCART_AUTOLOAD', true);
    spl_autoload_register(static function (string $class): void {
        $map = [
            'VexPay\\OpenCart\\Core\\' => __DIR__ . '/../Core/',
            'VexPay\\OpenCart\\Shell\\' => __DIR__ . '/../Shell/',
            'VexPay\\OpenCart\\' => __DIR__ . '/',
        ];
        foreach ($map as $prefix => $dir) {
            if (strncmp($class, $prefix, strlen($prefix)) === 0) {
                $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        }
    });
}
