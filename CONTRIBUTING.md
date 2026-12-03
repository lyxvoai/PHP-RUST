# Contributing to Lyxvo

Thanks for helping! Before opening a pull request:

1. `composer install` and `cargo build -p lyxvo-server --release`
2. `vendor/bin/phpunit` and `vendor/bin/phpstan analyse` pass
3. `cargo fmt --all`, `cargo clippy --all-targets -- -D warnings` and `cargo test` pass
4. Routing changes update `tests/fixtures/routes.json`, so the PHP matcher
   and Lyxvo Native stay identical
5. New public behaviour is documented in `README.md`

Branches are named by feature (`feat/...`, `fix/...`, `docs/...`, `ci/...`)
and merge into `Lyxvo.ai` through a pull request.

By contributing you agree that your work is released under the MIT license.
