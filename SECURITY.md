# Security Policy

## Supported versions

Security fixes are provided for the latest 1.x release of Connect.

| Version | Supported |
| --- | --- |
| 1.x | Yes |
| < 1.0 | No |

Connect requires PHP 8.2 or newer. Deployments using TLS also need the OpenSSL
extension, and graceful signal shutdown requires the `pcntl` extension.

## Reporting a vulnerability

Please do not open a public issue for security problems. Report them privately
through GitHub's security advisory workflow:

- https://github.com/cosmira/connect/security/advisories/new

Include a description of the issue, the affected version or commit, the
configuration needed to reproduce it, and a minimal proof of concept if
available. You can expect an initial acknowledgement within a few business
days. We will coordinate disclosure and credit with you.

## Scope

Reports should concern the library itself: SMTP protocol parsing, STARTTLS or
implicit TLS handling, authentication, rate limiting, PROXY protocol parsing,
message tracing, resource limits, and shutdown behavior. Misconfiguration of a
deployment (for example exposing an unauthenticated relay, trusting an
untrusted proxy network, or failing to protect certificate keys) is outside the
scope of this policy.

Deployment guidance and known limitations are described in
[docs/security.md](docs/security.md) and [docs/operations.md](docs/operations.md).
