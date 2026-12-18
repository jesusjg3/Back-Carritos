<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Trip extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'driver_id',
        'vehicle_id',
        'state_id',
        'origin_lat',
        'origin_lng',
        'origin_address',
        'destination_lat',
        'destination_lng',
        'destination_address',
        'distance',
        'passengers_count',
        'request_attempt',
        'cancel_reason',
        'accepted_at',
        'started_at',
        'finished_at',
    ];

    /**
     * Define las transformaciones de atributos para garantizar tipos de datos precisos.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'origin_lat' => 'float',
            'origin_lng' => 'float',
            'destination_lat' => 'float',
            'destination_lng' => 'float',
            'distance' => 'float',
            'passengers_count' => 'integer',
            'accepted_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function passengers()
    {
        return $this->belongsToMany(User::class, 'trip_passengers', 'trip_id', 'passenger_id')
                    ->withPivot('status', 'pickup_lat', 'pickup_lng', 'pickup_address', 'passengers_count')
                    ->withTimestamps()
                    ->orderBy('trip_passengers.created_at', 'asc');
    }

    public function tripPassengers()
    {
        return $this->hasMany(TripPassenger::class);
    }

    public function driver()
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    // A deleted vehicle keeps its trips: the history must still show which cart did them.
    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function state()
    {
        return $this->belongsTo(State::class);
    }

    public function ratings()
    {
        return $this->hasMany(TripRating::class);
    }
}
