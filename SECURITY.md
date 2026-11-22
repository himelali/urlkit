# Security policy

## Supported versions

| Version | Supported |
|---|---|
| 1.x | Yes |

## Reporting a vulnerability

**Please do not report security vulnerabilities in public issues, discussions or pull requests.**

Use GitHub's private vulnerability reporting: open the
[Security tab of himelali/urlkit](https://github.com/himelali/urlkit/security) and choose
"Report a vulnerability". Please include:

- the URLKit, PHP and (if relevant) framework versions;
- a minimal reproduction: the input URL or configuration and the method called;
- what you expected and what happened.

## Scope

URLKit's security checks are syntactic unless you explicitly ask for DNS checks, and complete SSRF
protection also depends on the HTTP client connecting to the vetted addresses. Please read the
documented limitations in [docs/security.md](docs/security.md) before reporting. A bypass of a
documented guarantee is a vulnerability; a limitation that is already documented is not.
