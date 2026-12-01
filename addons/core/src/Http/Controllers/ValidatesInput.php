<?php

namespace Sewaka\Core\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Sewaka\Core\Support\Http\ProblemException;

trait ValidatesInput
{
    /** Validasi input; gagal → 422 validation_failed (problem+json). */
    protected function input(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            throw new ProblemException(422, 'validation_failed', 'Data tidak valid', $validator->errors()->first(), ['errors' => $validator->errors()->toArray()]);
        }

        return $validator->validated();
    }
}
