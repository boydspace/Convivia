<?php
// Isolated release-metadata tests: no WordPress installation or network needed.
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
require __DIR__ . '/../github-updates.php';
use function Convivia\Updates\release_data;

function verify($expected, $actual, $label) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
}
$release = [
    'tag_name' => 'v0.1.1',
    'draft' => false,
    'prerelease' => false,
    'assets' => [[
        'name' => 'convivia.zip',
        'state' => 'uploaded',
        'browser_download_url' => 'https://github.com/boydspace/Convivia/releases/download/v0.1.1/convivia.zip',
        'digest' => 'sha256:' . str_repeat('a', 64),
    ]],
];
verify('0.1.1', release_data($release)['version'] ?? '', 'valid release');
foreach (['draft', 'prerelease'] as $flag) {
    $bad = $release; $bad[$flag] = true;
    verify([], release_data($bad), $flag);
}
foreach (['digest' => 'sha256:invalid', 'browser_download_url' => 'https://example.org/convivia.zip', 'name' => 'other.zip', 'state' => 'open'] as $key => $value) {
    $bad = $release; $bad['assets'][0][$key] = $value;
    verify([], release_data($bad), $key);
}
$bad = $release; $bad['tag_name'] = 'v0.1.1-beta';
verify([], release_data($bad), 'invalid version');
echo "Release metadata tests passed.\n";
