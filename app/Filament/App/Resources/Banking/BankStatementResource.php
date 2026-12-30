<?php

namespace App\Filament\App\Resources\Banking;

use App\Filament\App\Resources\Banking\BankStatementResource\Pages;
use App\Filament\Concerns\ResolvesUploadedFile;
use App\Models\Account;
use App\Models\Banking\BankStatement;
use App\Models\Banking\BankStatementFormat;
use App\Services\Banking\BankStatementImporter;
use App\Support\ModuleGate;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * Extractos bancarios cargados.
 *
 * Desde aquí se sube el archivo del banco; el trabajo de conciliar pasa en
 * la ficha de cada extracto.
 *
 * El mapeo de columnas se pregunta la primera vez por cuenta y se recuerda:
 * cada banco exporta a su manera, y adivinarlo acierta casi siempre —que en
 * conciliación significa que un día los movimientos entran invertidos y
 * nadie lo nota—.
 */
class BankStatementResource extends Resource
{
    protected static ?string $model = BankStatement::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-arrow-up';

    protected static ?string $navigationLabel = 'Extractos bancarios';

    protected static ?string $modelLabel = 'Extracto';

    protected static ?string $pluralModelLabel = 'Extractos bancarios';

    protected static ?string $navigationGroup = 'Contabilidad';

    protected static ?int $navigationSort = 41;

    protected static ?string $slug = 'bancos/extractos';

    public static function canAccess(): bool
    {
        if (! \App\Support\AccountantContext::ready()) {
            return false;
        }

        if (! ModuleGate::active(ModuleGate::ACCOUNTING)) {
            return false;
        }

        return (bool) auth()->user()?->can('reports.general_ledger');
    }

