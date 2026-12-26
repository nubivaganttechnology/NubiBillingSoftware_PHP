<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductFieldDefinition extends Model
{
    public const GLOBAL_SCOPE_KEY = '__GLOBAL__';

    public const CATEGORY_SCOPE_KEY = '__CATEGORY__';

    public const ENTITY_PRODUCT = 'PRODUCT';

    public const ENTITY_VARIANT = 'VARIANT';

    public const SUPPORTED_ENTITY_TYPES = [
        self::ENTITY_PRODUCT,
        self::ENTITY_VARIANT,
    ];

    public const TYPE_TEXT = 'TEXT';

    public const TYPE_NUMBER = 'NUMBER';

    public const TYPE_DECIMAL = 'DECIMAL';

    public const TYPE_BOOLEAN = 'BOOLEAN';

    public const TYPE_DATE = 'DATE';

    public const TYPE_DROPDOWN = 'DROPDOWN';

    public const TYPE_MULTI_SELECT = 'MULTI_SELECT';

    public const SUPPORTED_TYPES = [
        self::TYPE_TEXT,
        self::TYPE_NUMBER,
        self::TYPE_DECIMAL,
        self::TYPE_BOOLEAN,
        self::TYPE_DATE,
        self::TYPE_DROPDOWN,
        self::TYPE_MULTI_SELECT,
    ];

    protected $table = 'product_field_definitions';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'business_id',
        'scope_key',
        'entity_type',
        'category_id',
        'subcategory_id',
        'subcategory_scope_key',
        'field_key',
        'field_label',
        'field_type',
        'is_required',
        'is_enabled',
        'validation_rules',
        'options',
        'display_order',
        'definition_version',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_required' => 'boolean',
        'is_enabled' => 'boolean',
        'validation_rules' => 'array',
        'options' => 'array',
        'display_order' => 'integer',
        'definition_version' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public static function scopeKeyFor(?string $businessId): string
    {
        $trimmed = $businessId !== null ? trim($businessId) : '';

        return $trimmed === '' ? self::GLOBAL_SCOPE_KEY : $trimmed;
    }

    public static function subcategoryScopeKeyFor(?string $subcategoryId): string
    {
        $trimmed = $subcategoryId !== null ? trim($subcategoryId) : '';

        return $trimmed === '' ? self::CATEGORY_SCOPE_KEY : $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (string) $this->id,
            'business_id' => $this->business_id !== null && $this->business_id !== '' ? (string) $this->business_id : null,
            'scope_type' => $this->business_id !== null && $this->business_id !== '' ? 'BUSINESS' : 'GLOBAL',
            'entity_type' => (string) $this->entity_type,
            'category_id' => (string) $this->category_id,
            'subcategory_id' => $this->subcategory_id !== null && $this->subcategory_id !== '' ? (string) $this->subcategory_id : null,
            'field_key' => (string) $this->field_key,
            'field_label' => (string) $this->field_label,
            'field_type' => (string) $this->field_type,
            'is_required' => (bool) $this->is_required,
            'is_enabled' => (bool) $this->is_enabled,
            'validation_rules' => is_array($this->validation_rules) ? $this->validation_rules : (object) [],
            'options' => is_array($this->options) ? array_values($this->options) : [],
            'display_order' => (int) $this->display_order,
            'definition_version' => (int) $this->definition_version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
