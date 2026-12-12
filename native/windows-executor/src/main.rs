#![deny(warnings)]

mod config;
mod operations;
mod protocol;
mod replay;
mod windows_pipe;

use config::Configuration;

fn main() {
    if let Err(error) = run() {
        // Error categories contain no configuration, identity, request, or key material.
        eprintln!("windows native executor stopped: {error}");
        std::process::exit(1);
    }
}

fn run() -> Result<(), &'static str> {
    let mut arguments = std::env::args_os();
    let _program = arguments.next();
    let configuration_path = arguments.next().ok_or("configuration_path_required")?;
    if arguments.next().is_some() {
        return Err("unexpected_command_line_argument");
    }
    let configuration = Configuration::load(&configuration_path)?;
    windows_pipe::serve(configuration)
}
