<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Permiso para pagar varios cobros a la vez.
     *
     * Solo se crea; no se asigna a ningún rol para no modificar la
     * configuración existente. Se asigna desde la gestión de Roles.
     */
    public function up(): void
    {
        Permission::firstOrCreate(['name' => 'pagar-cobros-en-grupo', 'guard_name' => 'web']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'pagar-cobros-en-grupo')->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
