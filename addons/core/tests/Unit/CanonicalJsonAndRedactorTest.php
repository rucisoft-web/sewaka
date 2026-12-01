<?php

namespace Sewaka\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sewaka\Core\Audit\AuditRedactor;
use Sewaka\Core\Support\CanonicalJson;

class CanonicalJsonAndRedactorTest extends TestCase
{
    public function test_canonical_json_ignores_key_order(): void
    {
        $a = ['b' => 1, 'a' => ['y' => 2, 'x' => 'é']];
        $b = ['a' => ['x' => 'é', 'y' => 2], 'b' => 1];

        $this->assertSame(CanonicalJson::encode($a), CanonicalJson::encode($b));
        $this->assertSame(CanonicalJson::hash($a), CanonicalJson::hash($b));
        $this->assertSame('{"a":{"x":"é","y":2},"b":1}', CanonicalJson::encode($a));
    }

    public function test_list_order_is_significant(): void
    {
        $this->assertNotSame(CanonicalJson::hash([1, 2]), CanonicalJson::hash([2, 1]));
    }

    public function test_redactor_masks_secrets_recursively(): void
    {
        $out = (new AuditRedactor)->redact([
            'name' => 'Budi',
            'password' => 'rahasia',
            'profile' => ['api_key' => 'abc', 'card_number' => '4111111111111111', 'city' => 'Bandung'],
            'totp_secret' => ['from' => 'x', 'to' => 'y'],
        ]);

        $this->assertSame('Budi', $out['name']);
        $this->assertSame('Bandung', $out['profile']['city']);
        $this->assertNotSame('rahasia', $out['password']);
        $this->assertNotSame('abc', $out['profile']['api_key']);
        $this->assertNotSame('4111111111111111', $out['profile']['card_number']);
        $this->assertStringNotContainsString('x', json_encode($out['totp_secret']));
    }
}
