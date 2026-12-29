<?php

namespace App\Http\Controllers;

use App\Exports\CobrosExport;
use App\Models\Cobro;
use App\Models\PagoCobro;
use App\Services\CobroService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class CobrosExportController extends Controller
{
    private const MARGEN = 12;

    /** Columnas del PDF y su ancho en mm (suman el ancho útil de la hoja A4 horizontal). */
    private const COLUMNAS = [
        'Fecha' => 16,
        'Código' => 17,
        'Paciente' => 26,
        'Veterinaria' => 34,
        'Sucursal' => 22,
        'Examen' => 42,
        'Total' => 17,
        'Pagado' => 17,
        'Saldo' => 17,
        'Método' => 15,
        'Estado' => 17,
        'Observación' => 33,
    ];

    private const INDICE_CODIGO = 1;

    private const INDICES_MONTO = [6, 7, 8];

    private const INDICE_ESTADO = 10;

    private const COLORES_ESTADO = [
        Cobro::ESTADO_PAGADO => [22, 101, 52],
        Cobro::ESTADO_PARCIAL => [146, 64, 14],
        Cobro::ESTADO_PENDIENTE => [153, 27, 27],
        Cobro::ESTADO_EXONERADO => [30, 64, 175],
    ];

    /**
     * Obtener cobros con los mismos filtros de la tabla y su resumen.
     */
    private function obtenerDatos(Request $request, CobroService $cobroService): array
    {
        $fechaDesde = $request->fecha_desde ?: null;
        $fechaHasta = $request->fecha_hasta ?: null;
        $filtroEstado = $request->estado ?: null;
        $filtroMetodo = $request->metodo ?: null;

        $cobros = $cobroService->consulta([
            'buscar' => $request->buscar,
            'estado' => $filtroEstado,
            'metodo' => $filtroMetodo,
            'veterinaria_id' => $request->veterinaria_id,
            'sucursal_id' => $request->sucursal_id,
            'fecha_desde' => $fechaDesde,
            'fecha_hasta' => $fechaHasta,
        ], $request->user())
            ->with(['muestra.veterinaria', 'muestra.sucursal', 'pagosVigentes'])
            ->get();

        $resumen = $cobroService->resumir($cobros);
        $porEstado = collect($resumen['estados']);

        $porMetodo = collect(PagoCobro::METODOS)
            ->mapWithKeys(fn ($metodo) => [
                $metodo => $cobros->sum(fn ($c) => (float) $c->pagosVigentes->where('metodo', $metodo)->sum('monto')),
            ]);

        $titulo = 'Reporte de Cobros';

        return compact(
            'cobros',
            'resumen',
            'porEstado',
            'porMetodo',
            'titulo',
            'fechaDesde',
            'fechaHasta',
            'filtroEstado',
            'filtroMetodo',
        );
    }

    /**
     * Genera un nombre de archivo descriptivo.
     */
    private function generarNombreArchivo(array $datos, string $extension): string
    {
        $nombre = $datos['titulo'];
        if ($datos['fechaDesde'] || $datos['fechaHasta']) {
            $desde = $datos['fechaDesde'] ? \Carbon\Carbon::parse($datos['fechaDesde'])->format('d-m-Y') : 'inicio';
            $hasta = $datos['fechaHasta'] ? \Carbon\Carbon::parse($datos['fechaHasta'])->format('d-m-Y') : now()->format('d-m-Y');
            $nombre .= " ({$desde} al {$hasta})";
        }
        $nombre = preg_replace('/[^A-Za-z0-9áéíóúñÁÉÍÓÚÑ\s\-_()]/u', '', $nombre);
        $nombre = preg_replace('/\s+/', '-', trim($nombre));

        return "{$nombre}.{$extension}";
    }

    /**
     * Exportar a Excel (.xlsx)
     */
    public function exportarExcel(Request $request, CobroService $cobroService)
    {
        $datos = $this->obtenerDatos($request, $cobroService);

        return Excel::download(new CobrosExport($datos), $this->generarNombreArchivo($datos, 'xlsx'));
    }

    /**
     * Exportar a PDF usando TCPDF.
     *
     * No usa DomPDF porque guarda en memoria cada celda de la tabla y con
     * unos cientos de cobros supera el límite de memoria del servidor.
     */
    public function exportarPdf(Request $request, CobroService $cobroService)
    {
        ini_set('memory_limit', '512M');
        ini_set('max_execution_time', 120);

        $datos = $this->obtenerDatos($request, $cobroService);
        $filename = $this->generarNombreArchivo($datos, 'pdf');

        return response($this->construirPdf($datos)->Output('', 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
        ]);
    }

    private function construirPdf(array $datos): \TCPDF
    {
        $pdf = new \TCPDF('L', 'mm', 'A4', true, 'UTF-8');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(self::MARGEN, 10, self::MARGEN);
        $pdf->SetTitle($datos['titulo']);
        $pdf->AddPage();

        $this->dibujarTitulo($pdf, $datos);
        $this->dibujarResumen($pdf, $datos);
        $this->dibujarEncabezadoTabla($pdf);

        $anchos = array_values(self::COLUMNAS);
        $limiteInferior = $pdf->getPageHeight() - 15;

        foreach ($datos['cobros']->values() as $numero => $cobro) {
            $muestra = $cobro->muestra;
            $celdas = [
                $muestra->fecha_recepcion?->format('d/m/Y') ?? '-',
                $muestra->codigo_muestra,
                $muestra->paciente_nombre,
                $muestra->veterinaria->nombre ?? 'N/A',
                $muestra->sucursal->nombre ?? 'N/A',
                $cobro->examen ?: '-',
                number_format((float) $cobro->total, 2),
                number_format((float) $cobro->total_pagado, 2),
                $cobro->exonerado ? '-' : number_format($cobro->saldo, 2),
                $cobro->metodo ?? '-',
                $cobro->estado,
                $cobro->observacion ?: '-',
            ];

            // La fila toma la altura de su celda más larga para no recortar textos
            $alto = 0;
            foreach ($celdas as $i => $texto) {
                $alto = max($alto, $pdf->getStringHeight($anchos[$i], $texto));
            }

            if ($pdf->GetY() + $alto > $limiteInferior) {
                $pdf->AddPage();
                $this->dibujarEncabezadoTabla($pdf);
            }

            $numero % 2 === 0 ? $pdf->SetFillColor(255, 255, 255) : $pdf->SetFillColor(250, 251, 252);

            foreach ($celdas as $i => $texto) {
                $esEstado = $i === self::INDICE_ESTADO;
                $pdf->SetFont('helvetica', $i === self::INDICE_CODIGO || $esEstado ? 'B' : '', 7);
                $pdf->SetTextColor(...($esEstado ? self::COLORES_ESTADO[$texto] ?? [26, 26, 26] : [26, 26, 26]));
                $pdf->MultiCell($anchos[$i], $alto, $texto, 'B', $this->alineacion($i), true, 0);
            }
            $pdf->Ln($alto);
            $pdf->SetFont('helvetica', '', 7);
        }

        if ($datos['cobros']->isEmpty()) {
            $pdf->SetTextColor(153, 153, 153);
            $pdf->Cell(0, 12, 'No se encontraron cobros con los filtros seleccionados.', 0, 1, 'C');
        }

        $pdf->Ln(3);
        $pdf->SetFont('helvetica', '', 6);
        $pdf->SetTextColor(153, 153, 153);
        $pdf->Cell(0, 3, 'Laboratorio Clínico Veterinario - '.now()->format('d/m/Y H:i'), 0, 1, 'R');

        return $pdf;
    }

    private function dibujarTitulo(\TCPDF $pdf, array $datos): void
    {
        $pdf->SetFont('helvetica', 'B', 13);
        $pdf->SetTextColor(20, 83, 45);
        $pdf->Cell(0, 6, mb_strtoupper($datos['titulo']), 0, 1, 'C');
        $pdf->SetFont('helvetica', '', 9);
        $pdf->SetTextColor(51, 51, 51);
        $pdf->Cell(0, 4, 'Laboratorio Clínico Veterinario', 0, 1, 'C');

        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(85, 85, 85);

        if ($datos['fechaDesde'] || $datos['fechaHasta']) {
            $desde = $datos['fechaDesde'] ? \Carbon\Carbon::parse($datos['fechaDesde'])->format('d/m/Y') : 'Inicio';
            $hasta = $datos['fechaHasta'] ? \Carbon\Carbon::parse($datos['fechaHasta'])->format('d/m/Y') : now()->format('d/m/Y');
            $pdf->Cell(0, 4, "Período: {$desde} al {$hasta}", 0, 1, 'C');
        }

        $filtros = array_filter([
            $datos['filtroEstado'] ? "Estado: {$datos['filtroEstado']}" : null,
            $datos['filtroMetodo'] ? "Método: {$datos['filtroMetodo']}" : null,
        ]);
        if ($filtros) {
            $pdf->Cell(0, 4, implode(' · ', $filtros), 0, 1, 'C');
        }

        $pdf->SetDrawColor(20, 83, 45);
        $pdf->SetLineWidth(0.4);
        $pdf->Line(self::MARGEN, $pdf->GetY() + 2, $pdf->getPageWidth() - self::MARGEN, $pdf->GetY() + 2);
        $pdf->Ln(5);
    }

    private function dibujarResumen(\TCPDF $pdf, array $datos): void
    {
        $bs = fn ($monto) => 'Bs '.number_format($monto, 2);
        $resumen = $datos['resumen'];

        $filas = [
            [
                'Cobros' => $resumen['cantidad'],
                'Total' => $bs($resumen['total']),
                'Pagado' => $bs($resumen['pagado']),
                'Saldo pendiente' => $bs($resumen['saldo']),
            ],
            $datos['porEstado']->all(),
            $datos['porMetodo']->map($bs)->all(),
        ];

        $y = $pdf->GetY();
        $pdf->SetLineWidth(0.2);
        $pdf->SetFillColor(240, 253, 244);
        $pdf->SetDrawColor(208, 213, 221);
        $pdf->RoundedRect(self::MARGEN, $y, array_sum(self::COLUMNAS), 20, 1, '1111', 'DF');

        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetTextColor(20, 83, 45);
        $pdf->SetXY(self::MARGEN + 4, $y + 1);
        $pdf->Cell(0, 4, 'RESUMEN', 0, 1, 'L');

        foreach ($filas as $i => $fila) {
            $pdf->SetXY(self::MARGEN + 4, $y + 6 + $i * 4);
            foreach ($fila as $etiqueta => $valor) {
                $pdf->SetFont('helvetica', '', 7.5);
                $pdf->SetTextColor(85, 85, 85);
                $pdf->Cell(28, 4, "{$etiqueta}:", 0, 0, 'L');
                $pdf->SetFont('helvetica', 'B', 7.5);
                $pdf->SetTextColor(26, 26, 26);
                $pdf->Cell(36, 4, (string) $valor, 0, 0, 'L');
            }
        }

        $pdf->SetY($y + 23);
    }

    /**
     * Encabezado de la tabla; se repite en cada página y deja lista la fuente de las filas.
     */
    private function dibujarEncabezadoTabla(\TCPDF $pdf): void
    {
        $pdf->setCellPaddings(1, 0.7, 1, 0.7);
        $pdf->SetFont('helvetica', 'B', 6.5);
        $pdf->SetFillColor(20, 83, 45);
        $pdf->SetTextColor(255, 255, 255);

        foreach (array_keys(self::COLUMNAS) as $i => $titulo) {
            $pdf->Cell(self::COLUMNAS[$titulo], 5, mb_strtoupper($titulo), 0, 0, $this->alineacion($i), true);
        }
        $pdf->Ln();

        $pdf->SetFont('helvetica', '', 7);
        $pdf->SetDrawColor(224, 224, 224);
    }

    private function alineacion(int $columna): string
    {
        return in_array($columna, self::INDICES_MONTO, true) ? 'R' : 'L';
    }
}
