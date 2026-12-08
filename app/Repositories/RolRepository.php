<?php

namespace App\Repositories;

use App\Exceptions\DomainException;
use App\Models\Rol;

class RolRepository
{
    public function all()
    {
        return Rol::all();
    }

    public function find(int $id)
    {
        return Rol::find($id);
    }

    public function findByName(string $name)
    {
        return Rol::where('rol_name', $name)->first();
    }

    public function create(array $data)
    {
        return Rol::create($data);
    }

    public function update(int $id, array $data)
    {
        $rol = Rol::findOrFail($id);
        $rol->update($data);

        return $rol;
    }

    public function delete(int $id)
    {
        $rol = Rol::findOrFail($id);
        if ($rol->users()->exists()) {
            throw new DomainException('No se puede eliminar el rol porque tiene usuarios asignados.', DomainException::UNPROCESSABLE);
        }
        return $rol->delete();
    }
}



