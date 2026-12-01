<?php

namespace Sewaka\Core\Tests\Support;

use Sewaka\Core\Contracts\Approval\ApprovalHandler;
use Sewaka\Core\Contracts\Tenancy\HotelContext;

class TestApprovalHandler implements ApprovalHandler
{
    /** @var list<array{event: string, request: array<string, mixed>, hotel: ?string}> */
    public static array $calls = [];

    public static bool $fail = false;

    public function execute(array $request): void
    {
        if (self::$fail) {
            throw new \RuntimeException('Order sudah ditutup.');
        }
        self::$calls[] = ['event' => 'execute', 'request' => $request, 'hotel' => app(HotelContext::class)->current()];
    }

    public function closed(array $request, string $status): void
    {
        self::$calls[] = ['event' => $status, 'request' => $request, 'hotel' => app(HotelContext::class)->current()];
    }
}
