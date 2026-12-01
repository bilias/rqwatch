# Security Policy

## How the code is checked

On every push, [CI](.github/workflows/ci.yml) runs:

- static analysis with PHPStan and Psalm
- taint analysis with Psalm: whether untrusted input (a request, a mail) can reach
  a database query, a page or a command, and whether a secret (a password, a token,
  a setting of `.env`) can reach a log line
- security rules with Opengrep
- `composer audit` for known vulnerabilities in the dependencies (also every day)
- unit, integration and end-to-end tests, the last with a real Rspamd, MariaDB and Redis
- ShellCheck on the shell scripts

The tests run on PHP 8.4 and 8.5, the analysis also on PHP 8.3 (unsupported, but it still runs).

Every week, an OWASP ZAP scan runs against the running application, as a user and as an admin.

Run by hand, outside CI: mutation testing of the unit tests (Infection), fuzzing of the
parsers of sender-controlled data, a scan of the public history for secrets (Betterleaks),
and reviews with external code scanners.

None of this is a guarantee. If you find a problem, please report it.

## Reporting a Vulnerability

Please report any security vulnerability via email to
bilias [at] edu.physics.uoc.gr
