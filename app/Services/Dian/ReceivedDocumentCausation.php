<?php

namespace App\Services\Dian;

use App\Models\Dian\ReceivedDocument;
use App\Models\Dian\SupplierProductMap;
use App\Models\Location;
use App\Models\PurchaseInvoice;
use App\Models\Tax;
use App\Models\ThirdParty;
use App\Services\Purchases\PurchaseInvoiceEngine;
use App\Services\Purchases\PurchaseInvoiceNumberer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Convierte una factura recibida de la DIAN en una factura de compra.
 *
 * ---------------------------------------------------------------------
 * CAUSA EN BORRADOR, SIEMPRE
 * ---------------------------------------------------------------------
 *
 * La factura del proveedor trae SUS códigos, no los nuestros. En la primera
 * factura de un proveedor nuevo no hay nada emparejado, así que la
 * causación no puede saber qué producto es cada renglón. Tres salidas había:
 *
 *   - no causar hasta emparejarlo todo (nadie ve nada hasta que alguien se
 *     siente a emparejar);
 *   - crear productos automáticamente desde la descripción del proveedor
 *     (así se llena un catálogo de basura en dos meses);
 *   - causar en borrador dejando marcado lo que falta.
 *
 * Se eligió la tercera. La factura existe y se puede trabajar, los renglones
 * sin resolver se ven, y NO se deja contabilizar hasta resolverlos: un
 * renglón sin producto ni cuenta se contabilizaría contra la cuenta de gasto
 * por defecto (6135) sin que nadie se entere, y eso no se descubre hasta que
 * el kardex o el balance no cuadran meses después.
 *
 * ---------------------------------------------------------------------
 * LO QUE NO HACE
 * ---------------------------------------------------------------------
 *
 * No contabiliza, no mueve inventario y no paga. Causar es traer el
 * documento a la contabilidad como borrador; lo demás son decisiones del
 * usuario y pasan por el motor de compras de siempre.
 */
class ReceivedDocumentCausation
{
    public function __construct(
        protected ReceivedDocumentImporter $importador,
    ) {}

