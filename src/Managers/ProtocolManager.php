<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\Syntax;
use Himelali\URLKit\ValueObjects\Domain;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLQuery;

/**
 * Builders for non-web URL schemes and app links. All input is validated and encoded; every
 * result is checked by the strict parser before it is returned.
 */
final class ProtocolManager
{
    /**
     * Schemes deepLink() refuses because they execute code or expose local data.
     *
     * @var list<string>
     */
    public const FORBIDDEN_DEEP_LINK_SCHEMES = [
        'javascript', 'vbscript', 'jscript', 'wscript', 'livescript', 'data', 'file', 'about', 'blob', 'filesystem',
        'view-source', 'jar', 'mhtml', 'mk', 'ms-msdt', 'search-ms', 'search', 'ms-officecmd', 'ms-cxh', 'ms-cxh-full',
    ];

    public function __construct(private readonly Builder $builder = new Builder())
    {
    }

    /**
     * "mailto:" link (RFC 6068). Line breaks in the body are sent as CRLF, as the RFC requires.
     *
     * @param string|list<string> $to
     * @param string|list<string> $cc
     * @param string|list<string> $bcc
     *
     * @throws URLException for invalid e-mail addresses
     */
    public function mailto(
        string|array $to,
        ?string $subject = null,
        ?string $body = null,
        string|array $cc = [],
        string|array $bcc = [],
    ): string {
        $query = [];
        foreach (['cc' => $cc, 'bcc' => $bcc] as $field => $addresses) {
            if ((array) $addresses !== []) {
                $query[$field] = self::addresses((array) $addresses);
            }
        }
        if ($subject !== null) {
            $query['subject'] = $subject;
        }
        if ($body !== null) {
            $query['body'] = preg_replace('/\r\n|\r|\n/', "\r\n", $body) ?? $body;
        }

        $path = implode(',', array_map(
            static fn (string $address): string => str_replace('%40', '@', rawurlencode($address)),
            self::validAddresses((array) $to, allowEmpty: true),
        ));

        return $this->finish('mailto:' . $path, $query);
    }

    /**
     * "tel:" link (RFC 3966). Spaces and visual separators ("-", ".", "(", ")") are removed.
     *
     * @throws URLException for invalid numbers
     */
    public function tel(string $number, ?string $extension = null): string
    {
        $tel = 'tel:' . self::phone($number, keepPlus: true);

        if ($extension !== null) {
            if (preg_match('/^\d{1,10}$/D', $extension) !== 1) {
                throw URLException::invalidArgument(sprintf('Invalid phone extension "%s".', $extension));
            }
            $tel .= ';ext=' . $extension;
        }

        return $this->finish($tel);
    }

    /**
     * "sms:" link (RFC 5724) with an optional message body.
     */
    public function sms(string $number, ?string $body = null): string
    {
        return $this->finish('sms:' . self::phone($number, keepPlus: true), $body === null ? [] : ['body' => $body]);
    }

    /**
     * WhatsApp click-to-chat link ("https://wa.me/<number>"). The number must include the country code.
     */
    public function whatsapp(string $number, ?string $text = null): string
    {
        return $this->finish(
            'https://wa.me/' . self::phone($number, keepPlus: false),
            $text === null ? [] : ['text' => $text],
        );
    }

    /**
     * Telegram profile link ("https://t.me/<username>"). A leading "@" is ignored.
     *
     * @throws URLException for invalid usernames (5 to 32 characters: letters, digits, "_", starting with a letter)
     */
    public function telegram(string $username): string
    {
        $username = ltrim($username, '@');

        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/D', $username) !== 1) {
            throw URLException::invalidArgument(sprintf('Invalid Telegram username "%s".', $username));
        }

