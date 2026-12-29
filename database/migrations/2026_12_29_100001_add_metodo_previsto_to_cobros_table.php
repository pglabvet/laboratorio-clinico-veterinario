<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Método con el que se espera cobrar un cobro que aún no tiene pagos.
     * Es solo informativo: no cuenta como pago. Los cobros existentes quedan sin definir.
     */
    public function up(): void
    {
        Schema::table('cobros', function (Blueprint $table) {
            $table->string('metodo_previsto', 20)->nullable(); // QR, Efectivo, Tarjeta
        });
    }

    public function down(): void
    {
        Schema::table('cobros', function (Blueprint $table) {
            $table->dropColumn('metodo_previsto');
        });
    }
};
