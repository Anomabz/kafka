# Security Policy

## Supported Versions

Only the latest version running on `main` is actively maintained and receives security fixes.

| Version | Supported |
|---|---|
| `main` (latest) | Yes |
| Older branches | No |

## Reporting a Vulnerability

**Do not open a public GitHub issue for security vulnerabilities.**

If you discover a security issue in SAPTO, please report it privately to the maintainer team. Include:

- A description of the vulnerability and its potential impact
- Steps to reproduce the issue
- Any relevant logs, screenshots, or proof-of-concept (without exposing sensitive data)

We will acknowledge your report within 3 business days and aim to release a fix within 14 days for critical issues.

## Scope

The following are in scope for security reports:

- Authentication and session management (Keycloak SSO integration)
- Authorization bypass — accessing data outside your assigned role or scope
- SQL injection or other data exposure via the Feeder mirror database
- reCAPTCHA bypass on the login endpoint (`POST /auth/login`)
- Privilege escalation via the admin panel

The following are out of scope:

- Vulnerabilities in Keycloak itself — report those to the [Keycloak project](https://github.com/keycloak/keycloak/security)
- Issues requiring physical access to the server
- Social engineering attacks
- Denial of service via legitimate high-volume requests

## Notes

- SAPTO is **read-only** — there is no data input module. The attack surface for data modification is limited to the admin panel and database-level access.
- All pages and API endpoints require an authenticated SSO session. Unauthenticated access returns a welcome page or `401`, never application data.
- Admin accounts are managed only via `artisan tinker` — there is no UI to escalate privileges.
