# Security Policy

## Supported Versions

Only the latest release of Phproject is supported. Please update whenever a new version is released, as releases frequently include security fixes.

## Security Model and Scope

Phproject is a single-tenant application for a trusted team. The security boundary is between your instance and the outside world, not between users of the same instance. Authenticated users are trusted, and administrators are fully trusted.

Within that model, the following are treated as security issues:

- Remote code execution, authentication bypass, or SQL injection
- Disclosure of configuration, credentials, or other secrets
- File upload flaws that allow executing uploaded code
- Password storage, session handling, or password reset flaws
- Stored XSS or CSRF that allows a lower-privilege user to act as an administrator

The following are known, documented limitations, and are not treated as security issues:

- **`security.restrict_access` is not an authorization boundary.** It is a best-effort visibility filter that hides issues unrelated to the current user in most listings. It was never fully implemented across every feature (search, exports, feeds, the API, notifications, and plugins may expose issue data to any authenticated user), and completing it is not planned. Do not use it to separate untrusted users or clients. If you need that separation, run a separate Phproject instance for each group that should not see the others' data.
- Plugins run with the full privileges of the application, by design. Only install plugins you trust.
- Public registration and demo mode expose your instance to untrusted users, which is outside the security model above. Enable them only if you understand and accept that risk.
- Exploits requiring administrator access, physical access, or access to the server or database are generally out of scope.

If you are unsure whether something is in scope, report it anyway and we will let you know.

## Reporting a Vulnerability

Report vulnerabilities through [GitHub](https://github.com/Alanaktion/phproject/security/advisories/new), or by email to alanaktion+phproject@gmail.com.
If emailing, encrypting your communication with [my PGP public key](https://keybase.io/alanaktion/pgp_keys.asc) is recommended.

Phproject is maintained in spare time, so response times vary and no response-time guarantee is offered. In-scope critical issues are fixed and released as promptly as possible. Lower-severity issues may be batched into a later release. Reports that fall under the documented limitations above will be closed with a reference to this policy.
