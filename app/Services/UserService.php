<?php

namespace App\Services;

use App\Exceptions\DomainException;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Repositories\RolRepository;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

class UserService
{
    protected UserRepository $userRepo;
    protected RolRepository $rolRepo;
    protected SessionRevocationService $sessionRevocation;

    public function __construct(UserRepository $userRepo, RolRepository $rolRepo, SessionRevocationService $sessionRevocation)
    {
        $this->userRepo = $userRepo;
        $this->rolRepo = $rolRepo;
        $this->sessionRevocation = $sessionRevocation;
    }

    private function revokeDisabledAccount(User $user): void
    {
        $this->sessionRevocation->revokeUser(
            $user,
            DriverAccessService::CODE_ACCOUNT_INACTIVE,
            DriverAccessService::MESSAGE_ACCOUNT_INACTIVE
        );
    }

    private function assertCanBeDeactivated(User $user, array $data): void
    {
        $isDeactivating = $user->is_active && array_key_exists('is_active', $data) && !$data['is_active'];
        if ($isDeactivating) {
            $this->sessionRevocation->assertNoTripInProgress($user->id);
        }
    }

    private function revokeIfDeactivated(User $before, User $after): void
    {
        if ($before->is_active && !$after->is_active) {
            $this->revokeDisabledAccount($after);
        }
    }

    public function listUsers(int $perPage = 10, ?string $search = null, ?int $roleId = null, ?string $status = null, ?string $roleName = null)
    {
        return $this->userRepo->paginate($perPage, $search, $roleId, $status, $roleName);
    }

    public function createDriver(array $data)
    {
        $driverRole = $this->rolRepo->findByName('conductor');

        if (!$driverRole) {
            throw new DomainException('El rol de conductor no existe.');
        }

        $user = $this->userRepo->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'rol_id' => $driverRole->id,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->userRepo->find($user->id);
    }

    public function createPassenger(array $data)
    {
        $passengerRole = $this->rolRepo->findByName('pasajero');

        if (!$passengerRole) {
            throw new DomainException('El rol de pasajero no existe.');
        }

        $user = $this->userRepo->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'rol_id' => $passengerRole->id,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->userRepo->find($user->id);
    }

