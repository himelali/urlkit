<?php

declare(strict_types=1);

namespace Himelali\URLKit\Contracts;

use JsonSerializable;
use Stringable;

/**
 * Read access to the components of a URL (or relative reference).
 *
 * Component values are returned exactly as stored, i.e. still percent-encoded.
 * A null component is absent; an empty string is present but empty
 * ("https://example.com/?" has an empty query, "https://example.com/" has none).
 */
interface URLInterface extends Stringable, JsonSerializable
{
    public function scheme(): ?string;

    public function username(): ?string;

    public function password(): ?string;

    public function host(): ?string;

    public function port(): ?int;

    /**
     * "[userinfo@]host[:port]", or null when the URL has no authority.
     */
    public function authority(): ?string;

    public function path(): string;

    public function query(): ?string;

    public function fragment(): ?string;

    public function toString(): string;
}
