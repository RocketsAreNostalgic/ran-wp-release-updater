# Security

Only the latest beta receives security fixes.

Report suspected vulnerabilities through GitHub's private vulnerability
reporting form:

https://github.com/RocketsAreNostalgic/ran-wp-release-updater/security/advisories/new

If that form is unavailable, open a public issue containing only a request for
confidential contact. Do not include vulnerability details, repository or
WordPress credentials, access tokens, signed URLs, raw HTTP responses, release
assets, temporary paths, site data, or log extracts in a public issue.

Include the package, WordPress, and PHP versions in a private report. State the
provider and affected update operation, but redact repository and site
identities when they are not needed to reproduce the problem.

Several plugins on one site can share one copy of this library.
[Security when plugins share a copy](https://github.com/RocketsAreNostalgic/ran-wp-release-updater/blob/main/docs/architecture.md#security-when-plugins-share-a-copy)
explains what that protects and what it doesn't.
