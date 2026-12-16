<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TermsAndCondition extends Model
{
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_PUBLISHED = 'PUBLISHED';
    public const STATUS_ARCHIVED = 'ARCHIVED';

    protected $table = 'terms_and_conditions';

    protected $fillable = [
        'version',
        'title',
        'content',
        'status',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function isDraft(): bool
    {
        return strtoupper((string) $this->status) === self::STATUS_DRAFT;
    }

    public function isPublished(): bool
    {
        return strtoupper((string) $this->status) === self::STATUS_PUBLISHED;
    }

    public static function currentPublished(): ?self
    {
        return static::query()
            ->published()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Public representation containing only non-sensitive published fields.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'version' => (string) $this->version,
            'title' => (string) $this->title,
            'content' => (string) $this->content,
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }

    /**
     * Full representation for Super Admin management endpoints.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (int) $this->id,
            'version' => (string) $this->version,
            'title' => (string) $this->title,
            'content' => (string) $this->content,
            'status' => strtoupper((string) $this->status),
            'published_at' => $this->published_at?->toIso8601String(),
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
