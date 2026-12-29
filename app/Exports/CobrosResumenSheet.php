<?php

namespace App\Exports;

use App\Models\Cobro;
use App\Services\CobroService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class CobrosResumenSheet implements FromArray, ShouldAutoSize, WithEvents, WithStrictNullComparison, WithTitle
{
    private const LAST_COL = 'I';

    private const COLOR = '14532D';

    private int $filaGeneral = 0;

    private int $filaVeterinarias = 0;

    private int $filaCobros = 0;

    /** @var array<int, int> Filas con el título de cada sucursal */
    private array $filasSucursal = [];

    /** @var array<int, int> Filas con el subtotal de cada sucursal */
    private array $filasSubtotal = [];

    private int $totalRows = 0;

    public function __construct(
        private array $datos,
        private Collection $grupos,
    ) {}

    public function title(): string
    {
        return 'Resumen';
    }

    public function array(): array
    {
        $rows = [];

        $rows[] = [$this->datos['titulo']];
        $rows[] = ['Generado: '.now()->format('d/m/Y')];

        if ($this->datos['fechaDesde'] || $this->datos['fechaHasta']) {
            $desde = $this->datos['fechaDesde']
                ? \Carbon\Carbon::parse($this->datos['fechaDesde'])->format('d/m/Y')
                : 'Inicio';
            $hasta = $this->datos['fechaHasta']
                ? \Carbon\Carbon::parse($this->datos['fechaHasta'])->format('d/m/Y')
                : now()->format('d/m/Y');
            $rows[] = ["Período: {$desde} al {$hasta}"];
        }

        if ($this->datos['filtroEstado']) {
            $rows[] = ['Estado: '.$this->datos['filtroEstado']];
        }

        if ($this->datos['filtroMetodo']) {
            $rows[] = ['Método: '.$this->datos['filtroMetodo']];
        }

        $rows[] = [''];
        $this->filaGeneral = count($rows) + 1;
        $resumen = $this->datos['resumen'];
        $rows[] = ['RESUMEN GENERAL'];
        $rows[] = ['Total Veterinarias', $this->grupos->count()];
        $rows[] = ['Total Cobros', $resumen['cantidad']];
        $rows[] = ['Total (Bs)', $resumen['total']];
        $rows[] = ['Pagado (Bs)', $resumen['pagado']];
        $rows[] = ['Saldo pendiente (Bs)', $resumen['saldo']];
        foreach ($this->datos['porMetodo'] as $metodo => $monto) {
            $rows[] = ["Pagado con {$metodo} (Bs)", $monto];
        }

        $rows[] = [''];
        $this->filaVeterinarias = count($rows) + 1;
        $rows[] = ['Veterinaria', 'Cobros', 'Total (Bs)', 'Pagado (Bs)', 'Saldo (Bs)', 'Pendientes', 'Parciales', 'Pagados', 'Exonerados'];
        foreach ($this->grupos as $grupo) {
            $resumen = $grupo['resumen'];
            $rows[] = [
                $grupo['veterinaria']->nombre ?? 'Sin veterinaria',
                $resumen['cantidad'],
                $resumen['total'],
                $resumen['pagado'],
                $resumen['saldo'],
                $resumen['estados'][Cobro::ESTADO_PENDIENTE],
                $resumen['estados'][Cobro::ESTADO_PARCIAL],
                $resumen['estados'][Cobro::ESTADO_PAGADO],
                $resumen['estados'][Cobro::ESTADO_EXONERADO],
            ];
        }

        $rows[] = [''];
        $this->filaCobros = count($rows) + 1;
        $rows[] = ['Veterinaria', 'Sucursal', 'Examen', 'Fecha', 'Código', 'Total (Bs)', 'Pagado (Bs)', 'Saldo (Bs)', '¿Pagado?'];
        foreach ($this->cobrosPorSucursal() as $sucursal => $cobros) {
            $rows[] = [$sucursal];
            $this->filasSucursal[] = count($rows);

            foreach ($cobros as $cobro) {
                $rows[] = [
                    $this->nombreVeterinaria($cobro),
                    $sucursal,
                    $cobro->examen ?: '-',
                    $cobro->muestra->fecha_recepcion?->format('d/m/Y'),
                    $cobro->muestra->codigo_muestra,
                    (float) $cobro->total,
                    (float) $cobro->total_pagado,
                    $cobro->exonerado ? 0 : $cobro->saldo,
                    match ($cobro->estado) {
                        Cobro::ESTADO_PAGADO => 'Sí',
                        Cobro::ESTADO_PENDIENTE => 'No',
                        default => $cobro->estado,
                    },
                ];
            }

            $resumen = app(CobroService::class)->resumir($cobros);
            $rows[] = ["Subtotal {$sucursal} ({$resumen['cantidad']})", '', '', '', '', $resumen['total'], $resumen['pagado'], $resumen['saldo'], ''];
            $this->filasSubtotal[] = count($rows);
        }

        $this->totalRows = count($rows);

        return $rows;
    }

    /**
     * Cobros agrupados por sucursal y, dentro de cada una, ordenados por veterinaria.
     */
    private function cobrosPorSucursal(): Collection
    {
        return $this->datos['cobros']
            ->sortBy(fn ($cobro) => mb_strtolower($this->nombreVeterinaria($cobro)))
            ->groupBy(fn ($cobro) => $cobro->muestra->sucursal->nombre ?? 'Sin sucursal')
            ->sortKeys(SORT_NATURAL | SORT_FLAG_CASE);
    }

    private function nombreVeterinaria(Cobro $cobro): string
    {
        return $cobro->muestra->veterinaria->nombre ?? 'Sin veterinaria';
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastCol = self::LAST_COL;

                // Título, fecha, período y filtros
                for ($r = 1; $r < $this->filaGeneral - 1; $r++) {
                    $sheet->mergeCells("A{$r}:{$lastCol}{$r}");
                }
                $sheet->getStyle('A1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => self::COLOR]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F0FDF4']],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(24);

                // Resumen general
                $general = $this->filaGeneral;
                $sheet->getStyle("A{$general}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR]],
                ]);
                $sheet->getStyle('B'.($general + 1).':B'.($this->filaVeterinarias - 2))->applyFromArray([
                    'font' => ['bold' => true],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);
                $sheet->getStyle('B'.($general + 3).':B'.($this->filaVeterinarias - 2))
                    ->getNumberFormat()->setFormatCode('#,##0.00');

                // Tabla por veterinaria
                $finVeterinarias = $this->filaCobros - 2;
                $this->estiloTabla($sheet, $this->filaVeterinarias, $finVeterinarias);
                $sheet->getStyle("C{$this->filaVeterinarias}:E{$finVeterinarias}")
                    ->getNumberFormat()->setFormatCode('#,##0.00');

                // Tabla de cobros: sucursal, examen y si se pagó
                $this->estiloTabla($sheet, $this->filaCobros, $this->totalRows);
                $sheet->getStyle("F{$this->filaCobros}:H{$this->totalRows}")
                    ->getNumberFormat()->setFormatCode('#,##0.00');
                foreach (['D', 'E', 'I'] as $col) {
                    $sheet->getStyle("{$col}{$this->filaCobros}:{$col}{$this->totalRows}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }

                // Título y subtotal de cada sucursal
                foreach ($this->filasSucursal as $r) {
                    $sheet->mergeCells("A{$r}:{$lastCol}{$r}");
                    $sheet->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => self::COLOR]],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCFCE7']],
                    ]);
                }
                foreach ($this->filasSubtotal as $r) {
                    $sheet->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F5F7FA']],
                    ]);
                }

                // Examen puede ser largo: ancho fijo con salto de línea
                $sheet->getColumnDimension('C')->setAutoSize(false)->setWidth(40);
                $sheet->getStyle("C{$this->filaCobros}:C{$this->totalRows}")->getAlignment()->setWrapText(true);
            },
        ];
    }

    private function estiloTabla(Worksheet $sheet, int $encabezado, int $fin): void
    {
        $lastCol = self::LAST_COL;

        $sheet->getStyle("A{$encabezado}:{$lastCol}{$fin}")->applyFromArray([
            'font' => ['size' => 9],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D0D5DD']]],
        ]);
        $sheet->getStyle("A{$encabezado}:{$lastCol}{$encabezado}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
    }
}
