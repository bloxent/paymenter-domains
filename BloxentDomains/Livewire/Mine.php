<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Livewire;

use App\Livewire\Component;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Person;
use Paymenter\Extensions\Servers\BloxentDomains\Owner;

/** All domains of a customer, and who they belong to. */
class Mine extends Component
{
    public array $owner = [];

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $this->owner = Owner::of(Auth::user());
    }

    public function save(): void
    {
        $this->owner = array_map(fn ($one): string => trim(is_string($one) ? $one : ''), array_intersect_key($this->owner + array_fill_keys(Owner::FIELDS, ''), array_flip(Owner::FIELDS)));
        $this->owner['phone'] = Owner::phone($this->owner['phone']);
        $rules = collect(Owner::rules($this->owner['country']))->mapWithKeys(fn (array $rule, string $key): array => ["owner.$key" => $rule])->all();
        $this->validate($rules, ['owner.phone.regex' => __('bxdomains::t.phone_wrong')], collect(Owner::FIELDS)->mapWithKeys(fn (string $one): array => ["owner.$one" => __("bxdomains::t.f_$one")])->all());
        Person::updateOrCreate(['user_id' => Auth::id()], ['data' => $this->owner]);
        // Whoever was waited for goes on at once.
        Name::whereIn('state', [Name::DATA, Name::MOVING])->whereNull('sent_at')->whereHas('service', fn ($q) => $q->where('user_id', Auth::id()))->get()->each->later(1);
        $this->notify(__('bxdomains::t.saved'));
        if ($this->to === 'cart') {
            $this->redirect(route('cart'), true);
        }
    }

    public function render()
    {
        return view('bxdomains::mine', ['names' => Name::whereHas('service', fn ($q) => $q->where('user_id', Auth::id()))->whereNotIn('state', [Name::ENDED])->with('service')->orderBy('name')->get(), 'countries' => Owner::countries()])->layoutData(['title' => __('bxdomains::t.mine')]);
    }
}
