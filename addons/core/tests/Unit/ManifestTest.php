<?php

namespace Sewaka\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sewaka\Core\Addons\Exceptions\AddonException;
use Sewaka\Core\Addons\Manifest;

class ManifestTest extends TestCase
{
    private function raw(array $override = []): array
    {
        return array_merge([
            'code' => 'pms', 'name' => 'Front Office', 'version' => '1.2.0', 'sewaka' => '^1.0',
            'depends' => ['core'], 'table_prefix' => 'pms_',
        ], $override);
    }

    public function test_valid_manifest_is_parsed_with_defaults(): void
    {
        $m = Manifest::fromArray($this->raw(), '/srv/addons/pms');

        $this->assertSame('pms', $m->code);
        $this->assertSame(['core'], $m->depends);
        $this->assertTrue($m->userUninstallable);
        $this->assertFalse($m->autoInstall);
        $this->assertSame('/srv/addons/pms/database/migrations', $m->migrationsPath());
        $this->assertSame(64, strlen($m->hash()));
    }

    public function test_fixture_directory_is_readable(): void
    {
        $m = Manifest::fromDirectory(dirname(__DIR__).'/Fixtures/addons/bridge');

        $this->assertTrue($m->autoInstall);
        $this->assertSame(['alpha', 'beta'], $m->depends);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidManifests(): array
    {
        return [
            'tanpa nama' => [['name' => ''], "field 'name'"],
            'kode huruf besar' => [['code' => 'PMS'], 'huruf kecil'],
            'kode beda folder' => [['code' => 'hk'], 'nama folder'],
            'versi bukan semver' => [['version' => '1.0'], 'semver'],
            'depends bukan daftar' => [['depends' => ['a' => 'core']], 'depends'],
            'tanpa prefix tabel' => [['table_prefix' => ''], 'table_prefix'],
            'prefix tanpa garis bawah' => [['table_prefix' => 'pms'], 'table_prefix'],
        ];
    }

    #[DataProvider('invalidManifests')]
    public function test_invalid_manifest_is_rejected(array $override, string $message): void
    {
        $this->expectException(AddonException::class);
        $this->expectExceptionMessage($message);

        Manifest::fromArray($this->raw($override), '/srv/addons/pms');
    }

    public function test_core_does_not_need_table_prefix(): void
    {
        $m = Manifest::fromArray(['code' => 'core', 'name' => 'Core', 'version' => '1.0.0'], '/srv/addons/core');

        $this->assertSame('', $m->tablePrefix);
    }

    public function test_core_version_compatibility(): void
    {
        $m = Manifest::fromArray($this->raw(['sewaka' => '^1.2']), '/srv/addons/pms');

        $this->assertTrue($m->isCompatibleWith('1.2.0'));
        $this->assertTrue($m->isCompatibleWith('1.9.3'));
        $this->assertFalse($m->isCompatibleWith('1.1.9'));
        $this->assertFalse($m->isCompatibleWith('2.0.0'));
    }
}
