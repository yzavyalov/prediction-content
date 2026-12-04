<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class MarketResolutionRequest extends FormRequest
{
    public function authorize(): bool
    {
        /*
         * Authentication is handled by
         * VerifyWrangleResolutionSignature middleware.
         */

        return true;
    }

    public function rules(): array
    {
        return [
            'request_id' => [
                'required',
                'string',
                'uuid',
            ],

            'market_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'question' => [
                'required',
                'string',
                'max:5000',
            ],

            'description' => [
                'nullable',
                'string',
                'max:30000',
            ],

            'outcomes' => [
                'required',
                'array',
                'list',
                'min:2',
            ],

            'outcomes.*' => [
                'required',
                'array:id,title',
            ],

            'outcomes.*.id' => [
                'required',
                'integer',
                'min:1',
                'distinct',
            ],

            'outcomes.*.title' => [
                'required',
                'string',
                'max:2000',
            ],
        ];
    }

    public function resolutionData(): array
    {
        $validated = $this->validated();

        return [
            'request_id' => strtolower(
                $validated['request_id']
            ),

            'remote_market_id' => (int) $validated['market_id'],

            'question' => trim($validated['question']),

            'description' => isset($validated['description'])
                ? trim($validated['description'])
                : null,

            'outcomes' => array_map(
                static fn (array $outcome): array => [
                    'id' => (int) $outcome['id'],
                    'title' => trim($outcome['title']),
                ],
                $validated['outcomes']
            ),
        ];
    }

    protected function failedValidation(
        Validator $validator
    ): void {
        throw new HttpResponseException(
            response()->json([
                'message' => 'Invalid market resolution request.',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}
