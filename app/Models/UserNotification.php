<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class UserNotification extends Model
{
    use HasUuids;

    protected $table = 'user_notifications';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'business_id',
        'category',
        'type',
        'title',
        'body',
        'target_screen',
        'data',
        'dedupe_key',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (string) $this->id,
            'user_id' => (string) $this->user_id,
            'business_id' => $this->business_id ? (string) $this->business_id : null,
            'category' => strtoupper((string) ($this->category ?: 'SYSTEM')),
            'type' => (string) ($this->type ?: 'general'),
            'title' => (string) $this->title,
            'body' => (string) $this->body,
            'target_screen' => $this->target_screen ? (string) $this->target_screen : null,
            'data' => is_array($this->data) ? $this->data : [],
            'is_read' => $this->read_at !== null,
            'read_at' => $this->read_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
