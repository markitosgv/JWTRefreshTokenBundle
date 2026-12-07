# Changelog

## 2.3.1

### Changed

* Map `valid` as `datetime_immutable` instead of `datetime` in the Doctrine ORM mapping and the DBAL schema/manager defaults, and build `DateTimeImmutable` instances across the model, repositories, the authenticator and the clearing command. Avoids the `DateTimeType` deprecation introduced in Doctrine DBAL 4.6 while keeping `DateTimeInterface` on all public getters and setters and preserving custom `dbal_columns` overrides. Backport of the 3.2.0 change to the 2.x line ([#438](https://github.com/markitosgv/JWTRefreshTokenBundle/issues/438), [#439](https://github.com/markitosgv/JWTRefreshTokenBundle/issues/439), [#440](https://github.com/markitosgv/JWTRefreshTokenBundle/pull/440))

## 2.3.0

### Added

* `Model\ExpiredRefreshTokenManagerInterface::revokeAllExpired()`, which clears expired tokens with
  one statement sent to the database rather than reading each one first. The hydrating path costs one
  object per dead row, so clearing a long backlog that way is the one thing it is bad at; what this
  costs does not grow with the backlog. The trade is that the tokens are only counted and no
  life-cycle events are raised, which is why it is a method of its own rather than a change to
  `revokeAllInvalid()`. Available with the ORM, ODM and DBAL backends, and a repository of your own
  gains it by implementing `Doctrine\DeleteExpiredRefreshTokenRepositoryInterface`.
  `gesdinet:jwt:clear` is unchanged on this branch: the `--direct` flag that runs this from the
  command line is in 3.1.0. The implementation is [@Rainrider](https://github.com/Rainrider)'s, from
  [#432](https://github.com/markitosgv/JWTRefreshTokenBundle/pull/432), which he withdrew

### Security

* With `hash_tokens` on, the value stored for a token was accepted as the token. The lookup of the
  hash of what was presented cannot match a row, but the fallback that keeps tokens issued before
  hashing was turned on working looks the presented value up as it is, and the stored value matches
  the row holding it. Anyone able to read the table, which is the one thing hashing is there to
  survive, could hand a row back and be given a JWT and a refresh token for its owner, and go on
  doing it with each replacement. A value in the stored format is now refused before that fallback.
  Affects 2.2.0 to 2.2.2 and 3.0.0, both with `hash_tokens` enabled, and only reachable with read
  access to the stored rows. Reported privately by Rathnadeepan (HotWater)

## 2.2.2

### Fixed

* `ttl` and `max_tokens_per_user` can be read from an environment variable on every supported Symfony, which 2.2.1 did not manage. Switching to `min()` was only half the answer: `NumericNode` skips it while a placeholder is being handled, but that skip is not in symfony/config before 6.4.37, 7.4.9 and 8.0.9, and is in no release of 7.0 to 7.3, which are end of life and still supported here. Neither node is validated at all now — refusing to boot an application that reads its ttl from the environment is worse than accepting a `0` written by hand

## 2.2.1

### Fixed

* `ttl` and `max_tokens_per_user` can be read from an environment variable again. Both were checked with a `validate()` closure, which rejects every `%env(int:...)%` put in front of them: the container is compiled a second time with a sample value of the declared type in place, and for an integer that sample is `0`. `min()` is skipped while a placeholder is being handled and a closure is not, so the built-in constraint is used instead. Reported as #431 against 2.2.0, where the `ttl` check was introduced; 2.1.0 has no such check and is unaffected

## 2.2.0

Released 2026-08-04. See [UPGRADE-2.2.md](UPGRADE-2.2.md) for what to check before upgrading.

### Changed

* An expired JWT can be exchanged with `jwt` and `refresh_jwt` on the same firewall. Symfony orders authenticators by the priority their factories declare rather than by the order written on the firewall, and this one sat below the JWT authenticator, which rejected the expired token before the refresh authenticator was reached. Reordering them in `security.yaml` never had any effect. It now sits above it, and since it only takes over requests matching its `check_path`, nothing else changes
* A refresh makes one query for the token rather than two. The authenticator loads it to authenticate with, and the listener loaded it again; Symfony puts the authenticated token in storage before calling the success handler, so it is already to hand. The value is compared rather than trusted on type alone, so a token left in storage by anything else is never acted on — which also means hashed storage, where the comparison cannot match, queries as it did before
* `object_manager` naming a service that does not exist is reported as such, with the object managers there are, rather than as Symfony being unable to replace an alias with a definition. The usual cause is giving the name an entity manager is configured under instead of its service id, which the message now says
* The refresh token is read from a JSON body whatever the request declares its content type to be. A client that sets no header, which is what `fetch()` does when given none, or a proxy that strips it, was answered as though no token had been supplied
* `delete()` reports what the storage actually deleted rather than one row after reading the token back. Two callers racing for the same token were both told they had deleted it, which is the answer a single use token needs to tell them apart
* Logging out invalidates the refresh token of the user logging out and not one belonging to somebody else, which is answered as a token that no longer exists. A request with no authenticated user still invalidates the token it carries
* `gesdinet:jwt:clear` reports how many tokens it revoked and lists them only with `-v`. A run clearing a backlog revokes thousands, and listing them all buried the count
* A `ttl` of `0` or less is rejected. It describes a token that has expired by the time it is handed over, so every refresh made with one fails, and it is what an application reaching for a token that never expires tends to try first
* `cookie.same_site` can be read from an environment variable. It accepted a fixed list of words, and an environment variable is checked at compile time against an empty sample value of its type, so every variable put in front of it was rejected whatever it held. It now accepts what `Symfony\Component\HttpFoundation\Cookie` itself documents: the three values in any case, or an empty one to leave the attribute off the cookie
* The refresh token cookie expires when the token inside it does rather than a `ttl` from when it was set. The two only ever agreed because the token was issued with a full `ttl`, which `single_use_ttl_update` no longer guarantees
* The manager service is defined once by the backend in use. `config/services.php` also defined it, naming a class it never imported and an object manager the DBAL backend does not have, which went unnoticed only because both backends overwrote it

### Added

* `single_use_ttl_update`, on by default, which keeps a token issued in place of a single use one starting its ttl over. Turned off, the replacement expires when the one it replaced would have, so refreshing cannot be chained indefinitely and the user signs in again a `ttl` after the first token was issued
* A DBAL backend, configured with `dbal_connection`, storing the tokens through a plain connection rather than the ORM or the ODM. The table and its columns are named with `dbal_table_name` and `dbal_columns`, and `dbal_auto_create_table` creates the table on the first request when a migration is not practical
* `RevokeRefreshTokenManagerInterface`, aliased to the manager so it can be injected by type, whose `revokeAllForUser()` revokes every refresh token issued to a user, for a password reset or an account being disabled, and returns how many were revoked. It is deleted by the database, so no token is hydrated and no life-cycle event is raised
* `DeleteRefreshTokenRepositoryInterface::deleteByUser()` backs it. Both are separate interfaces, so an existing manager or repository keeps working without them
* `ListRefreshTokenManagerInterface::findAllForUser()`, which returns every refresh token issued to a user, the one expiring last first, for showing somebody the sessions they have open. Expired ones are included, since they are still rows, and `isValid()` tells them apart
* `RevokeRefreshTokenManagerInterface` and `ListRefreshTokenManagerInterface` are aliased to the manager for every backend, the DBAL one included. Revoking by user was only offered to the ORM and the ODM
* `hash_tokens`, which stores `sha256$` and the hash of a refresh token rather than the token, so a copy of the database cannot be used to refresh. Off by default. Turning it on signs nobody out: tokens already stored are taken as they are and rewritten hashed the first time they are used, until `accept_stored_in_the_clear` is turned off. Note that `getRefreshToken()` then returns the stored hash, since that is what is stored
* `max_tokens_per_user`, a limit on how many refresh tokens a user may hold at once, which is a limit on signed-in devices since each login stores one. Signing in beyond it revokes the session that has gone longest without being refreshed, expired tokens first. Unlimited when not set
* `RevokeRefreshTokenManagerInterface::revokeAllButNewestForUser()` and `DeleteRefreshTokenRepositoryInterface::deleteAllButNewestForUser()` back it
* `api_platform.enabled`, which documents the refresh token in the OpenAPI specification API Platform generates: the `refresh_token` Lexik's login schema was missing, and the refresh endpoint nobody documented, one path per firewall the authenticator is on. It follows the bundle's own configuration, so the cookie replacing the body is documented as such rather than promising a field that never arrives. Off by default, since an application documenting it by hand would end up with it twice
* `refresh_token_manager`, naming a service of your own, which replaces the manager the bundle would build and wires none of its storage, so the tokens can live in a PDO repository or anywhere else and Doctrine need not be installed at all. `RefreshTokenManagerInterface` is now held to the same test suite from outside the bundle, so it stays implementable

## 2.1.0

### Fixed

* `revokeAllInvalidBatch()` returned the last batch read, which is empty once the loop ends, so it always returned an empty array and `gesdinet:jwt:clear` reported that there was nothing to revoke after deleting tokens
* `revokeAllInvalidBatch()` looped forever with the MongoDB ODM, as its condition tested the repository result with `empty()`, which is never true for the iterator the ODM returns
* `revokeAllInvalidBatch()` skipped expired tokens: each batch is deleted before the next is read, so the remaining tokens shift down and the offset has to stay where it is
* The document repository reads its results through `Query::getIterator()`, so they are the iterable the interface promises
* `delete()` returns `0` when the token is not in storage, which the ODM reported as `1` regardless
* The success listener no longer brings the request down when a token has no expiration date, and both of its checks for a usable token string now agree
* The logout listener clears the cookie on the response it just built rather than reading it back from the event
* A refresh token without a username is rejected with an `InvalidTokenException` instead of a `TypeError` while building the passport
* `refresh_token_class` reports a configuration error when the class cannot be loaded, instead of a `TypeError` while building the container
* `gesdinet:jwt:clear` rejects a `--batch-size` that is not a positive number, which read no tokens and reported success while leaving every expired token in place
* Both request extractors check what they read before returning it, and `PostRefreshTokenAuthenticationToken` checks the serialized state it is given

### Changed

* `AuthenticationSuccessHandler::onAuthenticationSuccess()` is typed `?Response`, matching the handler it decorates. What is returned at runtime has not changed
* `RefreshTokenRepositoryInterface` documents, through a `@method` tag, that `findOneBy()` takes an optional `$orderBy` argument
* The `php` constraint is written as `^8.2`, the same minimum without claiming support for a future PHP 9
* Dropped the compatibility shims for Symfony versions below 6.4, which is already the minimum

See [UPGRADE-2.1.md](UPGRADE-2.1.md) for the details.

## 2.0.0

* [B/C Break] Removed the `Gesdinet\JWTRefreshTokenBundle\EventListener\LogoutEventListener` service definition; if needed, an abstract `gesdinet_jwt_refresh_token.security.listener.logout` definition replaces it and does not have a `kernel.event_listener` tag
* [B/C Break] The `logout_firewall` config node default value is now null
* Deprecated the `logout_firewall` config node, the `invalidate_token_on_logout` option should be set on the `refresh_jwt` authenticator
* Added support for `doctrine/persistence` 4.0

## 1.4.0

* Dropped support for Symfony 4.4

## 1.3.0

* Added support for partitioned cookies

## 1.2.0

* Added support for `LexikJWTAuthenticationBundle` 3.0
* Added support for Symfony 7.0

## 1.1.0

* [B/C Break] Changed the object mappings to mapped superclasses, this requires updating your app's configuration
* Added support for checking the request path in the `refresh_jwt` authenticator
* Deprecated not configuring the request path to check in the `refresh_jwt` authenticator
* Added feature to add the expiration timestamp on the response

## 1.0.0

* Dropped support for MongoDB ODM 1.x
* Dropped support for Symfony 3.4
* Added support for Symfony 6.0
* Added a LogoutEventListener that will invalidate the supplied refresh token and clear the cookie (if configured) when a LogoutEvent is triggered on the configured firewall.

## 1.0.0-beta4

* Added `Gesdinet\JWTRefreshTokenBundle\Doctrine\RefreshTokenRepositoryInterface`
* `Gesdinet\JWTRefreshTokenBundle\Doctrine\RefreshTokenManager` now requires all object repositories implement `Gesdinet\JWTRefreshTokenBundle\Doctrine\RefreshTokenRepositoryInterface`

## 1.0.0-beta2

* Added `Gesdinet\JWTRefreshTokenBundle\Request\Extractor\ExtractorInterface` as an interface for extracting the refresh token from the request, implementations provided by this bundle include:
  * `Gesdinet\JWTRefreshTokenBundle\Request\Extractor\ChainExtractor` - Calls all registered extractors to find the request token (by default, this extractor is aliased to the interface in the DI container)
  * `Gesdinet\JWTRefreshTokenBundle\Request\Extractor\RequestBodyExtractor` - Decodes a JSON request body and loads the token from it
  * `Gesdinet\JWTRefreshTokenBundle\Request\Extractor\RequestParameterExtractor` - Loads the refresh token by calling `$request->get()`
* Removed the `Gesdinet\JWTRefreshTokenBundle\Request\RequestRefreshToken` class, a `Gesdinet\JWTRefreshTokenBundle\Request\Extractor\ExtractorInterface` implementation should be used instead
* `Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface` now extends `Stringable`, refresh token models now require a `__toString()` method
