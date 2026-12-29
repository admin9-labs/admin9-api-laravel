<?php

namespace App\Support\Auth;

use Closure;
use PHPOpenSourceSaver\JWTAuth\Blacklist;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Payload;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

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
        try {
            $result = $operation();
            if ($this->blacklist->has($source)) {
                return $result;
            }
        } catch (JWTException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new ServiceUnavailableHttpException(1, 'Token revocation is unavailable. Please retry.', $exception);
        }

        throw new ServiceUnavailableHttpException(1, 'Token revocation is unavailable. Please retry.');
    }
}
