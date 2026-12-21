<?php
// Smoke test the packaged plugin entry point with minimal WordPress hook stubs.
// Running against an extracted release catches omitted runtime dependencies.
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function register_deactivation_hook(...$args) {}

$plugin = $argv[1] ?? __DIR__ . '/../convivia.php';
require $plugin;
if (!defined('Convivia\\VERSION') || !function_exists('Convivia\\welcome_panel') || !function_exists('Convivia\\workflow_mail_screen')) {
    fwrite(STDERR, "Packaged Convivia did not load its welcome module.\n");
    exit(1);
}
echo 'Packaged Convivia ' . \Convivia\VERSION . " bootstrapped successfully.\n";
