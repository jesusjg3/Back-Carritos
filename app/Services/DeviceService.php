<?php

namespace App\Services;

use App\Models\UserDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeviceService
{
    public function registerExpoToken(int $userId, string $expoToken, ?string $deviceName)
    {
        return DB::transaction(function () use ($userId, $expoToken, $deviceName) {
            // A token moves between accounts when the same phone is used by another login, so it is
            // reassigned, but never silently: the previous owners are logged for abuse investigation.
            $previousOwnerIds = UserDevice::where('expo_token', $expoToken)
                ->where('user_id', '!=', $userId)
                ->pluck('user_id');

            if ($previousOwnerIds->isNotEmpty()) {
                Log::warning('Expo push token reassigned to another user', [
                    'new_user_id' => $userId,
                    'previous_user_ids' => $previousOwnerIds->all(),
                ]);
                UserDevice::where('expo_token', $expoToken)->where('user_id', '!=', $userId)->delete();
            }

            return UserDevice::updateOrCreate(
                [
                    'user_id' => $userId,
                    'expo_token' => $expoToken,
                ],
                [
                    'device_name' => $deviceName,
                    'is_active' => true,
                ]
            );
        });
    }
}
