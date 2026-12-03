<?php

namespace Min\FileManager\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

trait CustomErrorMessage
{
    /**
     * Validation error response
     *
     * @param  Validator  $validator
     */
    protected function failedValidation(Validator $validator)
    {
        $message = (method_exists($this, 'message'))
            ? $this->container->call([$this, 'message'])
            : 'The given data was invalid.';

        throw new HttpResponseException(response()->json([
            'status'  => 'error',
            'code'    => 'validation_failed',
            'errors'  => $validator->errors(),
            'message' => $message,
        ], 422));
    }
}
