<?php

namespace Sewaka\Core\Addons;

use Sewaka\Core\Addons\Exceptions\AddonException;

/**
 * Isi addon.json (padanan __manifest__.py Odoo, §2.3). Dibaca sebagai JSON,
 * tidak pernah dieksekusi, sehingga aman untuk memindai addon yang belum terpasang.
 */
final class Manifest
{
    /**
     * @param  list<string>  $depends
     * @param  list<string>  $data
     * @param  list<string>  $demo
     * @param  array<string, class-string>  $hooks
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly string $version,
        public readonly string $path,
        public readonly ?string $number,
        public readonly ?string $summary,
        public readonly ?string $category,
        public readonly bool $application,
        public readonly ?string $author,
        public readonly ?string $icon,
        public readonly string $sewaka,
        public readonly ?string $namespace,
        public readonly ?string $provider,
        public readonly array $depends,
        public readonly bool $autoInstall,
        public readonly bool $userUninstallable,
        public readonly string $tablePrefix,
        public readonly string $migrations,
        public readonly array $data,
        public readonly array $demo,
        public readonly array $hooks,
        public readonly array $phpExtensions,
        public readonly array $raw,
        public readonly string $accessLevels = 'data/access_levels.php',
    ) {}

    public static function fromDirectory(string $dir): self
    {
        $file = rtrim($dir, '/').'/addon.json';
        if (! is_file($file)) {
            throw new AddonException("addon.json tidak ditemukan di {$dir}");
        }

        try {
            $raw = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new AddonException("addon.json di {$dir} bukan JSON valid: {$e->getMessage()}");
        }

        return self::fromArray(is_array($raw) ? $raw : [], $dir);
    }

    /** @param  array<string, mixed>  $raw */
    public static function fromArray(array $raw, string $dir): self
    {
        $errors = [];
        foreach (['code', 'name', 'version'] as $field) {
            if (! isset($raw[$field]) || ! is_string($raw[$field]) || $raw[$field] === '') {
                $errors[] = "field '{$field}' wajib diisi";
            }
        }

        $code = (string) ($raw['code'] ?? '');
        if ($code !== '' && preg_match('/^[a-z][a-z0-9_]{1,39}$/', $code) !== 1) {
            $errors[] = "code '{$code}' hanya boleh huruf kecil, angka, garis bawah (2–40 karakter)";
        }
        if ($code !== '' && basename(rtrim($dir, '/')) !== $code) {
            $errors[] = "code '{$code}' harus sama dengan nama folder '".basename(rtrim($dir, '/'))."'";
        }
        if (isset($raw['version']) && preg_match('/^\d+\.\d+\.\d+$/', (string) $raw['version']) !== 1) {
            $errors[] = 'version harus berformat semver (mis. 1.0.0)';
        }
        if (isset($raw['depends']) && (! is_array($raw['depends']) || ! array_is_list($raw['depends']))) {
            $errors[] = 'depends harus berupa daftar kode addon';
        }
        $prefix = (string) ($raw['table_prefix'] ?? '');
        if ($code !== '' && $code !== 'core' && preg_match('/^[a-z][a-z0-9]*_$/', $prefix) !== 1) {
            $errors[] = "table_prefix wajib diisi dan diakhiri '_' (mis. 'pms_')";
        }

        if ($errors !== []) {
            throw new AddonException('Manifest '.($code ?: basename($dir)).' tidak valid: '.implode('; ', $errors));
        }

        return new self(
            code: $code,
            name: (string) $raw['name'],
            version: (string) $raw['version'],
            path: rtrim($dir, '/'),
            number: $raw['number'] ?? null,
            summary: $raw['summary'] ?? null,
            category: $raw['category'] ?? null,
            application: (bool) ($raw['application'] ?? false),
            author: $raw['author'] ?? null,
            icon: $raw['icon'] ?? null,
            sewaka: (string) ($raw['sewaka'] ?? '^1.0'),
            namespace: $raw['namespace'] ?? null,
            provider: $raw['provider'] ?? null,
            depends: array_values(array_map('strval', $raw['depends'] ?? [])),
            autoInstall: (bool) ($raw['auto_install'] ?? false),
            userUninstallable: (bool) ($raw['user_uninstallable'] ?? true),
            tablePrefix: $prefix,
            migrations: (string) ($raw['migrations'] ?? 'database/migrations'),
            data: array_values($raw['data'] ?? []),
            demo: array_values($raw['demo'] ?? []),
            hooks: (array) ($raw['hooks'] ?? []),
            phpExtensions: array_values($raw['external_dependencies']['php_ext'] ?? []),
            raw: $raw,
            accessLevels: (string) ($raw['access_levels'] ?? 'data/access_levels.php'),
        );
    }

    public function migrationsPath(): string
    {
        return $this->path.'/'.trim($this->migrations, '/');
    }

    /** File level akses addon (§5.7.2), atau null bila addon tidak mendefinisikannya. */
    public function accessLevelsFile(): ?string
    {
        $file = $this->path.'/'.ltrim($this->accessLevels, '/');

        return is_file($file) ? $file : null;
    }

    public function hash(): string
    {
        return hash('sha256', json_encode($this->raw, JSON_THROW_ON_ERROR));
    }

    /** Cocokkan field "sewaka" (mis. "^1.0") dengan versi Core. */
    public function isCompatibleWith(string $coreVersion): bool
    {
        if (preg_match('/^\^(\d+)\.(\d+)/', $this->sewaka, $m) !== 1) {
            return false;
        }

        [$major] = array_map('intval', explode('.', $coreVersion));

        return $major === (int) $m[1] && version_compare($coreVersion, $m[1].'.'.$m[2].'.0', '>=');
    }
}
