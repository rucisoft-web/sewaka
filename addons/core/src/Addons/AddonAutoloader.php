<?php

namespace Sewaka\Core\Addons;

/**
 * Autoloader PSR-4 untuk addon (§2.8): namespace dari addon.json dipetakan ke
 * folder src/ addon, sehingga menambah addon tidak memerlukan composer dump-autoload.
 */
class AddonAutoloader
{
    /** @var array<string, string> prefix namespace => direktori */
    private static array $map = [];

    private static bool $registered = false;

    public static function add(string $namespace, string $dir): void
    {
        self::$map[rtrim($namespace, '\\').'\\'] = rtrim($dir, '/').'/';

        if (! self::$registered) {
            spl_autoload_register([self::class, 'load']);
            self::$registered = true;
        }
    }

    public static function load(string $class): void
    {
        foreach (self::$map as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require_once $file;

                    return;
                }
            }
        }
    }

    public static function addManifest(Manifest $manifest): void
    {
        if ($manifest->namespace !== null && $manifest->code !== 'core') {
            self::add($manifest->namespace, $manifest->path.'/src');
        }
    }
}
