<?php

namespace App\Filament\App\Resources\Banking\BankStatementResource\Pages;

use App\Filament\App\Resources\Banking\BankStatementResource;
use App\Models\Account;
use App\Models\Banking\BankStatement;
use App\Models\Banking\BankStatementLine;
use App\Models\JournalEntryLine;
use App\Models\ThirdParty;
use App\Services\Banking\BankStatementMatcher;
use App\Services\Banking\BankStatementPosting;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * La pantalla donde se concilia.
 *
 * Arriba el cuadre; abajo, los movimientos del banco con lo que el sistema
 * propone para cada uno. Tres caminos por línea:
 *
 *   - cruzarla con un movimiento del libro (automático si no hay duda, a
 *     mano si hay varios candidatos);
 *   - contabilizarla, cuando está en el banco y no en los libros (una
 *     comisión, el 4x1000);
 *   - ignorarla, diciendo por qué.
 *
 * El botón de conciliar automático NO elige cuando hay dudas: cruza lo que
 * tiene un solo candidato y deja el resto a la vista. Una conciliación
 * automática equivocada deja las cifras cuadrando, y entonces el error ya no
 * se puede encontrar.
 */
class ConciliarExtracto extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = BankStatementResource::class;

    protected static string $view = 'filament.app.resources.banking.conciliar';

    // El `$record` lo gestiona Filament. Declararlo aquí como
    // `public BankStatement $record` rompe al montar: Livewire intenta
    // asignarle el id —un entero— a una propiedad tipada como modelo.
    use InteractsWithRecord;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    /** El extracto, ya tipado, para no andar comprobando nulls por todas partes. */
    protected function extracto(): BankStatement
    {
        /** @var BankStatement $extracto */
        $extracto = $this->getRecord();

        return $extracto;
    }

    public function getTitle(): string
    {
        return 'Conciliar — '.($this->extracto()->account?->fullName() ?? '');
    }

    public function getSubheading(): ?string
    {
        return $this->extracto()->period_from?->format('Y-m-d')
            .' a '.$this->extracto()->period_to?->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    public function getCuadreProperty(): array
    {
        return app(BankStatementMatcher::class)->cuadre($this->extracto());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('autoConciliar')
                ->label('Conciliar automático')
                ->icon('heroicon-o-bolt')
                ->color('primary')
                ->modalDescription('Cruza los movimientos que coinciden en valor exacto y fecha y '
                    .'que tienen UN SOLO candidato. Los que tengan varios se quedan para que los '
                    .'decidas tú: elegir al azar dejaría las cifras cuadrando con el cruce equivocado.')
                ->modalSubmitActionLabel('Conciliar lo que no tenga dudas')
                ->action(function () {
                    $r = app(BankStatementMatcher::class)->conciliar($this->extracto());

                    Notification::make()
                        ->title("{$r['conciliadas']} movimiento(s) conciliado(s)")
                        ->body(trim(sprintf(
                            '%s %s',
                            $r['ambiguas'] > 0
                                ? "{$r['ambiguas']} con varios candidatos: decídelos tú."
                                : '',
                            $r['sin_candidato'] > 0
                                ? "{$r['sin_candidato']} sin equivalente en libros: puede que haya que contabilizarlos."
                                : '',
                        )) ?: 'Todo cruzado.')
                        ->success()->persistent()->send();
                }),

            Actions\Action::make('contabilizarConocidos')
                ->label('Contabilizar los conocidos')
                ->icon('heroicon-o-sparkles')
                ->color('warning')
                ->visible(fn () => (bool) auth()->user()?->can('journal_entries.post'))
                ->modalDescription('Contabiliza las líneas cuyo concepto ya se clasificó antes en '
                    .'esta cuenta: la comisión de manejo, el 4x1000, los intereses. Genera asientos '
                    .'contables de verdad, con la fecha del banco.')
                ->modalSubmitActionLabel('Contabilizar')
                ->action(function () {
                    $r = app(BankStatementPosting::class)->contabilizarLoConocido($this->extracto());

                    $errores = $r['errores'] === []
                        ? ''
                        : ' No se pudieron: '.implode(' · ', array_slice($r['errores'], 0, 3));

                    Notification::make()
                        ->title("{$r['contabilizadas']} asiento(s) creado(s)")
                        ->body(($r['sin_regla'] > 0
                            ? "{$r['sin_regla']} sin concepto conocido: clasifícalos una vez y el mes que viene se harán solos."
                            : '').$errores)
                        ->{$r['errores'] === [] ? 'success' : 'warning'}()
                        ->persistent()->send();
                }),

            Actions\Action::make('volver')
                ->label('Volver a los extractos')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(BankStatementResource::getUrl('index')),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => BankStatementLine::query()
                ->where('bank_statement_id', $this->extracto()->id)
                ->with(['journalLine.entry']))
            // `date` es una fecha sin hora: sin desempate, dentro del mismo día
            // PostgreSQL devuelve las filas en el orden que quiera y el extracto
            // sale revuelto. El `id` las deja en el orden en que venían en el
            // archivo del banco, que es como el cliente las lee en su PDF.
            ->defaultSort(fn (Builder $query) => $query
                ->orderBy('date')
                ->orderBy('id'))
            ->defaultPaginationPageOption(50)
            ->columns([
                Tables\Columns\TextColumn::make('date')->label('Fecha')->date('Y-m-d')->sortable(),

                Tables\Columns\TextColumn::make('description')
                    ->label('Concepto')->limit(40)->searchable()->wrap(),

                Tables\Columns\TextColumn::make('reference')
                    ->label('Referencia')->fontFamily('mono')->toggleable()->placeholder('—'),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Valor')->money('COP')->alignEnd()->weight('semibold')
                    // El color dice de un vistazo si entró o salió plata, que
                    // es lo primero que mira quien concilia.
                    ->color(fn (BankStatementLine $r) => $r->esEntrada() ? 'success' : 'danger'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => BankStatementLine::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        BankStatementLine::STATUS_CONCILIADA => 'success',
                        BankStatementLine::STATUS_IGNORADA => 'gray',
                        default => 'warning',
                    }),

                Tables\Columns\TextColumn::make('cruce')
                    ->label('Cruzado con')
                    ->state(function (BankStatementLine $r) {
                        if (! $r->journalLine) {
                            return $r->status === BankStatementLine::STATUS_PENDIENTE
                                ? $this->resumenDeCandidatos($r)
                                : '—';
                        }

                        $asiento = $r->journalLine->entry;

                        return trim(($asiento?->description ?? '').' · '.($asiento?->date?->format('Y-m-d') ?? ''));
                    })
                    ->limit(44)
                    ->color(fn (BankStatementLine $r) => $r->journalLine ? null : 'warning')
                    ->wrap(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Estado')->options(BankStatementLine::STATUSES)
                    ->default(BankStatementLine::STATUS_PENDIENTE),
            ])
            ->actions([
                $this->cruzarAction(),
                $this->contabilizarAction(),
                $this->deshacerAction(),
                $this->ignorarAction(),
            ]);
    }

    /* ------------------------------------------------------------------ */

    /** Cruzar a mano, eligiendo entre los candidatos. */
    protected function cruzarAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('cruzar')
            ->label('Cruzar')
            ->icon('heroicon-o-link')
            ->color('primary')
            ->visible(fn (BankStatementLine $r) => $r->status === BankStatementLine::STATUS_PENDIENTE)
            ->modalHeading(fn (BankStatementLine $r) => 'Cruzar — '.($r->description ?: 'Movimiento'))
            ->modalWidth('2xl')
            ->form(fn (BankStatementLine $r) => [
                Forms\Components\Placeholder::make('delBanco')
                    ->label('El banco dice')
                    ->content(fn () => sprintf(
                        '%s · %s · $ %s',
                        $r->date?->format('Y-m-d'),
                        $r->description ?: '—',
                        number_format((float) $r->amount, 2, ',', '.'),
                    )),

                Forms\Components\Select::make('journal_entry_line_id')
                    ->label('Movimiento del libro')
                    ->required()
                    ->native(false)
                    ->options(fn () => app(BankStatementMatcher::class)->candidatos($r)
                        ->mapWithKeys(fn (JournalEntryLine $l) => [
                            $l->id => sprintf(
                                '%s · %s · $ %s',
                                $l->entry?->date?->format('Y-m-d') ?? '',
                                mb_substr((string) ($l->entry?->description ?: $l->description), 0, 48),
                                number_format((float) $l->debit - (float) $l->credit, 2, ',', '.'),
                            ),
                        ])->all())
                    ->helperText('Solo salen los que coinciden en valor exacto y están dentro de la ventana de fechas.'),
            ])
            ->modalSubmitActionLabel('Cruzar')
            ->action(function (BankStatementLine $r, array $data) {
                $contable = JournalEntryLine::find($data['journal_entry_line_id']);

                if (! $contable) {
                    Notification::make()->danger()->title('Ese movimiento ya no existe')->send();

                    return;
                }

                try {
                    app(BankStatementMatcher::class)->enlazar($r, $contable);
                } catch (\Throwable $e) {
                    Notification::make()->danger()->title('No se pudo cruzar')
                        ->body($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('Movimiento conciliado')->send();
            });
    }

    /** Contabilizar lo que está en el banco y no en los libros. */
    protected function contabilizarAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('contabilizar')
            ->label('Contabilizar')
            ->icon('heroicon-o-calculator')
            ->color('warning')
            ->visible(fn (BankStatementLine $r) => $r->status === BankStatementLine::STATUS_PENDIENTE
                && auth()->user()?->can('journal_entries.post'))
            ->modalHeading(fn (BankStatementLine $r) => 'Contabilizar — '.($r->description ?: 'Movimiento'))
            ->modalDescription(new HtmlString(
                'Crea un asiento con la <strong>fecha del banco</strong>. El lado del banco lo decide '
                .'el movimiento: si salió plata va al haber, si entró al debe.'
            ))
            ->modalWidth('2xl')
            ->fillForm(function (BankStatementLine $r) {
                // Si ya se clasificó un concepto parecido antes, viene puesto.
                $regla = app(BankStatementPosting::class)->cuentaSugerida($r);

                return [
                    'counterpart_account_id' => $regla?->counterpart_account_id,
                    'third_party_id' => $regla?->third_party_id,
                    'description' => $r->description,
                    'recordar' => true,
                ];
            })
            ->form([
                Forms\Components\Select::make('counterpart_account_id')
                    ->label('Cuenta contra la que va')
                    ->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Account::query()
                        ->where('company_id', auth()->user()?->company_id)
                        ->where('accepts_movements', true)->where('active', true)
                        ->where(fn ($q) => $q->where('name', 'ilike', "%{$search}%")
                            ->orWhere('code', 'like', "{$search}%"))
                        ->orderBy('code')->limit(25)->get()
                        ->mapWithKeys(fn (Account $a) => [$a->id => $a->fullName()])->all())
                    ->getOptionLabelUsing(fn ($value) => Account::find($value)?->fullName())
                    ->helperText('La comisión va a un gasto; los intereses ganados, a un ingreso.'),

                Forms\Components\Select::make('third_party_id')
                    ->label('Tercero (opcional)')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => ThirdParty::query()
                        ->where('company_id', auth()->user()?->company_id)
                        ->where(fn ($q) => $q->where('name', 'ilike', "%{$search}%")
                            ->orWhere('document_number', 'like', "{$search}%"))
                        ->limit(20)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value) => ThirdParty::find($value)?->name),

                Forms\Components\TextInput::make('description')
                    ->label('Concepto del asiento')->maxLength(200),

                Forms\Components\Toggle::make('recordar')
                    ->label('Recordar para este concepto')
                    ->default(true)
                    ->helperText('El mes que viene, el mismo concepto se contabiliza solo.'),
            ])
            ->modalSubmitActionLabel('Contabilizar')
            ->action(function (BankStatementLine $r, array $data) {
                try {
                    $asiento = app(BankStatementPosting::class)->contabilizar(
                        $r,
                        (int) $data['counterpart_account_id'],
                        $data['description'] ?? null,
                        isset($data['third_party_id']) ? (int) $data['third_party_id'] : null,
                        (bool) ($data['recordar'] ?? true),
                    );
                } catch (\Throwable $e) {
                    Notification::make()->danger()->title('No se pudo contabilizar')
                        ->body($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()
                    ->title('Asiento '.$asiento->prefix.'-'.$asiento->number.' creado')
                    ->body('Queda conciliado con este movimiento.')
                    ->send();
            });
    }

    protected function deshacerAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('deshacer')
            ->label('Deshacer')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (BankStatementLine $r) => $r->status !== BankStatementLine::STATUS_PENDIENTE)
            ->requiresConfirmation()
            ->modalDescription(fn (BankStatementLine $r) => $r->journal_entry_id
                ? 'Se borra el asiento que se creó desde aquí y el movimiento vuelve a quedar sin cruzar.'
                : 'El movimiento vuelve a quedar sin cruzar, en los dos lados.')
            ->action(function (BankStatementLine $r) {
                try {
                    $r->journal_entry_id
                        ? app(BankStatementPosting::class)->deshacer($r)
                        : app(BankStatementMatcher::class)->desenlazar($r);

                    if ($r->fresh()->status === BankStatementLine::STATUS_IGNORADA) {
                        $r->update(['status' => BankStatementLine::STATUS_PENDIENTE, 'ignore_reason' => null]);
                    }
                } catch (\Throwable $e) {
                    Notification::make()->danger()->title('No se pudo deshacer')
                        ->body($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('Deshecho')->send();
            });
    }

    protected function ignorarAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('ignorar')
            ->label('Ignorar')
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->visible(fn (BankStatementLine $r) => $r->status === BankStatementLine::STATUS_PENDIENTE)
            ->form([
                Forms\Components\Textarea::make('motivo')
                    ->label('¿Por qué no se concilia?')
                    ->placeholder('Es de otra cuenta, el banco lo reversó, se concilió por otro lado…')
                    ->required()->rows(2),
            ])
            ->action(function (BankStatementLine $r, array $data) {
                $r->update([
                    'status' => BankStatementLine::STATUS_IGNORADA,
                    'ignore_reason' => trim($data['motivo']),
                ]);

                Notification::make()->success()->title('Movimiento ignorado')->send();
            });
    }

    /**
     * Cuántos candidatos tiene una línea sin cruzar.
     *
     * Es lo que dice de un vistazo si falta decidir algo o si el movimiento
     * sencillamente no está en los libros.
     */
    protected function resumenDeCandidatos(BankStatementLine $linea): string
    {
        $cuantos = app(BankStatementMatcher::class)->candidatos($linea)->count();

        return match (true) {
            $cuantos === 0 => 'Sin equivalente en libros',
            $cuantos === 1 => '1 candidato',
            default => "{$cuantos} candidatos: elige tú",
        };
    }
}