        return $this->finish('https://t.me/' . $username);
    }

    /**
     * "ftp://" URL. Credentials and path are encoded as needed.
     */
    public function ftp(
        string $host,
        string $path = '',
        ?string $username = null,
        ?string $password = null,
        ?int $port = null,
    ): string {
        return $this->builder->build([
            'scheme' => 'ftp',
            'host' => $host,
            'port' => $port,
            'path' => $path === '' || $path[0] === '/' ? $path : '/' . $path,
            'user' => $username,
            'pass' => $username === null ? null : $password,
        ])->toString();
    }

    /**
     * WebSocket URL. Accepts a host ("example.com", "example.com:8080") or a URL: http becomes
     * ws and https becomes wss. $secure forces wss.
     *
     * @param array<array-key, mixed> $query
     */
    public function websocket(string $hostOrUrl, string $path = '', array $query = [], bool $secure = false): string
    {
        if (str_contains($hostOrUrl, '://')) {
            $url = URLComponents::fromString($hostOrUrl);
            $scheme = match (strtolower((string) $url->scheme())) {
                'http', 'ws' => $secure ? 'wss' : 'ws',
                'https', 'wss' => 'wss',
                default => throw InvalidSchemeException::notAllowed(
                    (string) $url->scheme(),
                    ['http', 'https', 'ws', 'wss'],
                ),
            };
            $url = $url->withScheme($scheme);
        } else {
            if (
                preg_match('/^(\[[0-9A-Fa-f:.]+\]|[^:\/?#@\[\]\\\\]+)(?::\d{1,5})?$/D', $hostOrUrl, $m) !== 1
                || Domain::tryFrom($m[1]) === null
            ) {
                throw URLException::invalidArgument(
                    sprintf('Invalid WebSocket host "%s" (expected "host" or "host:port").', $hostOrUrl),
                );
            }
            $url = URLComponents::fromString(($secure ? 'wss' : 'ws') . '://' . $hostOrUrl);
        }

        if ($path !== '') {
            $url = $this->builder->join($url, $path);
        }

        return $this->builder->to(null, $url, $query)->toString();
    }

    /**
     * Alias of websocket() with wss forced.
     *
     * @param array<array-key, mixed> $query
     */
    public function secureWebsocket(string $hostOrUrl, string $path = '', array $query = []): string
    {
        return $this->websocket($hostOrUrl, $path, $query, secure: true);
    }

    /**
     * App deep link: deepLink('myapp', 'product/42', ['ref' => 'mail']) gives "myapp://product/42?ref=mail".
     *
     * @param array<array-key, mixed> $query
     *
     * @throws InvalidSchemeException for malformed or dangerous schemes (javascript:, data:, file:, ...)
     */
    public function deepLink(string $scheme, string $path = '', array $query = []): string
    {
        if (!Syntax::isValidScheme($scheme)) {
            throw InvalidSchemeException::malformed($scheme);
        }

        if (in_array(strtolower($scheme), self::FORBIDDEN_DEEP_LINK_SCHEMES, true)) {
            throw InvalidSchemeException::notAllowed($scheme, ['application schemes such as "myapp"']);
        }

        $encoded = (new Encoder())->encodePath(ltrim($path, '/'));

        return $this->finish(strtolower($scheme) . '://' . $encoded, $query);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function finish(string $url, array $query = []): string
    {
        $components = URLComponents::fromString($url);

        return ($query === [] ? $components : $components->withQuery(URLQuery::fromArray($query)))->toString();
    }

    /**
     * @param list<string> $addresses
     */
    private static function addresses(array $addresses): string
    {
        return implode(',', self::validAddresses($addresses));
    }

    /**
     * Quoted local parts are refused: a quoted "," would be read as an address separator.
     *
     * @param list<string> $addresses
     *
     * @return list<string>
     */
    private static function validAddresses(array $addresses, bool $allowEmpty = false): array
    {
        if ($addresses === [] && !$allowEmpty) {
            throw URLException::invalidArgument('At least one e-mail address is required.');
        }

        foreach ($addresses as $address) {
            if (
                str_contains($address, '"')
                || str_contains($address, ',')
                || filter_var($address, FILTER_VALIDATE_EMAIL) === false
            ) {
                throw URLException::invalidArgument(sprintf('Invalid e-mail address "%s".', $address));
            }
        }

        return $addresses;
    }

    private static function phone(string $number, bool $keepPlus): string
    {
        $clean = preg_replace('/[\s\-.()]/', '', $number) ?? '';

        if (preg_match('/^\+?\d{3,15}$/D', $clean) !== 1) {
            throw URLException::invalidArgument(sprintf('Invalid phone number "%s".', $number));
        }

        return $keepPlus ? $clean : ltrim($clean, '+');
    }
}
