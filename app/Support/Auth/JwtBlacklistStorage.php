<?php

namespace App\Support\Auth;

use Closure;
use Exception;
use PHPOpenSourceSaver\JWTAuth\Providers\Storage\Illuminate as CacheStorage;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class JwtBlacklistStorage extends CacheStorage
{
    public function get(mixed $key): mixed
    {
        return $this->access(fn () => parent::get($key));
    }

    public function add(mixed $key, mixed $value, mixed $minutes): void
    {
        $this->access(fn () => parent::add($key, $value, $minutes));
    }

    public function forever(mixed $key, mixed $value): void
    {
        $this->access(fn () => parent::forever($key, $value));
    }

    private function access(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (Exception $exception) {
            if (! request()->routeIs('admin.auth.logout', 'admin.auth.refresh', 'member.auth.refresh')) {
                throw $exception;
            }

            throw new ServiceUnavailableHttpException(1, 'Token revocation is unavailable. Please retry.', $exception);
        }
    }
}
