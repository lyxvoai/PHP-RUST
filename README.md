# Lyxvo

**A modern PHP framework with a Rust core.** You write your app in PHP 8.6;
Rust handles the network, static files and route matching. Realtime chat,
presence, calls and push come built in through Lyxvo Realtime.

> Status: **0.1, early preview.** Core HTTP, routing, container, CLI, Lyxvo
> Server, Lyxvo Validator, Lyxvo View, Lyxvo DB, Lyxvo Auth, Lyxvo Queue and Lyxvo
> Realtime work and are tested. The rest of the roadmap is not built yet.

```php
use Lyxvo\Routing\Attribute\{Get, Post, Prefix};
use Lyxvo\Http\{Request, Response};

#[Prefix('/orders', name: 'orders.')]
final class OrderController
{
    public function __construct(private readonly OrderRepository $orders) {}

    #[Get('/{id:int}', name: 'show')]
    public function show(int $id): array          // returned arrays become JSON
    {
        return $this->orders->find($id);
    }

    #[Post('/')]
    public function create(Request $request): Response
    {
        $order = $this->orders->create($request->input('item'));
        return Response::json($order, 201);
    }
}
```

## Components

| Component | What it does | Built with |
|---|---|---|
| **Lyxvo Core** | Container, HTTP request/response, routing, middleware, config | PHP 8.6 |
| **Lyxvo Server** | App server: HTTP/1.1 + HTTP/2, keeps PHP workers in memory, static files, limits, security headers | Rust |
| **Lyxvo Native** | PHP extension: route matching in Rust (optional; a PHP fallback follows the same rules) | Rust |
| **Lyxvo CLI** | `php lyxvo serve`, `routes`, `make:controller`, `security:check` … | PHP |
| **Lyxvo Validator** | Typed, attribute-based input validation with 422 errors per field | PHP |
| **Lyxvo View** | `.lyxvo` templates: auto-escaping, layouts and blocks, compiled to PHP and cached | PHP |
| **Lyxvo DB** | SQLite, MySQL/MariaDB, PostgreSQL: query builder, typed models, SQL migrations | PHP (PDO) |
| **Lyxvo Auth** | Sessions, sign-in, API tokens, rate limiting; `make:auth` scaffolds it all | PHP |
| **Lyxvo Queue** | Background jobs: database queue, retries with backoff, failed-job tools | PHP |
| **Lyxvo Realtime** | Chat, presence, live location, calls, push, signed webhooks via the [Lyxvo Realtime API](https://lyxvo.ai/docs/realtime/) | PHP |
| **Lyxvo Edge Cache** | `#[Cache]` pages kept and served by Rust without PHP; purge by tag | Rust + PHP |
| **Lyxvo Guards** | `#[RateLimit]` and sign-in checks enforced in Rust before PHP | Rust + PHP |
| `lyxvo-router` | The route matcher as a Rust crate ([crates.io](https://crates.io/crates/lyxvo-router)) | Rust |

Planned: Lyxvo Schedule, Lyxvo Cache, Lyxvo Mail,
Lyxvo Debug, Lyxvo Docker, Lyxvo Starter kits, Lyxvo Shell, Lyxvo Format.

## Requirements

- PHP **8.6** or newer (`mbstring`; `curl` recommended; `pdo_sqlite`, `pdo_mysql` or `pdo_pgsql` for Lyxvo DB)
- For Lyxvo Server and Lyxvo Native: a release binary, or Rust 1.85+ to build them

## Quick start

> `lyxvo/framework` and `lyxvo/starter` are not on Packagist yet. Until they
> are, clone this repository and run the starter app in `skeleton/`.

```bash
composer create-project lyxvo/starter my-app
cd my-app
php lyxvo serve            # http://127.0.0.1:8080
```

`php lyxvo serve` starts **Lyxvo Server** when it finds the binary
(`LYXVO_SERVER`, `vendor/bin`, `bin/` or `PATH`). Without it, it falls back
to PHP's built-in server for development and says so.

Build the Rust parts from source:

```bash
cargo build -p lyxvo-server --release   # target/release/lyxvo-server
cargo build -p lyxvo-native --release   # target/release/liblyxvo.so
```

Enable Lyxvo Native in **php.ini** (`extension=/path/to/liblyxvo.so`), not
with `php -d`: Lyxvo Server starts its workers with the plain PHP binary.
`php lyxvo about` shows whether it is active.

## Performance

Lyxvo answers as many requests as it can without PHP. On a 4-CPU VM
(load generator on the same CPUs):

| Request | Answered by | Req/s |
|---|---|---:|
| Static file | Rust | ~140,000 |
| Page with `#[Cache]` | Rust (Lyxvo Edge Cache) | ~100,000 |
| Route written in Rust (same app) | Rust | ~150,000 |
| PHP route (JSON) | PHP 8.6 worker, OPcache + JIT | ~14,500 |
| Same page rendered by PHP every time | PHP worker | ~9,500 |

Details, method and the honest comparison with all-Rust frameworks:
[docs/PERFORMANCE.md](docs/PERFORMANCE.md). Run it yourself with
`bench/run.sh`.

## How a request runs

```
client ──► Lyxvo Server (Rust)
             ├─ static file in public/?          ──► from memory (no PHP)
             ├─ guard: #[RateLimit] / sign-in    ──► 429 / 401 / redirect (no PHP)
             ├─ route written in Rust?           ──► Rust handler (no PHP)
             ├─ #[Cache] answer stored?          ──► Lyxvo Edge Cache (no PHP)
             └─ otherwise ──► free PHP worker (already booted, OPcache + JIT)
                               └─ Lyxvo Core: route → middleware → controller
```

Each worker boots the app **once** and then serves requests in a loop, so
config, routes and services are not rebuilt per request. Workers are
replaced after `--max-requests` (default 1000), after a timeout, or if they
crash. The wire format is in [docs/PROTOCOL.md](docs/PROTOCOL.md).

## Routing

Routes are attributes on controller methods in `app/Http/Controllers`:

| Pattern | Matches |
|---|---|
| `/users/{id}` | any segment |
| `/users/{id:int}` | typed: `int`, `uuid`, `slug`, `alpha` |
| `/files/{path*}` | catch-all (last segment only) |

Controller arguments are filled by name and type: route parameters are cast
to `int`, `float`, `bool`, `string` or a backed enum (unknown value → 404);
`Request` is injected; any other class comes from the container.

Return a `Response`, a string (HTML), an array or object (JSON), or `null`
(204). Throw `HttpException(422, 'message')` to answer with a status.

Small apps can also register closures in `routes.php`:

```php
return function (Lyxvo\Routing\Router $router): void {
    $router->get('/ping', fn () => ['pong' => true]);
};
```

## Lyxvo Validator

Describe input as a class; Lyxvo fills it from the JSON or form body (plus
query string), converts types and checks rules before your controller runs.
Invalid input answers **422** with every problem per field.

```php
use Lyxvo\Validation\Input;
use Lyxvo\Validation\Rule\{Email, Length, NotBlank, Range};

final class CreateOrder implements Input
{
    public function __construct(
        #[NotBlank, Length(max: 100)] public string $item,
        #[Range(min: 1, max: 99)] public int $qty = 1,
        #[Email] public ?string $email = null,
        public OrderStatus $status = OrderStatus::New,   // backed enum
        public ?Address $address = null,                 // nested Input
    ) {}
}

#[Post('/orders')]
public function create(CreateOrder $input): Response { /* $input is valid */ }
```

```json
{"error": {"status": 422, "message": "The given data is invalid.",
  "fields": {"item": ["Is required."], "qty": ["Must be at most 99."]}}}
```

Rules: `NotBlank`, `Length`, `Range`, `Email`, `Url`, `Pattern`, `In`, or
your own class implementing `Lyxvo\Validation\Rule\Rule`.

## Lyxvo Edge Cache

```php
#[Get('/products')]
#[Cache(ttl: 300, tags: ['products'])]
public function index(View $view): Response { ... }

$edge->purge('products');      // inject Lyxvo\Http\EdgeCache; works from requests, CLI and queue jobs
```

Lyxvo Server keeps the answer (with brotli/gzip copies) and serves it
without PHP until the TTL ends or the tag is purged (`x-lyxvo-cache:
HIT|MISS|BYPASS`). Requests with the session cookie or `Authorization`
always reach PHP, and answers that set cookies or are private are never
stored. Use `vary: ['accept-language']` when a page depends on a header.

## Lyxvo Guards

```php
#[Post('/login')]
#[RateLimit(max: 20, per: 60)]           // per client IP; 429 + Retry-After
```

Workers send their rules to Lyxvo Server at start-up; Rust enforces
`#[RateLimit]` and answers signed-out requests to routes behind
`Authenticate` (401 or redirect to sign-in) without taking a PHP worker.
`--rate-limit N` adds a per-IP limit for everything that reaches PHP.

## Routes in Rust, in the same app

```bash
php lyxvo make:rust                     # creates rust/ (a small Cargo project)
cd rust && cargo build --release        # php lyxvo serve now uses it
```

```rust
Lyxvo::new()
    .get("/api/price/{id:int}", |req: Req| async move {
        Reply::json(&serde_json::json!({ "id": req.param("id") }))
    })
    .run();
```

Rust routes use the same patterns as PHP routes and get the same security
headers, static files, guards and edge cache; everything they do not match
goes to PHP.

## Lyxvo View

Templates live in `resources/views/*.lyxvo`. Output is HTML-escaped by
default; templates compile to PHP once and are cached in
`bootstrap/cache/views` (recompiled on change in debug mode).

```
{% layout 'layouts/app' %}

{% block title %}Orders{% endblock %}

{% block content %}
  <h1>{{ $user->name }}</h1>             {# escaped #}
  {% for $orders as $order %}
    {% include 'orders/row', ['order' => $order] %}
  {% empty %}
    <p>No orders yet.</p>
  {% endfor %}
  {% if $user->isAdmin %}<a href="/admin">Admin</a>{% endif %}
  {{ raw($trustedHtml) }}                {# not escaped: only for HTML you trust #}
{% endblock %}
```

```php
#[Get('/orders')]
public function index(View $view): Response
{
    return $view->response('orders/index', ['user' => $user, 'orders' => $orders]);
}
```

Tags: `if`/`elseif`/`else`, `for`/`empty`, `layout`, `block` (layouts can
extend layouts), `include`, `php`. Comments: `{# … #}`. `$view->share()`
makes a value available to every template; `php lyxvo view:clear` removes
compiled templates.

## Lyxvo DB

Set the connection in `.env` (`DB_DRIVER=sqlite|mysql|pgsql`, `DB_DATABASE`,
`DB_HOST`, …). Values are always bound as parameters; column and table names
are checked and quoted.

```php
use Lyxvo\Database\Database;

$db->table('orders')
    ->where('status', 'paid')
    ->where('total', '>=', 100)
    ->orderBy('id', 'desc')
    ->limit(20)
    ->get();

$db->transaction(function (Database $db) { /* committed, or rolled back on error */ });
```

Models are typed classes; public properties are columns:

```php
use Lyxvo\Database\Model;
use Lyxvo\Database\Attribute\Table;

#[Table('orders')]
final class Order extends Model
{
    public ?int $id = null;
    public string $item;
    public int $qty = 1;
    public OrderStatus $status = OrderStatus::New;   // backed enum
    public ?\DateTimeImmutable $paidAt = null;       // column paid_at
}

$order = new Order();
$order->item = 'Coffee';
$order->save();                                     // INSERT, sets $id

Order::findOrFail($id);                             // 404 when missing
Order::where('status', OrderStatus::Paid)->orderBy('id', 'desc')->get();
```

`update()` and `delete()` on a query refuse to run without a `where` (call
`everything()` to mean it). Migrations are plain SQL files:

```bash
php lyxvo make:migration create_orders   # database/migrations/2026_12_03_120000_create_orders.sql
php lyxvo migrate
php lyxvo migrate:status
```

## Lyxvo Auth

```bash
php lyxvo make:auth     # User model, AuthController, views, migration
php lyxvo migrate       # then open /register
```

You get `/register`, `/login`, `/logout`, a protected `/dashboard`, and an
API: `GET /api/me`, `POST /api/tokens`, `DELETE /api/tokens/{id}`. Protect
any route with `#[Middleware(Authenticate::class)]`; browsers are sent to
`/login`, APIs get 401.

```php
#[Get('/orders')]
#[Middleware(Authenticate::class)]
public function index(Request $request, Auth $auth): array
{
    return Order::where('user_id', $auth->id($request))->get();
}
```

- **Sessions** (`StartSession` middleware, file or database store): random
  256-bit ids, `HttpOnly; SameSite=Lax` cookie (`Secure` on HTTPS), a cookie
  only once there is data, flash messages via `$request->session()->flash()`.
- **Sign-in** renews the session id, takes the same time whether the user
  exists or not, is rate limited per login and IP (429 + `Retry-After`), and
  rehashes passwords when Argon2id settings change. Changing a password
  ends the user's other sessions.
- **API tokens** look like `lyxvo_<id>_<64 hex>`; only a SHA-256 is stored.
  Tokens carry abilities (`$auth->can($request, 'orders:write')`) and can expire.
- `Auth` keeps no state between requests, so it is safe in long-running workers.

## Lyxvo Queue

```php
use Lyxvo\Queue\Job;
use Lyxvo\Queue\Attribute\Retry;

#[Retry(times: 3, backoff: [10, 60])]
final class SendWelcomeMail implements Job
{
    public function __construct(public int $userId) {}

    public function handle(Mailer $mailer): void   // services are injected
    {
        // ...
    }
}

$queue->push(new SendWelcomeMail($user->id));            // inject Lyxvo\Queue\Queue
$queue->push(new BuildReport($id), delay: 300);
```

```bash
php lyxvo queue:install && php lyxvo migrate
php lyxvo queue:work --queue=high,default     # stops cleanly on SIGTERM
php lyxvo queue:failed | queue:retry <id|all> | queue:forget <id|all>
```

- Jobs are stored as **JSON**, never PHP-serialized; only classes implementing
  `Job` are ever built from stored data, so a tampered row cannot create
  arbitrary objects.
- Many workers can share the queue: a job is claimed with a conditional
  `UPDATE`. A crashed worker's job is picked up again after `--timeout`.
- `QUEUE_DRIVER=sync` runs jobs immediately (local development, tests).

## Middleware

```php
final class RequireApiKey implements Lyxvo\Http\Middleware\Middleware
{
    public function process(Request $request, Closure $next): Response
    {
        if ($request->header('x-api-key') !== Env::get('API_KEY')) {
            throw new HttpException(401);
        }
        return $next($request);
    }
}
```

Use it on a route or controller with `#[Middleware(RequireApiKey::class)]`,
or globally in `config/app.php`.

## Security by default

- **Security headers** on every response: CSP, `nosniff`, frame and referrer
  policy, permissions policy, HSTS on HTTPS (`config/security.php`).
- **CSRF protection without tokens:** cross-site `POST`/`PUT`/`PATCH`/`DELETE`
  from browsers is refused using `Sec-Fetch-Site` and `Origin`. Opt a route
  out with `#[AllowCrossOrigin]` only when it verifies requests another way
  (signed webhooks).
- **Lyxvo Server:** request body limit (8 MB), header and request timeouts,
  no access to dotfiles, `.php` sources or paths outside `public/`.
- **Responses:** header values with CR/LF are rejected; redirects accept only
  relative paths or http(s) URLs; cookies default to `Secure; HttpOnly;
  SameSite=Lax`.
- **Errors:** details only with `APP_DEBUG=true`.
- **Passwords:** Argon2id via `Lyxvo\Security\Password`.
- **Patched PHP:** Lyxvo requires PHP 8.6+. Workers report a PHP version
  with a newer security release at start-up, and `php lyxvo security:check`
  asks php.net for the current release of your branch and checks
  `php.ini` and app settings.

See [SECURITY.md](SECURITY.md) to report a vulnerability.

## Lyxvo Realtime

Set `LYXVO_REALTIME_APP_ID`, `LYXVO_REALTIME_SECRET` and
`LYXVO_REALTIME_WEBHOOK_SECRET` in `.env` (from
[Realtime API in the Lyxvo studio](https://lyxvo.ai/studio/realtime/)), then inject
`Lyxvo\Realtime\Realtime`:

```php
#[Post('/realtime/token')]
public function token(Realtime $realtime, Request $request): array
{
    $user = $this->auth->user($request);              // your own sign-in
    return $realtime->token((string) $user->id, $user->name, ['chat', 'presence']);
}
```

Also available: `sendMessage`, `history`, `presence`, `startCall`, `getCall`,
`endCall`, `registerPush`, `sendPush`, `revokeUser`, `revokeAll`,
`checkKey`, and `Lyxvo\Realtime\Webhook::verify()` for signed webhooks.

## CLI

```
php lyxvo serve [--host= --port= --workers=]
php lyxvo routes
php lyxvo make:controller Order
php lyxvo route:cache | route:clear
php lyxvo view:clear
php lyxvo make:migration create_orders
php lyxvo migrate | migrate:status
php lyxvo make:auth
php lyxvo queue:install | queue:work | queue:failed | queue:retry | queue:forget
php lyxvo make:rust
php lyxvo security:check [--offline]
php lyxvo about
```

## Development

```bash
composer install
cargo build -p lyxvo-server --release     # enables the end-to-end tests
vendor/bin/phpunit
vendor/bin/phpstan analyse
cargo test && cargo clippy --all-targets
```

The PHP matcher and Lyxvo Native are checked against the same fixture
(`tests/fixtures/routes.json`), so they always agree.

## License

[MIT](LICENSE) © Lyxvo