    public static function canCreate(): bool
    {
        // No se crean a mano: nacen de un archivo del banco.
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('period_to', 'desc')
            ->emptyStateHeading('Todavía no has cargado ningún extracto')
            ->emptyStateDescription('Sube el archivo que entrega el banco (.xlsx o .csv) para conciliar contra los libros.')
            ->columns([
                Tables\Columns\TextColumn::make('account.code')
                    ->label('Cuenta')
                    ->state(fn (BankStatement $r) => $r->account?->fullName() ?? '—')
                    ->searchable()->limit(34),

                Tables\Columns\TextColumn::make('period_from')->label('Desde')->date('Y-m-d'),
                Tables\Columns\TextColumn::make('period_to')->label('Hasta')->date('Y-m-d')->sortable(),

                Tables\Columns\TextColumn::make('lines_count')->label('Movimientos')->alignEnd(),

                Tables\Columns\TextColumn::make('pendientes')
                    ->label('Sin cruzar')
                    ->state(fn (BankStatement $r) => $r->lines()->where('status', 'pendiente')->count())
                    ->alignEnd()
                    ->badge()
                    ->color(fn ($state) => $state > 0 ? 'warning' : 'success'),

                Tables\Columns\TextColumn::make('closing_balance')
                    ->label('Saldo extracto')->money('COP')->alignEnd()->placeholder('—'),

                Tables\Columns\TextColumn::make('file_name')
                    ->label('Archivo')->limit(26)->toggleable()->placeholder('—'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Cargado')->dateTime('Y-m-d H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('account_id')
                    ->label('Cuenta bancaria')
                    ->options(fn () => static::cuentasBancarias()),
            ])
            ->headerActions([
                static::subirAction(),
            ])
            ->actions([
                Tables\Actions\Action::make('conciliar')
                    ->label('Conciliar')
                    ->icon('heroicon-o-scale')
                    ->color('primary')
                    ->url(fn (BankStatement $r) => Pages\ConciliarExtracto::getUrl(['record' => $r->id])),

                Tables\Actions\DeleteAction::make()
                    ->label('Borrar')
                    ->modalDescription('Se borra el extracto y sus movimientos. Lo que ya se haya '
                        .'conciliado queda sin cruzar, y los asientos creados desde aquí NO se borran: '
                        .'si hay que deshacerlos, hazlo antes desde la pantalla de conciliación.')
                    ->visible(fn () => (bool) auth()->user()?->can('journal_entries.create')),
            ]);
    }

    /* ------------------------------------------------------------------ */

    use ResolvesUploadedFile;

    /**
     * Subir el archivo del banco.
     *
     * El mapeo viene prellenado con lo que se guardó para esa cuenta, así
     * que a partir de la segunda carga es cuestión de elegir el archivo.
     */
    protected static function subirAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('subir')
            ->label('Subir extracto')
            ->icon('heroicon-o-arrow-up-tray')
            ->color('primary')
            ->visible(fn () => (bool) auth()->user()?->can('journal_entries.create'))
            ->modalHeading('Subir el extracto del banco')
            ->modalDescription(new HtmlString(
                'Acepta <strong>.xlsx</strong> y <strong>.csv</strong>. Si el banco entrega PDF, '
                .'hay que exportarlo a Excel primero. Dile al sistema qué columna es cada cosa: '
                .'se recuerda para esta cuenta y no vuelve a preguntarlo.'
            ))
            ->modalWidth('3xl')
            ->form([
                Forms\Components\Select::make('account_id')
                    ->label('Cuenta bancaria')
                    ->required()->searchable()->live()
                    ->options(fn () => static::cuentasBancarias())
                    ->helperText('Cuentas 1105 Caja, 1110 Bancos, 1120 Ahorros…'),

                Forms\Components\FileUpload::make('file')
                    ->label('Archivo del banco')
                    ->required()
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-excel',
                        'text/csv', 'text/plain',
                    ])
                    ->maxSize(10240)
                    ->disk('local')->directory('tmp/bank-statements')->visibility('private'),

                Forms\Components\TextInput::make('closing_balance')
                    ->label('Saldo final del extracto')
                    ->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->prefix('$')
                    ->helperText('Es contra lo que se mide si la conciliación cuadró.'),

                Forms\Components\Section::make('Qué columna es cada cosa')
                    ->description('Se cuentan como en Excel: la primera columna es la 1.')
                    ->columns(4)
                    ->schema([
                        Forms\Components\TextInput::make('header_row')
                            ->label('Los datos empiezan en la fila')
                            ->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1)->default(2)->required()
                            ->helperText('Sin contar membretes ni la fila de títulos.'),

                        Forms\Components\TextInput::make('date_column')
                            ->label('Fecha')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1)->required(),

                        Forms\Components\Select::make('date_format')
                            ->label('Formato de la fecha')->native(false)
                            ->options([
                                'd/m/Y' => '31/01/2026 (día/mes/año)',
                                'm/d/Y' => '01/31/2026 (mes/día/año)',
                                'Y-m-d' => '2026-01-31',
                                'd-m-Y' => '31-01-2026',
                            ])
                            ->default('d/m/Y')->required()
                            // 03/04/2026 no se distingue sola, y equivocarse
                            // mueve el movimiento tres semanas de sitio.
                            ->helperText('03/04/2026 puede ser marzo o abril: hay que decirlo.'),

                        Forms\Components\TextInput::make('description_column')
                            ->label('Descripción')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1),

