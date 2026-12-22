<?php
// Smoke test the packaged plugin entry point with minimal WordPress hook stubs.
// Running against an extracted release catches omitted runtime dependencies.
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function register_deactivation_hook(...$args) {}

$plugin = $argv[1] ?? __DIR__ . '/../convivia.php';
// Reject broken encoding in runtime files before loading the packaged plugin.
foreach (glob(dirname($plugin).'/*') as $file) {
    if (!is_file($file) || !preg_match('/\.(php|js|css|md)$/i',$file)) continue;
    $content=file_get_contents($file);
    if ($content===false || !preg_match('//u',$content) || strpos($content,"\xEF\xBF\xBD")!==false) {
        fwrite(STDERR,'Invalid UTF-8 or replacement character in '.basename($file)."\n");
        exit(1);
    }
}
require $plugin;
if (!function_exists('Convivia\\ticket_code') || !is_file(dirname($plugin).'/ticket-qr-reader.js') || !is_file(dirname($plugin).'/ticket-scan.js') || !is_file(dirname($plugin).'/ticket-view.js')) {fwrite(STDERR,"Ticket runtime missing.\n");exit(1);}
if (!function_exists('Convivia\\ticket_pdf_bytes') || !function_exists('Convivia\\ticket_manager_screen') || !is_file(dirname($plugin).'/ticket-admin.js')) {fwrite(STDERR,"PDF ticket designer missing.\n");exit(1);}
if (!defined('Convivia\\VERSION') || !function_exists('Convivia\\welcome_panel') || !function_exists('Convivia\\workflow_mail_screen') || !function_exists('Convivia\\door_device_valid')) {
    fwrite(STDERR, "Packaged Convivia did not load its welcome module.\n");
    exit(1);
}
echo 'Packaged Convivia ' . \Convivia\VERSION . " bootstrapped successfully.\n";

