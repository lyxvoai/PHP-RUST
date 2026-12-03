<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

use Lyxvo\Database\Model;

/** Users stored as a Lyxvo DB model (config `auth.model`, `auth.login`). */
final readonly class ModelUserProvider implements UserProvider
{
    /** @param class-string<Model&Authenticatable> $model */
    public function __construct(private string $model, private string $loginColumn = 'email')
    {
    }

    public function findById(int|string $id): ?Authenticatable
    {
        $user = ($this->model)::find($id);
        return $user instanceof Authenticatable ? $user : null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        $user = ($this->model)::where($this->loginColumn, $login)->first();
        return $user instanceof Authenticatable ? $user : null;
    }

    public function updatePasswordHash(Authenticatable $user, string $hash): void
    {
        if ($user instanceof Model && property_exists($user, 'password')) {
            $user->password = $hash;
            $user->save();
        }
    }
}
