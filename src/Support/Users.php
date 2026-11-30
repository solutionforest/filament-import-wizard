<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Support;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;

/**
 * Finds users through the auth guard's user provider. Laravel binds the
 * Authenticatable contract to the *current* user, which is null on a queue
 * worker or in the console, so it cannot be used to look a user up there.
 */
final class Users
{
    public static function find(mixed $id, ?string $guard = null): ?Authenticatable
    {
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        $user = self::provider($guard)?->retrieveById($id);

        return $user instanceof Authenticatable ? $user : null;
    }

    /**
     * The user model of the guard's provider (for relations), Laravel's base User otherwise.
     *
     * @return class-string<Model>
     */
    public static function model(?string $guard = null): string
    {
        $provider = self::provider($guard);

        return $provider instanceof EloquentUserProvider ? $provider->getModel() : User::class;
    }

    private static function provider(?string $guard): ?UserProvider
    {
        $instance = auth()->guard($guard);
        $provider = method_exists($instance, 'getProvider') ? $instance->getProvider() : null;

        return $provider instanceof UserProvider ? $provider : null;
    }
}
