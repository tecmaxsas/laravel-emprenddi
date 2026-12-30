<?php

namespace App\Filament\App\Resources;

use App\Filament\App\Resources\PurchaseInvoiceResource\RelationManagers\PaymentsRelationManager;
use App\Filament\App\Resources\SupportDocumentResource\Pages;
use App\Filament\Concerns\ChecksPermission;
use App\Models\Location;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Tax;
use App\Models\ThirdParty;
use App\Services\Purchases\SupportDocumentNumberer;
use App\Support\ProductOptions;
use App\Support\RetentionBase;
use App\Support\TaxOptions;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Documento Soporte en adquisiciones. Comparte la tabla y la lógica
 * contable de PurchaseInvoice (kind = support_document): se contabiliza
 * con el mismo PurchaseInvoiceEngine y se transmite a la DIAN desde la
 * ficha, con SupportDocumentSender.
 */
class SupportDocumentResource extends Resource
{
    use ChecksPermission;

    protected static function viewPermission(): string { return 'support_documents.view'; }
    protected static function managePermission(): string { return 'support_documents.create'; }

    protected static ?string $model = PurchaseInvoice::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Documentos Soporte';

    protected static ?string $modelLabel = 'Documento Soporte';

    protected static ?string $pluralModelLabel = 'Documentos Soporte';

    protected static ?string $navigationGroup = 'Compras';

    protected static ?int $navigationSort = 20;

