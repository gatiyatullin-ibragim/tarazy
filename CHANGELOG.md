# Changelog

Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow [SemVer](https://semver.org/).

## [Unreleased]
### Added
- Phase 2 skeleton: Laravel 13 on PHP 8.6, Inertia 3 + React 19 + TypeScript (strict) + Tailwind 4 with design tokens of direction A.
- Sign-up, sign-in, e-mail verification, password reset, TOTP two-factor protection with recovery codes (Fortify).
- Roles student / teacher / administrator, role management page, `tarazy:role` console command; every change audited.
- Append-only audit log enforced by PostgreSQL triggers.
- Strict Content-Security-Policy with per-request nonces; Russian and English interface, Kazakh wired with English fallback.
- `make up` from a clean clone: PostgreSQL 18.7, Valkey 9.2.2, Garage 2.6.0, Mailpit, Caddy, PHP-FPM.
- Message contracts v1 (job, result, progress) with valid and invalid fixtures, checked by PHP and Python validators.
- CI: PHP, frontend, contracts, security (gitleaks, composer/npm audit, actionlint) behind one required check `ci-gate`.

### Phase 0–1
- Plan, architecture diagrams, ADR 0001–0012, threat model, `make doctor`, three design directions; direction A chosen.
