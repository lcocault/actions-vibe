<?php

declare(strict_types=1);

$css = file_get_contents(__DIR__ . '/../public/assets/portal.css');
preg_match('/^:root\s*\{([^}]*)\}/s', $css, $root);
preg_match_all('/--([\w-]+):\s*(#[0-9a-f]{6})\s*;/i', $root[1] ?? '', $matches, PREG_SET_ORDER);
$colors = [];
foreach ($matches as $match) {
    $colors[$match[1]] = $match[2];
}

function luminance(string $hex): float
{
    $channels = [];
    foreach ([1, 3, 5] as $offset) {
        $value = hexdec(substr($hex, $offset, 2)) / 255;
        $channels[] = $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }
    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

$failures = 0;
foreach ([
    ['fg', 'bg'], ['fg', 'card'], ['muted', 'bg'], ['muted', 'card'],
    ['accent', 'bg'], ['accent', 'card'], ['card', 'accent'], ['card', 'accent-hover'],
    ['todo-fg', 'todo-bg'], ['scheduled-fg', 'scheduled-bg'],
    ['progress-fg', 'progress-bg'], ['done-fg', 'done-bg'],
    ['pro-fg', 'pro-bg'], ['perso-fg', 'perso-bg'],
    ['danger', 'card'], ['danger', 'bg'], ['danger', 'danger-bg'],
    ['progress-fg', 'card'], ['ok', 'card'], ['muted', 'danger-bg'],
    ['accent', 'danger-bg'], ['fg', 'danger-bg'], ['accent', 'todo-bg'], ['danger', 'todo-bg'],
] as [$foreground, $background]) {
    $a = isset($colors[$foreground]) ? luminance($colors[$foreground]) : 0;
    $b = isset($colors[$background]) ? luminance($colors[$background]) : 0;
    $ratio = (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    $ok = isset($colors[$foreground], $colors[$background]) && $ratio >= 4.5;
    echo ($ok ? 'OK   ' : 'FAIL ') . "$foreground / $background : " . number_format($ratio, 2) . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

$outsideRoot = substr($css, strlen($root[0] ?? ''));
$ok = !preg_match('/#[0-9a-f]{3,8}\b/i', $outsideRoot);
echo ($ok ? 'OK   ' : 'FAIL ') . "couleurs définies dans les tokens\n";
$failures += $ok ? 0 : 1;

exit($failures === 0 ? 0 : 1);
