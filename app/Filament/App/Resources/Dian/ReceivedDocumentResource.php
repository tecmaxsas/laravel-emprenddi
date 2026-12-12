<?php

namespace App\Filament\App\Resources\Dian;

use App\Filament\App\Resources\Dian\ReceivedDocumentResource\Pages;
use App\Filament\App\Resources\PurchaseInvoiceResource;
use App\Jobs\ExtraerDocumentosDian;
use App\Models\Account;
use App\Models\Dian\CompanyConfig;
use App\Models\Dian\ReceivedDocument;
use App\Models\Product;
use App\Services\Dian\ReceivedDocumentCausation;
use App\Services\Dian\ReceivedDocumentImporter;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * Las facturas que nos emitieron, traídas de la DIAN.
 *
 * Es la cara de compras de la facturación electrónica. Desde aquí se extrae
 * lo del mes, se revisa y se causa: cada documento se convierte en una
 * factura de compra en borrador.
 *
 * Solo aparece si la empresa tiene la facturación electrónica configurada:
 * sin el certificado y el token, el extractor no puede consultar nada y el
 * menú solo sería una promesa que no se cumple.
 */
class ReceivedDocumentResource extends Resource
{
    protected static ?string $model = ReceivedDocument::class;

    protected static ?string $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $navigationLabel = 'Facturas de compra DIAN';

    protected static ?string $modelLabel = 'Documento recibido';

    protected static ?string $pluralModelLabel = 'Documentos recibidos';

    protected static ?string $navigationGroup = 'Compras';

    protected static ?int $navigationSort = 25;

    protected static ?string $slug = 'dian/documentos-recibidos';

    public static function canAccess(): bool
    {
        if (! auth()->user()?->can('purchases.view')) {
            return false;
        }

        // Sin empresa registrada en la DIAN no hay con qué consultar.
        return CompanyConfig::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('company_registered', true)
            ->exists();
    }

