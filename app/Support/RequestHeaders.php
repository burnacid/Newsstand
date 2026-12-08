<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Extra HTTP headers for one feed, as an admin types them: "Name: value", one per line.
 *
 * Headers that would break the request or Newsstand's own handling (Host, lengths, conditional GETs, proxies) are
 * refused. Credentials (Cookie, Authorization) are only ever sent to the feed's own host.
 */
class RequestHeaders
{
    public const MAX = 20;

    /** Lowercase names Newsstand sets itself or that change how the request is sent. */
    private const FORBIDDEN = [
        'host', 'content-length', 'content-type', 'transfer-encoding', 'connection', 'keep-alive', 'upgrade', 'expect',
        'te', 'trailer', 'if-none-match', 'if-modified-since', 'if-match', 'if-unmodified-since', 'if-range', 'range',
        'forwarded', 'x-forwarded-for', 'x-forwarded-host', 'x-real-ip',
    ];

    /** Lowercase names that are safe to send to other hosts too (article pages on another domain). */
    private const PORTABLE = ['user-agent', 'accept', 'accept-language'];

    /**
     * @return array<string, string>
     *
     * @throws InvalidArgumentException with a message for the user
     */
    public static function parse(string $text): array
    {
        $headers = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $number => $line) {
            if (trim($line) === '') {
                continue;
            }

            if (! str_contains($line, ':')) {
                throw new InvalidArgumentException(__('Line :n needs a name and a value, like “User-Agent: MyReader/1.0”.', ['n' => $number + 1]));
            }

            [$name, $value] = array_map('trim', explode(':', $line, 2));

            if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,100}$/', $name) !== 1) {
                throw new InvalidArgumentException(__('“:name” isn’t a valid header name.', ['name' => mb_substr($name, 0, 100)]));
            }

            $lower = strtolower($name);

            if (in_array($lower, self::FORBIDDEN, true) || str_starts_with($lower, 'proxy-')) {
                throw new InvalidArgumentException(__('Newsstand sets the :name header itself.', ['name' => $name]));
            }

            if ($value === '' || mb_strlen($value) > 2000 || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException(__('The value of :name is empty, too long or contains control characters.', ['name' => $name]));
            }

            $headers[$name] = $value;
        }

        if (count($headers) > self::MAX) {
            throw new InvalidArgumentException(__('At most :max headers.', ['max' => self::MAX]));
        }

        return $headers;
    }

    /** @param array<string, string> $headers */
    public static function format(array $headers): string
    {
        return implode("\n", array_map(fn (string $name, string $value) => "{$name}: {$value}", array_keys($headers), $headers));
    }

    /**
     * The headers to send to $url: all of them on the feed's own host, only the harmless ones elsewhere.
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    public static function for(array $headers, string $feedUrl, string $url): array
    {
        if (self::host($feedUrl) !== null && self::host($feedUrl) === self::host($url)) {
            return $headers;
        }

        return array_filter($headers, fn (string $name) => in_array(strtolower($name), self::PORTABLE, true), ARRAY_FILTER_USE_KEY);
    }

    private static function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : null;
    }
}
