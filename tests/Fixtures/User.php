<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

use Lyxvo\Auth\Authenticatable;
use Lyxvo\Auth\PasswordUser;
use Lyxvo\Database\Attribute\Hidden;
use Lyxvo\Database\Model;

final class User extends Model implements Authenticatable
{
    use PasswordUser;

    public ?int $id = null;
    public string $email;
    #[Hidden]
    public string $password;
}
