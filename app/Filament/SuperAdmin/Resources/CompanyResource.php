<?php

namespace App\Filament\SuperAdmin\Resources;

use App\Filament\SuperAdmin\Resources\CompanyResource\Pages;
use App\Filament\SuperAdmin\Resources\CompanyResource\RelationManagers;
use App\Models\Account;
use App\Models\Company;
use App\Models\Tax;
use App\Services\Accounting\PucProvisioner;
use App\Services\Accounting\TaxesProvisioner;
use App\Services\Ai\AiCredits;
use App\Services\Ai\AiMoney;
use App\Services\Maintenance\CompanyDataReset;
use App\Services\Maintenance\CompanyEraser;
use App\Support\ResumenDeEmpresa;
use Filament\Forms;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class CompanyResource extends Resource
{
    protected static ?string $model = Company::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationLabel = 'Compañías';

    protected static ?string $modelLabel = 'Compañía';

    protected static ?string $pluralModelLabel = 'Compañías';

    protected static ?int $navigationSort = 5;

    public static function form(Form $form): Form
    {
        return $form->schema([
            // El resumen va PRIMERO y no al final: es lo que se viene a mirar
            // cuando se abre una empresa desde soporte. Los datos de
            // identificacion ya se conocen —se llego aqui buscandolos—.
            Forms\Components\Section::make('Resumen de la operación')
                ->description('Lo que esta empresa hace con el sistema. Se calcula al abrir la ficha.')
                ->collapsible()
                ->schema([
                    Forms\Components\Placeholder::make('resumen')
                        ->label('')
                        ->content(fn (?Company $record) => $record
                            ? new HtmlString(static::resumenHtml($record))
                            : 'Disponible al guardar la empresa.'),
                ]),

            Forms\Components\Section::make('Identificación')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nombre comercial')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('legal_name')
                        ->label('Razón social')
                        ->maxLength(255),

                    Forms\Components\Select::make('document_type')
                        ->label('Tipo de documento')
                        ->options([
                            'nit' => 'NIT',
                            'cc' => 'CC',
                            'ce' => 'CE',
                            'pasaporte' => 'Pasaporte',
                            'rut' => 'RUT',
                        ])
                        ->required(),

                    TextInput::make('nit')
                        ->label('Número')
                        ->required()
                        ->unique(ignoreRecord: true),

                    TextInput::make('dv')->label('DV')->maxLength(1),

                    Forms\Components\Select::make('organization_type')
                        ->label('Tipo de organización')
                        ->options([
                            'juridica' => 'Persona Jurídica',
                            'natural' => 'Persona Natural',
                        ])
                        ->required(),
                ]),

            Forms\Components\Section::make('Identidad visual')
                ->description('Logo de la empresa — aparece en tickets POS, facturas y menú público cuando no se haya cargado uno específico.')
                ->schema([
                    Forms\Components\FileUpload::make('logo_path')
                        ->label('Logo de la empresa')
                        ->image()
                        ->imageEditor()
                        ->directory('companies/logos')
                        ->visibility('public')
                        ->maxSize(2048)
                        ->helperText('PNG o JPG, máximo 2 MB. Recomendado fondo transparente y proporción horizontal (ej. 600×200 px).'),
                ]),

            Forms\Components\Section::make('Configuración fiscal y operativa')
                ->columns(3)
                ->schema([
                    Forms\Components\Select::make('regime_type')
                        ->label('Régimen')
                        ->options([
                            'comun' => 'Responsable de IVA',
                            'no_responsable_iva' => 'No Responsable de IVA',
                            'gran_contribuyente' => 'Gran Contribuyente',
                            'simplificado' => 'Simplificado',
                        ])
                        ->required(),

                    Forms\Components\Select::make('accounting_method')
                        ->label('Contabilidad')
                        ->options([
                            'niif_pymes' => 'NIIF Pymes',
                            'niif_full' => 'NIIF Full',
                        ])
                        ->required(),

                    Forms\Components\Select::make('inventory_method')
                        ->label('Inventario')
                        ->options([
                            'weighted_average' => 'Promedio Ponderado',
                            'fifo' => 'FIFO',
                            'lifo' => 'LIFO',
                        ])
                        ->required(),

                    Forms\Components\Select::make('currency')
                        ->label('Moneda')
                        ->options(['COP' => 'COP', 'USD' => 'USD'])
                        ->required(),
                ]),

            Forms\Components\Section::make('Contacto')
                ->columns(2)
                ->schema([
                    TextInput::make('email')->email(),
                    TextInput::make('phone')->tel(),
                    TextInput::make('address')->columnSpanFull(),
                    TextInput::make('city'),
                    TextInput::make('department'),
                ]),

            Forms\Components\Section::make('Estado')
                ->columns(2)
                ->schema([
                    Forms\Components\Toggle::make('active')->label('Activa'),
                ]),

            Forms\Components\Section::make('Módulos activos')
                ->description('Habilita capacidades verticales de esta empresa. Las requeridas por el plan se activan solas. Apagar Contabilidad solo OCULTA lo contable: los asientos se siguen generando, así que al activarla la empresa ve sus libros completos desde el primer día.')
                ->schema([
                    Forms\Components\CheckboxList::make('active_modules')
                        ->label('Módulos opcionales')
                        ->options([
                            'accounting' => 'Contabilidad (plan de cuentas, asientos, libros y estados financieros)',
                            'restaurant' => 'Restaurante (mesas, comandas, cocina, delivery)',
                            'parking' => 'Parqueadero (tarifas, espacios, mensualidades, incidentes)',
                            'billiards' => 'Billares (mesas, tiempo de juego, consumos, tarifas por franja)',
                            'hotel' => 'Hotel (zonas, habitaciones, reservas, huéspedes, folio)',
                            'order_taking' => 'Toma pedidos B2B (listas de precios, pedidos, despachos, cartera)',
                            'pharmacy' => 'Farmacia (próximamente)',
                            'retail' => 'Retail / Tiendas (próximamente)',
                            'services' => 'Servicios profesionales (próximamente)',
                            'ecommerce' => 'E-commerce (próximamente)',
                            'payroll' => 'Nómina (próximamente)',
                            'assets' => 'Activos fijos avanzado (próximamente)',
                            'multi_currency' => 'Multi-moneda',
                        ])
                        ->columns(2)
                        ->bulkToggleable(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Las ocultas se caen de este listado pero NO de getEloquentQuery(),
            // asi que su ficha sigue abriendose por URL directa.
            ->modifyQueryUsing(fn (Builder $query) => $query->visibleInAdmin())
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold')
                    ->description(fn (Company $record) => strtoupper($record->document_type).' '.$record->fullNit()),

                Tables\Columns\TextColumn::make('city')
                    ->label('Ciudad')
                    ->searchable(),

                Tables\Columns\TextColumn::make('locations_count')
                    ->label('Sedes')
                    ->counts('locations')
                    ->alignCenter()
                    ->sortable(),

                Tables\Columns\TextColumn::make('users_count')
                    ->label('Usuarios')
                    ->counts('users')
                    ->alignCenter()
                    ->sortable(),

                Tables\Columns\TextColumn::make('activeSubscription.plan.name')
                    ->label('Plan actual')
                    ->badge()
                    ->placeholder('Sin suscripción'),

                Tables\Columns\TextColumn::make('activeSubscription.status')
                    ->label('Estado sub.')
                    ->badge()
                    ->color(fn (?string $state) => match ($state) {
                        'trial' => 'warning',
                        'active' => 'success',
                        'past_due' => 'warning',
                        'cancelled', 'expired' => 'gray',
                        'suspended' => 'danger',
                        default => 'gray',
                    })
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('activeSubscription.ends_at')
                    ->label('Vence')
                    ->date('Y-m-d')
                    ->placeholder('—'),

                Tables\Columns\IconColumn::make('active')->label('Activa')->boolean(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Registrada')
                    ->date('Y-m-d')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('active')->label('Activa'),
                Tables\Filters\Filter::make('without_subscription')
                    ->label('Sin suscripción activa')
                    ->query(fn (Builder $query) => $query->whereDoesntHave('activeSubscription')),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),

                // Recarga del saldo de Claude. Es la contraparte del boton de
                // WhatsApp que el cliente usa para pedirla: Tecmax cobra por
                // fuera y aqui abona lo pagado.
                Tables\Actions\Action::make('recargarSaldoClaude')
                    ->label('Saldo Claude')
                    ->icon('heroicon-o-sparkles')
                    ->color('warning')
                    ->modalHeading(fn (Company $record) => 'Saldo Claude — '.$record->name)
                    ->modalDescription(fn (Company $record) => sprintf(
                        'Saldo actual: %s (≈ %s)',
                        AiMoney::usd(app(AiCredits::class)->saldo($record)),
                        AiMoney::cop(app(AiCredits::class)->saldo($record)),
                    ))
                    ->modalSubmitActionLabel('Aplicar')
                    ->form([
                        Forms\Components\Radio::make('tipo')
                            ->label('Tipo de movimiento')
                            ->options([
                                'recarga' => 'Recarga (suma)',
                                'ajuste' => 'Ajuste (puede restar)',
                            ])
                            ->default('recarga')
                            ->live()
                            ->required(),

                        TextInput::make('monto')
                            ->label('Valor en dolares')
                            ->numeric()
                            ->extraInputAttributes(['onwheel' => 'this.blur()'])
                            ->step(0.01)
                            ->required()
                            ->prefix('US$')
                            ->live(onBlur: true)
                            ->helperText(fn (Forms\Get $get) => $get('tipo') === 'ajuste'
                                ? 'Usa un valor negativo para descontar.'
                                : 'Lo que el cliente pago. El monedero va en dolares porque asi '
                                    .'factura Anthropic: si recarga 50, ve 50.')
                            ->hint(fn (Forms\Get $get) => $get('monto')
                                ? '≈ '.AiMoney::cop((float) $get('monto'))
                                : null),

                        TextInput::make('nota')
                            ->label('Nota')
                            ->maxLength(200)
                            ->placeholder('Ej. Transferencia Bancolombia 12/09'),
                    ])
                    ->action(function (Company $record, array $data) {
                        $creditos = app(AiCredits::class);
                        $monto = (float) $data['monto'];

                        $movimiento = $data['tipo'] === 'ajuste'
                            ? $creditos->ajustar($record, $monto, $data['nota'] ?: 'Ajuste manual')
                            : $creditos->recargar($record, $monto, $data['nota'] ?: null);

                        Notification::make()
                            ->success()
                            ->title('Saldo actualizado')
                            ->body(sprintf('%s queda con %s de saldo.',
                                $record->name,
                                AiMoney::usd((float) $movimiento->balance_after)))
                            ->send();
                    }),

                Tables\Actions\Action::make('provisionPuc')
                    ->label('Provisionar PUC')
                    ->icon('heroicon-o-list-bullet')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading('Provisionar Plan Único de Cuentas')
                    ->modalDescription(fn (Company $record) => sprintf(
                        'La empresa "%s" tiene actualmente %d cuentas. Esto añadirá el PUC estándar Colombia (~280 cuentas) sin duplicar las que ya existan.',
                        $record->name,
                        Account::withoutGlobalScopes()->where('company_id', $record->id)->count()
                    ))
                    ->modalSubmitActionLabel('Provisionar')
                    ->action(function (Company $record) {
                        $created = app(PucProvisioner::class)->provision($record);

                        Notification::make()
                            ->success()
                            ->title('PUC provisionado')
                            ->body("Se crearon {$created} cuentas nuevas en {$record->name}.")
                            ->send();
                    }),

                Tables\Actions\Action::make('provisionTaxes')
                    ->label('Provisionar Impuestos')
                    ->icon('heroicon-o-receipt-percent')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading('Provisionar Impuestos Colombia')
                    ->modalDescription(fn (Company $record) => sprintf(
                        'La empresa "%s" tiene actualmente %d impuestos. Esto añadirá el catálogo estándar (IVA 19/5/0, INC, Retefuente, ReteIVA, ReteICA — ~13 impuestos) sin duplicar.',
                        $record->name,
                        Tax::withoutGlobalScopes()->where('company_id', $record->id)->count()
                    ))
                    ->modalSubmitActionLabel('Provisionar')
                    ->action(function (Company $record) {
                        $created = app(TaxesProvisioner::class)->provision($record);

                        Notification::make()
                            ->success()
                            ->title('Impuestos provisionados')
                            ->body("Se crearon {$created} impuestos nuevos en {$record->name}.")
                            ->send();
                    }),

                Tables\Actions\ActionGroup::make([
                    self::resetDataAction(withProducts: false),
                    self::resetDataAction(withProducts: true),
                    self::eliminarEmpresaAction(),
                ])
                    ->label('Resetear datos')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('danger')
                    ->button(),
            ]);
    }

    /**
     * Borrar la empresa entera, sin vuelta atrás.
     *
     * Es para la empresa que no debería existir: el registro de prueba que
     * nadie terminó de montar, la demo vieja, el alta duplicada. Para la
     * empresa viva que quiere empezar limpia está «Resetear datos», que
     * conserva la configuración.
     *
     * Tres salvaguardas, y la más importante no es la que parece:
     *
     *  1. Solo super-admin.
     *  2. Hay que escribir el NIT exacto. Un «¿está seguro?» se contesta
     *     que sí sin leerlo; un NIT hay que ir a buscarlo.
     *  3. **La modal dice qué hay adentro**: cuántas facturas, cuántos
     *     asientos, cuántos usuarios. Es lo que de verdad frena la mano
     *     cuando uno se equivocó de fila, porque una empresa de prueba se
     *     ve vacía y un cliente real no.
     *
     * No hay acción masiva a propósito. Borrar ocho empresas son ocho
     * confirmaciones, y eso es una característica: cada una obliga a mirar
     * lo que se está destruyendo.
     */
    protected static function eliminarEmpresaAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('eliminarEmpresa')
            ->label('ELIMINAR la empresa completa')
            ->icon('heroicon-o-fire')
            ->color('danger')
            ->visible(fn () => (bool) auth()->user()?->is_super_admin)
            ->modalIcon('heroicon-o-fire')
            ->modalIconColor('danger')
            ->modalHeading('Eliminar la empresa y todo lo suyo')
            ->modalWidth('xl')
            ->modalDescription(function (Company $record) {
                $grave = app(CompanyEraser::class)->loGrave($record);

                $msg = sprintf(
                    'Vas a borrar "%s" (NIT %s) y TODO lo que tiene dentro: usuarios, '
                    .'contabilidad, facturas, productos, inventario y la configuración. '
                    ."La empresa deja de existir.\n\n",
                    $record->name,
                    $record->nit,
                );

                if ($grave === []) {
                    $msg .= 'Esta empresa está vacía: no tiene facturas, ni asientos, ni usuarios.';
                } else {
                    $msg .= "Esto es lo que hay adentro ahora mismo:\n";

                    foreach ($grave as $que => $cuantos) {
                        $msg .= "  · {$que}: ".number_format($cuantos)."\n";
                    }

                    $msg .= "\nSi esperabas una empresa vacía y ves cifras, estás en la fila equivocada.";
                }

                $msg .= "\n\nNo se puede deshacer y no hay papelera.";

                return $msg;
            })
            ->form([
                TextInput::make('confirm_nit')
                    ->label('Escribe el NIT de la empresa para confirmar')
                    ->placeholder('NIT exacto, sin puntos ni guiones')
                    ->required()
                    ->autocomplete('off')
                    ->helperText('Se valida el NIT para que no se borre la empresa equivocada.'),
            ])
            ->modalSubmitActionLabel('Eliminar para siempre')
            ->action(function (Company $record, array $data) {
                if (trim((string) ($data['confirm_nit'] ?? '')) !== (string) $record->nit) {
                    Notification::make()->danger()
                        ->title('El NIT no coincide')
                        ->body('No se borró nada.')
                        ->persistent()->send();

                    return;
                }

                // Nadie se borra el piso donde está parado: un super-admin
                // que elimine su propia empresa se queda sin sesión a mitad
                // de la operación.
                if ((int) auth()->user()?->company_id === (int) $record->id) {
                    Notification::make()->danger()
                        ->title('Esa es tu propia empresa')
                        ->body('No se puede borrar la empresa a la que perteneces.')
                        ->persistent()->send();

                    return;
                }

                $nombre = $record->name;

                try {
                    $borradas = app(CompanyEraser::class)->borrar($record);
                } catch (\Throwable $e) {
                    Notification::make()->danger()
                        ->title('No se borró nada')
                        ->body($e->getMessage())
                        ->persistent()->send();

                    return;
                }

                Notification::make()->success()
                    ->title('Empresa eliminada')
                    ->body(sprintf(
                        '"%s" ya no existe. Se borraron %s registros de %d tablas.',
                        $nombre,
                        number_format(array_sum($borradas)),
                        count($borradas),
                    ))
                    ->persistent()->send();
            });
    }

    /**
     * Acción destructiva: borra los datos transaccionales de la empresa.
     * - $withProducts=false  → conserva products y product_locations (stock queda en 0 al borrar inventory_movements).
     * - $withProducts=true   → borra TODO incluyendo productos.
     *
     * Doble salvaguarda: el usuario debe escribir el NIT EXACTO en un input
     * antes de poder confirmar (anti error humano). Solo super-admin puede
     * ver/ejecutar la acción.
     */
    protected static function resetDataAction(bool $withProducts): Tables\Actions\Action
    {
        $modeKey = $withProducts ? 'full' : 'preserve';
        $modeLabel = $withProducts
            ? 'Borrar TODO (incluso productos)'
            : 'Borrar datos (mantener productos)';

        return Tables\Actions\Action::make('reset_'.$modeKey)
            ->label($modeLabel)
            ->icon($withProducts ? 'heroicon-o-trash' : 'heroicon-o-archive-box-x-mark')
            ->color('danger')
            ->visible(fn () => (bool) auth()->user()?->is_super_admin)
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('danger')
            ->modalHeading($modeLabel)
            ->modalWidth('xl')
            ->modalDescription(function (Company $record) use ($withProducts) {
                $preview = app(CompanyDataReset::class)
                    ->preview($record, withProducts: $withProducts);
                $total = array_sum($preview);

                $msg = sprintf(
                    'Vas a borrar todos los datos transaccionales de "%s" (NIT %s). ',
                    $record->name,
                    $record->nit,
                );
                $msg .= $withProducts
                    ? 'Esto incluye los PRODUCTOS y todo su histórico. '
                    : 'Los productos se mantienen pero su inventario queda en 0. ';
                $msg .= 'NO se borran usuarios, clientes, proveedores, sedes, PUC, impuestos, plantillas ni catálogos del restaurante. ';
                $msg .= 'La operación es IRREVERSIBLE.';

                if ($total === 0) {
                    $msg .= "\n\nLa empresa no tiene datos transaccionales — no hay nada para borrar.";
                } else {
                    $msg .= "\n\nSe borrarán {$total} registros distribuidos así:";
                    arsort($preview);
                    $top = array_slice($preview, 0, 8, true);
                    foreach ($top as $table => $count) {
                        $msg .= "\n  · {$table}: ".number_format($count);
                    }
                    if (count($preview) > 8) {
                        $msg .= "\n  · ... y ".(count($preview) - 8).' tabla(s) más';
                    }
                }

                return $msg;
            })
            ->form([
                TextInput::make('confirm_nit')
                    ->label('Escribe el NIT de la empresa para confirmar')
                    ->placeholder('NIT exacto sin puntos ni guiones')
                    ->required()
                    ->autocomplete('off')
                    ->helperText('Esta acción no se puede deshacer. Validamos el NIT para evitar borrar la empresa equivocada.'),
            ])
            ->modalSubmitActionLabel('Borrar definitivamente')
            ->action(function (Company $record, array $data) use ($withProducts) {
                if (trim((string) ($data['confirm_nit'] ?? '')) !== (string) $record->nit) {
                    Notification::make()
                        ->danger()
                        ->title('NIT no coincide')
                        ->body('El NIT digitado no coincide con el de la empresa. No se borró nada.')
                        ->persistent()
                        ->send();

                    return;
                }

                try {
                    $service = app(CompanyDataReset::class);
                    $counts = $withProducts
                        ? $service->resetTransactional($record)
                        : $service->resetTransactionalKeepingProducts($record);

                    $total = array_sum($counts);
                    Notification::make()
                        ->success()
                        ->title('Reset completado')
                        ->body(sprintf(
                            'Se borraron %s registros de "%s". %s',
                            number_format($total),
                            $record->name,
                            $withProducts
                                ? 'Productos eliminados.'
                                : 'Productos conservados (inventario en 0).',
                        ))
                        ->persistent()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('Error en el reset')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();
                }
            });
    }

    /**
     * El resumen, en tarjetas.
     *
     * Se arma en HTML y no con componentes de Filament porque son doce cifras
     * de solo lectura: doce Placeholders serian doce consultas y una pantalla
     * que tarda en abrir.
     */
    protected static function resumenHtml(Company $record): string
    {
        $r = ResumenDeEmpresa::de($record);

        $plata = fn ($n) => '$'.number_format((float) $n, 0, ',', '.');

        $tarjeta = fn (string $titulo, string $valor, ?string $nota = null, string $color = '#111827') => '<div style="background:#f9fafb; border:1px solid #e5e7eb; border-radius:8px; padding:10px 12px;">'
            .'<div style="font-size:11px; color:#6b7280; text-transform:uppercase; letter-spacing:.03em;">'.e($titulo).'</div>'
            .'<div style="font-size:19px; font-weight:800; color:'.$color.'; line-height:1.25;">'.e($valor).'</div>'
            .($nota ? '<div style="font-size:11px; color:#6b7280;">'.e($nota).'</div>' : '')
            .'</div>';

        // La ultima venta es el dato que de verdad dice si la empresa sigue
        // viva, asi que se colorea: un mes sin facturar es una senal.
        if ($r['ultima_venta'] === null) {
            $ventaTxt = 'Nunca';
            $ventaNota = 'No ha facturado';
            $ventaColor = '#b91c1c';
        } else {
            $dias = $r['dias_sin_vender'];
            $ventaTxt = $r['ultima_venta']->format('d/m/Y');
            $ventaNota = $dias === 0 ? 'Hoy' : ('Hace '.$dias.' día'.($dias === 1 ? '' : 's'));
            $ventaColor = $dias <= 7 ? '#047857' : ($dias <= 30 ? '#b45309' : '#b91c1c');
        }

        $tarjetas = implode('', [
            $tarjeta('Sedes / bodegas', (string) $r['sedes']),
            $tarjeta('Usuarios', (string) $r['usuarios'], $r['usuarios_activos'].' activos'),
            $tarjeta('Facturas POS', number_format($r['facturas_pos'], 0, ',', '.')),
            $tarjeta('Facturas electrónicas', number_format($r['facturas_electronicas'], 0, ',', '.')),
            $tarjeta('Última venta', $ventaTxt, $ventaNota, $ventaColor),
            $tarjeta('Vendido este mes', $plata($r['vendido_mes'])),
            $tarjeta('Vendido histórico', $plata($r['vendido_total'])),
            $tarjeta('Productos', number_format($r['productos'], 0, ',', '.')),
            $tarjeta('Clientes', number_format($r['clientes'], 0, ',', '.')),
        ]);

        return '<div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:8px;">'
            .$tarjetas.'</div>';
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\SubscriptionsRelationManager::class,
            RelationManagers\UsersRelationManager::class,
            RelationManagers\LocationsRelationManager::class,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCompanies::route('/'),
            'edit' => Pages\EditCompany::route('/{record}/edit'),
        ];
    }
}
