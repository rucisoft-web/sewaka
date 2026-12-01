<?php

namespace Sewaka\Core\Addons;

/** Diteruskan ke hook addon (pre/post install, uninstall, upgrade, retention). */
final class AddonContext
{
    public function __construct(
        public readonly Manifest $manifest,
        public readonly ?string $operationId = null,
        public readonly bool $keepData = true,
    ) {}
}
