<?php

namespace Sewaka\Core\Tenancy;

use RuntimeException;

class MissingHotelContextException extends RuntimeException
{
    public function __construct(string $message = 'Hotel aktif belum ditetapkan; query data ber-scope hotel ditolak.')
    {
        parent::__construct($message);
    }
}
