<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Admin\Resources;

use App\Models\Product;
use App\Models\Server;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Ending;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Paymenter\Extensions\Servers\BloxentDomains\Shelf;
use Paymenter\Extensions\Servers\BloxentDomains\Word;

class EndingResource extends Resource
{
    protected static ?string $model = Ending::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-price-tag-3-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Domains';

    protected static ?string $modelLabel = 'ending';

    protected static ?string $slug = 'bloxent-domains-endings';

    protected static ?int $navigationSort = 2;

    /** @return array<int, string> */
    public static function accounts(): array
    {
        return Server::where('extension', 'BloxentDomains')->pluck('name', 'id')->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('ending')->label('Ending')->required()->maxLength(60)->placeholder('com')->unique(ignoreRecord: true)->disabledOn('edit')
                ->dehydrateStateUsing(fn (?string $state): ?string => Word::ascii(ltrim(trim((string) $state), '.')))->rule(fn (): Closure => fn (string $field, mixed $value, Closure $fail) => Word::ascii(ltrim(trim((string) $value), '.')) ? null : $fail('This is not an ending.')),
            Select::make('server_id')->label('Account')->options(self::accounts())->required(),
            Select::make('product_id')->label('Product')->options(fn (): array => Product::whereIn('server_id', array_keys(self::accounts()))->pluck('name', 'id')->all())->searchable()->unique(ignoreRecord: true)->helperText('Its price has to repeat every one or more years.'),
            Toggle::make('moves')->label('Domains can be moved here')->default(true),
            Toggle::make('is_first')->label('Shown first')->default(false),
            Toggle::make('is_on')->label('On')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('ending')->emptyStateHeading('Nothing is sold yet')->emptyStateDescription('First add an account under Servers. Then make the products for many endings at once.')
            ->modifyQueryUsing(fn ($query) => $query->with(['product.plans.prices', 'server']))
            ->columns([
                TextColumn::make('ending')->label('Ending')->formatStateUsing(fn (string $state): string => '.'.Word::shown($state))->searchable()->sortable(),
                TextColumn::make('product.name')->label('Product')->placeholder('None yet')->url(fn (Ending $record): ?string => $record->product_id ? \App\Admin\Resources\ProductResource::getUrl('edit', ['record' => $record->product_id]) : null),
                TextColumn::make('server.name')->label('Account')->placeholder('Gone'),
                TextColumn::make('cost')->label('Costs you')->state(fn (Ending $record): ?string => isset($record->costs['register']) || isset($record->costs['renew']) ? number_format((float) ($record->costs['register'] ?? $record->costs['renew']), 2).' '.$record->costs['money'] : null)->placeholder('Not known')
                    ->description(fn (Ending $record): ?string => isset($record->costs['renew']) ? number_format((float) $record->costs['renew'], 2).' for a later year' : null),
                TextColumn::make('left')->label('Left for you')->state(fn (Ending $record): ?string => ($left = Shelf::left($record)) ? number_format($left['left'], 2).' '.$left['money'] : null)->placeholder('Other money')->color(fn (Ending $record): ?string => (Shelf::left($record)['left'] ?? 1) < 0 ? 'danger' : null)->tooltip('For a later year, before tax and payment fees'),
                ToggleColumn::make('is_first')->label('First')->disabled(fn (Ending $record): bool => ! auth()->user()?->can('update', $record)),
                ToggleColumn::make('is_on')->label('On')->disabled(fn (Ending $record): bool => ! auth()->user()?->can('update', $record)),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()->hidden(fn (Ending $record): bool => Name::where('name', 'like', "%.{$record->ending}")->whereNotIn('state', [Name::ENDED, Name::GONE])->exists())->modalDescription('The product stays.')]);
    }

    public static function getPages(): array
    {
        return ['index' => EndingResource\Pages\ManageEndings::route('/')];
    }
}
