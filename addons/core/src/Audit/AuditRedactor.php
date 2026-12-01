<?php

namespace Sewaka\Core\Audit;

/**
 * Membuang rahasia dari data audit (§7.2): kata sandi, token, secret,
 * nomor kartu, CVV, PIN, secret TOTP tidak pernah tersimpan.
 */
class AuditRedactor
{
    public const MASK = '[DISARING]';

    /** @var list<string> */
    private array $patterns = ['password', 'secret', 'token', 'card_number', 'cvv', 'pin', 'totp', 'recovery_code', 'api_key'];

    public function redact(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && $this->isSensitive($key)) {
            return self::MASK;
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->redact($v, is_string($k) ? $k : $key);
            }

            return $out;
        }

        return $value;
    }

    private function isSensitive(string $key): bool
    {
        $key = strtolower($key);

        foreach ($this->patterns as $pattern) {
            if (str_contains($key, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