    public function createAdmin(array $data)
    {
        return DB::transaction(function () use ($data) {
            $adminRole = $this->rolRepo->findByName('admin');

            if (!$adminRole) {
                throw new DomainException('El rol de administrador no existe.');
            }

            $user = $this->userRepo->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'rol_id' => $adminRole->id,
                'is_active' => true,
            ]);

            if (isset($data['permissions']) && is_array($data['permissions'])) {
                $user->permissions()->sync($data['permissions']);
            }

            return $this->userRepo->find($user->id);
        });
    }

    public function toggleUserStatus(int $id, ?int $actingUserId = null)
    {
        if ($actingUserId === $id) {
            throw new DomainException('No puedes desactivar tu propia cuenta.');
        }
        if ($id === User::SUPER_ADMIN_ID) {
            throw new DomainException('No se puede alterar el estado del Super Administrador.');
        }
        $user = $this->userRepo->find($id);
        if ($user->rol?->rol_name === 'admin') {
            throw new DomainException('Las cuentas administrativas requieren permisos de administrador.');
        }
        if ($user->is_active) {
            $this->sessionRevocation->assertNoTripInProgress($id);
        }

        $toggledUser = $this->userRepo->toggleStatus($id);
        $this->revokeIfDeactivated($user, $toggledUser);
        return $toggledUser;
    }

    public function updateUser(int $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $target = $this->userRepo->find($id);
            if ($target->rol?->rol_name === 'admin') {
                throw new DomainException('Las cuentas administrativas requieren permisos de administrador.');
            }

            $allowedFields = ['name', 'email', 'password', 'is_active'];
            $updateData = array_intersect_key($data, array_flip($allowedFields));

            if (!empty($updateData['password'])) {
                $updateData['password'] = Hash::make($updateData['password']);
            }

            $this->assertCanBeDeactivated($target, $updateData);
            $updatedUser = $this->userRepo->update($id, $updateData);
            $this->revokeIfDeactivated($target, $updatedUser);

            return [
                'id' => $updatedUser->id,
                'name' => $updatedUser->name,
                'email' => $updatedUser->email,
                'role' => $updatedUser->rol->rol_name ?? null,
                'role_id' => $updatedUser->rol_id,
                'is_active' => $updatedUser->is_active,
                'permissions' => []
            ];
        });
    }

    public function updateAdmin(int $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            if ($id === User::SUPER_ADMIN_ID) {
                throw new DomainException('No se puede modificar la cuenta del Super Administrador.');
            }

            $admin = $this->userRepo->find($id);
            if ($admin->rol?->rol_name !== 'admin') {
                throw new DomainException('La cuenta seleccionada no es administrativa.');
            }

            $updateData = array_intersect_key($data, array_flip(['name', 'email', 'password', 'is_active']));
            if (!empty($updateData['password'])) {
                $updateData['password'] = Hash::make($updateData['password']);
            }

            $updatedAdmin = $this->userRepo->update($id, $updateData);
            $this->revokeIfDeactivated($admin, $updatedAdmin);
            if (array_key_exists('permissions', $data)) {
                $updatedAdmin->permissions()->sync($data['permissions'] ?? []);
            }

            $updatedAdmin->load(['rol', 'permissions']);
            return [
                'id' => $updatedAdmin->id,
                'name' => $updatedAdmin->name,
                'email' => $updatedAdmin->email,
                'role' => $updatedAdmin->rol->rol_name ?? null,
                'role_id' => $updatedAdmin->rol_id,
                'is_active' => $updatedAdmin->is_active,
                'permissions' => $updatedAdmin->permissions->pluck('name')->values()->all(),
            ];
        });
    }

    public function toggleAdminStatus(int $id, ?int $actingUserId = null)
    {
        if ($actingUserId === $id || $id === User::SUPER_ADMIN_ID) {
            throw new DomainException('No se puede alterar esta cuenta administrativa.');
        }

        $admin = $this->userRepo->find($id);
        if ($admin->rol?->rol_name !== 'admin') {
            throw new DomainException('La cuenta seleccionada no es administrativa.');
        }

        $toggledAdmin = $this->userRepo->toggleStatus($id);
        $this->revokeIfDeactivated($admin, $toggledAdmin);
        return $toggledAdmin;
    }

    public function deleteAdmin(int $id, ?int $actingUserId = null)
    {
        if ($actingUserId === $id || $id === User::SUPER_ADMIN_ID) {
            throw new DomainException('No se puede eliminar esta cuenta administrativa.');
        }

        $admin = $this->userRepo->find($id);
        if ($admin->rol?->rol_name !== 'admin') {
            throw new DomainException('La cuenta seleccionada no es administrativa.');
        }

        $deleted = $this->userRepo->delete($id);
        $this->revokeDisabledAccount($admin);
        return $deleted;
    }

    public function deleteUser(int $id, ?int $actingUserId = null)
    {
        if ($actingUserId === $id) {
            throw new DomainException('No puedes eliminar tu propia cuenta.');
        }
        if ($id === User::SUPER_ADMIN_ID) {
            throw new DomainException('No se puede eliminar la cuenta del Super Administrador.');
        }

        $user = $this->userRepo->find($id);
        if ($user->rol?->rol_name === 'admin') {
            throw new DomainException('Las cuentas administrativas requieren permisos de administrador.');
        }
        if ($user->assignment()->exists()) {
            throw new DomainException('No se puede eliminar el usuario porque tiene una asignación de conductor.');
        }

        $this->sessionRevocation->assertNoTripInProgress($id);

        $this->userRepo->delete($id);
        $this->revokeDisabledAccount($user);
        return true;
    }
}