    public static function canCreate(): bool
    {
        // No se crean a mano: llegan de la DIAN.
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('issue_date', 'desc')
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('Todavía no has traído nada de la DIAN')
            ->emptyStateDescription('Usa «Extraer de la DIAN» para traer las facturas que te emitieron en un rango de fechas.')
            ->columns([
                Tables\Columns\TextColumn::make('issue_date')
                    ->label('Fecha')->date('Y-m-d')->sortable(),

                Tables\Columns\TextColumn::make('folio')
                    ->label('Factura')->fontFamily('mono')->weight('semibold')
                    ->searchable()->placeholder('—'),

                Tables\Columns\TextColumn::make('supplier_name')
                    ->label('Proveedor')->limit(32)->searchable()->placeholder('—')
                    ->description(fn (ReceivedDocument $r) => $r->supplier_document),

                Tables\Columns\TextColumn::make('subtotal')->label('Base')->money('COP')->alignEnd()->toggleable(),
                Tables\Columns\TextColumn::make('tax_total')->label('IVA')->money('COP')->alignEnd()->toggleable(),
                Tables\Columns\TextColumn::make('total')->label('Total')->money('COP')->alignEnd()->weight('semibold'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => ReceivedDocument::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        ReceivedDocument::STATUS_CAUSADA => 'success',
                        ReceivedDocument::STATUS_IGNORADA => 'gray',
                        default => 'warning',
                    }),

                // Si las líneas no suman lo que dice la cabecera, causarlo
                // metería en la contabilidad un total que no es el de la
                // factura. Se avisa en la lista, no al final.
                Tables\Columns\IconColumn::make('cuadra')
                    ->label('Cuadra')
                    ->state(fn (ReceivedDocument $r) => app(ReceivedDocumentImporter::class)->cuadra($r))
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')->falseIcon('heroicon-o-exclamation-triangle')
                    ->trueColor('success')->falseColor('danger')
                    ->tooltip(fn (ReceivedDocument $r) => app(ReceivedDocumentImporter::class)->cuadra($r)
                        ? 'Las líneas suman lo que dice la cabecera.'
                        : 'Las líneas NO suman el subtotal del documento. Revísalo antes de causar.'),

                Tables\Columns\TextColumn::make('purchaseInvoice.id')
                    ->label('Factura de compra')
                    ->state(fn (ReceivedDocument $r) => $r->purchaseInvoice
                        ? $r->purchaseInvoice->prefix.'-'.$r->purchaseInvoice->number
                        : '—')
                    ->url(fn (ReceivedDocument $r) => $r->purchase_invoice_id
                        ? PurchaseInvoiceResource::getUrl('view', ['record' => $r->purchase_invoice_id])
                        : null)
                    ->fontFamily('mono')->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Estado')->options(ReceivedDocument::STATUSES),

                Tables\Filters\Filter::make('fechas')
                    ->form([
                        Forms\Components\DatePicker::make('desde')->label('Desde')->native(false),
                        Forms\Components\DatePicker::make('hasta')->label('Hasta')->native(false),
                    ])
                    ->query(fn ($query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $v) => $q->whereDate('issue_date', '>=', $v))
                        ->when($data['hasta'] ?? null, fn ($q, $v) => $q->whereDate('issue_date', '<=', $v))),
            ])
            ->headerActions([
                static::extraerAction(),
            ])
            ->actions([
                static::verDetalleAction(),
                static::causarAction(),
                static::emparejarAction(),
                static::ignorarAction(),
            ]);
    }

    /* ------------------------------------------------------------------ */

    /**
     * Lanza la extracción en segundo plano.
     *
     * No se espera aquí: el proveedor consulta la DIAN una vez por
     * documento y un mes tarda minutos. Además, su job solo avanza mientras
     * alguien lo consulta, así que el polling lo hace el servidor —si lo
     * hiciera el navegador, cerrar la pestaña dejaría la extracción a
     * medias sin que nadie se entere—.
     */
    protected static function extraerAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('extraer')
            ->label('Extraer de la DIAN')
            ->icon('heroicon-o-cloud-arrow-down')
            ->color('primary')
            ->visible(fn () => (bool) auth()->user()?->can('purchases.create'))
            ->modalHeading('Traer facturas de compra de la DIAN')
            ->modalDescription(new HtmlString(
                'Pega el enlace <code>User/AuthToken</code> que emite el portal de la DIAN y elige el rango. '
                .'El proceso corre en segundo plano: puedes seguir trabajando y lo verás aquí al terminar.'
            ))
            ->form([
                Forms\Components\Textarea::make('url')
                    ->label('URL de consulta por Token DIAN')
                    ->placeholder('https://catalogo-vpfe.dian.gov.co/User/AuthToken?pk=...')
                    ->required()
                    ->rows(2)
                    ->helperText('Tiene que ser del mismo ambiente (habilitación o producción) que la empresa.'),

                Forms\Components\Grid::make(3)->schema([
                    Forms\Components\Select::make('tipo')
                        ->label('Tipo de listado')->native(false)
                        ->options([
                            'Received' => 'Recibidos — los que me facturaron',
                            'Sent' => 'Enviados — los que yo emití',
                        ])
                        ->default('Received')
                        ->selectablePlaceholder(false)
                        ->helperText('Para causar compras: recibidos.'),

                    Forms\Components\DatePicker::make('desde')
                        ->label('Desde')->native(false)->required()->default(now()->startOfMonth()),

                    Forms\Components\DatePicker::make('hasta')
                        ->label('Hasta')->native(false)->required()->default(now()),
                ]),
            ])
            ->modalSubmitActionLabel('Extraer')
            ->action(function (array $data) {
                ExtraerDocumentosDian::dispatch(
                    (int) auth()->user()->company_id,
                    trim($data['url']),
                    $data['desde'],
                    $data['hasta'],
                    $data['tipo'] ?? 'Received',
                    auth()->id(),
                );

                Notification::make()->success()
                    ->title('Extracción lanzada')
                    ->body('Corre en segundo plano. Refresca esta pantalla en unos minutos para ver lo que llegó.')
                    ->send();
            });
    }

    /** El detalle que entregó la DIAN, renglón por renglón. */
    protected static function verDetalleAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('detalle')
            ->label('Detalle')
            ->icon('heroicon-o-list-bullet')
            ->color('gray')
            ->modalHeading(fn (ReceivedDocument $r) => 'Detalle de '.$r->etiqueta())
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->modalWidth('4xl')
            ->modalContent(fn (ReceivedDocument $r) => view(
                'filament.app.resources.dian.detalle-documento',
                [
                    'documento' => $r,
                    'lineas' => app(ReceivedDocumentImporter::class)->lineasNormalizadas($r),
                    'cuadra' => app(ReceivedDocumentImporter::class)->cuadra($r),
                ],
            ));
    }

    protected static function causarAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('causar')
            ->label('Causar')
            ->icon('heroicon-o-document-plus')
            ->color('success')
            ->visible(fn (ReceivedDocument $r) => $r->status === ReceivedDocument::STATUS_PENDING
                && auth()->user()?->can('purchases.create'))
            ->modalHeading(fn (ReceivedDocument $r) => 'Causar '.$r->etiqueta())
            ->modalDescription(function (ReceivedDocument $r) {
                $base = 'Se crea una factura de compra EN BORRADOR con los renglones de este documento. '
                    .'No se contabiliza ni mueve inventario: eso lo decides tú después.';

                return app(ReceivedDocumentImporter::class)->cuadra($r)
                    ? $base
                    : '⚠️ Las líneas de este documento NO suman el subtotal de la cabecera. '
                        .'Revisa el detalle antes de causarlo. '.$base;
            })
            ->modalSubmitActionLabel('Causar en borrador')
            ->action(function (ReceivedDocument $r) {
                try {
                    $resultado = app(ReceivedDocumentCausation::class)->causar($r);
                } catch (\Throwable $e) {
                    Notification::make()->danger()
                        ->title('No se pudo causar')->body($e->getMessage())->persistent()->send();

                    return;
                }

                $sinResolver = $resultado['sin_resolver'];

                Notification::make()
                    ->title('Factura de compra creada en borrador')
                    ->body($sinResolver > 0
                        ? "Quedan {$sinResolver} renglón(es) sin emparejar. Usa «Emparejar» para decir qué producto "
                            .'o qué cuenta es cada uno; hasta entonces no se puede contabilizar.'
                        : 'Todos los renglones quedaron emparejados: ya se puede contabilizar.')
                    ->{$sinResolver > 0 ? 'warning' : 'success'}()
                    ->persistent()
                    ->send();
            });
    }

    /**
     * Emparejar los códigos del proveedor con el catálogo propio.
     *
     * Lo que se elige aquí se aprende para ese proveedor y se aplica además
     * a la factura que ya se causó: si solo valiera para la próxima, habría
     * que emparejar y encima corregir a mano la que se está mirando.
     */
    protected static function emparejarAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('emparejar')
            ->label('Emparejar')
            ->icon('heroicon-o-link')
            ->color('warning')
            ->visible(fn (ReceivedDocument $r) => $r->estaCausada()
                && auth()->user()?->can('purchases.create'))
            ->modalHeading(fn (ReceivedDocument $r) => 'Emparejar los renglones de '.$r->etiqueta())
            ->modalDescription('Dile al sistema qué es cada código del proveedor. Lo que elijas se recuerda: '
                .'la próxima factura de este proveedor se causa sola.')
            ->modalWidth('4xl')
            ->fillForm(fn (ReceivedDocument $r) => [
                'lineas' => collect(app(ReceivedDocumentImporter::class)->lineasNormalizadas($r))
                    ->map(fn (array $l) => [
                        'codigo' => $l['codigo'],
                        'descripcion' => $l['descripcion'],
                        'product_id' => null,
                        'account_id' => null,
                    ])
                    ->unique('codigo')
                    ->values()
                    ->all(),
            ])
            ->form([
                Forms\Components\Repeater::make('lineas')
                    ->label('')
                    ->addable(false)->deletable(false)->reorderable(false)
                    ->columns(2)
                    ->itemLabel(fn (array $state) => trim(($state['codigo'] ?? '').' — '.($state['descripcion'] ?? '')))
                    ->schema([
                        Forms\Components\Hidden::make('codigo'),
                        Forms\Components\Hidden::make('descripcion'),

                        Forms\Components\Select::make('product_id')
                            ->label('Producto del catálogo')
                            ->placeholder('Elegir producto')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => Product::query()
                                ->where('company_id', auth()->user()?->company_id)
                                ->where(fn ($q) => $q->where('name', 'ilike', "%{$search}%")
                                    ->orWhere('code', 'ilike', "%{$search}%"))
                                ->limit(20)->get()
                                ->mapWithKeys(fn (Product $p) => [$p->id => trim($p->code.' — '.$p->name, ' —')])
                                ->all())
                            ->helperText('Para lo que entra al inventario.'),

                        Forms\Components\Select::make('account_id')
                            ->label('O cuenta de gasto')
                            ->placeholder('Elegir cuenta')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => Account::query()
                                ->where('company_id', auth()->user()?->company_id)
                                ->where('accepts_movements', true)->where('active', true)
                                ->where(fn ($q) => $q->where('name', 'ilike', "%{$search}%")
                                    ->orWhere('code', 'like', "{$search}%"))
                                ->limit(20)->get()
                                ->mapWithKeys(fn (Account $a) => [$a->id => $a->code.' — '.$a->name])
                                ->all())
                            ->helperText('Para servicios y gastos: arriendo, papelería, software.'),
                    ]),
            ])
            ->modalSubmitActionLabel('Guardar emparejamiento')
            ->action(function (ReceivedDocument $r, array $data) {
                $causacion = app(ReceivedDocumentCausation::class);
                $hechos = 0;
                $errores = [];

                foreach ($data['lineas'] ?? [] as $linea) {
                    if (empty($linea['product_id']) && empty($linea['account_id'])) {
                        continue;   // lo dejó sin resolver; se puede volver después
                    }

                    try {
                        $causacion->emparejar(
                            $r,
                            (string) $linea['codigo'],
                            $linea['product_id'] ? (int) $linea['product_id'] : null,
                            $linea['account_id'] ? (int) $linea['account_id'] : null,
                            $linea['descripcion'] ?? null,
                        );
                        $hechos++;
                    } catch (\Throwable $e) {
                        $errores[] = $linea['codigo'].': '.$e->getMessage();
                    }
                }

                if ($errores !== []) {
                    Notification::make()->danger()
                        ->title('Algunos renglones no se pudieron emparejar')
                        ->body(implode(' · ', array_slice($errores, 0, 3)))
                        ->persistent()->send();

                    return;
                }

                $pendiente = $r->purchaseInvoice
                    ? $causacion->porQueNoSePuedeContabilizar($r->purchaseInvoice)
                    : null;

                Notification::make()
                    ->title("{$hechos} renglón(es) emparejado(s)")
                    ->body($pendiente ?: 'La factura de compra ya se puede contabilizar.')
                    ->{$pendiente ? 'warning' : 'success'}()
                    ->send();
            });
    }

    protected static function ignorarAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('ignorar')
            ->label('Ignorar')
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->visible(fn (ReceivedDocument $r) => $r->status === ReceivedDocument::STATUS_PENDING
                && auth()->user()?->can('purchases.create'))
            ->modalDescription('El documento se queda guardado —es un hecho de la DIAN y no se borra— '
                .'pero deja de aparecer como pendiente por causar.')
            ->form([
                Forms\Components\Textarea::make('motivo')
                    ->label('¿Por qué no se causa?')
                    ->placeholder('No es nuestra, la anularon, se causó por otro lado…')
                    ->required()->rows(2),
            ])
            ->action(function (ReceivedDocument $r, array $data) {
                $r->update([
                    'status' => ReceivedDocument::STATUS_IGNORADA,
                    'ignore_reason' => trim($data['motivo']),
                ]);

                Notification::make()->success()->title('Documento marcado como ignorado')->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReceivedDocuments::route('/'),
        ];
    }
}