    /**
     * Este resource solo opera los documentos soporte; las facturas de
     * compra normales viven en PurchaseInvoiceResource.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('kind', PurchaseInvoice::KIND_SUPPORT_DOCUMENT);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Cabecera')
                ->description('El documento soporte lo emite la empresa al comprar a un proveedor no obligado a facturar electrónicamente.')
                // En un celular o una tablet angosta cada campo ocupa su
                // propio renglón. Repartir cuatro columnas en una pantalla de
                // 600 px deja cajas de 120 px donde un valor en pesos no cabe,
                // que es justo lo que se quejaban los clientes.
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    Forms\Components\TextInput::make('prefix')
                        ->label('Prefijo')
                        ->default('DS')
                        ->maxLength(10)
                        ->required()
                        ->readOnly(fn () => self::prefijoDian() !== null)
                        ->helperText(fn () => ($p = self::prefijoDian())
                            ? "Provisional: al contabilizar toma el siguiente número de tu resolución {$p}."
                            : null),

                    Forms\Components\TextInput::make('number')
                        ->label('Número')
                        ->numeric()
                        ->extraInputAttributes(['onwheel' => 'this.blur()'])
                        ->disabled()
                        ->dehydrated()
                        ->placeholder('Auto al guardar'),

                    Forms\Components\Select::make('third_party_id')
                        ->label('Proveedor (no obligado a facturar)')
                        ->required()
                        ->live()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search) => ThirdParty::query()
                            ->where('company_id', auth()->user()?->company_id)
                            ->where('active', true)
                            ->where(function ($q) use ($search) {
                                $q->where('document_number', 'ilike', "%{$search}%")
                                  ->orWhere('name', 'ilike', "%{$search}%");
                            })
                            ->orderBy('name')
                            ->limit(30)
                            ->get()
                            ->mapWithKeys(fn (ThirdParty $t) => [$t->id => "{$t->document_number} — {$t->name}"])
                            ->all())
                        ->getOptionLabelUsing(fn ($value) => ThirdParty::find($value)
                            ? ThirdParty::find($value)->document_number.' — '.ThirdParty::find($value)->name
                            : null)
                        ->helperText('Cualquier tercero. Debe tener documento e identificación correctos para la DIAN.')
                        ->columnSpan(2),

                    Forms\Components\Select::make('location_id')
                        ->label('Sede')
                        ->required()
                        ->options(fn () => Location::query()
                            ->where('company_id', auth()->user()?->company_id)
                            ->where('active', true)
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (Location $l) => [$l->id => $l->fullName()])
                            ->all())
                        ->default(fn () => Location::query()
                            ->where('company_id', auth()->user()?->company_id)
                            ->where('is_main', true)
                            ->value('id'))
                        ->native(false)
                        ->columnSpan(2),

                    Forms\Components\DatePicker::make('date')
                        ->label('Fecha del documento')
                        ->required()
                        ->default(now())
                        ->live(),

                    Forms\Components\TextInput::make('payment_terms_days')
                        ->label('Plazo pago (días)')
                        ->numeric()
                        ->extraInputAttributes(['onwheel' => 'this.blur()'])
                        ->minValue(0)
                        ->default(0)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                            $date = $get('date');
                            if ($date && $state !== null) {
                                $set('due_date', \Carbon\Carbon::parse($date)->addDays((int) $state)->toDateString());
                            }
                        }),

                    Forms\Components\DatePicker::make('due_date')
                        ->label('Fecha vencimiento'),

                    Forms\Components\Select::make('currency')
                        ->label('Moneda')
                        ->options(['COP' => 'COP', 'USD' => 'USD'])
                        ->default('COP')
                        ->required(),
                ]),

            Forms\Components\Section::make('Líneas del documento')
                ->schema([
                    Forms\Components\Repeater::make('lines')
                        ->relationship('lines')
                        ->label('')
                        ->schema([
                            Forms\Components\Select::make('product_id')
                                ->label('Producto / servicio')
                                ->searchable()
                                ->live()
                                // Precargado: al abrirlo ya hay productos, no
                                // un cajón vacío que exige saber el nombre.
                                ->options(fn () => ProductOptions::initial('purchase'))
                                ->getSearchResultsUsing(fn (string $search) => ProductOptions::search('purchase', $search))
                                ->getOptionLabelUsing(fn ($value) => ProductOptions::label($value))
                                ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                    if (! $state) {
                                        return;
                                    }
                                    $product = Product::find($state);
                                    if (! $product) {
                                        return;
                                    }
                                    $set('description', $product->name);
                                    $set('unit_cost', (float) $product->default_purchase_price);
                                    $set('tax_id', $product->default_purchase_tax_id);
                                    // Escribir los campos desde aquí no
                                    // dispara su recálculo: sin esto, quien
                                    // acepta el costo sugerido guarda en $0.
                                    self::recomputeLine($set, $get);
                                })
                                ->columnSpan(['default' => 1, 'md' => 6, 'xl' => 5]),

                            Forms\Components\TextInput::make('description')
                                ->label('Descripción')
                                ->required()
                                ->maxLength(250)
                                ->columnSpan(['default' => 1, 'md' => 6, 'xl' => 7]),

                            Forms\Components\TextInput::make('quantity')
                                ->label('Cant.')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->default(1)
                                ->required()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recomputeLine($set, $get))
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 2]),

                            Forms\Components\TextInput::make('unit_cost')
                                ->label('Costo unit.')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->prefix('$')
                                ->default(0)
                                ->required()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recomputeLine($set, $get))
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 3]),

                            Forms\Components\TextInput::make('discount_percentage')
                                ->label('Desc. %')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->maxValue(100)
                                ->default(0)
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recomputeLine($set, $get))
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 2]),

                            Forms\Components\Select::make('tax_id')
                                ->label('Impuesto')
                                ->live()
                                ->searchable()
                                // Son pocos por empresa: se cargan todos.
                                ->options(fn () => TaxOptions::taxes('purchase'))
                                ->getOptionLabelUsing(fn ($value) => ($t = Tax::find($value))
                                    ? TaxOptions::shortLabel($t)
                                    : null)
                                ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recomputeLine($set, $get))
                                ->columnSpan(['default' => 1, 'md' => 3, 'xl' => 3]),

                            Forms\Components\TextInput::make('total')
                                ->label('Total')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->prefix('$')
                                ->disabled()
                                ->dehydrated()
                                ->default(0)
                                ->columnSpan(['default' => 1, 'md' => 3, 'xl' => 2]),

                            // El desglose de la línea, en letra legible y con
                            // separador de miles.
                            //
                            // El campo «Total» va sin formato porque es un
                            // input numérico, y «1500000» no se lee: hay que
                            // contar los ceros para saber si son un millón y
                            // medio o quince. Esta línea es la que responde a
                            // «no sé si quedó bien»: muestra de dónde sale el
                            // total, cifra por cifra.
                            Forms\Components\Placeholder::make('line_breakdown')
                                ->label('')
                                ->content(fn (Forms\Get $get) => self::lineBreakdown($get))
                                ->visible(fn (Forms\Get $get) => (float) ($get('quantity') ?? 0) > 0
                                    && (float) ($get('unit_cost') ?? 0) > 0)
                                ->columnSpanFull(),

                            Forms\Components\Hidden::make('subtotal')->default(0),
                            Forms\Components\Hidden::make('discount_amount')->default(0),
                            Forms\Components\Hidden::make('tax_rate')->default(0),
                            Forms\Components\Hidden::make('tax_amount')->default(0),
                        ])
                        // Misma rejilla que las facturas de compra: un renglón
                        // por campo en el celular, seis columnas en tablet y
                        // doce en escritorio. Antes eran 16 columnas fijas, así
                        // que «Cant.» y «Desc. %» quedaban en 1/16 del ancho
                        // —unos 60 px— y el costo unitario en 1/8.
                        ->columns(['default' => 1, 'md' => 6, 'xl' => 12])
                        ->minItems(1)
                        ->defaultItems(1)
                        ->live()
                        ->addActionLabel('+ Añadir línea')
                        ->reorderableWithButtons()
                        ->orderColumn('line_number'),
                ]),

            self::retencionesSection(),

            Forms\Components\Section::make('Totales')
                ->columns(['default' => 2, 'xl' => 3])
                ->schema([
                    Forms\Components\Placeholder::make('subtotal_display')
                        ->label('Subtotal')
                        ->content(fn (Forms\Get $get) => self::cifra(self::sumaDeLineas($get, 'subtotal'))),
                    Forms\Components\Placeholder::make('discount_display')
                        ->label('Descuento')
                        ->content(fn (Forms\Get $get) => self::cifra(self::sumaDeLineas($get, 'discount_amount'))),
                    Forms\Components\Placeholder::make('tax_display')
                        ->label('IVA')
                        ->content(fn (Forms\Get $get) => self::cifra(self::sumaDeLineas($get, 'tax_amount'))),

                    // El total va más grande que los otros tres. Es la cifra
                    // que el usuario compara contra el papel del proveedor
                    // antes de guardar, y la que decide si el documento quedó
                    // bien: no debería costar encontrarla.
                    Forms\Components\Placeholder::make('total_display')
                        ->label('TOTAL')
                        ->content(fn (Forms\Get $get) => self::cifra(
                            self::sumaDeLineas($get, 'total'), destacada: true)),
                    Forms\Components\Placeholder::make('retention_display')
                        ->label('Retenciones')
                        ->content(fn (Forms\Get $get) => self::cifra(-self::sumaDeRetenciones($get))),
                    // Lo que de verdad se le gira al proveedor, y contra lo que
                    // se mide el saldo pendiente.
                    Forms\Components\Placeholder::make('net_payable_display')
                        ->label('NETO A PAGAR')
                        ->content(fn (Forms\Get $get) => self::cifra(
                            self::sumaDeLineas($get, 'total') - self::sumaDeRetenciones($get), destacada: true)),
                ]),

            Forms\Components\Textarea::make('notes')
                ->label('Notas / concepto')
                ->rows(2)
                ->columnSpanFull(),
        ]);
    }

    /** El prefijo de la resolución de documento soporte, si la empresa tiene. */
    protected static function prefijoDian(): ?string
    {
        return once(fn () => app(SupportDocumentNumberer::class)
            ->resolucion((int) auth()->user()?->company_id)?->prefix);
    }

