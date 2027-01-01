<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Models;

use App\Models\Server;
use App\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Paymenter\Extensions\Servers\BloxentDomains\Jobs\Keep;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Word;

/** The domain of one service. */
class Name extends Model
{
    /** Is bought as soon as the queue comes to it. */
    public const string ORDERING = 'ordering';

    /** The data of the owner is missing. */
    public const string DATA = 'data';

    /** Somebody was faster: the customer chooses another one. */
    public const string TAKEN = 'taken';

    /** Moving here needs the code of the old registrar. */
    public const string CODE = 'code';

    public const string MOVING = 'moving';

    public const string RUNNING = 'running';

    /** The owner of the shop has to do something. */
    public const string STUCK = 'stuck';

    public const string ENDED = 'ended';

    public const string GONE = 'gone';

    protected $table = 'ext_bxdomains_names';

    protected $guarded = [];

    protected $hidden = ['code'];

    protected $casts = ['code' => 'encrypted', 'hosts' => 'array', 'locked' => 'boolean', 'anyway' => 'boolean', 'seen_until' => 'datetime', 'sent_until' => 'datetime', 'sent_at' => 'datetime', 'told_at' => 'datetime'];

    public static function of(Service $service): ?self
    {
        return self::where('service_id', $service->id)->latest('id')->first();
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function registrar(): Registrar
    {
        return Registrar::of($this->server ?? throw new Refused('setup', 'The account of this domain is gone.'));
    }

    public function cloud(): HasOne
    {
        return $this->hasOne(Cloud::class);
    }

    /** The Cloudflare of the person this service belongs to now. A key never goes over to the next owner. */
    public function sky(): ?Cloud
    {
        $one = $this->cloud()->first();

        return $one && $one->user_id === $this->service->user_id ? $one : null;
    }

    public function shown(): string
    {
        return Word::shown($this->name);
    }

    public function later(int $seconds = 5): void
    {
        Keep::dispatch($this->id)->delay($seconds)->afterCommit();
    }
}
