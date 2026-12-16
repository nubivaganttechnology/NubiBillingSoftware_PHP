<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\TermsAndCondition;
use Illuminate\Http\JsonResponse;

class TermsController extends Controller
{
    /**
     * Return the latest published Terms & Conditions (public read-only endpoint).
     */
    public function current(): JsonResponse
    {
        $current = TermsAndCondition::currentPublished();

        if (! $current) {
            return ApiResponse::error(
                'No Terms & Conditions have been published yet.',
                404,
                null,
                'TERMS_NOT_PUBLISHED'
            );
        }

        return ApiResponse::success(
            $current->toPublicArray(),
            'Current Terms & Conditions retrieved.'
        );
    }
}
