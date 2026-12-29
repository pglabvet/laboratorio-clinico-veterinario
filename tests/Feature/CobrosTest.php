<?php

use App\Livewire\Cobros\GestionarCobros;
use App\Livewire\Cobros\RegistrarCobroMuestra;
use App\Models\Cobro;
use App\Models\Muestra;
use App\Models\PagoCobro;
use App\Models\User;
use App\Services\CobroService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;

function crearSucursal(string $nombre): int
{
    return DB::table('sucursales')->insertGetId([
        'nombre' => $nombre,
        'codigo' => strtoupper($nombre),
        'direccion' => 'Calle 1',
        'telefono' => '70000000',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function crearMuestra(int $sucursalId, string $codigo = 'C260001'): Muestra
{
    $especieId = DB::table('especies')->insertGetId(['nombre' => 'Canino', 'created_at' => now(), 'updated_at' => now()]);
    $veterinariaId = DB::table('veterinarias')->insertGetId([
        'nombre' => 'Vet '.md5($codigo),
        'responsable' => 'Dr. Prueba',
        'email' => md5($codigo).'@vet.test',
        'direccion' => 'Calle 2',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return Muestra::create([
        'codigo_muestra' => $codigo,
        'paciente_nombre' => 'Firulais',
        'especie_id' => $especieId,
        'edad' => '2 años',
        'sexo' => 'M',
        'propietario_nombre' => 'Juan',
        'veterinaria_id' => $veterinariaId,
        'sucursal_id' => $sucursalId,
        'tipo_muestra' => 'Sangre',
        'fecha_recepcion' => now(),
        'estado' => Muestra::ESTADO_PENDIENTE,
    ]);
}

function usuarioConPermisos(array $permisos, ?int $sucursalId = null): User
{
    $user = User::factory()->create(['sucursal_id' => $sucursalId]);
    $user->givePermissionTo($permisos);

    return $user;
}

beforeEach(function () {
    $this->service = app(CobroService::class);
    $this->sucursalId = crearSucursal('Centro');
    $this->muestra = crearMuestra($this->sucursalId);
    $this->cobro = $this->service->crearParaMuestra($this->muestra);
});

test('la migración crea los permisos de cobros sin asignarlos a ningún rol', function () {
    $permisos = Permission::where('name', 'like', '%cobro%')->pluck('name');

    expect($permisos)->toHaveCount(11)
        ->and(DB::table('role_has_permissions')
            ->whereIn('permission_id', Permission::where('name', 'like', '%cobro%')->pluck('id'))
            ->count())->toBe(0);
});

test('un cobro nuevo queda pendiente y sin monto', function () {
    expect($this->cobro->estado)->toBe(Cobro::ESTADO_PENDIENTE)
        ->and((float) $this->cobro->total)->toBe(0.0)
        ->and($this->cobro->metodo)->toBeNull();
});

test('el estado se calcula según los pagos', function () {
    $this->service->actualizar($this->cobro, 120, 'Hemograma', null);
    expect($this->cobro->fresh()->estado)->toBe(Cobro::ESTADO_PENDIENTE);

    $this->service->registrarPago($this->cobro, 50, PagoCobro::METODO_QR);
    $cobro = $this->cobro->fresh();
    expect($cobro->estado)->toBe(Cobro::ESTADO_PARCIAL)
        ->and($cobro->saldo)->toBe(70.0)
        ->and($cobro->metodo)->toBe('QR');

    $this->service->registrarPago($this->cobro, 70, PagoCobro::METODO_EFECTIVO);
    $cobro = $this->cobro->fresh();
    expect($cobro->estado)->toBe(Cobro::ESTADO_PAGADO)
        ->and($cobro->metodo)->toBe('Mixto');
});

test('no se puede pagar más que el saldo ni bajar el total por debajo de lo pagado', function () {
    $this->service->actualizar($this->cobro, 100, null, null);
    $this->service->registrarPago($this->cobro, 60, PagoCobro::METODO_TARJETA);

    expect(fn () => $this->service->registrarPago($this->cobro, 50, PagoCobro::METODO_QR))
        ->toThrow(DomainException::class);

    expect(fn () => $this->service->actualizar($this->cobro, 50, null, null))
        ->toThrow(DomainException::class);
});

test('anular un pago lo deja en el historial y recalcula el estado', function () {
    $this->service->actualizar($this->cobro, 100, null, null);
    $pago = $this->service->registrarPago($this->cobro, 100, PagoCobro::METODO_EFECTIVO);

    $this->service->anularPago($pago, 'Monto equivocado');

    $cobro = $this->cobro->fresh();
    expect($cobro->estado)->toBe(Cobro::ESTADO_PENDIENTE)
        ->and((float) $cobro->total_pagado)->toBe(0.0)
        ->and($cobro->pagos()->count())->toBe(1)
        ->and($pago->fresh()->estaAnulado())->toBeTrue();
});

test('exonerar y quitar la exoneración', function () {
    $this->service->actualizar($this->cobro, 100, null, null);
    $this->service->registrarPago($this->cobro, 40, PagoCobro::METODO_QR);

    $this->service->exonerar($this->cobro->fresh(), 'Cortesía');
    expect($this->cobro->fresh()->estado)->toBe(Cobro::ESTADO_EXONERADO);

    expect(fn () => $this->service->registrarPago($this->cobro, 10, PagoCobro::METODO_QR))
        ->toThrow(DomainException::class);

    $this->service->quitarExoneracion($this->cobro->fresh());
    expect($this->cobro->fresh()->estado)->toBe(Cobro::ESTADO_PARCIAL);
});

test('sin permiso ver-cobros no se accede al módulo', function () {
    $this->actingAs(usuarioConPermisos([], $this->sucursalId));

    $this->get(route('cobros.index'))->assertForbidden();
});

test('con permiso ver-cobros se ve la tabla con sus columnas', function () {
    $this->actingAs(usuarioConPermisos(['ver-cobros'], $this->sucursalId));

    $this->get(route('cobros.index'))
        ->assertOk()
        ->assertSeeInOrder(['Fecha', 'Código', 'Paciente', 'Veterinaria', 'Sucursal', 'Examen', 'Total', 'Método', 'Estado', 'Observación', 'Acciones'])
        ->assertSee('C260001');
});

test('cada usuario ve solo los cobros de su sucursal salvo vista general', function () {
    $otraSucursal = crearSucursal('Norte');
    $otro = $this->service->crearParaMuestra(crearMuestra($otraSucursal, 'N260001'));

    $this->actingAs(usuarioConPermisos(['ver-cobros'], $this->sucursalId));
    Livewire::test(GestionarCobros::class)
        ->assertSee('C260001')
        ->assertDontSee('N260001');

    Permission::firstOrCreate(['name' => 'vista-general-sistema', 'guard_name' => 'web']);
    $this->actingAs(usuarioConPermisos(['ver-cobros', 'vista-general-sistema'], $this->sucursalId));
    Livewire::test(GestionarCobros::class)
        ->assertSee('C260001')
        ->assertSee('N260001');
});

test('los botones de acciones dependen de su permiso', function () {
    $this->actingAs(usuarioConPermisos(['ver-cobros'], $this->sucursalId));
    Livewire::test(GestionarCobros::class)
        ->assertDontSee('Registrar pago')
        ->call('abrirPago', $this->cobro->id)
        ->assertForbidden();

    $this->actingAs(usuarioConPermisos(['ver-cobros', 'registrar-pago-cobro'], $this->sucursalId));
    Livewire::test(GestionarCobros::class)
        ->assertSee('Registrar pago');
});

test('registrar pago desde la tabla', function () {
    $this->service->actualizar($this->cobro, 80, null, null);
    $this->actingAs(usuarioConPermisos(['ver-cobros', 'registrar-pago-cobro'], $this->sucursalId));

    Livewire::test(GestionarCobros::class)
        ->call('abrirPago', $this->cobro->id)
        ->assertSet('montoPago', '80.00')
        ->set('metodoPago', 'QR')
        ->call('guardarPago')
        ->assertHasNoErrors();

    expect($this->cobro->fresh()->estado)->toBe(Cobro::ESTADO_PAGADO);
});

test('no puede actuar sobre cobros de otra sucursal', function () {
    $otro = $this->service->crearParaMuestra(crearMuestra(crearSucursal('Sur'), 'S260001'));
    $this->actingAs(usuarioConPermisos(['ver-cobros', 'eliminar-cobros'], $this->sucursalId));

    expect(fn () => Livewire::test(GestionarCobros::class)->call('confirmarEliminar', $otro->id))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});

test('el formulario flotante guarda total y pago inicial', function () {
    $this->actingAs(usuarioConPermisos(['registrar-cobro-muestra'], $this->sucursalId));

    Livewire::test(RegistrarCobroMuestra::class, ['muestraId' => $this->muestra->id])
        ->assertSet('modalAbierto', true)
        ->assertSee('C260001')
        ->set('total', '150')
        ->set('montoPago', '50')
        ->set('metodoPago', 'Tarjeta')
        ->set('observacion', 'Paga el propietario')
        ->call('guardar')
        ->assertHasNoErrors()
        ->assertDispatched('cobro-muestra-cerrado');

    $cobro = $this->cobro->fresh();
    expect($cobro->estado)->toBe(Cobro::ESTADO_PARCIAL)
        ->and($cobro->saldo)->toBe(100.0)
        ->and($cobro->observacion)->toBe('Paga el propietario');
});

test('el formulario flotante no aparece sin permiso', function () {
    $this->actingAs(usuarioConPermisos([], $this->sucursalId));

    Livewire::test(RegistrarCobroMuestra::class, ['muestraId' => $this->muestra->id])
        ->assertSet('modalAbierto', false);
});

test('los permisos de cobros aparecen en su propia sección en roles', function () {
    Permission::firstOrCreate(['name' => 'ver-roles', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'crear-roles', 'guard_name' => 'web']);
    $this->actingAs(usuarioConPermisos(['ver-roles', 'crear-roles'], $this->sucursalId));

    Livewire::test(App\Livewire\Roles\GestionarRoles::class)
        ->call('crear')
        ->assertSeeInOrder(['cobros', 'anular-pago-cobro', 'editar-cobros', 'eliminar-cobros', 'exonerar-cobro']);
});

test('el filtro de método distingue un método, mixto y sin pago', function () {
    $qr = $this->service->crearParaMuestra(crearMuestra($this->sucursalId, 'C260002'));
    $mixto = $this->service->crearParaMuestra(crearMuestra($this->sucursalId, 'C260003'));
    foreach ([$qr, $mixto] as $cobro) {
        $this->service->actualizar($cobro, 100, null, null);
    }
    $this->service->registrarPago($qr, 30, PagoCobro::METODO_QR);
    $this->service->registrarPago($mixto, 30, PagoCobro::METODO_QR);
    $this->service->registrarPago($mixto, 30, PagoCobro::METODO_EFECTIVO);

    $usuario = usuarioConPermisos(['ver-cobros'], $this->sucursalId);
    $ids = fn ($metodo) => $this->service->consulta(['metodo' => $metodo], $usuario)->pluck('id')->all();

    expect($ids('QR'))->toBe([$qr->id])
        ->and($ids('Mixto'))->toBe([$mixto->id])
        ->and($ids('Sin pago'))->toBe([$this->cobro->id])
        ->and($ids('Tarjeta'))->toBe([]);

    $this->actingAs($usuario);
    Livewire::test(GestionarCobros::class)
        ->set('filtroMetodo', 'Mixto')
        ->assertSee('C260003')
        ->assertDontSee('C260002');
});

test('sin permiso exportar-cobros no se ve el botón ni se puede exportar', function () {
    $this->actingAs(usuarioConPermisos(['ver-cobros'], $this->sucursalId));

    Livewire::test(GestionarCobros::class)->assertDontSee('Exportar PDF');
    $this->get(route('cobros.exportar.pdf'))->assertForbidden();
    $this->get(route('cobros.exportar.excel'))->assertForbidden();
});

test('exporta cobros a PDF y Excel con los filtros', function () {
    $this->service->actualizar($this->cobro, 100, 'Hemograma', null);
    $this->service->registrarPago($this->cobro, 40, PagoCobro::METODO_QR);
    $this->actingAs(usuarioConPermisos(['ver-cobros', 'exportar-cobros'], $this->sucursalId));

    Livewire::test(GestionarCobros::class)->assertSee('Exportar PDF')->assertSee('Exportar Excel');

    $this->get(route('cobros.exportar.pdf', ['metodo' => 'QR']))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $this->get(route('cobros.exportar.excel', ['estado' => 'Parcial']))
        ->assertOk()
        ->assertDownload();
});

test('el PDF de cobros con cientos de registros no agota la memoria', function () {
    $muestra = collect($this->muestra->getAttributes())->except('id')->all();
    foreach (range(1, 400) as $i) {
        $muestraId = DB::table('muestras')->insertGetId([...$muestra, 'codigo_muestra' => "MASIVO{$i}"]);
        DB::table('cobros')->insert([
            'muestra_id' => $muestraId,
            'examen' => 'Hemograma',
            'total' => 100,
            'estado' => Cobro::ESTADO_PENDIENTE,
            'observacion' => 'Paga a fin de mes',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    $this->actingAs(usuarioConPermisos(['ver-cobros', 'exportar-cobros'], $this->sucursalId));

    gc_collect_cycles();
    memory_reset_peak_usage();
    $memoriaInicial = memory_get_usage();

    $this->get(route('cobros.exportar.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');

    expect((memory_get_peak_usage() - $memoriaInicial) / 1048576)->toBeLessThan(60);
});

describe('pago en grupo', function () {
    beforeEach(function () {
        // Uno pendiente, uno parcial, uno sin monto y uno exonerado
        $this->service->actualizar($this->cobro, 100, 'Hemograma', null);
        $this->parcial = $this->service->crearParaMuestra(crearMuestra($this->sucursalId, 'C260002'));
        $this->service->actualizar($this->parcial, 200, 'Hemograma', null);
        $this->service->registrarPago($this->parcial, 50, PagoCobro::METODO_QR);
        $this->sinMonto = $this->service->crearParaMuestra(crearMuestra($this->sucursalId, 'C260003'));
        $this->exonerado = $this->service->crearParaMuestra(crearMuestra($this->sucursalId, 'C260004'));
        $this->service->actualizar($this->exonerado, 80, 'Hemograma', null);
        $this->service->exonerar($this->exonerado->fresh(), 'Cortesía');
    });

    test('selecciona los pendientes del filtro y paga solo su saldo', function () {
        $usuario = usuarioConPermisos(['ver-cobros', 'pagar-cobros-en-grupo'], $this->sucursalId);
        $this->actingAs($usuario);

        Livewire::test(GestionarCobros::class)
            ->call('seleccionarPendientes')
            ->assertCount('seleccionados', 2)
            ->assertSee('2 cobros seleccionados')
            ->call('abrirPagoGrupal')
            ->assertSet('totalPagoGrupal', 250.0)
            ->set('metodoPagoGrupal', PagoCobro::METODO_EFECTIVO)
            ->call('guardarPagoGrupal')
            ->assertHasNoErrors()
            ->assertSet('modalPagoGrupal', false)
            ->assertSet('seleccionados', []);

        expect($this->cobro->fresh()->estado)->toBe(Cobro::ESTADO_PAGADO)
            ->and($this->parcial->fresh()->estado)->toBe(Cobro::ESTADO_PAGADO)
            ->and((float) $this->parcial->pagos()->reorder('id', 'desc')->first()->monto)->toBe(150.0)
            ->and($this->cobro->pagos()->first()->registrado_por)->toBe($usuario->id)
            ->and($this->sinMonto->pagos()->count())->toBe(0)
            ->and($this->exonerado->pagos()->count())->toBe(0);
    });

    test('la selección respeta el rango de fechas y se quita al cambiar un filtro', function () {
        $this->muestra->update(['fecha_recepcion' => now()->subMonth()]);
        $this->actingAs(usuarioConPermisos(['ver-cobros', 'pagar-cobros-en-grupo'], $this->sucursalId));

        Livewire::test(GestionarCobros::class)
            ->set('filtroDesde', now()->subDay()->format('Y-m-d'))
            ->call('seleccionarPendientes')
            ->assertSet('seleccionados', [(string) $this->parcial->id])
            ->set('filtroDesde', '')
            ->assertSet('seleccionados', []);
    });

    test('no paga cobros de otra sucursal aunque se envíe su id', function () {
        $ajeno = $this->service->crearParaMuestra(crearMuestra(crearSucursal('Norte'), 'N260001'));
        $this->service->actualizar($ajeno, 300, 'Hemograma', null);
        $this->actingAs(usuarioConPermisos(['ver-cobros', 'pagar-cobros-en-grupo'], $this->sucursalId));

        Livewire::test(GestionarCobros::class)
            ->set('seleccionados', [(string) $ajeno->id, (string) $this->cobro->id])
            ->call('abrirPagoGrupal')
            ->assertSet('totalPagoGrupal', 100.0)
            ->call('guardarPagoGrupal');

        expect($ajeno->pagos()->count())->toBe(0)
            ->and($this->cobro->pagos()->count())->toBe(1);
    });

    test('si un cobro cambia antes de confirmar no se paga ninguno', function () {
        $this->actingAs(usuarioConPermisos(['ver-cobros', 'pagar-cobros-en-grupo'], $this->sucursalId));

        $componente = Livewire::test(GestionarCobros::class)
            ->call('seleccionarPendientes')
            ->call('abrirPagoGrupal');
        $this->service->registrarPago($this->cobro, 100, PagoCobro::METODO_QR);

        $componente->call('guardarPagoGrupal')->assertHasErrors('metodoPagoGrupal');

        expect($this->parcial->fresh()->estado)->toBe(Cobro::ESTADO_PARCIAL)
            ->and($this->cobro->pagos()->count())->toBe(1);
    });

    test('sin el permiso no se ve ni se puede usar', function () {
        $this->actingAs(usuarioConPermisos(['ver-cobros', 'registrar-pago-cobro'], $this->sucursalId));

        Livewire::test(GestionarCobros::class)->assertDontSee('Seleccionar todos los pendientes');
        Livewire::test(GestionarCobros::class)->call('seleccionarPendientes')->assertForbidden();
        Livewire::test(GestionarCobros::class)
            ->set('seleccionados', [(string) $this->cobro->id])
            ->call('guardarPagoGrupal')
            ->assertForbidden();
    });
});

describe('editar método de pago', function () {
    beforeEach(function () {
        $this->service->actualizar($this->cobro, 200, 'Hemograma', null);
        $this->actingAs(usuarioConPermisos(['ver-cobros', 'editar-cobros'], $this->sucursalId));
    });

    test('corrige el método de cada pago sin cambiar montos ni estado', function () {
        $primero = $this->service->registrarPago($this->cobro, 50, PagoCobro::METODO_EFECTIVO);
        $segundo = $this->service->registrarPago($this->cobro, 150, PagoCobro::METODO_QR);

        Livewire::test(GestionarCobros::class)
            ->call('editar', $this->cobro->id)
            ->assertSee('Método del pago de Bs 50.00')
            ->set("metodosPorPago.{$primero->id}", PagoCobro::METODO_TARJETA)
            ->call('guardarEdicion')
            ->assertHasNoErrors()
            ->assertSet('modalEditar', false);

        expect($primero->fresh()->metodo)->toBe('Tarjeta')
            ->and($segundo->fresh()->metodo)->toBe('QR')
            ->and($this->cobro->pagos()->count())->toBe(2)
            ->and($this->cobro->fresh()->estado)->toBe('Pagado');
    });

    test('rechaza métodos no válidos y no toca pagos de otro cobro', function () {
        $pago = $this->service->registrarPago($this->cobro, 50, PagoCobro::METODO_EFECTIVO);
        $otro = $this->service->crearParaMuestra(crearMuestra($this->sucursalId, 'C260002'));
        $this->service->actualizar($otro, 100, 'Hemograma', null);
        $pagoAjeno = $this->service->registrarPago($otro, 100, PagoCobro::METODO_EFECTIVO);

        Livewire::test(GestionarCobros::class)
            ->call('editar', $this->cobro->id)
            ->set("metodosPorPago.{$pago->id}", 'Cheque')
            ->call('guardarEdicion')
            ->assertHasErrors("metodosPorPago.{$pago->id}")
            ->set("metodosPorPago.{$pago->id}", PagoCobro::METODO_QR)
            ->set("metodosPorPago.{$pagoAjeno->id}", PagoCobro::METODO_QR)
            ->call('guardarEdicion');

        expect($pago->fresh()->metodo)->toBe('QR')
            ->and($pagoAjeno->fresh()->metodo)->toBe('Efectivo');
    });

    test('en un cobro pendiente guarda el método previsto sin marcarlo como pagado', function () {
        $this->actingAs(usuarioConPermisos(['ver-cobros', 'editar-cobros', 'registrar-pago-cobro'], $this->sucursalId));

        Livewire::test(GestionarCobros::class)
            ->call('editar', $this->cobro->id)
            ->assertSet('metodoPrevisto', '')
            ->set('metodoPrevisto', PagoCobro::METODO_QR)
            ->call('guardarEdicion')
            ->assertHasNoErrors()
            ->assertSee('previsto')
            ->call('abrirPago', $this->cobro->id)
            ->assertSet('metodoPago', PagoCobro::METODO_QR);

        $cobro = $this->cobro->fresh();
        expect($cobro->metodo_previsto)->toBe('QR')
            ->and($cobro->estado)->toBe('Pendiente')
            ->and((float) $cobro->total_pagado)->toBe(0.0)
            ->and($cobro->pagos()->count())->toBe(0);
    });

    test('el método previsto se puede quitar y no acepta valores no válidos', function () {
        $this->cobro->fresh()->update(['metodo_previsto' => PagoCobro::METODO_QR]);

        Livewire::test(GestionarCobros::class)
            ->call('editar', $this->cobro->id)
            ->assertSet('metodoPrevisto', 'QR')
            ->set('metodoPrevisto', 'Cheque')
            ->call('guardarEdicion')
            ->assertHasErrors('metodoPrevisto')
            ->set('metodoPrevisto', '')
            ->call('guardarEdicion')
            ->assertHasNoErrors();

        expect($this->cobro->fresh()->metodo_previsto)->toBeNull();
    });
});

describe('Excel de cobros', function () {
    beforeEach(function () {
        $this->muestra->veterinaria->update(['nombre' => 'Clínica Veterinaria San Francisco Norte']);
        $this->service->actualizar($this->cobro, 200, 'Hemograma', null);
        $this->service->registrarPago($this->cobro, 200, PagoCobro::METODO_QR);

        // Nombre igual en los primeros 31 caracteres y con un símbolo que Excel no admite en hojas
        $otra = crearMuestra(crearSucursal('Norte'), 'N260001');
        $otra->veterinaria->update(['nombre' => 'Clínica Veterinaria San Francisco Sur']);
        $this->service->actualizar($this->service->crearParaMuestra($otra), 300, 'Urianálisis', null);
        $tercera = crearMuestra($this->sucursalId, 'C260002');
        $tercera->veterinaria->update(['nombre' => 'Pet/Care: 24h']);
        $this->service->crearParaMuestra($tercera);

        $this->actingAs(tap(usuarioConPermisos(['ver-cobros', 'exportar-cobros'], $this->sucursalId), function ($usuario) {
            Permission::firstOrCreate(['name' => 'vista-general-sistema', 'guard_name' => 'web']);
            $usuario->givePermissionTo('vista-general-sistema');
        }));

        $archivo = $this->get(route('cobros.exportar.excel'))->assertDownload()->baseResponse->getFile()->getPathname();
        $this->libro = IOFactory::load($archivo);
    });

    test('tiene una hoja de resumen y una por veterinaria', function () {
        expect($this->libro->getSheetNames())->toBe([
            'Resumen',
            'Clínica Veterinaria San Francis',
            'Clínica Veterinaria San Fra (2)',
            'Pet Care  24h',
        ]);

        $hojaSur = collect($this->libro->getSheet(2)->toArray())->flatten();
        expect($hojaSur)->toContain('N260001')->not->toContain('C260001');
    });

    test('el resumen agrupa los cobros por sucursal con su subtotal', function () {
        $filas = collect($this->libro->getSheet(0)->toArray());
        $desde = $filas->search(fn ($fila) => $fila[8] === '¿Pagado?') + 1;

        expect($filas->slice($desde)->map(fn ($fila) => $fila[4] ?: $fila[0])->values()->all())->toBe([
            'Centro', 'C260001', 'C260002', 'Subtotal Centro (2)',
            'Norte', 'N260001', 'Subtotal Norte (1)',
        ])->and($filas->keyBy(0)['Subtotal Centro (2)'][6])->toBe('200.00')
            ->and($filas->keyBy(0)['Subtotal Norte (1)'][7])->toBe('300.00');
    });

    test('el resumen muestra sucursal, examen y si se pagó, sin la hora', function () {
        $filas = collect($this->libro->getSheet(0)->toArray());
        $porCodigo = $filas->keyBy(4);

        expect($porCodigo['C260001'][1])->toBe('Centro')
            ->and($porCodigo['C260001'][2])->toBe('Hemograma')
            ->and($porCodigo['C260001'][8])->toBe('Sí')
            ->and($porCodigo['N260001'][1])->toBe('Norte')
            ->and($porCodigo['N260001'][8])->toBe('No')
            ->and($filas->keyBy(0)['Total (Bs)'][1])->toBe('500.00')
            ->and($filas->keyBy(0)['Saldo pendiente (Bs)'][1])->toBe('300.00')
            ->and(collect($porCodigo)->only(['C260001', 'N260001'])->pluck(5)->sort()->values()->all())->toBe(['200.00', '300.00']);

        foreach ($this->libro->getAllSheets() as $hoja) {
            expect(collect($hoja->toArray())->flatten()->implode(' '))->not->toMatch('/\\d{2}:\\d{2}/');
        }
    });
});
