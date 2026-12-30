<?php

namespace App\Filament\App\Resources;

use App\Filament\App\Resources\ProductResource\Pages;
use App\Filament\Concerns\ChecksPermission;
use App\Models\Account;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductLocation;
use App\Models\Tax;
use App\Services\Inventory\InventoryEngine;
use App\Support\LabelsSettings;
use App\Support\ModuleGate;
use App\Support\RestaurantSettings;
use App\Support\SerialsSettings;
use App\Support\WarrantiesSettings;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class ProductResource extends Resource
{
    use ChecksPermission;

    protected static function viewPermission(): string
    {
        return 'products.view';
    }

    protected static function managePermission(): string
    {
        return 'products.manage';
    }

    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Lista de productos';

    protected static ?string $modelLabel = 'Producto';

    protected static ?string $pluralModelLabel = 'Productos';

    protected static ?string $navigationGroup = 'Productos';

    protected static ?int $navigationSort = 10;

    public static function form(Form $form): Form
    {
        // Una sola pagina, no pestanas.
        //
        // Crear un producto obligaba a recorrer cinco pestanas sin saber cual
        // faltaba: lo que no se ve no se llena, y los campos de las pestanas
        // de atras quedaban vacios una y otra vez. En una pagina se baja y se
        // ve todo lo que hay.
        //
        // Las dos secciones que casi nadie toca nacen plegadas, para que la
        // pagina no abrume: ninguna tiene campos obligatorios, asi que plegarlas
        // no puede esconder un error de validacion.
        return $form->schema([
            Forms\Components\Section::make('General')
                ->collapsible()
                ->icon('heroicon-o-information-circle')
                ->schema([
                    Forms\Components\Section::make('Imagen del producto')
                        ->description('Aparece en la grilla del POS y en el catálogo del menú público. Si no la cargas, se muestra un placeholder con icono.')
                        ->collapsed(fn ($record) => $record !== null && empty($record->image_path))
                        ->collapsible()
                        ->schema([
                            Forms\Components\FileUpload::make('image_path')
                                ->label('')
                                ->image()
                                ->imageEditor()
                                ->imageCropAspectRatio('1:1')
                                ->imageResizeTargetWidth('400')
                                ->imageResizeTargetHeight('400')
                                ->directory('products')
                                ->visibility('public')
                                ->maxSize(2048)
                                ->helperText('PNG o JPG, máx 2 MB. Se recomienda cuadrada (ej. 400×400 px); el editor te permite recortarla antes de guardar.'),
                        ]),

                    Forms\Components\Group::make()->columns(3)->schema([
                        Forms\Components\TextInput::make('code')
                            ->label('Código (SKU)')
                            ->required()
                            ->maxLength(50)
                            ->unique(
                                ignoreRecord: true,
                                modifyRuleUsing: fn ($rule) => $rule->where('company_id', auth()->user()->company_id)
                            ),

                        Forms\Components\TextInput::make('barcode')
                            ->label('Código de barras')
                            ->maxLength(50)
                            ->placeholder('EAN13/UPC'),

                        Forms\Components\TextInput::make('brand')
                            ->label('Marca')
                            ->maxLength(100),

                        Forms\Components\TextInput::make('name')
                            ->label('Nombre')
                            ->required()
                            ->maxLength(200)
                            ->columnSpan(3),

                        Forms\Components\Textarea::make('description')
                            ->label('Descripción')
                            ->rows(2)
                            ->columnSpan(3),

                        Forms\Components\Select::make('category_id')
                            ->label('Categoría')
                            ->searchable()
                            ->live()
                            ->helperText('La categoría aporta las cuentas contables por defecto; puedes sobrescribirlas en este producto si hace falta. Los impuestos (IVA) se configuran producto por producto.')
                            ->getSearchResultsUsing(fn (string $search) => Category::query()
                                ->where('company_id', auth()->user()?->company_id)
                                ->where('name', 'ilike', "%{$search}%")
                                ->orderBy('name')
                                ->limit(20)
                                ->pluck('name', 'id')
                                ->all())
                            ->getOptionLabelUsing(fn ($value) => Category::query()->where('company_id', auth()->user()?->company_id)->find($value)?->fullName())
                            ->placeholder('— sin categoría —'),

                        Forms\Components\Select::make('type')
                            ->label('Tipo')
                            ->options(Product::TYPES)
                            ->default('good')
                            ->required()
                            ->live()
                            ->native(false)
                            ->helperText(fn ($state) => match ($state) {
                                'good' => 'Bien físico que se compra y se vende. Controla stock por sede.',
                                'service' => 'Servicio intangible. No controla inventario.',
                                'kit' => 'Combo de productos. Al venderse desglosa componentes.',
                                'consumable' => 'Insumo de uso interno (no se vende a clientes).',
                                'variable' => 'Padre con N variantes (talla/color). Las variantes son las que se venden.',
                                default => null,
                            })
                            ->afterStateUpdated(function ($state, Forms\Set $set) {
                                if ($state === 'service') {
                                    $set('track_inventory', false);
                                }
                                if ($state === 'variable') {
                                    $set('is_sellable', false);
                                    $set('is_purchasable', false);
                                    $set('track_inventory', false);
                                }
                            }),

                        Forms\Components\Select::make('unit_of_measure')
                            ->label('Unidad de medida')
                            ->options(Product::COMMON_UNITS)
                            ->default('unit')
                            ->required()
                            ->searchable()
                            ->native(false),
                    ]),

                    // LA RECETA DEL COMBO.
                    //
                    // El tipo «kit» existia desde el principio y esta
                    // misma pantalla prometia que «al venderse desglosa
                    // componentes», pero no habia donde definirlos. Era
                    // una etiqueta: el combo se vendia sin descargar nada
                    // y con margen del 100%.
                    Forms\Components\Section::make('Qué incluye el combo')
                        ->description('Al vender el combo, esto es lo que sale del almacén. El costo de la venta es la suma de lo que costaron estas piezas.')
                        ->visible(fn (Forms\Get $get) => $get('type') === 'kit')
                        ->schema([
                            Forms\Components\Repeater::make('components')
                                ->relationship()
                                ->label('')
                                ->addActionLabel('Agregar componente')
                                ->columns(3)
                                ->defaultItems(1)
                                ->schema([
                                    Forms\Components\Select::make('component_product_id')
                                        ->label('Producto')
                                        ->required()
                                        ->searchable()
                                        ->getSearchResultsUsing(fn (string $search) => Product::query()
                                            ->where('company_id', auth()->user()?->company_id)
                                            ->where('active', true)
                                            // Un combo dentro de otro combo
                                            // obligaria a desarmar en cadena
                                            // al vender, y a vigilar que no
                                            // se referencien entre si.
                                            ->whereNotIn('type', ['kit', 'variable'])
                                            ->where(function ($q) use ($search) {
                                                $q->where('name', 'ilike', "%{$search}%")
                                                    ->orWhere('code', 'ilike', "%{$search}%");
                                            })
                                            ->orderBy('name')
                                            ->limit(30)
                                            ->get()
                                            ->mapWithKeys(fn (Product $p) => [$p->id => $p->code.' — '.$p->name])
                                            ->all())
                                        ->getOptionLabelUsing(function ($value) {
                                            $p = Product::query()->find($value);

                                            return $p ? $p->code.' — '.$p->name : null;
                                        })
                                        ->columnSpan(2),

                                    Forms\Components\TextInput::make('quantity')
                                        ->label('Cantidad')
                                        ->numeric()
                                        ->minValue(0.001)
                                        ->default(1)
                                        ->required()
                                        ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                        ->helperText('Por cada combo vendido.'),
                                ])
                                ->addable()
                                ->deletable()
                                ->reorderable(false)
                                ->helperText('Un combo sin componentes no se puede vender: no habría nada que descargar del almacén.'),
                        ]),

                    Forms\Components\Section::make('Comportamiento')
                        ->columns(4)
                        ->schema([
                            Forms\Components\Toggle::make('track_inventory')
                                ->label('Controla inventario')
                                ->default(true)
                                ->helperText('Off para servicios.'),

                            Forms\Components\Toggle::make('tracks_serials')
                                ->label('Maneja seriales')
                                ->default(false)
                                ->helperText('Cada unidad entra y sale con su número de serie. Útil para equipos con garantía.')
                                ->visible(fn () => SerialsSettings::enabled()),

                            Forms\Components\TextInput::make('warranty_days')
                                ->label('Días de garantía')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->maxValue(3650)
                                ->default(0)
                                ->helperText('0 = sin garantía. Se usa para calcular fecha de vencimiento al crear tickets.')
                                ->visible(fn () => WarrantiesSettings::enabled()),

                            Forms\Components\Toggle::make('is_purchasable')
                                ->label('Se compra')
                                ->default(true),

                            Forms\Components\Toggle::make('is_sellable')
                                ->label('Se vende')
                                ->default(true),

                            // En un mostrador el grueso de las ventas sale de
                            // veinte productos. Marcarlos aqui los pone a un
                            // clic en el POS, en vez de buscarlos entre
                            // cientos con el cliente esperando.
                            Forms\Components\Toggle::make('is_favorite')
                                ->label('Favorito en el POS')
                                ->helperText('Aparece en el filtro «Favoritos» del POS.')
                                ->default(false),

                            Forms\Components\Toggle::make('active')
                                ->label('Activo')
                                ->default(true),
                        ]),
                ]),

            Forms\Components\Section::make('Precios e impuestos')
                ->collapsible()
                ->icon('heroicon-o-currency-dollar')
                ->schema([
                    Forms\Components\Placeholder::make('variable_hint_prices')
                        ->label('')
                        ->content('💡 Para productos variables, estos valores son DEFAULTS que las variantes heredan al crearse. Cada variante puede tener su propio override.')
                        ->visible(fn (Forms\Get $get) => $get('type') === 'variable'),
                    Forms\Components\Group::make()->columns(3)->schema([
                        Forms\Components\TextInput::make('default_purchase_price')
                            ->label('Precio compra (default)')
                            ->numeric()
                            ->extraInputAttributes(['onwheel' => 'this.blur()'])
                            ->minValue(0)
                            ->prefix('$')
                            ->default(0),

                        Forms\Components\TextInput::make('default_sale_price')
                            ->label('Precio venta (default)')
                            ->numeric()
                            ->extraInputAttributes(['onwheel' => 'this.blur()'])
                            ->minValue(0)
                            ->prefix('$')
                            ->default(0)
                            ->live()
                            ->helperText(fn (Forms\Get $get) => $get('sale_price_includes_tax')
                                ? '✓ Este precio YA incluye el impuesto (precio final al cliente).'
                                : '⚠ Este precio es ANTES de impuestos (se agregan al cobrar).'),

                        Forms\Components\TextInput::make('min_sale_price')
                            ->label('Precio mínimo de venta')
                            ->numeric()
                            ->extraInputAttributes(['onwheel' => 'this.blur()'])
                            ->minValue(0)
                            ->prefix('$')
                            ->helperText('No permite vender por debajo (si se define).'),

                        Forms\Components\Select::make('default_purchase_tax_id')
                            ->label('Impuesto compra (default)')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => Tax::query()
                                ->where('company_id', auth()->user()?->company_id)
                                ->where('is_active', true)
                                ->whereIn('applies_to', ['purchase', 'both'])
                                ->where(function ($q) use ($search) {
                                    $q->where('name', 'ilike', "%{$search}%")
                                        ->orWhere('code', 'ilike', "%{$search}%");
                                })
                                ->orderBy('name')
                                ->limit(20)
                                ->get()
                                ->mapWithKeys(fn (Tax $t) => [$t->id => "{$t->code} — {$t->name}"])
                                ->all())
                            ->getOptionLabelUsing(fn ($value) => Tax::find($value)
                                ? Tax::find($value)->code.' — '.Tax::find($value)->name
                                : null),

                        Forms\Components\Select::make('default_sale_tax_id')
                            ->label('Impuesto venta (default)')
                            ->live()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => Tax::query()
                                ->where('company_id', auth()->user()?->company_id)
                                ->where('is_active', true)
                                ->whereIn('applies_to', ['sale', 'both'])
                                ->where(function ($q) use ($search) {
                                    $q->where('name', 'ilike', "%{$search}%")
                                        ->orWhere('code', 'ilike', "%{$search}%");
                                })
                                ->orderBy('name')
                                ->limit(20)
                                ->get()
                                ->mapWithKeys(fn (Tax $t) => [$t->id => "{$t->code} — {$t->name}"])
                                ->all())
                            ->getOptionLabelUsing(fn ($value) => Tax::find($value)
                                ? Tax::find($value)->code.' — '.Tax::find($value)->name
                                : null),
                    ]),

                    Forms\Components\Toggle::make('sale_price_includes_tax')
                        ->label('El precio de venta YA incluye el impuesto')
                        ->helperText('Si está ON, el precio que escribiste arriba es el precio FINAL al cliente. El sistema lo descompone en base + impuesto al facturar. Si está OFF, el impuesto se SUMA al precio al cobrar.')
                        ->inline(false)
                        ->live()
                        ->columnSpanFull(),

                    Forms\Components\Placeholder::make('price_breakdown')
                        ->label('Vista previa del cálculo')
                        ->visible(fn (Forms\Get $get) => (float) $get('default_sale_price') > 0 && $get('default_sale_tax_id'))
                        ->content(function (Forms\Get $get) {
                            $price = (float) $get('default_sale_price');
                            $taxId = $get('default_sale_tax_id');
                            $tax = $taxId ? Tax::find($taxId) : null;
                            if (! $tax || $price <= 0) {
                                return '—';
                            }
                            $rate = (float) $tax->rate;

                            if ($get('sale_price_includes_tax')) {
                                $base = round($price / (1 + $rate / 100), 2);
                                $taxAmount = round($price - $base, 2);

                                return sprintf(
                                    '📊 Cliente paga: $%s · Base: $%s · %s: $%s',
                                    number_format($price, 0, ',', '.'),
                                    number_format($base, 0, ',', '.'),
                                    $tax->code,
                                    number_format($taxAmount, 0, ',', '.'),
                                );
                            } else {
                                $taxAmount = round($price * $rate / 100, 2);
                                $final = round($price + $taxAmount, 2);

                                return sprintf(
                                    '📊 Base: $%s + %s ($%s) = Cliente paga $%s',
                                    number_format($price, 0, ',', '.'),
                                    $tax->code,
                                    number_format($taxAmount, 0, ',', '.'),
                                    number_format($final, 0, ',', '.'),
                                );
                            }
                        })
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('Cuentas contables')
                ->collapsible()
                ->collapsed()
                ->visible(fn () => ModuleGate::active(ModuleGate::ACCOUNTING))
                ->icon('heroicon-o-banknotes')
                ->description('Opcional')
                ->schema([
                    Forms\Components\Placeholder::make('accounts_inheritance_hint')
                        ->label('')
                        ->content(new HtmlString(
                            '<div style="padding:10px 12px; background:#eef2ff; color:#3730a3; border-radius:8px; font-size:13px;">'
                            .'💡 <strong>Estas cuentas son un override opcional.</strong> Si las dejas vacías, el producto hereda las cuentas configuradas en su <strong>categoría</strong> (o en la categoría padre si la suya no las define). Solo configúralas aquí si este producto necesita cuentas distintas a las del resto de su categoría.'
                            .'</div>'
                        )),
                    Forms\Components\Placeholder::make('variable_hint_accounts')
                        ->label('')
                        ->content('💡 Para productos variables, estas cuentas son DEFAULTS que las variantes heredan automáticamente al crearse.')
                        ->visible(fn (Forms\Get $get) => $get('type') === 'variable'),
                    Forms\Components\Group::make()->columns(1)->schema([
                        self::accountSelect(
                            'inventory_account_id',
                            'Cuenta de inventario (override)',
                            'Vacío = heredar de la categoría. Típico: 1435.'
                        )->helperText(fn (Forms\Get $get) => self::inheritanceHint(
                            $get('category_id'),
                            'default_inventory_account_id',
                            'Vacío = heredar de la categoría. Típico: 1435.'
                        )),
                        self::accountSelect(
                            'sale_account_id',
                            'Cuenta de ingreso por venta (override)',
                            'Vacío = heredar de la categoría. Típico: 4135.'
                        )->helperText(fn (Forms\Get $get) => self::inheritanceHint(
                            $get('category_id'),
                            'default_sale_account_id',
                            'Vacío = heredar de la categoría. Típico: 4135.'
                        )),
                        self::accountSelect(
                            'cost_account_id',
                            'Cuenta de costo de venta (override)',
                            'Vacío = heredar de la categoría. Típico: 6135.'
                        )->helperText(fn (Forms\Get $get) => self::inheritanceHint(
                            $get('category_id'),
                            'default_cost_account_id',
                            'Vacío = heredar de la categoría. Típico: 6135.'
                        )),
                    ]),
                ]),

            Forms\Components\Section::make('Sedes / Inventario')
                ->collapsible()
                ->icon('heroicon-o-building-storefront')
                ->schema([
                    Forms\Components\Placeholder::make('variable_hint_locations')
                        ->label('')
                        ->content('💡 Para productos variables, las sedes definidas aquí son DEFAULTS para las variantes. Cada variante maneja su propio inventario por sede de forma independiente.')
                        ->visible(fn (Forms\Get $get) => $get('type') === 'variable'),
                    Forms\Components\Repeater::make('productLocations')
                        ->relationship()
                        ->label('Disponibilidad por sede')
                        ->helperText('Añade las sedes donde este producto está disponible. Cada sede puede tener su propio inventario, precios y stock mínimo.')
                        ->schema([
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
                                ->native(false)
                                ->columnSpan(3),

                            Forms\Components\Toggle::make('active')
                                ->label('Activo')
                                ->default(true)
                                ->columnSpan(1),

                            Forms\Components\TextInput::make('min_stock')
                                ->label('Stock mín.')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->columnSpan(2),

                            Forms\Components\TextInput::make('max_stock')
                                ->label('Stock máx.')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->columnSpan(2),

                            Forms\Components\TextInput::make('reorder_point')
                                ->label('Punto reorden')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->columnSpan(2),

                            Forms\Components\TextInput::make('override_sale_price')
                                ->label('Precio venta (override)')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->prefix('$')
                                ->placeholder('— usa default —')
                                ->columnSpan(3),

                            Forms\Components\TextInput::make('override_purchase_price')
                                ->label('Precio compra (override)')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->prefix('$')
                                ->placeholder('— usa default —')
                                ->columnSpan(3),

                            Forms\Components\TextInput::make('shelf_location')
                                ->label('Ubicación física (estante)')
                                ->maxLength(50)
                                ->placeholder('A-12-3')
                                ->columnSpan(3),

                            Forms\Components\TextInput::make('initial_quantity')
                                ->label('Cantidad inicial')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->default(0)
                                ->dehydrated(false)
                                ->visibleOn('create')
                                ->helperText('Stock con el que arranca esta sede.')
                                ->columnSpan(6),

                            Forms\Components\TextInput::make('initial_unit_cost')
                                ->label('Costo unitario inicial')
                                ->numeric()
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->minValue(0)
                                ->prefix('$')
                                ->dehydrated(false)
                                ->visibleOn('create')
                                ->helperText('Si se deja vacío usa el precio de compra default.')
                                ->columnSpan(6),

                            Forms\Components\Placeholder::make('current_stock_display')
                                ->label('Stock actual')
                                ->visibleOn('edit')
                                ->content(function (Forms\Get $get, ?ProductLocation $record = null) {
                                    $locationId = $get('location_id');
                                    // En el Repeater de productLocations, $record es la fila del pivot
                                    // (ProductLocation) y su product_id es el del producto editado.
                                    $productId = $record?->product_id;
                                    if (! $locationId || ! $productId) {
                                        return '—';
                                    }
                                    $stock = app(InventoryEngine::class)
                                        ->currentStock($productId, $locationId);
                                    $cost = app(InventoryEngine::class)
                                        ->currentAvgCost($productId, $locationId);

                                    return sprintf(
                                        '%s unidades · costo prom. $%s',
                                        number_format($stock, 2),
                                        number_format($cost, 2),
                                    );
                                })
                                ->columnSpan(12),
                        ])
                        ->columns(12)
                        ->addActionLabel('+ Añadir sede')
                        ->reorderableWithButtons()
                        ->itemLabel(fn (array $state): ?string => isset($state['location_id'])
                            ? Location::find($state['location_id'])?->fullName()
                            : 'Nueva sede'),
                ]),

            Forms\Components\Section::make('Modificadores (Restaurante)')
                ->collapsible()
                ->collapsed()
                ->icon('heroicon-o-adjustments-horizontal')
                ->visible(fn () => ModuleGate::active('restaurant')
                    && RestaurantSettings::isEnabled('modifiers'))
                ->schema([
                    Forms\Components\Placeholder::make('modifier_hint')
                        ->label('')
                        ->content('💡 Asocia grupos de modificadores existentes. Al agregar este producto al pedido, el cajero podrá elegir las opciones que correspondan. Los grupos se administran en Restaurante → Modificadores.'),

                    Forms\Components\Select::make('modifierGroups')
                        ->label('Grupos de modificadores')
                        ->relationship('modifierGroups', 'name')
                        ->multiple()
                        ->preload()
                        ->searchable(),
                ]),
        ]);
    }

    /**
     * Texto para el helperText de los campos de override de cuenta contable:
     * si el producto deja el campo vacio, muestra que cuenta heredaria de
     * su categoria. Los impuestos NO se heredan — se configuran producto
     * por producto porque pueden variar dentro de una misma categoria.
     */
    private static function inheritanceHint(?int $categoryId, string $field, string $fallback): string
    {
        if (! $categoryId) {
            return $fallback;
        }
        $category = Category::with('parent')->find($categoryId);
        if (! $category) {
            return $fallback;
        }
        $resolvedId = $category->resolveDefault($field);
        if (! $resolvedId) {
            return "Vacío = heredar (la categoría \"{$category->name}\" no tiene esta cuenta configurada).";
        }
        $account = Account::query()->where('company_id', auth()->user()?->company_id)->find($resolvedId);

        return $account
            ? "Vacío = heredar de la categoría → {$account->code} — {$account->name}"
            : $fallback;
    }

    private static function accountSelect(string $name, string $label, ?string $help = null): Forms\Components\Select
    {
        return Forms\Components\Select::make($name)
            ->label($label)
            ->helperText($help)
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Account::query()
                ->where('company_id', auth()->user()?->company_id)
                ->where('accepts_movements', true)
                ->where('active', true)
                ->where(function ($q) use ($search) {
                    $q->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'ilike', "%{$search}%");
                })
                ->orderBy('code')
                ->limit(50)
                ->get()
                ->mapWithKeys(fn (Account $a) => [$a->id => "{$a->code} — {$a->name}"])
                ->all())
            ->getOptionLabelUsing(fn ($value) => Account::find($value)
                ? Account::find($value)->code.' — '.Account::find($value)->name
                : null);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                Tables\Columns\TextColumn::make('code')
                    ->label('SKU')
                    ->searchable()
                    ->sortable()
                    ->fontFamily('mono')
                    ->weight('semibold'),

                Tables\Columns\TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->description(function (Product $record) {
                        $parts = [];
                        if ($record->barcode) {
                            $parts[] = "Barcode: {$record->barcode}";
                        }
                        if ($record->isVariant() && $record->attributesLabel()) {
                            $parts[] = $record->attributesLabel();
                        }
                        if ($record->isVariable()) {
                            $parts[] = $record->variants()->count().' variantes';
                        }

                        return $parts ? implode(' · ', $parts) : null;
                    }),

                Tables\Columns\TextColumn::make('category.name')
                    ->label('Categoría')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('type')
                    ->label('Tipo')
                    ->formatStateUsing(fn (string $state) => Product::TYPES[$state] ?? $state)
                    ->badge(),

                Tables\Columns\TextColumn::make('default_sale_price')
                    ->label('Precio venta')
                    ->money('COP')
                    ->alignEnd(),

                Tables\Columns\TextColumn::make('default_purchase_price')
                    ->label('Precio compra')
                    ->money('COP')
                    ->alignEnd()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('locations_count')
                    ->label('Sedes')
                    ->counts('locations')
                    ->alignCenter()
                    ->toggleable(),

                Tables\Columns\IconColumn::make('track_inventory')
                    ->label('Inv.')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\IconColumn::make('active')->label('Activo')->boolean(),
            ])
            ->filters([
                Tables\Filters\Filter::make('hide_variants')
                    ->label('Ocultar variantes (ver solo padres y simples)')
                    ->default()
                    ->query(fn (Builder $query) => $query->whereNull('parent_product_id')),
                Tables\Filters\SelectFilter::make('category_id')
                    ->label('Categoría')
                    ->relationship('category', 'name')
                    ->searchable(),
                Tables\Filters\SelectFilter::make('type')->label('Tipo')->options(Product::TYPES),
                Tables\Filters\TernaryFilter::make('is_sellable')->label('Se vende'),
                Tables\Filters\TernaryFilter::make('is_favorite')->label('Favorito en el POS'),
                Tables\Filters\TernaryFilter::make('is_purchasable')->label('Se compra'),
                Tables\Filters\TernaryFilter::make('track_inventory')->label('Controla inventario'),
                Tables\Filters\TernaryFilter::make('active')->label('Activo')->default(true),
            ])
            ->actions([
                Tables\Actions\Action::make('printLabels')
                    ->label('Imprimir etiquetas')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->visible(fn () => LabelsSettings::enabled())
                    ->form([
                        Forms\Components\TextInput::make('qty')
                            ->label('Cantidad de etiquetas')
                            ->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1)->maxValue(1000)->default(1)
                            ->required(),
                    ])
                    ->action(function (Product $record, array $data, $livewire) {
                        $qty = max(1, (int) ($data['qty'] ?? 1));
                        $url = route('labels.print', ['products' => "{$record->id}:{$qty}"]);
                        $livewire->js('window.open('.json_encode($url).", '_blank')");
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('printLabelsBulk')
                    ->label('Imprimir etiquetas')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->visible(fn () => LabelsSettings::enabled())
                    ->form([
                        Forms\Components\TextInput::make('qty_per_product')
                            ->label('Etiquetas por cada producto seleccionado')
                            ->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1)->maxValue(1000)->default(1)
                            ->required(),
                    ])
                    ->action(function ($records, array $data, $livewire) {
                        $qty = max(1, (int) ($data['qty_per_product'] ?? 1));
                        $spec = $records->map(fn ($r) => "{$r->id}:{$qty}")->implode(',');
                        $url = route('labels.print', ['products' => $spec]);
                        $livewire->js('window.open('.json_encode($url).", '_blank')");
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ProductResource\RelationManagers\VariantsRelationManager::class,
            ProductResource\RelationManagers\LocationsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