                        Forms\Components\TextInput::make('reference_column')
                            ->label('Referencia')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1),

                        Forms\Components\TextInput::make('amount_column')
                            ->label('Valor (una sola columna)')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1)
                            ->helperText('Si el banco trae un valor con signo.'),

                        Forms\Components\TextInput::make('debit_column')
                            ->label('Débito (salidas)')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1)
                            ->helperText('Si trae dos columnas.'),

                        Forms\Components\TextInput::make('credit_column')
                            ->label('Crédito (entradas)')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1),

                        Forms\Components\TextInput::make('balance_column')
                            ->label('Saldo')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(1),
                    ]),
            ])
            ->fillForm(function () {
                // Prellenado con lo último que se usó, para que la segunda
                // carga sea solo elegir el archivo.
                $formato = BankStatementFormat::query()
                    ->where('company_id', auth()->user()?->company_id)
                    ->latest('updated_at')->first();

                return $formato
                    ? $formato->only([
                        'account_id', 'header_row', 'date_column', 'description_column',
                        'reference_column', 'amount_column', 'debit_column',
                        'credit_column', 'balance_column', 'date_format',
                    ])
                    : ['header_row' => 2, 'date_format' => 'd/m/Y'];
            })
            ->modalSubmitActionLabel('Subir y leer')
            ->action(function (array $data) {
                $cuenta = Account::query()
                    ->where('company_id', auth()->user()?->company_id)
                    ->find($data['account_id']);

                if (! $cuenta) {
                    Notification::make()->danger()->title('Esa cuenta no existe')->send();

                    return;
                }

                $ruta = (new class
                {
                    use ResolvesUploadedFile;

                    public function resolver(mixed $estado): ?string
                    {
                        return $this->resolveUploadedFile($estado);
                    }
                })->resolver($data['file'] ?? null);

                if (! $ruta) {
                    Notification::make()->danger()->title('No se encontró el archivo subido')->send();

                    return;
                }

                $formato = BankStatementFormat::updateOrCreate(
                    ['company_id' => $cuenta->company_id, 'account_id' => $cuenta->id],
                    collect($data)->only([
                        'header_row', 'date_column', 'description_column', 'reference_column',
                        'amount_column', 'debit_column', 'credit_column', 'balance_column', 'date_format',
                    ])->map(fn ($v) => $v === '' ? null : $v)->all(),
                );

                // Cargar dos veces el mismo mes duplicaría los movimientos del
                // banco, y entonces el cuadre no significaría nada. Se avisa,
                // no se bloquea: hay bancos que entregan el mes en dos archivos.
                $solapado = BankStatement::query()
                    ->where('company_id', $cuenta->company_id)
                    ->where('account_id', $cuenta->id)
                    ->exists();

                try {
                    $r = app(BankStatementImporter::class)->importar(
                        $cuenta,
                        $ruta,
                        $formato,
                        is_string($data['file'] ?? null) ? basename($data['file']) : null,
                        isset($data['closing_balance']) && $data['closing_balance'] !== ''
                            ? (float) $data['closing_balance']
                            : null,
                    );
                } catch (\Throwable $e) {
                    Notification::make()->danger()
                        ->title('No se pudo leer el archivo')->body($e->getMessage())
                        ->persistent()->send();

                    return;
                }

                $aviso = '';

                if ($solapado) {
                    $yaEstaba = BankStatement::query()
                        ->where('company_id', $cuenta->company_id)
                        ->where('account_id', $cuenta->id)
                        ->where('id', '!=', $r['extracto']->id)
                        ->where('period_from', '<=', $r['extracto']->period_to)
                        ->where('period_to', '>=', $r['extracto']->period_from)
                        ->exists();

                    if ($yaEstaba) {
                        $aviso = ' ⚠️ Ya había un extracto de esta cuenta que cubre esas fechas: '
                            .'revisa que no estés cargando lo mismo dos veces.';
                    }
                }

                Notification::make()->success()
                    ->title("Extracto cargado: {$r['leidas']} movimiento(s)")
                    ->body(($r['descartadas'] > 0
                        ? "Se descartaron {$r['descartadas']} fila(s) sin fecha o sin valor (membretes y totales)."
                        : '').$aviso)
                    ->persistent()
                    ->send();
            });
    }

    /** @return array<int, string> */
    protected static function cuentasBancarias(): array
    {
        return Account::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('accepts_movements', true)->where('active', true)
            ->where('code', 'like', '11%')
            ->orderBy('code')->limit(60)->get()
            ->mapWithKeys(fn (Account $a) => [$a->id => $a->fullName()])
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBankStatements::route('/'),
            'conciliar' => Pages\ConciliarExtracto::route('/{record}/conciliar'),
        ];
    }
}
