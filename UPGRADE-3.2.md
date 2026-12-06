# Upgrade from 3.1 (or 3.0) to 3.2

3.2 is a backwards-compatible minor release with one behaviour change worth checking if your
application mutates refresh token dates directly, plus several opt-in features.

## Requirements

| | 3.1 | 3.2 |
| --- | --- | --- |
| PHP | 8.4 | **8.4** |
| Symfony | 8.1 | **8.1** |
| LexikJWTAuthenticationBundle | 3.x | **3.x** |
| doctrine/dbal, if used | 4.x | **4.x** (4.6 deprecation-free) |

## `datetime_immutable` and `date_immutable` mappings

Doctrine DBAL 4.6 deprecated mutable `datetime` types in favour of `datetime_immutable`.

* `config/doctrine/RefreshToken.orm.xml` now maps `valid` and `familyValid` as `datetime_immutable`.
* `config/doctrine/RefreshToken.mongodb.xml` now maps `valid` and `familyValid` as `date_immutable`.
* `Doctrine\DBAL\TableSchemaManager` and `Doctrine\DBAL\RefreshTokenManager` default `valid` and
  `familyValid` to `Types::DATETIME_IMMUTABLE`.
* `AbstractRefreshToken`, repositories, listeners, commands, and cache hydration now build
  `DateTimeImmutable` instances.

### What to check

* **No database migration is needed.** DBAL 4 does not write type comments, so the underlying SQL
  column type does not change.
* **Check `getValid()` / `getFamilyValid()` callers.** The public interface remains
  `?\DateTimeInterface`, but the returned instance is now `\DateTimeImmutable`. Any code doing
  `$token->getValid() instanceof \DateTime` or calling `$token->getValid()->modify(...)` expecting
  in-place mutation must be updated to use `DateTimeInterface` / `DateTimeImmutable`.
* **Custom `dbal_columns` overrides** are still respected: if you explicitly configured
  `'type' => 'datetime'`, `Doctrine\DBAL\RefreshTokenManager` keeps using it and normalises
  `DateTimeInterface` inputs automatically.

## Concurrent `single_use` refresh protection

With `single_use: true`, two concurrent requests presenting the same refresh token can no longer both
succeed: only the request that actually deletes the stored row receives a new token pair, and the
losing request is rejected with `TokenNotFoundException`.

## New opt-in features in 3.2

* **Symfony Scheduler cleanup**: set `gesdinet_jwt_refresh_token.cleanup_schedule.enabled: true`
  (requires `symfony/scheduler`) to schedule periodic expired-token cleanup without a system cron.
* **Sessions CLI & family revocation**: `bin/console gesdinet:jwt:sessions <username>` (with
  `--end=<family>`) and `bin/console gesdinet:jwt:revoke --family=<family>`.
* **Audit events**: listen to `RefreshTokenCreatedEvent` and `RefreshTokenRevokedEvent`.
* **Symfony Profiler**: when `kernel.debug` is `true`, a `JWT Refresh` panel is registered in the
  Web Debug Toolbar.
* **Session metadata**: implement `SessionMetadataAwareRefreshTokenInterface` and use
  `SessionMetadataTrait` on your custom token entity to record `lastUsedAt`, `ipAddress`, and
  `userAgent`.
* **Diagnostic command**: run `bin/console gesdinet:jwt:doctor` to audit your configuration before
  deploying to production.