    /**
     * @return array{factura: PurchaseInvoice, sin_resolver: int}
     */
    public function causar(ReceivedDocument $documento, ?int $locationId = null): array
    {
        if ($documento->estaCausada()) {
            throw new RuntimeException(
                'Este documento ya se causó con la factura de compra #'.$documento->purchase_invoice_id.'.'
            );
        }

        if (ReceivedDocumentImporter::esNotaCredito($documento)) {
            throw new RuntimeException(
                'Es una nota crédito: resta de lo comprado. Causarla como factura de compra la sumaría.'
            );
        }

        $lineas = $this->importador->lineasNormalizadas($documento);

        if ($lineas === []) {
            throw new RuntimeException(
                'El documento no trae renglones utilizables. Revisa el detalle que entregó la DIAN: '
                .'sin cantidades no se puede costear ni inventariar nada.'
            );
        }

        $empresa = $documento->company;

        if (! $empresa) {
            throw new RuntimeException('El documento no tiene empresa asociada.');
        }

        $sede = $this->resolverSede($documento, $locationId);

        if (! $sede) {
            throw new RuntimeException(
                'La empresa no tiene una sede activa, y una compra entra al inventario de alguna sede.'
            );
        }

        $proveedor = $this->resolverProveedor($documento);

        return DB::transaction(function () use ($documento, $empresa, $sede, $proveedor, $lineas) {
            $numerador = app(PurchaseInvoiceNumberer::class);

            $factura = PurchaseInvoice::create([
                'company_id' => $empresa->id,
                'kind' => PurchaseInvoice::KIND_INVOICE,
                'location_id' => $sede->id,
                'third_party_id' => $proveedor->id,
                'prefix' => 'FC',
                'number' => $numerador->next($empresa, 'FC'),
                // El número del proveedor es el que importa para cruzar con
                // su factura; el nuestro es solo el consecutivo interno.
                'supplier_invoice_number' => $documento->folio ?: $documento->number,
                'date' => $documento->issue_date?->toDateString() ?? now()->toDateString(),
                'due_date' => $this->vencimientoDe($documento),
                'currency' => $documento->currency ?: 'COP',
                'status' => PurchaseInvoice::STATUS_DRAFT,
                'payment_status' => 'pendiente',
                'created_by_user_id' => Auth::id(),
                'cufe' => $documento->cufe,
                'description' => 'Causada de la DIAN — '.$documento->etiqueta(),
            ]);

            $sinResolver = 0;
            $numeroDeLinea = 1;

            foreach ($lineas as $linea) {
                $mapa = $this->mapaDe($documento, $proveedor, $linea['codigo']);

                if (! $mapa?->estaResuelto()) {
                    $sinResolver++;
                }

                $factura->lines()->create([
                    'line_number' => $numeroDeLinea++,
                    // Sin emparejar, los dos quedan en null: así es como se
                    // reconoce un renglón pendiente, y es lo que bloquea la
                    // contabilización.
                    'product_id' => $mapa?->product_id,
                    'account_id' => $mapa?->account_id,
                    'description' => $linea['descripcion'] !== ''
                        ? $linea['descripcion']
                        : ('Renglón '.$linea['codigo']),
                    'quantity' => $linea['cantidad'],
                    'unit_cost' => $linea['costo_unitario'],
                    'discount_percentage' => 0,
                    'discount_amount' => 0,
                    'tax_id' => $this->impuestoDe($empresa->id, $linea['tasa_iva']),
                    'tax_rate' => $linea['tasa_iva'],
                    'tax_amount' => $linea['iva'],
                    'subtotal' => $linea['base'],
                    'total' => round($linea['base'] + $linea['iva'], 2),
                ]);
            }

            // Los totales salen de los renglones. Sin esto el borrador se ve
            // en $0 hasta contabilizarlo y parece que se perdió la compra.
            app(PurchaseInvoiceEngine::class)->recalculateTotals($factura);

            $documento->update([
                'status' => ReceivedDocument::STATUS_CAUSADA,
                'purchase_invoice_id' => $factura->id,
                'third_party_id' => $proveedor->id,
                'causada_at' => now(),
                'causada_by_user_id' => Auth::id(),
            ]);

            return ['factura' => $factura->fresh('lines'), 'sin_resolver' => $sinResolver];
        });
    }

    /**
     * Todo de una vez: causar, emparejar y —si se pide— contabilizar.
     *
     * Va en una sola transacción: si contabilizar falla, tampoco queda la
     * factura a medio causar y se puede corregir y repetir sin limpiar nada.
     * Sirve igual para un documento nuevo y para uno que quedó en borrador.
     *
     * @param  array<int, array<string, mixed>>  $renglones  codigo, descripcion, product_id, account_id
     */
    public function procesar(
        ReceivedDocument $documento,
        array $renglones,
        ?string $vencimiento = null,
        bool $contabilizar = false,
    ): PurchaseInvoice {
        return DB::transaction(function () use ($documento, $renglones, $vencimiento, $contabilizar) {
            // Con bloqueo: dos clics seguidos no pueden causarla dos veces.
            $documento = ReceivedDocument::query()->lockForUpdate()->findOrFail($documento->id);

            $factura = $documento->estaCausada()
                ? $documento->purchaseInvoice
                : $this->causar($documento)['factura'];

            if (! $factura || $factura->status !== PurchaseInvoice::STATUS_DRAFT) {
                throw new RuntimeException('La factura de compra de este documento ya no está en borrador.');
            }

            $documento->refresh();

            foreach ($renglones as $renglon) {
                if (empty($renglon['product_id']) && empty($renglon['account_id'])) {
                    continue;
                }

                $this->emparejar(
                    $documento,
                    (string) $renglon['codigo'],
                    ! empty($renglon['product_id']) ? (int) $renglon['product_id'] : null,
                    ! empty($renglon['account_id']) ? (int) $renglon['account_id'] : null,
                    $renglon['descripcion'] ?? null,
                );
            }

            $factura->update(['due_date' => $vencimiento]);

            $motor = app(PurchaseInvoiceEngine::class);
            $motor->recalculateTotals($factura->refresh());

            return $contabilizar ? $motor->post($factura->refresh()) : $factura->refresh();
        });
    }

