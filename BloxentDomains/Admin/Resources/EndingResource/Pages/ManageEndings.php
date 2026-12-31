<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Admin\Resources\EndingResource\Pages;

use App\Models\Category;
use App\Models\Currency;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Paymenter\Extensions\Servers\BloxentDomains\Admin\Resources\EndingResource;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Ending;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Shelf;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

class ManageEndings extends ManageRecords
{
    protected static string $resource = EndingResource::class;

    protected function getHeaderActions(): array
    {
        $may = fn (): bool => (bool) auth()->user()?->can('create', Ending::class);

        return [
            Action::make('fill')->label('Make many products')->visible($may)->modalDescription('One product for every ending, with the price the registrar asks and what you add. What is there already stays as it is.')->schema([
                Select::make('server')->label('Account')->options(EndingResource::accounts())->required(),
                Textarea::make('endings')->label('Endings')->rows(3)->required()->maxLength(3000)->placeholder('com, net, org, gg, de, at'),
                Select::make('category')->label('Category')->options(fn (): array => Category::pluck('name', 'id')->all())->required()->searchable(),
                Select::make('money')->label('Money of the shop')->options(fn (): array => Currency::pluck('code', 'code')->all())->default(config('settings.default_currency'))->required(),
                TextInput::make('percent')->label('You add, in percent')->numeric()->minValue(0)->maxValue(1000)->default(20)->required(),
                TextInput::make('plus')->label('And a fixed amount')->numeric()->minValue(0)->maxValue(1000)->default(1)->required(),
                TextInput::make('rate')->label('One unit of the registrar in your money')->numeric()->minValue(0.0001)->maxValue(100000)->default(1)->required()->helperText('1 when both are the same money. Prices are rounded up to .99.'),
            ])->action(function (array $data) use ($may): void {
                abort_unless($may(), 403);
                self::says(function () use ($data): string {
                    $did = Shelf::fill(Server::where('extension', 'BloxentDomains')->findOrFail($data['server']), array_slice(Shelf::read($data['endings']), 0, 300), Category::findOrFail($data['category']), $data['money'], (float) $data['percent'], (float) $data['plus'], (float) $data['rate']);

                    return "{$did['made']} products are there.".($did['without'] ? ' Without a known price and hidden: .'.implode(', .', array_slice($did['without'], 0, 20)) : '').($did['more'] ? ' Hidden, because their registry asks for more than a name and an address: .'.implode(', .', $did['more']).'.' : '');
                });
            }),
            Action::make('look')->label('Ask for prices')->color('gray')->visible($may)->action(function () use ($may): void {
                abort_unless($may(), 403);
                self::says(function (): string {
                    Shelf::look();

                    return 'The prices of the registrar are up to date.';
                });
            }),
            CreateAction::make()->label('Add one'),
        ];
    }

    private static function says(callable $do): void
    {
        try {
            Notification::make()->title($do())->success()->send();
        } catch (Refused|Unsure $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }
}
