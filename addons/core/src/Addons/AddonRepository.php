<?php

namespace Sewaka\Core\Addons;

use Sewaka\Core\Addons\Exceptions\AddonException;

/** Memindai addons_paths dan membaca setiap addon.json. */
class AddonRepository
{
    /** @var array<string, string> folder => pesan error, dari pemindaian terakhir */
    public array $invalid = [];

    /** @param  list<string>  $paths */
    public function __construct(private array $paths) {}

    /** @return array<string, Manifest> */
    public function all(): array
    {
        $this->invalid = [];
        $found = [];

        foreach ($this->paths as $root) {
            foreach (glob(rtrim($root, '/').'/*/addon.json') ?: [] as $file) {
                $dir = dirname($file);
                try {
                    $manifest = Manifest::fromDirectory($dir);
                    if (isset($found[$manifest->code])) {
                        throw new AddonException("code '{$manifest->code}' dipakai lebih dari satu addon");
                    }
                    $found[$manifest->code] = $manifest;
                } catch (AddonException $e) {
                    $this->invalid[$dir] = $e->getMessage();
                }
            }
        }

        ksort($found);

        return $found;
    }

    public function find(string $code): ?Manifest
    {
        return $this->all()[$code] ?? null;
    }
}