    /**
     * A qué va cada código, según lo ya emparejado: primero lo que tenga el
     * borrador y, si no, lo aprendido de ese proveedor.
     *
     * @return array<string, array{product_id: ?int, account_id: ?int}>
     */
    public function destinosConocidos(ReceivedDocument $documento): array
    {
        $destinos = [];

        $proveedorId = $documento->third_party_id ?: ThirdParty::query()
            ->where('company_id', $documento->company_id)
            ->where('document_number', $documento->supplier_document)
            ->value('id');

        if ($proveedorId) {
            $mapas = SupplierProductMap::query()
                ->where('company_id', $documento->company_id)
                ->where('third_party_id', $proveedorId)
                ->get();

            foreach ($mapas as $mapa) {
                $destinos[$mapa->supplier_code] = [
                    'product_id' => $mapa->product_id, 'account_id' => $mapa->account_id,
                ];
            }
        }

        $enBorrador = $documento->purchaseInvoice?->lines()->get()->keyBy('line_number');

        if ($enBorrador) {
            foreach ($this->importador->lineasNormalizadas($documento) as $i => $linea) {
                $renglon = $enBorrador->get($i + 1);

                if ($renglon && ($renglon->product_id || $renglon->account_id)) {
                    $destinos[$linea['codigo']] = [
                        'product_id' => $renglon->product_id, 'account_id' => $renglon->account_id,
                    ];
                }
            }
        }

        return $destinos;
    }

