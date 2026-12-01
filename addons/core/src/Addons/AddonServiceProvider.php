<?php

namespace Sewaka\Core\Addons;

use Illuminate\Support\ServiceProvider;
use Sewaka\Core\Approval\ApprovalHandlers;
use Sewaka\Core\Contracts\Approval\ApprovalHandler;
use Sewaka\Core\Contracts\Outbox\EventHandler;
use Sewaka\Core\Outbox\EventSubscriptions;

/**
 * Kelas dasar service provider setiap addon (§2.4). Hanya didaftarkan
 * bila addon berstate terpasang; addon yang di-uninstall sama sekali tidak dimuat.
 */
abstract class AddonServiceProvider extends ServiceProvider
{
    /**
     * Konsumen event outbox milik addon.
     *
     * @return array<string, array<string, class-string<EventHandler>>>
     *                                                                  [eventType => [consumerName => HandlerClass]]
     */
    public function eventSubscriptions(): array
    {
        return [];
    }

    /**
     * Pelaksana aksi maker-checker milik addon (§6.3).
     *
     * @return array<string, class-string<ApprovalHandler>> [action_code => HandlerClass]
     */
    public function approvalHandlers(): array
    {
        return [];
    }

    /** Tabel milik addon (wajib berprefiks table_prefix). Dipakai purge. */
    public function ownedTables(): array
    {
        return [];
    }

    public function boot(): void
    {
        $subscriptions = $this->app->make(EventSubscriptions::class);

        foreach ($this->eventSubscriptions() as $eventType => $consumers) {
            foreach ($consumers as $consumer => $handler) {
                $subscriptions->subscribe($eventType, $consumer, $handler);
            }
        }

        $approvals = $this->app->make(ApprovalHandlers::class);
        foreach ($this->approvalHandlers() as $action => $handler) {
            $approvals->register($action, $handler);
        }

        $this->bootAddon();
    }

    /** Tempat addon mendaftarkan rute, view, policy, dll. */
    protected function bootAddon(): void {}
}
