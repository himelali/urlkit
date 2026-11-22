<?php

declare(strict_types=1);

namespace Himelali\URLKit\Security;

/**
 * Reasons a URL can be rejected by a SecurityPolicy.
 */
enum Violation: string
{
    case InvalidURL = 'invalid_url';
    case TooLong = 'too_long';
    case RelativeNotAllowed = 'relative_not_allowed';
    case SchemeNotAllowed = 'scheme_not_allowed';
    case MissingHost = 'missing_host';
    case InvalidHost = 'invalid_host';
    case Credentials = 'credentials';
    case PortNotAllowed = 'port_not_allowed';
    case AmbiguousHost = 'ambiguous_host';
    case IPAddressNotAllowed = 'ip_address_not_allowed';
    case UnicodeHost = 'unicode_host';
    case PrivateNetwork = 'private_network';
    case HostBlocked = 'host_blocked';
    case HostNotAllowed = 'host_not_allowed';
    case EncodedControlCharacters = 'encoded_control_characters';
    case Unresolvable = 'unresolvable';
    case ResolvesToPrivateNetwork = 'resolves_to_private_network';

    public function message(): string
    {
        return match ($this) {
            self::InvalidURL => 'the URL is malformed',
            self::TooLong => 'the URL exceeds the maximum length',
            self::RelativeNotAllowed => 'relative URLs are not allowed',
            self::SchemeNotAllowed => 'the scheme is not allowed',
            self::MissingHost => 'the URL has no host',
            self::InvalidHost => 'the host is not a valid hostname or IP address',
            self::Credentials => 'URLs with credentials (user:password@) are not allowed',
            self::PortNotAllowed => 'the port is not allowed',
            self::AmbiguousHost => 'the host is a non-standard numeric IP notation that parsers interpret differently',
            self::IPAddressNotAllowed => 'IP address hosts are not allowed',
            self::UnicodeHost => 'internationalized (Unicode or punycode) hosts are not allowed',
            self::PrivateNetwork => 'the host is a private, loopback, link-local or otherwise non-public address',
            self::HostBlocked => 'the host is blocked',
            self::HostNotAllowed => 'the host is not in the list of allowed hosts',
            self::EncodedControlCharacters => 'the URL contains percent-encoded control characters (e.g. %0D%0A)',
            self::Unresolvable => 'the host could not be resolved',
            self::ResolvesToPrivateNetwork => 'the host resolves to a private, loopback, link-local or otherwise'
                . ' non-public address',
        };
    }
}