    /**
     * Lo que la empresa le retiene al proveedor (retefuente, ReteICA, ReteIVA).
     *
     * El motor contable ya las sabía contabilizar; faltaba dónde escribirlas.
     */
    protected static function retencionesSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('Retenciones')
            ->description('Retención en la fuente, ReteICA o ReteIVA. No se le paga al proveedor sino a la '
                .'entidad de impuestos, así que se descuenta del neto a pagar.')
            ->schema([
                Forms\Components\Repeater::make('retentions')
                    ->relationship('retentions')
                    ->label('')
                    ->schema([
                        Forms\Components\Select::make('tax_id')
                            ->label('Tipo de retención')
                            ->required()
                            ->live()
                            ->searchable()
                            ->options(fn () => TaxOptions::retentions('purchase'))
                            ->getOptionLabelUsing(fn ($value) => ($t = Tax::find($value))
                                ? TaxOptions::longLabel($t)
                                : null)
                            ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                $tax = $state ? Tax::find($state) : null;

                                if (! $tax) {
                                    return;
                                }

                                $set('tax_code', $tax->code);
                                $set('tax_name', $tax->name);
                                $set('tax_type', $tax->type);
                                $set('rate', (float) $tax->rate);
                                // Siempre la base del tipo elegido: pasar de
                                // retefuente a ReteIVA cambia subtotal por IVA.
                                $set('base_amount', RetentionBase::deLineas($tax->type, $get('../../lines')));

                                self::recomputeRetention($set, $get);
                            })
                            ->columnSpan(['default' => 1, 'md' => 6, 'xl' => 5]),

                        Forms\Components\TextInput::make('base_amount')
                            ->label('Base')
                            ->numeric()
                            ->extraInputAttributes(['onwheel' => 'this.blur()'])
                            ->minValue(0)
                            ->prefix('$')
                            ->default(0)
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recomputeRetention($set, $get))
                            ->helperText('Se sugiere sola. Si cambias las líneas después, revísala.')
                            ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 3]),

                        Forms\Components\TextInput::make('rate')
                            ->label('%')
                            ->numeric()
                            ->extraInputAttributes(['onwheel' => 'this.blur()'])
                            ->disabled()
                            ->dehydrated()
                            ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 1]),

                        Forms\Components\TextInput::make('amount')
                            ->label('Valor retenido')
                            ->numeric()
                            ->extraInputAttributes(['onwheel' => 'this.blur()'])
                            ->prefix('$')
                            ->disabled()
                            ->dehydrated()
                            ->default(0)
                            ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 3]),

                        Forms\Components\Hidden::make('tax_code')->default(''),
                        Forms\Components\Hidden::make('tax_name')->default(''),
                        Forms\Components\Hidden::make('tax_type')->default(''),
                    ])
                    ->columns(['default' => 1, 'md' => 6, 'xl' => 12])
                    ->defaultItems(0)
                    ->live()
                    ->addActionLabel('+ Añadir retención'),
            ]);
    }

    /** El valor retenido sale de la base por la tarifa. */
    protected static function recomputeRetention(Forms\Set $set, Forms\Get $get): void
    {
        $set('amount', round((float) ($get('base_amount') ?? 0) * ((float) ($get('rate') ?? 0) / 100), 2));
    }

    protected static function sumaDeRetenciones(Forms\Get $get): float
    {
        return round(collect($get('retentions') ?? [])
            ->sum(fn ($r) => (float) ($r['amount'] ?? 0)), 2);
    }

    /**
     * La aritmética de una línea, sin formulario de por medio.
     *
     * Vive aparte porque la necesitan dos sitios —los campos ocultos que se
     * guardan y el desglose que se le muestra al usuario— y tener la fórmula
     * dos veces es como quedan desalineados: se corrige una y la otra sigue
     * mostrando otra cifra. Siendo esto lo que el usuario compara contra el
     * papel del proveedor, los dos números tienen que salir del mismo cálculo.
     *
     * @return array{subtotal: float, discount: float, taxable: float, tax_rate: float, tax: float, total: float}
     */
    public static function desglose(
        float $cantidad,
        float $costoUnitario,
        float $descuentoPct = 0,
        float $tarifaImpuesto = 0,
    ): array {
        $subtotal = round($cantidad * $costoUnitario, 2);
        $descuento = round($subtotal * ($descuentoPct / 100), 2);
        $gravable = round($subtotal - $descuento, 2);
        $impuesto = round($gravable * ($tarifaImpuesto / 100), 2);

        return [
            'subtotal' => $subtotal,
            'discount' => $descuento,
            'taxable' => $gravable,
            'tax_rate' => $tarifaImpuesto,
            'tax' => $impuesto,
            'total' => round($gravable + $impuesto, 2),
        ];
    }

    /**
     * Recalcula los campos derivados de una línea (subtotal, descuento,
     * tax_amount, total) — misma fórmula que las facturas de compra.
     */
    protected static function recomputeLine(Forms\Set $set, Forms\Get $get): void
    {
        $d = self::desgloseDe($get);

        $set('subtotal', $d['subtotal']);
        $set('discount_amount', $d['discount']);
        $set('tax_rate', $d['tax_rate']);
        $set('tax_amount', $d['tax']);
        $set('total', $d['total']);
    }

    /**
     * El desglose de la línea que se está editando.
     *
     * @return array{subtotal: float, discount: float, taxable: float, tax_rate: float, tax: float, total: float}
     */
    protected static function desgloseDe(Forms\Get $get): array
    {
        $tarifa = 0.0;
        if (($taxId = $get('tax_id')) && ($tax = Tax::find($taxId))) {
            $tarifa = (float) $tax->rate;
        }

        return self::desglose(
            (float) ($get('quantity') ?? 0),
            (float) ($get('unit_cost') ?? 0),
            (float) ($get('discount_percentage') ?? 0),
            $tarifa,
        );
    }

    /**
     * El desglose legible de una línea: de dónde sale su total.
     *
     * Se recalcula en vez de leer los campos ocultos porque esos solo se
     * escriben cuando un campo pierde el foco. Mientras se teclea, leerlos
     * mostraría el desglose de la cifra anterior —peor que no mostrar nada,
     * porque invita a confiar en un número que ya no corresponde.
     */
    protected static function lineBreakdown(Forms\Get $get): HtmlString
    {
        $d = self::desgloseDe($get);

        $partes = ['Base '.self::pesos($d['subtotal'])];

        if ($d['discount'] > 0) {
            $partes[] = '− Desc. '.self::pesos($d['discount']);
        }

        if ($d['tax'] > 0) {
            $partes[] = '+ Imp. '.self::porcentaje($d['tax_rate']).' '.self::pesos($d['tax']);
        }

        return new HtmlString(
            '<span class="text-sm text-gray-500 dark:text-gray-400">'
            .e(implode('   ', $partes))
            .' &nbsp;=&nbsp; </span><span class="text-base font-semibold text-gray-950 dark:text-white">'
            .e(self::pesos($d['total']))
            .'</span>'
        );
    }

    /** «19 %», «3,5 %» — sin los ceros que no dicen nada. */
    protected static function porcentaje(float $tarifa): string
    {
        $texto = rtrim(rtrim(number_format($tarifa, 2, ',', '.'), '0'), ',');

        return ($texto === '' ? '0' : $texto).' %';
    }

    /**
     * Pesos como se escriben en Colombia: miles con punto, decimales con coma.
     *
     * `number_format($v, 2)` deja «1,500,000.00», que un usuario colombiano
     * lee mal de un vistazo —el punto es el separador de miles aquí—.
     */
    protected static function pesos(float $valor): string
    {
        return '$ '.number_format($valor, 2, ',', '.');
    }

    /** Suma un campo de todas las líneas del documento. */
    protected static function sumaDeLineas(Forms\Get $get, string $campo): float
    {
        return round(collect($get('lines') ?? [])
            ->sum(fn ($linea) => (float) ($linea[$campo] ?? 0)), 2);
    }

    /** Una cifra de los totales. La destacada va más grande y en negrita. */
    protected static function cifra(float $valor, bool $destacada = false): HtmlString
    {
        $clases = $destacada
            ? 'text-xl font-bold text-gray-950 dark:text-white'
            : 'text-base text-gray-950 dark:text-white';

        return new HtmlString('<span class="'.$clases.'">'.e(self::pesos($valor)).'</span>');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query) => $query
                ->orderByDesc('date')
                ->orderByDesc('number')
                ->orderByDesc('id'))
            ->columns([
                Tables\Columns\TextColumn::make('full_number')
                    ->label('Número')
                    ->state(fn (PurchaseInvoice $record) => $record->fullNumber())
                    ->fontFamily('mono')
                    ->weight('semibold')
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->where('number', 'like', "%{$search}%")),

                Tables\Columns\TextColumn::make('date')->label('Fecha')->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('due_date')->label('Vence')->date('Y-m-d')->placeholder('—')->toggleable(),

                Tables\Columns\TextColumn::make('supplier.name')
                    ->label('Proveedor')
                    ->searchable()
                    ->wrap(),

                Tables\Columns\TextColumn::make('location.name')->label('Sede')->toggleable(),

                Tables\Columns\TextColumn::make('total')->label('Total')->money('COP')->alignEnd(),
                Tables\Columns\TextColumn::make('paid_amount')->label('Pagado')->money('COP')->alignEnd()->toggleable(),
                Tables\Columns\TextColumn::make('balance')
                    ->label('Saldo')
                    ->state(fn (PurchaseInvoice $record) => $record->balance)
                    ->money('COP')
                    ->alignEnd(),

                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Pago')
                    ->formatStateUsing(fn (string $state) => PurchaseInvoice::PAYMENT_STATUSES[$state] ?? $state)
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'pendiente' => 'warning',
                        'parcial' => 'info',
                        'pagado' => 'success',
                        'vencido' => 'danger',
                        'cancelada' => 'gray',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')
                    ->formatStateUsing(fn (string $state) => PurchaseInvoice::STATUSES[$state] ?? $state)
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'draft' => 'gray',
                        'posted' => 'success',
                        'cancelled' => 'danger',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('dian_status')
                    ->label('DIAN')
                    ->formatStateUsing(fn (string $state) => PurchaseInvoice::DIAN_STATUSES[$state] ?? $state)
                    ->placeholder('Sin enviar')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'accepted' => 'success',
                        'rejected' => 'danger',
                        default => 'warning',
                    })
                    ->tooltip(fn (PurchaseInvoice $record) => $record->dian_error_message),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Estado')->options(PurchaseInvoice::STATUSES),
                Tables\Filters\SelectFilter::make('payment_status')->label('Pago')->options(PurchaseInvoice::PAYMENT_STATUSES),
                Tables\Filters\Filter::make('date')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Desde'),
                        Forms\Components\DatePicker::make('to')->label('Hasta'),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return $query
                            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('date', '>=', $d))
                            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('date', '<=', $d));
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make()->visible(fn (PurchaseInvoice $record) => $record->status === 'draft'),
            ])
            ->emptyStateHeading('Sin documentos soporte')
            ->emptyStateDescription('Registrá las compras a proveedores no obligados a facturar electrónicamente.');
    }

    public static function getRelations(): array
    {
        return [
            PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSupportDocuments::route('/'),
            'create' => Pages\CreateSupportDocument::route('/create'),
            'view' => Pages\ViewSupportDocument::route('/{record}'),
            'edit' => Pages\EditSupportDocument::route('/{record}/edit'),
        ];
    }
}
