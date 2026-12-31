<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Admin\Resources;

use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Keeper;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;

class NameResource extends Resource
{
    private const array STATES = [
        Name::ORDERING => 'Being registered', Name::DATA => 'Owner is missing', Name::TAKEN => 'Was taken, customer chooses', Name::CODE => 'Waits for the code', Name::MOVING => 'Moving here',
        Name::RUNNING => 'Registered', Name::STUCK => 'Needs you', Name::ENDED => 'Ended', Name::GONE => 'Gone from the account',
    ];

    private const array NOTES = [
        'silence' => 'The registrar did not answer. Look there whether it happened before you try again.', 'dear' => 'This name has a price of its own.', 'loss' => 'The registrar asks more than the customer pays.',
        'credit' => 'Your credit at the registrar is used up.', 'setup' => 'The settings of the account are not right.', 'hand' => 'Do this at your registrar, then press Done.', 'data' => 'The registrar does not accept the data of the owner.',
        'short' => 'It ends before the days that were given in the shop do. Renew it by hand if you want to give them.', 'wait' => 'Ordered, the registry has not said yes yet.', 'moving' => 'On its way.', 'gone' => 'It is not in your account any longer.', 'stop' => 'Could not be set to end by itself. It is tried again.', 'slow' => 'Too many questions to the registrar. It goes on by itself.',
    ];

    protected static ?string $model = Name::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-global-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Domains';

    protected static ?string $modelLabel = 'domain';

    protected static ?string $slug = 'bloxent-domains';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        return ((string) Name::where('state', Name::STUCK)->count()) ?: null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->emptyStateHeading('No domain was sold yet')->modifyQueryUsing(fn ($query) => $query->with(['service.user', 'server']))
            ->columns([
                TextColumn::make('name')->label('Domain')->formatStateUsing(fn (Name $record): string => $record->shown())->searchable()->sortable()->url(fn (Name $record): string => \App\Admin\Resources\ServiceResource::getUrl('edit', ['record' => $record->service_id]))->description(fn (Name $record): ?string => $record->service?->user?->email),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state): string => self::STATES[$state] ?? $state)->color(fn (string $state): ?string => $state === Name::STUCK ? 'danger' : null)
                    ->description(fn (Name $record): ?string => implode(' ', array_filter([$record->note ? (self::NOTES[$record->note] ?? null) : null, $record->said])) ?: null)->wrap(),
                TextColumn::make('seen_until')->label('Registered until')->date()->sortable()->placeholder('-'),
                TextColumn::make('service.expires_at')->label('Paid until')->date()->placeholder('-'),
                TextColumn::make('server.name')->label('Account')->placeholder('Gone')->toggleable(),
            ])
            ->filters([SelectFilter::make('state')->options(self::STATES)])
            ->recordActions([
                Action::make('look')->label('Look')->authorize('update')->visible(fn (Name $record): bool => in_array($record->state, [Name::RUNNING, Name::ORDERING, Name::MOVING], true))->action(fn (Name $record) => self::says($record, fn () => Keeper::step($record))),
                Action::make('again')->label('Try again')->authorize('update')->visible(fn (Name $record): bool => in_array($record->state, [Name::STUCK, Name::GONE], true) && $record->note !== 'hand')->requiresConfirmation()->modalDescription('It is looked up first whether it happened already.')->action(fn (Name $record) => self::says($record, fn () => Keeper::again($record))),
                Action::make('anyway')->label('Pay for it anyway')->color('danger')->authorize('update')->visible(fn (Name $record): bool => $record->state === Name::STUCK && in_array($record->note, ['loss', 'dear'], true))->requiresConfirmation()->modalDescription('It costs you more than the customer pays. Look at the price at your registrar first.')->action(fn (Name $record) => self::says($record, fn () => Keeper::again($record, true))),
                Action::make('done')->label('Done')->authorize('update')->visible(fn (Name $record): bool => $record->state === Name::STUCK && $record->note === 'hand')->modalDescription(fn (Name $record): ?string => $record->way === 'move' && $record->code ? "Transfer code: {$record->code}" : null)->schema([DatePicker::make('until')->label('Registered until')->required()->after('today')])->action(fn (Name $record, array $data) => self::says($record, fn () => Keeper::done($record, Carbon::parse($data['until'])))),
            ]);
    }

    private static function says(Name $record, callable $do): void
    {
        $do();
        $record->refresh();
        $fine = $record->state !== Name::STUCK;
        Notification::make()->title($record->shown().': '.(self::STATES[$record->state] ?? $record->state))->body($record->note ? (self::NOTES[$record->note] ?? $record->said) : null)->{$fine ? 'success' : 'danger'}()->send();
    }

    public static function getPages(): array
    {
        return ['index' => NameResource\Pages\ListNames::route('/')];
    }
}
