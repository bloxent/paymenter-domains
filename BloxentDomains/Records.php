<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

/** Records of a domain: {name, type, value, ttl, prio}. The name is written short, "@" is the domain itself. */
final class Records
{
    public const array TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS'];

    public const int MOST = 150;

    /** @return array{name: string, type: string, value: string, ttl: int, prio: int} throws Refused with the word for what is wrong */
    public static function one(array $row, string $domain): array
    {
        $type = strtoupper((string) ($row['type'] ?? ''));
        in_array($type, self::TYPES, true) || throw new Refused('type');
        $name = strtolower(trim((string) ($row['name'] ?? ''), " \t."));
        $name = $name === '' || $name === $domain ? '@' : (str_ends_with($name, ".$domain") ? substr($name, 0, -strlen($domain) - 1) : $name);
        if ($name !== '@' && ! preg_match('/^[\x21-\x7e]+$/', $name)) {
            $name = (preg_match('/^[^\s\/]+$/u', $name) ? Word::ascii($name) : null) ?? throw new Refused('name');
        }
        $free = preg_replace('/^\*(\.|$)/', 'x$1', $name);
        ($name === '@' || Word::host($free)) && strlen("$name.$domain") <= 253 || throw new Refused('name');
        $value = trim((string) ($row['value'] ?? ''));
        $prio = (int) ($row['prio'] ?? 0);
        $prio >= 0 && $prio <= 65535 || throw new Refused('prio');
        $host = function (string $to) use ($domain): string {
            $to = strtolower(rtrim(trim($to), '.'));
            $to = $to === '@' ? $domain : $to;

            return Word::host($to) && str_contains($to, '.') ? $to : throw new Refused('host');
        };
        $value = match ($type) {
            'A' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: throw new Refused('ip4'),
            'AAAA' => inet_ntop(inet_pton(filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ?: throw new Refused('ip6'))),
            'CNAME', 'NS', 'MX' => $host($value),
            'TXT' => $value !== '' && strlen($value) <= 2000 && ! preg_match('/[\x00-\x1f\x7f]/', $value) ? preg_replace('/^"([^"]*)"$/', '$1', $value) : throw new Refused('text'),
            'SRV' => preg_match('/^(\d{1,5})\s+(\d{1,5})\s+(\S+)$/', $value, $m) && $m[1] <= 65535 && $m[2] <= 65535 ? (int) $m[1].' '.(int) $m[2].' '.$host($m[3]) : throw new Refused('srv'),
            'CAA' => preg_match('/^(\d{1,3})\s+(issue|issuewild|iodef)\s+"?([^"\s]{1,200})"?$/', $value, $m) && $m[1] <= 255 ? (int) $m[1]." $m[2] \"$m[3]\"" : throw new Refused('caa'),
        };
        $type !== 'SRV' || preg_match('/^_[a-z0-9-]+\._(tcp|udp|tls)(\.|$)/', $name) || throw new Refused('srvname');
        $type !== 'CNAME' || $name !== '@' || throw new Refused('cname');
        $type !== 'NS' || $name !== '@' || throw new Refused('ns');

        return ['name' => $name, 'type' => $type, 'value' => $value, 'ttl' => min(86400, max(300, (int) ($row['ttl'] ?? 3600) ?: 3600)), 'prio' => in_array($type, ['MX', 'SRV'], true) ? $prio : 0]
            // Only Cloudflare knows this: visitors come through its servers.
            + (isset($row['proxy']) ? ['proxy' => $row['proxy'] && in_array($type, ['A', 'AAAA', 'CNAME'], true)] : []);
    }

    /** All together: an alias stands alone, and nothing is there twice. */
    public static function all(array $rows, string $domain): array
    {
        count($rows) <= self::MOST || throw new Refused('many');
        $out = $names = [];
        foreach (array_values($rows) as $at => $row) {
            try {
                $one = self::one($row, $domain);
                $names[$one['name']][$one['type']] = ($names[$one['name']][$one['type']] ?? 0) + 1;
                isset($names[$one['name']]['CNAME']) && array_sum($names[$one['name']]) > 1 && throw new Refused('alone');
            } catch (Refused $e) {
                throw new Refused($e->reason, (string) $at);
            }
            $out[self::key($one)] = $one;
        }

        return array_values($out);
    }

    public static function key(array $one): string
    {
        return implode('|', [$one['name'], $one['type'], $one['value'], $one['prio']]);
    }

    /** @return array{list<array>, list<array>} what goes and what comes */
    public static function change(array $had, array $new): array
    {
        $old = $now = [];
        $key = fn (array $one): string => self::key($one)."|{$one['ttl']}|".(int) ($one['proxy'] ?? false);
        foreach ($had as $one) {
            $old[$key($one)] = $one;
        }
        foreach ($new as $one) {
            $now[$key($one)] = $one;
        }

        return [array_values(array_diff_key($old, $now)), array_values(array_diff_key($now, $old))];
    }
}
