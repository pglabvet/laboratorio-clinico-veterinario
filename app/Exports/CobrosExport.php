<?php

namespace App\Exports;

use App\Services\CobroService;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class CobrosExport implements WithMultipleSheets
{
    public function __construct(
        private array $datos,
    ) {}

    public function sheets(): array
    {
        $grupos = $this->datos['cobros']
            ->groupBy(fn ($cobro) => $cobro->muestra->veterinaria_id)
            ->map(fn ($cobros) => [
                'veterinaria' => $cobros->first()->muestra->veterinaria,
                'cobros' => $cobros,
                'resumen' => app(CobroService::class)->resumir($cobros),
            ])
            ->sortBy(fn ($grupo) => mb_strtolower($grupo['veterinaria']->nombre ?? 'Sin veterinaria'))
            ->values();

        $sheets = [new CobrosResumenSheet($this->datos, $grupos)];
        $titulosUsados = ['resumen'];

        // Una hoja por cada veterinaria
        foreach ($grupos as $grupo) {
            $titulo = $this->tituloHoja($grupo['veterinaria']->nombre ?? 'Sin veterinaria', $titulosUsados);
            $titulosUsados[] = mb_strtolower($titulo);
            $sheets[] = new CobrosDetalleSheet($grupo, $titulo);
        }

        return $sheets;
    }

    /**
     * Excel limita el nombre de hoja a 31 caracteres, no admite algunos símbolos y no permite repetidos.
     */
    private function tituloHoja(string $nombre, array $usados): string
    {
        $base = trim(str_replace(['*', ':', '/', '\\', '?', '[', ']'], ' ', $nombre), " '") ?: 'Sin veterinaria';
        $titulo = mb_substr($base, 0, 31);

        for ($i = 2; in_array(mb_strtolower($titulo), $usados, true); $i++) {
            $sufijo = " ({$i})";
            $titulo = mb_substr($base, 0, 31 - mb_strlen($sufijo)).$sufijo;
        }

        return $titulo;
    }
}
