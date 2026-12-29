<?php

namespace App\Filament\App\Resources\Dian;

use App\Filament\App\Resources\Dian\ReceivedDocumentResource\Pages;
use App\Filament\App\Resources\PurchaseInvoiceResource;
use App\Jobs\ExtraerDocumentosDian;
use App\Models\Account;
use App\Models\Dian\CompanyConfig;
use App\Models\Dian\ReceivedDocument;
use App\Models\Product;
use App\Models\Tax;
use App\Services\Dian\RadianEvents;
use App\Services\Dian\RadianEventSender;
use App\Services\Dian\ReceivedDocumentCausation;
use App\Services\Dian\ReceivedDocumentImporter;
use App\Support\TaxOptions;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rules\Unique;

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
                    ->searchable()->placeholder('—')
                    ->description(fn (ReceivedDocument $r) => match (true) {
                        ReceivedDocumentImporter::sinDetalle($r) => '⚠️ Sin detalle: vuelve a extraer',
                        ReceivedDocumentImporter::esNotaCredito($r) => 'Nota crédito',
                        default => null,
                    }),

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
                static::radianAction(),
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
                && ! ReceivedDocumentImporter::esNotaCredito($r)
                && ! ReceivedDocumentImporter::sinDetalle($r)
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
                        'costo' => $l['costo_unitario'],
                        'tasa_iva' => $l['tasa_iva'],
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
                        Forms\Components\Hidden::make('costo'),
                        Forms\Components\Hidden::make('tasa_iva'),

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
                            ->getOptionLabelUsing(function ($value) {
                                $p = Product::query()
                                    ->where('company_id', auth()->user()?->company_id)->find($value);

                                return $p ? trim($p->code.' — '.$p->name, ' —') : null;
                            })
                            ->noSearchResultsMessage('No está en tu catálogo. Créalo con el botón +.')
                            // Un producto que no existe no puede obligar a
                            // abandonar el emparejamiento para ir a crearlo.
                            ->createOptionForm(static::formularioDeProductoNuevo())
                            ->createOptionUsing(fn (array $data): int => static::crearProducto($data))
                            ->createOptionModalHeading('Nuevo producto')
                            ->createOptionAction(fn (Forms\Components\Actions\Action $action) => $action
                                ->tooltip('Crear un producto nuevo')
                                ->visible(fn () => (bool) auth()->user()?->can('products.manage'))
                                ->fillForm(fn (Forms\Get $get): array => static::datosDelRenglon(
                                    (string) $get('codigo'),
                                    (string) $get('descripcion'),
                                    (float) $get('costo'),
                                    (float) $get('tasa_iva'),
                                )))
                            ->helperText('Para lo que entra al inventario. Si no existe, créalo con el botón +.'),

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
                            ->getOptionLabelUsing(function ($value) {
                                $a = Account::query()
                                    ->where('company_id', auth()->user()?->company_id)->find($value);

                                return $a ? $a->code.' — '.$a->name : null;
                            })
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

    /** @return array<Forms\Components\Component> */
    protected static function formularioDeProductoNuevo(): array
    {
        return [
            Forms\Components\Grid::make(2)->schema([
                Forms\Components\TextInput::make('code')
                    ->label('Código / SKU')
                    ->required()
                    ->maxLength(50)
                    // Se rechaza en vez de usar el que ya existe: el código
                    // lo propone el proveedor, y su «20» puede ser otra cosa
                    // en nuestro catálogo. Cuenta también los borrados,
                    // porque la base no deja repetirlos.
                    ->unique(
                        table: Product::class,
                        column: 'code',
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('company_id', auth()->user()?->company_id),
                    )
                    ->validationMessages(['unique' => 'Ese código ya lo usa otro producto (o uno borrado). Pon otro.'])
                    ->helperText('Viene el del proveedor; puedes cambiarlo por el tuyo.'),

                Forms\Components\Select::make('type')
                    ->label('Tipo')
                    ->options(array_intersect_key(Product::TYPES, array_flip(['good', 'service', 'consumable'])))
                    ->required()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('track_inventory', $state !== 'service')),
            ]),

            Forms\Components\TextInput::make('name')
                ->label('Nombre')
                ->required()
                ->maxLength(200),

            Forms\Components\Grid::make(3)->schema([
                Forms\Components\Select::make('unit_of_measure')
                    ->label('Unidad')
                    ->options(Product::COMMON_UNITS)
                    ->required()
                    ->native(false),

                Forms\Components\TextInput::make('default_purchase_price')
                    ->label('Costo sin IVA')
                    ->numeric()->minValue(0)->prefix('$')->required()
                    ->extraInputAttributes(['onwheel' => 'this.blur()']),

                Forms\Components\TextInput::make('default_sale_price')
                    ->label('Precio de venta sin IVA')
                    ->numeric()->minValue(0)->prefix('$')->required()
                    ->extraInputAttributes(['onwheel' => 'this.blur()']),
            ]),

            Forms\Components\Grid::make(2)->schema([
                Forms\Components\Select::make('default_purchase_tax_id')
                    ->label('Impuesto de compra')
                    ->options(fn () => TaxOptions::taxes('purchase'))
                    ->native(false)->placeholder('Sin impuesto'),

                Forms\Components\Select::make('default_sale_tax_id')
                    ->label('Impuesto de venta')
                    ->options(fn () => TaxOptions::taxes('sale'))
                    ->native(false)->placeholder('Sin impuesto'),
            ]),

            Forms\Components\Toggle::make('track_inventory')
                ->label('Controla inventario')
                ->helperText('Arranca en cero: la entrada la da esta misma compra al contabilizarla.'),
        ];
    }

    /**
     * Lo que ya se sabe del producto por el renglón de la factura.
     *
     * @return array<string, mixed>
     */
    protected static function datosDelRenglon(string $codigo, string $descripcion, float $costo, float $tasaIva): array
    {
        $empresa = (int) auth()->user()?->company_id;
        $codigo = mb_substr(trim($codigo), 0, 50);

        $ocupado = Product::withoutGlobalScopes()
            ->where('company_id', $empresa)->where('code', $codigo)->exists();

        // Con 0% no se adivina: puede ser exento o excluido, y no es lo mismo.
        $impuesto = $tasaIva > 0
            ? Tax::query()->where('company_id', $empresa)->where('type', 'vat')
                ->where('rate', $tasaIva)->where('is_active', true)->value('id')
            : null;

        return [
            'code' => $ocupado ? null : $codigo,
            'type' => 'good',
            'name' => mb_substr($descripcion, 0, 200),
            'unit_of_measure' => 'unit',
            'default_purchase_price' => round($costo, 2),
            'default_sale_price' => 0,
            'default_purchase_tax_id' => array_key_exists($impuesto ?? 0, TaxOptions::taxes('purchase')) ? $impuesto : null,
            'default_sale_tax_id' => array_key_exists($impuesto ?? 0, TaxOptions::taxes('sale')) ? $impuesto : null,
            'track_inventory' => true,
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected static function crearProducto(array $data): int
    {
        abort_unless((bool) auth()->user()?->can('products.manage'), 403);

        return Product::create([
            ...$data,
            'company_id' => (int) auth()->user()->company_id,
            'is_purchasable' => true,
            'is_sellable' => $data['type'] !== 'consumable',
            'active' => true,
        ])->id;
    }

    /**
     * Registrar un evento RADIAN sobre la factura.
     *
     * RADIAN es el registro de las facturas que circulan como título valor,
     * y solo aplica a las de CRÉDITO. Dos de estos eventos tienen
     * consecuencias que no se deshacen, así que la pantalla dice qué hace
     * cada uno ANTES de pulsarlo —no después, en una confirmación genérica—:
     *
     *   - la aceptación expresa convierte la factura en título valor
     *     negociable: el proveedor puede venderla o endosarla;
     *   - el rechazo es irreversible.
     *
     * El código DIAN va en la etiqueta a propósito. El `event_id` que
     * entiende el proveedor y el código con el que la DIAN conoce el evento
     * son dos numeraciones distintas, y la documentación del proveedor se
     * contradice sobre cómo se corresponden; enseñar el código deja que
     * quien opera compare con lo que ve en el portal de la DIAN.
     */
    protected static function radianAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('radian')
            ->label('Evento RADIAN')
            ->icon('heroicon-o-shield-check')
            ->color('info')
            ->visible(fn () => (bool) auth()->user()?->can('purchases.post'))
            ->modalHeading(fn (ReceivedDocument $r) => 'Evento RADIAN — '.$r->etiqueta())
            ->modalDescription(new HtmlString(
                'Los eventos RADIAN solo aplican a facturas <strong>a crédito</strong>. '
                .'Si la factura es de contado, la DIAN los rechaza con la regla LGC62.'
            ))
            ->modalWidth('2xl')
            ->form(fn (ReceivedDocument $r) => [
                Forms\Components\Placeholder::make('ya')
                    ->label('Ya registrados ante la DIAN')
                    ->content(function () use ($r) {
                        $registrados = app(RadianEventSender::class)->registrados($r);

                        return $registrados === []
                            ? 'Ninguno todavía.'
                            : implode(' · ', $registrados);
                    }),

                Forms\Components\Select::make('event_id')
                    ->label('Evento a registrar')
                    ->native(false)
                    ->required()
                    ->live()
                    ->options(fn () => collect(RadianEvents::ENVIABLES)
                        ->mapWithKeys(fn (int $id) => [$id => RadianEvents::etiqueta($id)])
                        ->all())
                    // Lo que de verdad hace, debajo del selector: es la
                    // diferencia entre pulsar a ciegas y decidir.
                    ->helperText(fn (Forms\Get $get) => $get('event_id')
                        ? (RadianEvents::EFECTOS[(int) $get('event_id')] ?? '')
                        : 'Elige el evento para ver qué efecto tiene.'),

                Forms\Components\Select::make('type_rejection_id')
                    ->label('Motivo del rechazo')
                    ->native(false)
                    ->options(RadianEvents::MOTIVOS_DE_RECHAZO)
                    ->required(fn (Forms\Get $get) => (int) $get('event_id') === RadianEvents::RECHAZO)
                    ->visible(fn (Forms\Get $get) => (int) $get('event_id') === RadianEvents::RECHAZO)
                    ->helperText('Es lo que la DIAN le informa al proveedor.'),

                Forms\Components\Toggle::make('sendmail')
                    ->label('Avisarle al proveedor por correo')
                    ->default(false),
            ])
            ->modalSubmitActionLabel('Registrar ante la DIAN')
            ->action(function (ReceivedDocument $r, array $data) {
                try {
                    $evento = app(RadianEventSender::class)->enviar(
                        $r,
                        (int) $data['event_id'],
                        isset($data['type_rejection_id']) ? (int) $data['type_rejection_id'] : null,
                        (bool) ($data['sendmail'] ?? false),
                    );
                } catch (\Throwable $e) {
                    Notification::make()->danger()
                        ->title('No se registró el evento')->body($e->getMessage())->persistent()->send();

                    return;
                }

                if ($evento->registroOtroEvento()) {
                    Notification::make()->danger()->persistent()
                        ->title('⚠️ La DIAN registró un evento distinto')
                        ->body(sprintf(
                            'Se pidió el %s y la DIAN confirmó el %s. No registres más eventos sobre '
                            .'esta factura y avisa a soporte: la correspondencia entre los eventos del '
                            .'proveedor y los códigos de la DIAN no es la que el sistema asume.',
                            $evento->dian_code,
                            $evento->dian_code_confirmado,
                        ))
                        ->send();

                    return;
                }

                $evento->fueAceptado()
                    ? Notification::make()->success()
                        ->title('Evento '.$evento->dian_code.' registrado')
                        ->body('CUDE: '.$evento->cude)->persistent()->send()
                    : Notification::make()->danger()
                        ->title('La DIAN rechazó el evento')
                        ->body($evento->message ?: 'Sin detalle.')->persistent()->send();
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
