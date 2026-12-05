<?php

declare(strict_types=1);

/*
 * This file is part of the Gesdinet JWTRefreshTokenBundle package.
 *
 * (c) Gesdinet <http://www.gesdinet.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Gesdinet\JWTRefreshTokenBundle\Doctrine\DBAL;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Gesdinet\JWTRefreshTokenBundle\Model\ExpiredRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyAwareRefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\ListRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RevokeRefreshTokenManagerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class RefreshTokenManager implements ExpiredRefreshTokenManagerInterface, FamilyRefreshTokenManagerInterface, ListRefreshTokenManagerInterface, RefreshTokenManagerInterface, RevokeRefreshTokenManagerInterface
{
    /**
     * @var array<string, array{name: string, type: string}>
     */
    private array $columnConfig;

    /**
     * @param Connection                                       $connection       DBAL connection
     * @param positive-int                                     $defaultBatchSize
     * @param string                                           $tableName        Name of the refresh tokens table
     * @param class-string<RefreshTokenInterface>              $class            Fully qualified class name for refresh token instances
     * @param array<string, array{name: string, type: string}> $columnConfig     Map of aliases to column configuration ['alias' => ['name' => 'column_name', 'type' => Types::STRING]]
     *
     * @psalm-mutation-free
     */
    public function __construct(
        private Connection $connection,
        private int $defaultBatchSize,
        private string $tableName,
        private string $class,
        array $columnConfig = [],
    ) {
        $this->columnConfig = [] === $columnConfig ? TableSchemaManager::getDefaultColumnConfig() : $columnConfig;
    }

    /**
     * Get column name by alias.
     *
     * @psalm-mutation-free
     */
    private function getColumnName(string $alias): string
    {
        return $this->columnConfig[$alias]['name'] ?? $alias;
    }

    /**
     * Get properly quoted column identifier by alias.
     */
    private function quoteColumnIdentifier(string $alias): string
    {
        return $this->quote($this->getColumnName($alias));
    }

    /**
     * Get properly quoted table identifier.
     */
    private function quoteTableIdentifier(): string
    {
        return $this->quote($this->tableName);
    }

    /**
     * Quotes one identifier.
     *
     * The names are validated as single identifiers when the bundle is configured, so there is no
     * qualified name to split.
     */
    private function quote(string $identifier): string
    {
        return $this->connection->getDatabasePlatform()->quoteSingleIdentifier($identifier);
    }

    /**
     * Builds a token out of one row.
     *
     * Everything the model exposes a setter for goes through it; only the identifier does not have
     * one, as the mappings fill it in and there is no mapping here.
     *
     * @param array<string, mixed> $data Raw data from database
     */
    private function hydrate(array $data): RefreshTokenInterface
    {
        $class = $this->class;
        $instance = new $class();

        $refreshToken = $data[$this->getColumnName('refreshToken')] ?? $data['refresh_token'] ?? null;
        $username = $data[$this->getColumnName('username')] ?? $data['username'] ?? null;
        $valid = $this->connection->convertToPHPValue(
            $data[$this->getColumnName('valid')] ?? $data['valid'] ?? null,
            $this->getValidColumnType()
        );

        if (is_string($refreshToken)) {
            $instance->setRefreshToken($refreshToken);
        }

        if (is_string($username)) {
            $instance->setUsername($username);
        }

        if ($valid instanceof \DateTimeInterface) {
            $instance->setValid($valid);
        }

        // A family only reaches the model when the token class has somewhere to put it; a class of
        // an application's own need not, and a row predating the column has nothing to put there
        if ($instance instanceof FamilyAwareRefreshTokenInterface && $this->hasFamilyColumn()) {
            $family = $data[$this->getColumnName('family')] ?? null;

            if (is_string($family)) {
                $instance->setFamily($family);
            }

            $familyValid = $this->connection->convertToPHPValue(
                $data[$this->getColumnName('familyValid')] ?? null,
                $this->getFamilyValidColumnType()
            );

            if ($familyValid instanceof \DateTimeInterface) {
                $instance->setFamilyValid($familyValid);
            }
        }

        $this->assignIdentifier($instance, $data[$this->getColumnName('id')] ?? $data['id'] ?? null);

        return $instance;
    }

    /**
     * Assigns the identifier the database gave the row.
     *
     * An implementation is free not to have the property, in which case there is nothing to fill.
     */
    private function assignIdentifier(RefreshTokenInterface $token, mixed $id): void
    {
        // @codeCoverageIgnoreStart
        // Reached only by a row with no identifier in it, and dbal_columns is now required to name
        // the id column precisely because a table without one cannot have its expired tokens
        // revoked. The guard stays because hydrate() reads the value with a null coalesce and a
        // hand-written query could still hand one over.
        if (null === $id) {
            return;
        }
        // @codeCoverageIgnoreEnd

        $reflection = new \ReflectionObject($token);

        if (!$reflection->hasProperty('id')) {
            return;
        }

        $reflection->getProperty('id')->setValue($token, $id);
    }

    #[\Override]
    public function get(string $refreshToken): ?RefreshTokenInterface
    {
        $qb = $this->query()
            ->where($this->quoteColumnIdentifier('refreshToken').' = :refreshToken')
            ->setParameter('refreshToken', $refreshToken)
            ->setMaxResults(1);

        $data = $qb->fetchAssociative();
        if (false === $data) {
            return null;
        }

        return $this->hydrate($data);
    }

    #[\Override]
    public function getLastFromUsername(string $username): ?RefreshTokenInterface
    {
        $qb = $this->query()
            ->where($this->quoteColumnIdentifier('username').' = :username')
            ->setParameter('username', $username)
            ->setMaxResults(1)
            ->orderBy($this->quoteColumnIdentifier('valid'), 'DESC');

        $data = $qb->fetchAssociative();
        if (false === $data) {
            return null;
        }

        return $this->hydrate($data);
    }

    #[\Override]
    public function save(RefreshTokenInterface $refreshToken, bool $andFlush = true): void
    {
        $refreshTokenString = $refreshToken->getRefreshToken();

        if (null === $refreshTokenString) {
            throw new \InvalidArgumentException('Cannot save a refresh token without a token string.');
        }

        $validType = $this->getValidColumnType();
        $parameters = [
            'refresh_token' => $refreshTokenString,
            'username' => $refreshToken->getUsername(),
            'valid' => self::coerceDateTimeForType($refreshToken->getValid(), $validType),
        ];
        $types = ['valid' => $validType];

        $writesFamily = $this->hasFamilyColumn() && $refreshToken instanceof FamilyAwareRefreshTokenInterface;

        if ($writesFamily) {
            $familyValidType = $this->getFamilyValidColumnType();
            $parameters['family'] = $refreshToken->getFamily();
            $parameters['family_valid'] = self::coerceDateTimeForType($refreshToken->getFamilyValid(), $familyValidType);
            $types['family_valid'] = $familyValidType;
        }

        // Updating first tells us whether the row is there, so the read the other way round needs
        // does not happen. The token string is the natural key, so at most one row matches.
        $update = $this->connection->createQueryBuilder()
            ->update($this->quoteTableIdentifier())
            ->set($this->quoteColumnIdentifier('username'), ':username')
            ->set($this->quoteColumnIdentifier('valid'), ':valid')
            ->where($this->quoteColumnIdentifier('refreshToken').' = :refresh_token');

        if ($writesFamily) {
            $update->set($this->quoteColumnIdentifier('family'), ':family');
            $update->set($this->quoteColumnIdentifier('familyValid'), ':family_valid');
        }

        if ($update->setParameters($parameters, $types)->executeStatement() > 0) {
            return;
        }

        $values = [
            $this->quoteColumnIdentifier('refreshToken') => ':refresh_token',
            $this->quoteColumnIdentifier('username') => ':username',
            $this->quoteColumnIdentifier('valid') => ':valid',
        ];

        if ($writesFamily) {
            $values[$this->quoteColumnIdentifier('family')] = ':family';
            $values[$this->quoteColumnIdentifier('familyValid')] = ':family_valid';
        }

        $this->connection->createQueryBuilder()
            ->insert($this->quoteTableIdentifier())
            ->values($values)
            ->setParameters($parameters, $types)
            ->executeStatement();
    }

    /**
     * Deletes the given refresh token and returns the number of rows affected.
     *
     * @return int Number of rows deleted (should be 1 if deleted, 0 if not found)
     *
     * @throws Exception
     */
    #[\Override]
    public function delete(RefreshTokenInterface $refreshToken, bool $andFlush = true): int
    {
        $result = $this->connection->delete(
            $this->quoteTableIdentifier(),
            [$this->quoteColumnIdentifier('refreshToken') => $refreshToken->getRefreshToken()]
        );

        return (int) $result;
    }

    #[\Override]
    public function findAllForUser(UserInterface $user): array
    {
        $rows = $this->query()
            ->where($this->quoteColumnIdentifier('username').' = :username')
            ->setParameter('username', $user->getUserIdentifier())
            ->orderBy($this->quoteColumnIdentifier('valid'), 'DESC')
            ->fetchAllAssociative();

        return array_values(array_map($this->hydrate(...), $rows));
    }

    #[\Override]
    public function revokeAllForUser(UserInterface $user): int
    {
        return (int) $this->connection->delete(
            $this->quoteTableIdentifier(),
            [$this->quoteColumnIdentifier('username') => $user->getUserIdentifier()]
        );
    }

    #[\Override]
    public function revokeFamily(string $family): int
    {
        if (!$this->hasFamilyColumn()) {
            // Deleting nothing and reporting it would read as "that chain held no tokens", which is
            // the same answer a table that simply cannot record chains would give to every call
            throw new \LogicException(sprintf('The "dbal_columns" map for table "%s" names no "family" column, so there are no chains to revoke.', $this->tableName));
        }

        return (int) $this->connection->delete(
            $this->quoteTableIdentifier(),
            [$this->quoteColumnIdentifier('family') => $family]
        );
    }

    #[\Override]
    public function revokeAllButNewestForUser(UserInterface $user, int $keep): int
    {
        // The ids to delete are read first, since a DELETE takes neither an order nor an offset,
        // and the ones to keep are the newest, which is an offset away from the front
        $stale = $this->connection->createQueryBuilder()
            ->select($this->quoteColumnIdentifier('id'))
            ->from($this->quoteTableIdentifier())
            ->where($this->quoteColumnIdentifier('username').' = :username')
            ->setParameter('username', $user->getUserIdentifier())
            ->orderBy($this->quoteColumnIdentifier('valid'), 'DESC')
            ->setFirstResult($keep)
            // Every driver needs a limit before it will honour an offset, and no user has this many
            ->setMaxResults(\PHP_INT_MAX)
            ->fetchFirstColumn();

        if ([] === $stale) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE %s IN (?)', $this->quoteTableIdentifier(), $this->quoteColumnIdentifier('id')),
            [$stale],
            [ArrayParameterType::INTEGER]
        );
    }

    /**
     * Revokes all invalid (expired) refresh tokens in batches.
     *
     * @param ?\DateTimeInterface $datetime  The date and time to consider for invalidation
     * @param ?positive-int       $batchSize Number of tokens to process per batch, defaults to the {@see $defaultBatchSize} property when not provided
     * @param int<0, max>         $offset    The offset to start processing from, defaults to 0
     * @param bool                $andFlush  Whether to flush the object manager after revoking
     *
     * @return RefreshTokenInterface[]
     *
     * @throws Exception|\Throwable
     */
    #[\Override]
    public function revokeAllInvalidBatch(?\DateTimeInterface $datetime = null, ?int $batchSize = null, int $offset = 0, bool $andFlush = true): array
    {
        $batchSize ??= $this->defaultBatchSize;
        $datetime ??= new \DateTimeImmutable();
        $allRevokedData = [];

        $this->connection->beginTransaction();
        try {
            foreach ($this->generateInvalidTokenBatches($datetime, $batchSize, $offset) as $batchData) {
                $ids = array_column($batchData, $this->getColumnName('id'));

                $this->connection->executeStatement(
                    sprintf(
                        'DELETE FROM %s WHERE %s IN (%s)',
                        $this->quoteTableIdentifier(),
                        $this->quoteColumnIdentifier('id'),
                        implode(',', array_fill(0, count($ids), '?'))
                    ),
                    $ids
                );

                $allRevokedData = array_merge($allRevokedData, $batchData);
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        return array_map($this->hydrate(...), $allRevokedData);
    }

    /**
     * Revokes all invalid (expired) refresh tokens.
     *
     * @param ?\DateTimeInterface $datetime The date and time to consider for invalidation
     * @param bool                $andFlush Whether to flush the object manager after revoking
     *
     * @return RefreshTokenInterface[]
     *
     * @throws Exception|\Throwable
     */
    #[\Override]
    public function revokeAllInvalid(?\DateTimeInterface $datetime = null, bool $andFlush = true): array
    {
        $validType = $this->getValidColumnType();
        $datetime = self::coerceDateTimeForType($datetime ?? new \DateTimeImmutable(), $validType);

        $this->connection->beginTransaction();
        try {
            $invalidData = $this->query()
                ->where($this->quoteColumnIdentifier('valid').' < :datetime')
                ->setParameter('datetime', $datetime, $validType)
                ->fetchAllAssociative();

            if ([] !== $invalidData) {
                $this->connection->createQueryBuilder()
                    ->delete($this->quoteTableIdentifier())
                    ->where($this->quoteColumnIdentifier('valid').' < :datetime')
                    ->setParameter('datetime', $datetime, $validType)
                    ->executeStatement();
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        if ([] === $invalidData) {
            return [];
        }

        return array_map($this->hydrate(...), $invalidData);
    }

    /**
     * The cheap counterpart of revokeAllInvalid(): the rows are not read before being deleted, so
     * they cannot be reported, only counted, and no transaction is needed around the pair.
     *
     * @throws Exception
     */
    #[\Override]
    public function revokeAllExpired(?\DateTimeInterface $datetime = null): int
    {
        $validType = $this->getValidColumnType();

        return (int) $this->connection->createQueryBuilder()
            ->delete($this->quoteTableIdentifier())
            ->where($this->quoteColumnIdentifier('valid').' < :datetime')
            ->setParameter('datetime', self::coerceDateTimeForType($datetime ?? new \DateTimeImmutable(), $validType), $validType)
            ->executeStatement();
    }

    /**
     * Returns the fully qualified class name for a concrete RefreshTokenInterface class.
     *
     * @return class-string<RefreshTokenInterface>
     */
    #[\Override]
    public function getClass(): string
    {
        return $this->class;
    }

    /**
     * Generator that yields batches of invalid token data without hydration.
     *
     * After each batch is deleted, records shift down, so we always fetch from the same offset.
     * The initial offset parameter allows starting from a specific position if needed.
     *
     * @param positive-int $batchSize
     * @param int<0, max>  $offset    Starting offset for the first batch
     *
     * @return \Generator<int, array<int, array<string, mixed>>>
     *
     * @throws Exception
     */
    private function generateInvalidTokenBatches(\DateTimeInterface $datetime, int $batchSize, int $offset): \Generator
    {
        $validType = $this->getValidColumnType();
        $boundDatetime = self::coerceDateTimeForType($datetime, $validType);

        do {
            $qb = $this->query()
                ->where($this->quoteColumnIdentifier('valid').' < :datetime')
                ->setParameter('datetime', $boundDatetime, $validType)
                ->setMaxResults($batchSize)
                ->setFirstResult($offset);

            $results = $qb->fetchAllAssociative();

            if ([] !== $results) {
                yield $results;
            }

            // Don't increment offset - after deletion, remaining records shift to fill the gap
        } while ([] !== $results);
    }

    private function query(): QueryBuilder
    {
        $columns = [
            $this->quoteColumnIdentifier('id'),
            $this->quoteColumnIdentifier('refreshToken'),
            $this->quoteColumnIdentifier('username'),
            $this->quoteColumnIdentifier('valid'),
        ];

        // Only selected when it is configured: a dbal_columns map written before families existed
        // names no family column, and asking for one the table does not have fails every read
        if ($this->hasFamilyColumn()) {
            $columns[] = $this->quoteColumnIdentifier('family');
            $columns[] = $this->quoteColumnIdentifier('familyValid');
        }

        return $this->connection->createQueryBuilder()
            ->select(...$columns)
            ->from($this->quoteTableIdentifier());
    }

    /**
     * @psalm-mutation-free
     */
    private function hasFamilyColumn(): bool
    {
        // The two arrived together and are configured together; a map naming one and not the other
        // describes a table half of the queries below would fail against
        return isset($this->columnConfig['family'], $this->columnConfig['familyValid']);
    }

    /**
     * @psalm-mutation-free
     */
    private function getValidColumnType(): string
    {
        return $this->columnConfig['valid']['type'] ?? Types::DATETIME_IMMUTABLE;
    }

    /**
     * @psalm-mutation-free
     */
    private function getFamilyValidColumnType(): string
    {
        return $this->columnConfig['familyValid']['type'] ?? Types::DATETIME_IMMUTABLE;
    }

    /**
     * DBAL's DateTimeType and DateTimeImmutableType each reject the other PHP class on write.
     * Normalising here keeps callers free to pass any DateTimeInterface.
     */
    private static function coerceDateTimeForType(?\DateTimeInterface $value, string $type): ?\DateTimeInterface
    {
        if (null === $value) {
            return null;
        }

        return match ($type) {
            Types::DATETIME_IMMUTABLE, Types::DATETIMETZ_IMMUTABLE, Types::DATE_IMMUTABLE, Types::TIME_IMMUTABLE => $value instanceof \DateTimeImmutable ? $value : \DateTimeImmutable::createFromInterface($value),
            Types::DATETIME_MUTABLE, Types::DATETIMETZ_MUTABLE, Types::DATE_MUTABLE, Types::TIME_MUTABLE => $value instanceof \DateTime ? $value : \DateTime::createFromImmutable($value),
            default => $value,
        };
    }
}
