<?php

namespace Sewaka\Core\Identity;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Sewaka\Core\Support\Http\ProblemException;

/** Aturan kata sandi (§9.2): minimal 12 karakter, huruf + angka, opsional cek kebocoran (HIBP). */
class PasswordPolicy
{
    public function rule(): Password
    {
        $rule = Password::min((int) config('sewaka.auth.password_min_length', 12))->letters()->numbers();

        return config('sewaka.auth.check_breached_passwords') ? $rule->uncompromised() : $rule;
    }

    /** @throws ProblemException 422 validation_failed */
    public function assertValid(?string $password, string $field = 'password'): void
    {
        $validator = Validator::make([$field => $password], [$field => ['required', 'string', 'max:200', $this->rule()]], [], [$field => 'kata sandi']);
        if ($validator->fails()) {
            throw new ProblemException(422, 'validation_failed', 'Data tidak valid', $validator->errors()->first(), ['errors' => $validator->errors()->toArray()]);
        }
    }
}
