<?php

namespace Tapp\FilamentFormBuilder\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\EloquentSortable\Sortable;
use Spatie\EloquentSortable\SortableTrait;
use Tapp\FilamentFormBuilder\Enums\FilamentFieldTypeEnum;
use Tapp\FilamentFormBuilder\Models\Traits\BelongsToTenant;

/**
 * @property int $id
 * @property string $label
 * @property FilamentFieldTypeEnum $type
 * @property array|null $options
 * @property array|null $rules
 * @property bool $is_hidden
 * @property int $order
 * @property-read FilamentForm $filamentForm
 */
class FilamentFormField extends Model implements Sortable
{
    use BelongsToTenant;
    use HasFactory;
    use SortableTrait;

    public $sortable = [
        'order_column_name' => 'order',
        'sort_when_creating' => true,
    ];

    protected $guarded = [];

    protected $casts = [
        'type' => FilamentFieldTypeEnum::class,
        'options' => 'array',
        'rules' => 'array',
        'schema' => 'array',
        'is_hidden' => 'boolean',
    ];

    /**
     * @param  Builder<FilamentFormField>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->where('is_hidden', false);
    }

    public function filamentForm(): BelongsTo
    {
        return $this->belongsTo(FilamentForm::class);
    }
}
