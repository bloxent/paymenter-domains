<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use App\Models\User;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Person;

/** Who a domain belongs to: always the customer, never the shop. */
final class Owner
{
    public const array FIELDS = ['first', 'last', 'company', 'street', 'number', 'zip', 'city', 'state', 'country', 'phone', 'mail'];

    /** Registries of these countries want a state or province. */
    private const array STATES = ['US', 'CA', 'AU', 'IN', 'BR', 'MX', 'IT', 'ES'];

    public static function rules(string $country = ''): array
    {
        $line = fn (int $max): array => ['required', 'string', "max:$max", 'regex:/^[^<>\x00-\x1f]*$/u'];

        return [
            'first' => $line(60), 'last' => $line(60), 'company' => ['nullable', 'string', 'max:100', 'regex:/^[^<>\x00-\x1f]*$/u'],
            'street' => $line(100), 'number' => $line(12), 'zip' => $line(16), 'city' => $line(80),
            'state' => [in_array($country, self::STATES, true) ? 'required' : 'nullable', 'string', 'max:60', 'regex:/^[^<>\x00-\x1f]*$/u'],
            'country' => ['required', 'string', 'size:2', 'in:'.implode(',', array_keys(self::countries()))],
            'phone' => ['required', 'string', 'regex:/^\+[1-9]\d{0,2}\.\d{4,13}$/'],
            'mail' => ['required', 'email:rfc', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    public static function countries(): array
    {
        static $all = [];

        return $all[app()->getLocale()] ??= (function (): array {
            $list = [];
            foreach (\ResourceBundle::create('en', 'ICUDATA-region')?->get('Countries') ?? [] as $code => $_) {
                if (preg_match('/^[A-Z]{2}$/', $code) && ! in_array($code, ['EU', 'EZ', 'UN', 'ZZ', 'QO', 'XA', 'XB', 'AC', 'CP', 'CQ', 'DG', 'EA', 'IC', 'TA'], true)) {
                    $list[$code] = \Locale::getDisplayRegion("-$code", app()->getLocale());
                }
            }
            (new \Collator(app()->getLocale()))->asort($list);

            return $list;
        })();
    }

    /** Codes of one and two digits. All others have three. */
    private const string CODES = '/^(1|7|20|27|3[0-469]|4[013-9]|5[1-8]|6[0-6]|8[1246]|9[0-58]|\d{3})(\d{4,13})$/';

    /** "+43 (0)660 123 45" and "0043 660…" as registries write it: +43.66012345. Without a country in front it stays as it is, and does not pass. */
    public static function phone(string $typed): string
    {
        if (preg_match('/^\+[1-9]\d{0,2}\.\d+$/', $typed)) {
            return $typed;
        }
        $digits = preg_replace('/^00/', '+', preg_replace('/[^\d+]/', '', str_replace('(0)', '', $typed)));

        return preg_match('/^\+\d+$/', $digits) && preg_match(self::CODES, substr($digits, 1), $m) ? "+$m[1].$m[2]" : $typed;
    }

    /** @return array<string, string> */
    public static function of(User $user): array
    {
        $kept = Person::where('user_id', $user->id)->first()?->data ?? [];

        return array_merge(array_fill_keys(self::FIELDS, ''), $kept ?: ['first' => (string) $user->first_name, 'last' => (string) $user->last_name, 'mail' => (string) $user->email, 'country' => (string) ($user->properties()->where('key', 'country')->value('value') ?? '')]);
    }

    public static function whole(User $user): bool
    {
        $data = self::of($user);

        return validator($data, self::rules($data['country']))->passes();
    }

    public static function hash(array $data): string
    {
        ksort($data);

        return hash('sha256', json_encode($data));
    }

    /** Registries still take many fields only in plain letters. */
    public static function plain(string $text): string
    {
        $plain = \Transliterator::create('de-ASCII; Any-Latin; Latin-ASCII')?->transliterate($text);

        return is_string($plain) ? trim(preg_replace('/[^\x20-\x7e]/', '', $plain)) : $text;
    }
}
