//! `lyxvo-server`: Lyxvo Server without Rust routes. See the library docs.

fn main() {
    lyxvo_server::Lyxvo::new().run();
}
