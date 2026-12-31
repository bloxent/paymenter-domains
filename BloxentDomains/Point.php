<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use App\Helpers\ExtensionHelper;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** A domain for a game server: the panel knows its address, so nobody has to know what a record is. */
final class Point
{
    /** @return array<int, array{label: string, host: string, port: int, minecraft: bool}> */
    public static function servers(User $user): array
    {
        return Cache::remember("bxdomains:servers:{$user->id}", 120, function () use ($user): array {
            $list = [];
            $mine = $user->services()->where('status', Service::STATUS_ACTIVE)->whereHas('product.server', fn ($q) => $q->where('extension', 'Pterodactyl'))->with('product.server.settings')->latest('id')->limit(12)->get();
            foreach ($mine as $service) {
                try {
                    if ($one = self::address($service)) {
                        $list[$service->id] = $one;
                    }
                } catch (Throwable) {
                    // The panel is silent, or this one is not made yet.
                }
            }

            return $list;
        });
    }

    private static function address(Service $service): ?array
    {
        $server = $service->product->server;
        $said = ExtensionHelper::getExtension('server', $server->extension, $server->settings)->request('/api/application/servers/external/'.$service->id.'?include=allocations,node,egg')['attributes'] ?? [];
        $its = $said['relationships'] ?? [];
        $main = collect($its['allocations']['data'] ?? [])->pluck('attributes')->firstWhere('id', $said['allocation'] ?? null);
        if (! $main) {
            return null;
        }
        $outside = fn (?string $ip): bool => (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        $host = collect([$main['alias'] ?? null, $main['ip'] ?? null, $its['node']['attributes']['fqdn'] ?? null])->first(fn ($one) => is_string($one) && ($outside($one) || (! filter_var($one, FILTER_VALIDATE_IP) && Word::host($one) && str_contains($one, '.'))));

        return $host ? ['label' => (string) ($service->label ?: $said['name']), 'host' => strtolower($host), 'port' => (int) $main['port'], 'minecraft' => stripos(json_encode([$its['egg']['attributes']['name'] ?? '', $its['egg']['attributes']['description'] ?? '', array_keys((array) ($said['container']['environment'] ?? []))]), 'minecraft') !== false] : null;
    }

    /**
     * The records with this server at $name ("@" or "play"), and what players type in.
     *
     * @return array{list<array>, string}
     */
    public static function put(array $rows, string $domain, string $name, array $server): array
    {
        $full = $name === '@' ? $domain : "$name.$domain";
        $srv = '_minecraft._tcp'.($name === '@' ? '' : ".$name");
        $rows = array_values(array_filter($rows, fn (array $one): bool => ! ($one['name'] === $name && in_array($one['type'], ['A', 'AAAA', 'CNAME'], true)) && ! ($one['name'] === $srv && $one['type'] === 'SRV')));
        $ip = filter_var($server['host'], FILTER_VALIDATE_IP);
        $to = $full;
        if ($ip) {
            $rows[] = ['name' => $name, 'type' => str_contains($server['host'], ':') ? 'AAAA' : 'A', 'value' => $server['host'], 'ttl' => 300, 'prio' => 0];
        } elseif ($name !== '@' && ! array_filter($rows, fn (array $one): bool => $one['name'] === $name)) {
            $rows[] = ['name' => $name, 'type' => 'CNAME', 'value' => $server['host'], 'ttl' => 300, 'prio' => 0];
        } elseif ($server['minecraft']) {
            // The domain itself cannot be an alias, and for Minecraft it need not be one.
            $to = $server['host'];
        } else {
            throw new Refused('alias');
        }
        if ($server['minecraft'] && ($server['port'] !== 25565 || $to !== $full)) {
            $rows[] = ['name' => $srv, 'type' => 'SRV', 'value' => "5 {$server['port']} $to", 'ttl' => 300, 'prio' => 0];
        }

        return [$rows, $server['minecraft'] ? $full : "$full:{$server['port']}"];
    }
}
