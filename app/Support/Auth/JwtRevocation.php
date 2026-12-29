<?php

namespace App\Support\Auth;

use Closure;
use PHPOpenSourceSaver\JWTAuth\Blacklist;
use PHPOpenSourceSaver\JWTAuth\Payload;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class JwtRevocation
{
    public function __construct(private Blacklist $blacklist) {}

    /**
     * jwt-auth does not propagate a failed cache write. Verify the source token before reporting success.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function confirm(Payload $source, Closure $operation): mixed
    {
        $result = $operation();
        if (! $this->blacklist->has($source)) {
            throw new ServiceUnavailableHttpException(1, 'Token revocation is unavailable. Please retry.');
        }

        return $result;
    }
}
