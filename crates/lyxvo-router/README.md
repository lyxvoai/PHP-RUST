# lyxvo-router

Fast, dependency-light route matcher (radix trie keyed by path segment) used by
the [Lyxvo framework](https://github.com/lyxvoai/Lyxvo-framework-php-rust):
its PHP extension and its application server.

```rust
use lyxvo_router::{Match, Router};

let mut r = Router::new();
r.insert("GET", "/users/{id:int}", 1).unwrap();
r.insert("GET", "/files/{path*}", 2).unwrap();

assert_eq!(
    r.find("GET", "/users/42"),
    Match::Found { id: 1, params: vec![("id".into(), "42".into())] }
);
```

## Patterns

| Pattern | Matches |
|---|---|
| `/users` | static segment |
| `/users/{id}` | any non-empty segment |
| `/users/{id:int}` | typed: `int`, `uuid`, `slug`, `alpha` |
| `/files/{path*}` | catch-all, zero or more segments (last only) |

Priority at each level: static > typed > untyped > catch-all.
`HEAD` falls back to `GET`, `*` registers a route for every method, and a path
that exists with another method returns `Match::MethodNotAllowed` with the
allowed list (for a correct `405` + `Allow` header). Parameters are
percent-decoded; segments that are not valid UTF-8 never match.

## License

MIT
