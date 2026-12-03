<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

use Lyxvo\Http\Request;
use Lyxvo\Security\Password;
use Lyxvo\Security\RateLimiter;

/**
 * Lyxvo Auth. Holds no per-request state (workers serve many visitors), so
 * every method takes the Request.
 *
 *     if ($auth->attempt($request, $input->email, $input->password) === null) { ... }
 *     $auth->user($request);         // session sign-in or Bearer API token
 *     $auth->logout($request);
 *
 * Sign-in is rate limited per login name and IP (429 with Retry-After),
 * takes the same time whether or not the user exists, renews the session
 * id, and ends other sessions when the password changes.
 */
final class Auth
{
    private const string SESSION_ID = '_auth_id';
    private const string SESSION_HASH = '_auth_hash';

    private static ?string $dummyHash = null;

    public function __construct(
        private readonly UserProvider $users,
        private readonly RateLimiter $limiter,
        private readonly ?TokenRepository $tokens = null,
        private readonly int $maxAttempts = 5,
        private readonly int $decaySeconds = 60,
    ) {
    }

    /** Check the password and sign in. Returns the user, or null when wrong. */
    public function attempt(Request $request, string $login, #[\SensitiveParameter] string $password): ?Authenticatable
    {
        $key = 'login:' . mb_strtolower(trim($login)) . '|' . $request->ip();
        $this->limiter->hit($key, $this->maxAttempts, $this->decaySeconds);
        $this->limiter->hit('login-ip:' . $request->ip(), $this->maxAttempts * 4, $this->decaySeconds);

        $user = $this->users->findByLogin($login);
        // Hash anyway when the user does not exist, so timing does not tell.
        $hash = $user?->authPasswordHash() ?? (self::$dummyHash ??= Password::hash(bin2hex(random_bytes(16))));
        if ($user === null || !Password::verify($password, $hash)) {
            return null;
        }
        $this->limiter->clear($key);
        if (Password::needsRehash($hash)) {
            $this->users->updatePasswordHash($user, Password::hash($password));
        }
        $this->login($request, $user);
        return $user;
    }

    /** Sign in without a password (after registration, social sign-in, …). */
    public function login(Request $request, Authenticatable $user): void
    {
        $session = $request->session();
        $session->regenerate();
        $session->put(self::SESSION_ID, $user->authId());
        $session->put(self::SESSION_HASH, self::fingerprint($user));
    }

    public function logout(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->invalidate();
        }
    }

    /** The signed-in user: set by the Authenticate middleware, a Bearer token, or the session. */
    public function user(Request $request): ?Authenticatable
    {
        $user = $request->attribute('_user');
        if ($user instanceof Authenticatable) {
            return $user;
        }
        return $this->resolve($request)[0];
    }

    public function check(Request $request): bool
    {
        return $this->user($request) !== null;
    }

    public function id(Request $request): int|string|null
    {
        return $this->user($request)?->authId();
    }

    /**
     * Whether the request may do $ability. Session users may do everything;
     * API tokens only what they were created with ('*' = everything).
     */
    public function can(Request $request, string $ability): bool
    {
        $token = $request->attribute('_token');
        if (!is_array($token)) {
            [$user, $token] = $this->resolve($request);
            if ($user === null) {
                return false;
            }
        }
        if ($token === null) {
            return true;
        }
        $abilities = is_array($token['abilities'] ?? null) ? $token['abilities'] : [];
        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }

    public function tokens(): TokenRepository
    {
        return $this->tokens ?? throw new \LogicException('API tokens need a database (config/database.php).');
    }

    /**
     * @internal
     * @return array{?Authenticatable, ?array{id: int, user_id: string, abilities: list<string>}}
     */
    public function resolve(Request $request): array
    {
        $header = $request->header('authorization') ?? '';
        if ($this->tokens !== null && preg_match('/^Bearer\s+(\S+)$/i', $header, $m) === 1) {
            $token = $this->tokens->find($m[1]);
            $user = $token === null ? null : $this->users->findById($token['user_id']);
            return $user === null ? [null, null] : [$user, $token];
        }
        if (!$request->hasSession()) {
            return [null, null];
        }
        $session = $request->session();
        $id = $session->get(self::SESSION_ID);
        if (!is_int($id) && !is_string($id)) {
            return [null, null];
        }
        $user = $this->users->findById($id);
        if ($user === null || !hash_equals((string) $session->get(self::SESSION_HASH, ''), self::fingerprint($user))) {
            // Deleted user or changed password: end this session.
            $session->forget(self::SESSION_ID);
            $session->forget(self::SESSION_HASH);
            return [null, null];
        }
        return [$user, null];
    }

    private static function fingerprint(Authenticatable $user): string
    {
        return hash('sha256', $user->authPasswordHash());
    }
}
