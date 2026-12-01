<?php

namespace Sewaka\Core\Tests\Feature;

use Carbon\CarbonImmutable;
use Sewaka\Core\Contracts\Numbering\DocumentNumberGenerator;
use Sewaka\Core\Tests\TestCase;

class DocumentNumberingTest extends TestCase
{
    public function test_numbers_are_sequential_per_hotel_type_and_local_month(): void
    {
        $numbers = $this->app->make(DocumentNumberGenerator::class);
        $jkt = $this->makeHotel('JKT', 'Asia/Jakarta')->getKey();
        $bali = $this->makeHotel('DPS', 'Asia/Makassar')->getKey();

        $dec = CarbonImmutable::parse('2026-12-15 03:00:00', 'UTC');
        // 31 Des 18:30 UTC = 1 Jan 01:30 WIB → sudah periode Januari di Jakarta
        $newYear = CarbonImmutable::parse('2026-12-31 18:30:00', 'UTC');

        $this->assertSame('JKT-INV-202612-00001', $numbers->next($jkt, 'INV', $dec));
        $this->assertSame('JKT-INV-202612-00002', $numbers->next($jkt, 'INV', $dec));
        $this->assertSame('JKT-RCP-202612-00001', $numbers->next($jkt, 'RCP', $dec));
        $this->assertSame('DPS-INV-202612-00001', $numbers->next($bali, 'INV', $dec));
        $this->assertSame('JKT-INV-202701-00001', $numbers->next($jkt, 'INV', $newYear));
    }

    public function test_yearly_reset_and_custom_pattern(): void
    {
        config(['sewaka.numbering.default_reset' => 'yearly', 'sewaka.numbering.default_pattern' => '{DOC}/{YY}/{SEQ:3}']);
        $numbers = $this->app->make(DocumentNumberGenerator::class);
        $hotel = $this->makeHotel()->getKey();

        $this->assertSame('FO/26/001', $numbers->next($hotel, 'FO', CarbonImmutable::parse('2026-03-01', 'UTC')));
        $this->assertSame('FO/26/002', $numbers->next($hotel, 'FO', CarbonImmutable::parse('2026-11-01', 'UTC')));
    }
}
