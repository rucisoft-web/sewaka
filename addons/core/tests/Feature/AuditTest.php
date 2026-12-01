<?php

namespace Sewaka\Core\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Sewaka\Core\Audit\AuditChainVerifier;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Tests\TestCase;

class AuditTest extends TestCase
{
    public function test_entries_form_a_hash_chain_per_hotel(): void
    {
        $audit = $this->app->make(AuditLogger::class);
        $jkt = $this->makeHotel('JKT')->getKey();
        $bdg = $this->makeHotel('BDG')->getKey();

        $audit->record('pms.reservation.created', ['status' => ['from' => null, 'to' => 'confirmed']], ['hotel_id' => $jkt, 'subject_type' => 'pms.reservation', 'subject_id' => 'R1']);
        $audit->record('pms.reservation.updated', ['nights' => ['from' => 2, 'to' => 3]], ['hotel_id' => $jkt]);
        $this->app->make(HotelContext::class)->run($bdg, fn () => $audit->record('hk.room.cleaned'));
        $audit->record('core.platform.settings_changed');

        $rows = DB::table('audit_logs')->where('hotel_id', $jkt)->orderBy('id')->get();
        $this->assertSame(str_repeat('0', 64), $rows[0]->prev_hash);
        $this->assertSame($rows[0]->row_hash, $rows[1]->prev_hash);
        $this->assertSame('pms', $rows[0]->module_code);
        $this->assertSame('system', $rows[0]->actor_type);
        $this->assertSame(1, DB::table('audit_logs')->where('hotel_id', $bdg)->count());

        $verifier = $this->app->make(AuditChainVerifier::class);
        $this->assertSame(['ok' => true, 'checked' => 2, 'broken_id' => null], $verifier->verify($jkt));
        $this->assertTrue($verifier->verify($bdg)['ok']);
        $this->assertTrue($verifier->verify(null)['ok']);
    }

    public function test_secrets_are_redacted_before_storage(): void
    {
        $this->app->make(AuditLogger::class)->record('core.user.updated', ['password' => ['from' => 'lama', 'to' => 'baru'], 'name' => ['from' => 'A', 'to' => 'B']]);

        $changes = (string) DB::table('audit_logs')->value('changes');
        $this->assertStringNotContainsString('lama', $changes);
        $this->assertStringNotContainsString('baru', $changes);
        $this->assertStringContainsString('"B"', $changes);
    }

    public function test_tampering_is_detected(): void
    {
        $audit = $this->app->make(AuditLogger::class);
        $audit->record('core.a');
        $audit->record('core.b', ['amount' => ['from' => 100, 'to' => 200]]);
        $audit->record('core.c');
        $target = DB::table('audit_logs')->where('action', 'core.b')->value('id');

        if ($this->isMysql()) {
            // Di MySQL trigger menolak UPDATE/DELETE: tabel benar-benar append-only.
            try {
                DB::table('audit_logs')->where('id', $target)->update(['reason' => 'diubah']);
                $this->fail('UPDATE audit_logs seharusnya ditolak trigger.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
            $this->expectException(QueryException::class);
            DB::table('audit_logs')->where('id', $target)->delete();

            return;
        }

        DB::table('audit_logs')->where('id', $target)->update(['changes' => '{"amount":{"from":100,"to":999}}']);

        $result = $this->app->make(AuditChainVerifier::class)->verify(null);
        $this->assertFalse($result['ok']);
        $this->assertSame((int) $target, $result['broken_id']);
        $this->artisan('sewaka:audit:verify')->assertFailed();
    }
}
