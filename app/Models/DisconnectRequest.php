<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DisconnectRequest extends Model
{
    use HasFactory;

    /** Cache list of driver ids whose disconnection an admin approved; the dashboard marks them "Desconexión Aprobada". */
    public const APPROVED_IDS_CACHE_KEY = 'driver.disconnect.approved_ids';

    protected $fillable = [
        'driver_id',
        'reason',
        'status',
    ];

    /**
     * Get the driver that made the request.
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }
}
