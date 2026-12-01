<?php

namespace Sewaka\Core\Addons;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sewaka\Core\Addons\Models\Module;

/**
 * Daftar addon terpasang untuk boot aplikasi, disimpan sebagai file cache
 * (bootstrap/cache/sewaka-addons.php) dan dibangun ulang setiap operasi addon.
 */
class InstalledAddons
{
    public function __construct(private string $cacheFile) {}

    /** @return list<array{code: string, namespace: ?string, provider: ?string, path: string}> */
    public function load(): array
    {
        if (is_file($this->cacheFile)) {
            $data = require $this->cacheFile;

            return is_array($data) ? $data : [];
        }

        return $this->fromDatabase();
    }

    public function rebuild(): void
    {
        $entries = $this->fromDatabase();
        $dir = dirname($this->cacheFile);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $tmp = $this->cacheFile.'.'.bin2hex(random_bytes(4));
        file_put_contents($tmp, '<?php return '.var_export($entries, true).';'.PHP_EOL);
        rename($tmp, $this->cacheFile);

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->cacheFile, true);
        }
    }

    public function forget(): void
    {
        if (is_file($this->cacheFile)) {
            unlink($this->cacheFile);
        }
    }

    /** @return list<array{code: string, namespace: ?string, provider: ?string, path: string}> */
    private function fromDatabase(): array
    {
        try {
            if (! Schema::hasTable('modules')) {
                return [];
            }
        } catch (\Throwable) {
            return []; // database belum tersedia (mis. saat build)
        }

        // Query builder (bukan Eloquent): dipanggil saat fase register, sebelum Eloquent siap.
        $rows = DB::table('modules')->whereIn('state', Module::INSTALLED_STATES)->where('code', '!=', 'core')->get();
        $manifests = [];
        foreach ($rows as $row) {
            $manifests[$row->code] = Manifest::fromArray(json_decode($row->manifest, true), $row->path);
        }

        // urutan topologis supaya provider dependensi terdaftar lebih dulu
        $order = (new DependencyResolver($manifests))->installPlan(array_keys($manifests), ['core']);

        return array_map(fn (string $code) => [
            'code' => $code,
            'namespace' => $manifests[$code]->namespace,
            'provider' => $manifests[$code]->provider,
            'path' => $manifests[$code]->path,
        ], array_values(array_filter($order, fn ($c) => isset($manifests[$c]))));
    }
}