    /** El vencimiento que trae la factura, si es una fecha creíble. */
    public function vencimientoDe(ReceivedDocument $documento): ?string
    {
        try {
            $fecha = Carbon::parse((string) ($documento->payload['Fecha de Vencimiento'] ?? ''))->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        return ! empty($documento->payload['Fecha de Vencimiento'])
            && $documento->issue_date && $fecha->gte($documento->issue_date)
                ? $fecha->toDateString()
                : null;
    }

    /**
     * Deja aprendido que un código del proveedor es un producto nuestro (o
     * una cuenta de gasto), y lo aplica a la factura que ya se causó.
     *
     * Aplicarlo hacia atrás es la mitad del valor: si solo valiera para la
     * próxima factura, habría que emparejar y además corregir a mano la que
     * se está mirando.
     */
    public function emparejar(
        ReceivedDocument $documento,
        string $codigoDelProveedor,
        ?int $productId,
        ?int $accountId,
        ?string $descripcion = null,
    ): SupplierProductMap {
        if (! $documento->third_party_id) {
            throw new RuntimeException('El documento todavía no tiene proveedor asignado.');
        }

        if (! $productId && ! $accountId) {
            throw new RuntimeException(
                'Elige un producto o una cuenta contable: un renglón tiene que ir contra algo.'
            );
        }

        return DB::transaction(function () use ($documento, $codigoDelProveedor, $productId, $accountId, $descripcion) {
            $mapa = SupplierProductMap::updateOrCreate(
                [
                    'company_id' => $documento->company_id,
                    'third_party_id' => $documento->third_party_id,
                    'supplier_code' => $codigoDelProveedor,
                ],
                [
                    'product_id' => $productId,
                    'account_id' => $productId ? null : $accountId,
                    'supplier_description' => $descripcion,
                    'created_by_user_id' => Auth::id(),
                ],
            );

            $this->aplicarMapaALaFactura($documento, $codigoDelProveedor, $mapa);

            return $mapa;
        });
    }

    /**
     * Por qué esta factura causada todavía no se puede contabilizar, o null
     * si sí.
     */
    public function porQueNoSePuedeContabilizar(PurchaseInvoice $factura): ?string
    {
        $pendientes = $factura->lines()
            ->whereNull('product_id')
            ->whereNull('account_id')
            ->count();

        if ($pendientes === 0) {
            return null;
        }

        return sprintf(
            '%d renglón(es) sin emparejar. Hasta resolverlos no se puede contabilizar: '
            .'irían contra la cuenta de gasto por defecto sin que nadie se entere, y eso '
            .'no se descubre hasta que el inventario o el balance no cuadran.',
            $pendientes,
        );
    }

    /* ------------------------------------------------------------------ */

    /**
     * El proveedor, por NIT. Si no existe, se crea.
     *
     * Se crea con lo poco que trae la factura —NIT y razón social— y nada
     * más: inventarle dirección o régimen sería meter datos que nadie
     * verificó en la ficha de un tercero que después se usa para retenciones.
     *
     * Si el tercero ya existía como cliente, se le marca además como
     * proveedor en vez de crear un duplicado: es la misma empresa.
     */
    protected function resolverProveedor(ReceivedDocument $documento): ThirdParty
    {
        $nit = $documento->supplier_document;

        if (! $nit) {
            throw new RuntimeException(
                'El documento no trae el NIT del emisor, así que no se puede saber a quién se le compró.'
            );
        }

        $existente = ThirdParty::query()
            ->where('company_id', $documento->company_id)
            ->where('document_number', $nit)
            ->first();

        if ($existente) {
            if (! $existente->is_supplier) {
                $existente->update(['is_supplier' => true]);
            }

            return $existente;
        }

        return ThirdParty::create([
            'company_id' => $documento->company_id,
            'person_type' => 'juridica',
            'document_type' => 'nit',
            'document_number' => $nit,
            'name' => $documento->supplier_name ?: $nit,
            'is_supplier' => true,
            'is_customer' => false,
            'active' => true,
        ]);
    }

    protected function resolverSede(ReceivedDocument $documento, ?int $locationId): ?Location
    {
        if ($locationId) {
            $sede = Location::query()
                ->where('company_id', $documento->company_id)
                ->find($locationId);

            if ($sede) {
                return $sede;
            }
        }

        return Location::query()
            ->where('company_id', $documento->company_id)
            ->where('active', true)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();
    }

    protected function mapaDe(ReceivedDocument $documento, ThirdParty $proveedor, string $codigo): ?SupplierProductMap
    {
        if ($codigo === '') {
            return null;
        }

        return SupplierProductMap::query()
            ->where('company_id', $documento->company_id)
            ->where('third_party_id', $proveedor->id)
            ->where('supplier_code', $codigo)
            ->first();
    }

    /** Aplica un emparejamiento recién hecho a los renglones de la factura ya causada. */
    protected function aplicarMapaALaFactura(
        ReceivedDocument $documento,
        string $codigo,
        SupplierProductMap $mapa,
    ): void {
        $factura = $documento->purchaseInvoice;

        if (! $factura || $factura->status !== PurchaseInvoice::STATUS_DRAFT) {
            return;
        }

        // Qué renglones del documento llevan ese código del proveedor: se
        // identifican por posición, que es lo único estable —la descripción
        // puede repetirse entre renglones distintos—.
        $posiciones = [];

        foreach ($this->importador->lineasNormalizadas($documento) as $i => $linea) {
            if ($linea['codigo'] === $codigo) {
                $posiciones[] = $i + 1;
            }
        }

        if ($posiciones === []) {
            return;
        }

        $factura->lines()
            ->whereIn('line_number', $posiciones)
            ->update([
                'product_id' => $mapa->product_id,
                'account_id' => $mapa->account_id,
            ]);
    }

    /** El impuesto del catálogo que corresponde a esa tasa, si existe. */
    protected function impuestoDe(int $companyId, float $tasa): ?int
    {
        if ($tasa <= 0) {
            return null;
        }

        return Tax::query()
            ->where('company_id', $companyId)
            ->where('type', 'vat')
            ->where('rate', $tasa)
            ->where('is_active', true)
            ->value('id');
    }
}
