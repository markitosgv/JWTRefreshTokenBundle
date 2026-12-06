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

namespace Gesdinet\JWTRefreshTokenBundle\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class RefreshAuthenticationFailureResponse extends JsonResponse
{
    public function __construct(private string $message = 'Bad credentials', int $statusCode = Response::HTTP_UNAUTHORIZED)
    {
        parent::__construct(null, $statusCode);
    }

    #[\Override]
    public function setData(mixed $data = []): static
    {
        /** @psalm-suppress InvalidReturnStatement */
        return parent::setData((array) $data + ['code' => $this->statusCode, 'message' => $this->message]);
    }

    public function setMessage(string $message): self
    {
        $this->message = $message;

        return $this->setData();
    }

    public function getMessage(): string
    {
        return $this->message;
    }
}
