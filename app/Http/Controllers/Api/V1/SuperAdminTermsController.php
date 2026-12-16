<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\PublishTermsRequest;
use App\Http\Requests\SuperAdmin\StoreTermsRequest;
use App\Http\Requests\SuperAdmin\UpdateTermsRequest;
use App\Http\Responses\ApiResponse;
use App\Models\TermsAndCondition;
use App\Services\MasterDataAuditService;
use App\Services\TermsHtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SuperAdminTermsController extends Controller
{
    public function __construct(
        protected MasterDataAuditService $auditService,
        protected TermsHtmlSanitizer $sanitizer
    ) {}

    /**
     * List all Terms & Conditions versions (drafts, published, archived).
     */
    public function index(): JsonResponse
    {
        $items = TermsAndCondition::query()
            ->orderByRaw("CASE status WHEN 'PUBLISHED' THEN 0 WHEN 'DRAFT' THEN 1 ELSE 2 END")
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (TermsAndCondition $item) => $item->toApiArray())
            ->values();

        $current = TermsAndCondition::currentPublished();

        return ApiResponse::success([
            'terms' => $items,
            'current' => $current?->toApiArray(),
        ], 'Terms & Conditions retrieved.');
    }

    /**
     * Return the currently published Terms & Conditions for Super Admin.
     */
    public function current(): JsonResponse
    {
        $current = TermsAndCondition::currentPublished();

        return ApiResponse::success([
            'terms' => $current?->toApiArray(),
        ], $current ? 'Current Terms & Conditions retrieved.' : 'No Terms & Conditions published yet.');
    }

    /**
     * Return historical published and archived Terms & Conditions versions.
     */
    public function history(): JsonResponse
    {
        $history = TermsAndCondition::query()
            ->whereIn('status', [TermsAndCondition::STATUS_PUBLISHED, TermsAndCondition::STATUS_ARCHIVED])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (TermsAndCondition $item) => $item->toApiArray())
            ->values();

        return ApiResponse::success([
            'history' => $history,
        ], 'Terms & Conditions history retrieved.');
    }

    /**
     * Create a new draft Terms & Conditions version.
     */
    public function store(StoreTermsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $sanitizedContent = $this->sanitizer->sanitize((string) $validated['content']);
        $userId = (string) $request->user()->id;

        $terms = DB::transaction(function () use ($validated, $sanitizedContent, $userId) {
            $terms = TermsAndCondition::create([
                'version' => $validated['version'],
                'title' => $validated['title'],
                'content' => $sanitizedContent,
                'status' => TermsAndCondition::STATUS_DRAFT,
                'published_at' => null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->auditService->log(
                'terms_and_conditions',
                (string) $terms->id,
                'CREATE',
                null,
                $terms->toApiArray()
            );

            return $terms;
        });

        return ApiResponse::success([
            'terms' => $terms->toApiArray(),
        ], 'Draft Terms & Conditions created.', 201);
    }

    /**
     * Update an existing draft Terms & Conditions version.
     */
    public function update(UpdateTermsRequest $request, string $id): JsonResponse
    {
        $terms = TermsAndCondition::query()->findOrFail($id);

        if (! $terms->isDraft()) {
            return ApiResponse::error(
                'Published or archived Terms & Conditions cannot be modified. Create a new draft version instead.',
                422,
                ['status' => ['Only draft terms can be edited.']],
                'TERMS_IMMUTABLE'
            );
        }

        $validated = $request->validated();
        $previousValues = $terms->toApiArray();
        $userId = (string) $request->user()->id;

        $terms = DB::transaction(function () use ($terms, $validated, $previousValues, $userId) {
            if (array_key_exists('version', $validated)) {
                $terms->version = $validated['version'];
            }
            if (array_key_exists('title', $validated)) {
                $terms->title = $validated['title'];
            }
            if (array_key_exists('content', $validated)) {
                $terms->content = $this->sanitizer->sanitize((string) $validated['content']);
            }
            $terms->updated_by = $userId;
            $terms->save();

            $this->auditService->log(
                'terms_and_conditions',
                (string) $terms->id,
                'UPDATE',
                $previousValues,
                $terms->toApiArray()
            );

            return $terms;
        });

        return ApiResponse::success([
            'terms' => $terms->toApiArray(),
        ], 'Draft Terms & Conditions updated.');
    }

    /**
     * Publish a draft Terms & Conditions version atomically, preserving prior published versions.
     */
    public function publish(PublishTermsRequest $request, string $id): JsonResponse
    {
        $userId = (string) $request->user()->id;

        $result = DB::transaction(function () use ($id, $userId) {
            $terms = TermsAndCondition::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            if (! $terms->isDraft()) {
                $code = $terms->isPublished() ? 'TERMS_ALREADY_PUBLISHED' : 'TERMS_IMMUTABLE';
                $message = $terms->isPublished()
                    ? 'This Terms & Conditions version is already published.'
                    : 'Archived Terms & Conditions cannot be republished. Create a new draft version instead.';

                return ['error' => ApiResponse::error($message, 422, ['status' => [$message]], $code)];
            }

            $sanitizedContent = $this->sanitizer->sanitize((string) $terms->content);
            if ($this->sanitizer->isEmpty($sanitizedContent)) {
                return [
                    'error' => ApiResponse::error(
                        'Cannot publish Terms & Conditions with empty content.',
                        422,
                        ['content' => ['Terms & Conditions content cannot be empty when publishing.']],
                        'EMPTY_TERMS_CONTENT'
                    ),
                ];
            }

            $previousPublished = TermsAndCondition::query()
                ->where('status', TermsAndCondition::STATUS_PUBLISHED)
                ->lockForUpdate()
                ->get();

            $archivedSummary = $previousPublished->map(fn (TermsAndCondition $item) => [
                'id' => (int) $item->id,
                'version' => $item->version,
                'status' => $item->status,
                'published_at' => $item->published_at?->toIso8601String(),
            ])->values()->all();

            foreach ($previousPublished as $prev) {
                $prev->status = TermsAndCondition::STATUS_ARCHIVED;
                $prev->updated_by = $userId;
                $prev->save();
            }

            $terms->content = $sanitizedContent;
            $terms->status = TermsAndCondition::STATUS_PUBLISHED;
            $terms->published_at = now();
            $terms->updated_by = $userId;
            $terms->save();

            $this->auditService->log(
                'terms_and_conditions',
                (string) $terms->id,
                'PUBLISH',
                ['archived_previous' => $archivedSummary],
                $terms->toApiArray()
            );

            return ['terms' => $terms->toApiArray()];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return ApiResponse::success([
            'terms' => $result['terms'],
        ], 'Terms & Conditions published successfully.');
    }
}
