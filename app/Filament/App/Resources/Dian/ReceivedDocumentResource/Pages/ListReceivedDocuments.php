<?php

namespace App\Filament\App\Resources\Dian\ReceivedDocumentResource\Pages;

use App\Filament\App\Resources\Dian\ReceivedDocumentResource;
use App\Jobs\ExtraerDocumentosDian;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListReceivedDocuments extends ListRecords
{
    protected static string $resource = ReceivedDocumentResource::class;

    /**
     * El aviso de una extracción en curso.
     *
     * Se lee de la caché que publica el job: la pantalla no habla con el
     * proveedor, solo mira lo que el servidor va dejando anotado.
     */
    public function getSubheading(): string|Htmlable|null
    {
        $avance = ExtraerDocumentosDian::avance((int) auth()->user()?->company_id);

        if (! $avance) {
            return null;
        }

        return match ($avance['estado'] ?? '') {
            'running' => '⏳ Extracción en curso — '.($avance['mensaje'] ?? ''),
            'done' => '✅ Última extracción: '.($avance['mensaje'] ?? ''),
            'error' => '⚠️ La última extracción falló — '.($avance['mensaje'] ?? ''),
            default => null,
        };
    }

    /** Mientras algo esté corriendo, la pantalla se refresca sola. */
    protected function getPollingInterval(): ?string
    {
        $avance = ExtraerDocumentosDian::avance((int) auth()->user()?->company_id);

        return ($avance['estado'] ?? null) === 'running' ? '10s' : null;
    }
}
