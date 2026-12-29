<?php

namespace App\Exports;

use App\Models\Cobro;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class CobrosDetalleSheet implements FromArray, ShouldAutoSize, WithEvents, WithStrictNullComparison, WithTitle
{
    private int $totalRows = 0;

    private int $headerRow = 0;

    private const LAST_COL = 'L';

    private const COLOR = '14532D';

    public function __construct(
        private array $grupo,
        private string $titulo,
    ) {}

    public function title(): string
    {
        return $this->titulo;
    }

    public function array(): array
    {
        $vet = $this->grupo['veterinaria'];
        $resumen = $this->grupo['resumen'];
        $estados = $resumen['estados'];
        $rows = [];

        // Encabezado de la veterinaria
        $rows[] = [$vet->nombre ?? 'Sin veterinaria'];
        $rows[] = [implode('   |   ', [
            'Responsable: '.($vet->responsable ?? 'N/A'),
            "Cobros: {$resumen['cantidad']}",
            'Total: Bs '.number_format($resumen['total'], 2),
            'Pagado: Bs '.number_format($resumen['pagado'], 2),
            'Saldo: Bs '.number_format($resumen['saldo'], 2),
        ])];
        $rows[] = [implode('   |   ', [
            'Pendientes: '.$estados[Cobro::ESTADO_PENDIENTE],
            'Parciales: '.$estados[Cobro::ESTADO_PARCIAL],
            'Pagados: '.$estados[Cobro::ESTADO_PAGADO],
            'Exonerados: '.$estados[Cobro::ESTADO_EXONERADO],
        ])];

        // Header de columnas
        $this->headerRow = count($rows) + 1;
        $rows[] = [
            'Fecha',
            'Código',
            'Paciente',
            'Propietario',
            'Sucursal',
            'Examen',
            'Total (Bs)',
            'Pagado (Bs)',
            'Saldo (Bs)',
            'Método',
            'Estado',
            'Observación',
        ];

        // Datos
        foreach ($this->grupo['cobros'] as $cobro) {
            $rows[] = [
                $cobro->muestra->fecha_recepcion?->format('d/m/Y'),
                $cobro->muestra->codigo_muestra,
                $cobro->muestra->paciente_nombre,
                $cobro->muestra->propietario_nombre,
                $cobro->muestra->sucursal->nombre ?? 'N/A',
                $cobro->examen ?: '-',
                (float) $cobro->total,
                (float) $cobro->total_pagado,
                $cobro->exonerado ? 0 : $cobro->saldo,
                $cobro->metodo ?? '-',
                $cobro->estado,
                $cobro->observacion ?: '-',
            ];
        }

        $this->totalRows = count($rows);

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastCol = self::LAST_COL;
                $hr = $this->headerRow;

                // Título de la veterinaria, totales y estados (filas 1 a 3)
                foreach ([1, 2, 3] as $r) {
                    $sheet->mergeCells("A{$r}:{$lastCol}{$r}");
                }
                $sheet->getStyle('A1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => self::COLOR]],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F0FDF4']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'indent' => 1],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(24);
                $sheet->getStyle('A2')->applyFromArray([
                    'font' => ['size' => 9, 'color' => ['rgb' => '555555']],
                ]);
                $sheet->getStyle('A3')->applyFromArray([
                    'font' => ['size' => 9, 'bold' => true, 'color' => ['rgb' => self::COLOR]],
                ]);

                // Datos con bordes
                $sheet->getStyle("A{$hr}:{$lastCol}{$this->totalRows}")->applyFromArray([
                    'font' => ['size' => 9],
                    'alignment' => ['vertical' => Alignment::VERTICAL_TOP],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D0D5DD']]],
                ]);

                // Montos con 2 decimales
                $sheet->getStyle("G{$hr}:I{$this->totalRows}")
                    ->getNumberFormat()
                    ->setFormatCode('#,##0.00');

                // Centrar columnas cortas
                foreach (['A', 'B', 'E', 'J', 'K'] as $col) {
                    $sheet->getStyle("{$col}{$hr}:{$col}{$this->totalRows}")
                        ->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }

                // Textos largos: ancho fijo con salto de línea
                foreach (['F', 'L'] as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(false)->setWidth(40);
                    $sheet->getStyle("{$col}{$hr}:{$col}{$this->totalRows}")->getAlignment()->setWrapText(true);
                }

                // Header de columnas
                $sheet->getStyle("A{$hr}:{$lastCol}{$hr}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
            },
        ];
    }
}
