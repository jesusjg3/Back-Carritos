<?php

namespace Database\Seeders;

use App\Models\State;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StateSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        State::firstOrCreate(['id' => 1], ['state_name' => 'SOLICITADO']);
        State::firstOrCreate(['id' => 2], ['state_name' => 'ACEPTADO']);
        State::firstOrCreate(['id' => 3], ['state_name' => 'TERMINADO']);
        State::firstOrCreate(['id' => 4], ['state_name' => 'INICIADO']);
        State::firstOrCreate(['id' => 5], ['state_name' => 'CANCELADO']);
        State::firstOrCreate(['id' => 6], ['state_name' => 'EXPIRADO']);

        // Explicit ids do not advance the Postgres sequence: the next State::create() would collide with id 1.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('states', 'id'), (SELECT MAX(id) FROM states))");
        }
    }
}

