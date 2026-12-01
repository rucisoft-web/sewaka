<?php

namespace Sewaka\Core\Support\Exceptions;

use RuntimeException;

class VersionConflictException extends RuntimeException
{
    public function __construct(public readonly ?int $currentVersion = null)
    {
        parent::__construct('Data sudah diubah pengguna lain. Muat ulang lalu coba lagi.');
    }
}
