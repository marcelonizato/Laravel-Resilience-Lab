<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One completed HTTP request used for volume, errors, and latency.
 *
 * The route name is stored instead of the URL so order ids do not become metric labels.
 *
 * @property int $id
 * @property string $route_name
 * @property int $status_code
 * @property int $duration_ms
 * @property Carbon|null $created_at
 */
class HttpObservation extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'route_name',
        'status_code',
        'duration_ms',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
