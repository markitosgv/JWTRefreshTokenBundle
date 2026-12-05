<?php

declare(strict_types=1);

/*
 * This file is part of the GesdinetJWTRefreshTokenBundle package.
 *
 * (c) Gesdinet <http://www.gesdinet.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Gesdinet\JWTRefreshTokenBundle\Model;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Subclasses must keep the constructor signature of this class, it is instantiated with `new static()`.
 *
 * @phpstan-consistent-constructor
 *
 * @psalm-consistent-constructor
 */
abstract class AbstractRefreshToken implements RefreshTokenInterface
{
    protected int|string|null $id = null;

    protected ?string $refreshToken = null;

    protected ?string $username = null;

    protected ?DateTimeInterface $valid = null;

    /**
     * Creates a new model instance based on the provided details.
     */
    #[\Override]
    public static function createForUserWithTtl(string $refreshToken, UserInterface $user, int $ttl): static
    {
        $valid = new DateTimeImmutable();

        // Explicitly check for a negative number based on a behavior change in PHP 8.2, see https://github.com/php/php-src/issues/9950
        if ($ttl > 0) {
            $valid = $valid->modify('+'.$ttl.' seconds');
        } elseif ($ttl < 0) {
            $valid = $valid->modify($ttl.' seconds');
        }

        /** @phpstan-ignore new.staticInAbstractClassStaticMethod */
        $model = new static();
        $model->setRefreshToken($refreshToken);
        $model->setUsername($user->getUserIdentifier());
        $model->setValid($valid);

        return $model;
    }

    /**
     * @psalm-mutation-free
     */
    public function __toString(): string
    {
        $refreshToken = $this->getRefreshToken();

        return in_array($refreshToken, [null, '', '0'], true) ? '' : $refreshToken;
    }

    #[\Override]
    public function getId(): int|string|null
    {
        return $this->id;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[\Override]
    public function setRefreshToken(string $refreshToken): static
    {
        $this->refreshToken = $refreshToken;

        return $this;
    }

    #[\Override]
    public function getRefreshToken(): ?string
    {
        return $this->refreshToken;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[\Override]
    public function setValid(DateTimeInterface $valid): static
    {
        $this->valid = $valid;

        return $this;
    }

    #[\Override]
    public function getValid(): ?DateTimeInterface
    {
        return $this->valid;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[\Override]
    public function setUsername(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    #[\Override]
    public function getUsername(): ?string
    {
        return $this->username;
    }

    /**
     * @psalm-impure it compares against the current time
     */
    #[\Override]
    public function isValid(): bool
    {
        return null !== $this->valid && $this->valid >= new DateTimeImmutable();
    }
}
