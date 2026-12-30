<?php

namespace App\Console\Commands;

use App\Services\Dian\SupportDocumentActivator;
use Illuminate\Console\Command;

class ActivarDocumentoSoporte extends Command
{
    protected $signature = 'dian:activar-documento-soporte {empresa : ID de la empresa}';

    protected $description = 'Registra en el proveedor el ambiente, el software y la resolución del documento soporte';

    public function handle(SupportDocumentActivator $activador): int
    {
        try {
            foreach ($activador->activar((int) $this->argument('empresa')) as $paso => $respuesta) {
                $this->line("{$paso}: {$respuesta}");
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Listo: la empresa ya puede enviar documentos soporte.');

        return self::SUCCESS;
    }
}
