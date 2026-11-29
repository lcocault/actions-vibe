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
    'bg' => '#f4f0fa', 'card' => '#fcfaff', 'fg' => '#241b33', 'muted' => '#5d5370',
    'nav-bg' => '#3b1f5c', 'nav-fg' => '#f3ecfb', 'nav-current-bg' => '#5b3488', 'nav-current-fg' => '#ffffff',
    'accent' => '#6b3fa0', 'button-fg' => '#ffffff', 'line' => '#cfc3e0', 'field-border' => '#8c7ba8', 'focus' => '#c026d3',
    'todo-bg' => '#ece6f3', 'todo-fg' => '#4e4560', 'scheduled-bg' => '#ddf3f1', 'scheduled-fg' => '#0f6b66',
    'progress-bg' => '#fdf0d2', 'progress-fg' => '#8a4300', 'done-bg' => '#dcf5e3', 'done-fg' => '#166534',
    'blocked-bg' => '#fce7ec', 'blocked-fg' => '#9f1239', 'danger' => '#b91c1c', 'today' => '#a14a00',
    'pro-bg' => '#e3e7f0', 'pro-fg' => '#33415c', 'perso-bg' => '#f5e4f0', 'perso-fg' => '#6b2f5e',
] as $name => $expected) {
    $ok = isset($colors[$name]) && strtolower($colors[$name]) === $expected;
    echo ($ok ? 'OK   ' : 'FAIL ') . "valeur $name\n";
    $failures += $ok ? 0 : 1;
}

foreach ([
    ['fg', 'bg'], ['fg', 'card'], ['muted', 'bg'], ['muted', 'card'],
    ['nav-fg', 'nav-bg'], ['nav-current-fg', 'nav-current-bg'],
    ['accent', 'bg'], ['accent', 'card'], ['button-fg', 'accent'], ['button-fg', 'accent-hover'],
    ['todo-fg', 'todo-bg'], ['scheduled-fg', 'scheduled-bg'],
    ['progress-fg', 'progress-bg'], ['done-fg', 'done-bg'], ['blocked-fg', 'blocked-bg'],
    ['pro-fg', 'pro-bg'], ['perso-fg', 'perso-bg'],
    ['danger', 'card'], ['danger', 'bg'], ['danger', 'danger-bg'],
    ['today', 'card'], ['today', 'bg'], ['ok', 'card'], ['ok', 'bg'], ['muted', 'danger-bg'],
    ['accent', 'danger-bg'], ['fg', 'danger-bg'], ['accent', 'todo-bg'], ['danger', 'todo-bg'],
    ['focus', 'card', 3], ['focus', 'bg', 3],
    ['field-border', 'card', 3], ['field-border', 'bg', 3],
    ['card', 'nav-bg', 3], ['card', 'nav-current-bg', 3], ['card', 'accent', 3],
] as $pair) {
    [$foreground, $background] = $pair;
    $minimum = $pair[2] ?? 4.5;
    $a = isset($colors[$foreground]) ? luminance($colors[$foreground]) : 0;
    $b = isset($colors[$background]) ? luminance($colors[$background]) : 0;
    $ratio = (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    $ok = isset($colors[$foreground], $colors[$background]) && $ratio >= $minimum;
    echo ($ok ? 'OK   ' : 'FAIL ') . "$foreground / $background : " . number_format($ratio, 2) . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

$outsideRoot = substr($css, strlen($root[0] ?? ''));
$ok = !preg_match('/#[0-9a-f]{3,8}\b/i', $outsideRoot);
echo ($ok ? 'OK   ' : 'FAIL ') . "couleurs définies dans les tokens\n";
$failures += $ok ? 0 : 1;

$fontSizes = [];
preg_match_all('/(?<![-\w])font(?:-size)?\s*:\s*([^;{}]+)/i', $css, $fontDeclarations);
foreach ($fontDeclarations[1] as $declaration) {
    if (preg_match('/(?<![\w.-])([0-9]*\.?[0-9]+)\s*(rem|px)\b/i', $declaration, $size)) {
        $fontSizes[] = [
            'declaration' => trim($declaration),
            'rem' => (float) $size[1] * (strtolower($size[2]) === 'px' ? 1 / 16 : 1),
        ];
    }
}
$tooSmallFonts = array_filter($fontSizes, static fn(array $font): bool => $font['rem'] < 0.8125);
$ok = $fontSizes !== [] && $tooSmallFonts === [];
echo ($ok ? 'OK   ' : 'FAIL ') . 'tailles de police CSS d’au moins 0,8125 rem';
if (!$ok && $tooSmallFonts !== []) {
    echo ' : ' . implode(', ', array_column($tooSmallFonts, 'declaration'));
}
echo PHP_EOL;
$failures += $ok ? 0 : 1;

foreach (glob(__DIR__ . '/../src/Web/views/*.php') as $template) {
    $ok = !preg_match('/<style\b|style\s*=\s*["\'][^"\']*#[0-9a-f]{3,8}\b|#[0-9a-f]{3,8}\b/i', file_get_contents($template));
    echo ($ok ? 'OK   ' : 'FAIL ') . 'gabarit sans couleur en dur : ' . basename($template) . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

foreach ([':focus-visible', 'outline: 2px solid var(--focus)', 'box-shadow: 0 0 0 4px var(--focus-ring)',
    'border: 1px solid var(--field-border)', 'td.overdue::before', 'dd.overdue::before',
    'td.due-today::before', 'dd.due-today::before', 'min-width: 24px; min-height: 24px',
    '.btn, button, .btn-small, .icon-action, .matrix .count, .filter-panel summary, .top nav a:not(.btn) { min-width: 44px; min-height: 44px; }',
    '.task-table th { position: sticky; top: 0;',
    '.has-tooltip:hover .tooltip, .has-tooltip:focus-visible .tooltip',
    '.agenda-item-heading .agenda-title { display: block; flex: 1 1 auto; min-width: 24px; min-height: 24px;',
    'grid-template-rows: repeat(840, 2px)',
    'background-size: 100% 120px',
    'overflow: hidden; border: 1px solid var(--line); border-left: 4px solid var(--accent)'] as $rule) {
    $ok = str_contains($css, $rule);
    echo ($ok ? 'OK   ' : 'FAIL ') . "règle $rule\n";
    $failures += $ok ? 0 : 1;
}

$dark = $colors;
foreach ([
    'bg', 'card', 'line', 'fg', 'muted', 'nav-bg', 'nav-current-bg', 'accent', 'button-bg', 'accent-hover',
    'field-border', 'focus', 'danger', 'today', 'ok', 'todo-bg', 'todo-fg', 'scheduled-bg', 'scheduled-fg',
    'progress-bg', 'progress-fg', 'done-bg', 'done-fg', 'blocked-bg', 'blocked-fg', 'pro-bg', 'pro-fg', 'perso-bg', 'perso-fg',
] as $name) {
    $dark[$name] = $colors['dark-' . $name] ?? '';
}
$dark['danger-bg'] = $dark['blocked-bg'];
$dark['focus-ring'] = $dark['bg'];
preg_match('/:root:not\(\[data-theme="light"\]\):not\(\[data-theme="dark"\]\)\s*\{([^}]*)\}/s', $css, $automatic);
preg_match('/:root\[data-theme="dark"\]\s*\{([^}]*)\}/s', $css, $manual);
$ok = str_contains($css, '@media (prefers-color-scheme: dark)') && isset($automatic[1], $manual[1])
    && preg_replace('/\s+/', '', $automatic[1]) === preg_replace('/\s+/', '', $manual[1]);
echo ($ok ? 'OK   ' : 'FAIL ') . "mêmes variables pour les thèmes sombre automatique et manuel\n";
$failures += $ok ? 0 : 1;
foreach (array_keys($dark) as $name) {
    if (!isset($colors['dark-' . $name])) {
        continue;
    }
    $ok = str_contains($manual[1] ?? '', "--$name: var(--dark-$name);");
    echo ($ok ? 'OK   ' : 'FAIL ') . "activation sombre $name\n";
    $failures += $ok ? 0 : 1;
}
foreach (['--danger-bg: var(--dark-blocked-bg);', '--focus-ring: var(--dark-bg);', 'color-scheme: dark;'] as $rule) {
    $ok = str_contains($manual[1] ?? '', $rule);
    echo ($ok ? 'OK   ' : 'FAIL ') . "activation sombre $rule\n";
    $failures += $ok ? 0 : 1;
}
foreach ([
    'bg' => '#17121f', 'card' => '#211a2c', 'nav-bg' => '#2a1c40', 'fg' => '#ede7f6', 'muted' => '#b8adcb',
    'accent' => '#c4a5f5', 'button-bg' => '#7c4dcc', 'button-fg' => '#ffffff', 'field-border' => '#7d6f93', 'focus' => '#e879f9',
    'todo-bg' => '#2e2738', 'todo-fg' => '#d9d1e6', 'scheduled-bg' => '#0f3a38', 'scheduled-fg' => '#7eddd3',
    'progress-bg' => '#3d2a0a', 'progress-fg' => '#f6c766', 'done-bg' => '#123a22', 'done-fg' => '#86e0a3',
    'blocked-bg' => '#3f1220', 'blocked-fg' => '#fda4af', 'danger' => '#ff8a8a', 'today' => '#f5b25c',
    'pro-bg' => '#2a3244', 'pro-fg' => '#c9d3e6', 'perso-bg' => '#3a2236', 'perso-fg' => '#ebb8dd',
] as $name => $expected) {
    $ok = ($dark[$name] ?? '') === $expected;
    echo ($ok ? 'OK   ' : 'FAIL ') . "sombre valeur $name\n";
    $failures += $ok ? 0 : 1;
}
foreach ([
    ['fg', 'bg'], ['fg', 'card'], ['fg', 'danger-bg'], ['muted', 'bg'], ['muted', 'card'], ['muted', 'danger-bg'],
    ['nav-fg', 'nav-bg'], ['nav-current-fg', 'nav-current-bg'],
    ['accent', 'bg'], ['accent', 'card'], ['accent', 'danger-bg'], ['accent', 'todo-bg'],
    ['button-fg', 'button-bg'], ['button-fg', 'accent-hover'],
    ['todo-fg', 'todo-bg'], ['scheduled-fg', 'scheduled-bg'], ['progress-fg', 'progress-bg'], ['done-fg', 'done-bg'],
    ['blocked-fg', 'blocked-bg'], ['pro-fg', 'pro-bg'], ['perso-fg', 'perso-bg'],
    ['danger', 'bg'], ['danger', 'card'], ['danger', 'danger-bg'], ['danger', 'todo-bg'],
    ['today', 'bg'], ['today', 'card'], ['ok', 'bg'], ['ok', 'card'],
    ['focus', 'bg', 3], ['focus', 'card', 3], ['focus', 'nav-bg', 3], ['focus', 'nav-current-bg', 3],
    ['focus-ring', 'button-bg', 3], ['focus-ring', 'accent-hover', 3],
    ['field-border', 'bg', 3], ['field-border', 'card', 3],
] as $pair) {
    [$foreground, $background] = $pair;
    $minimum = $pair[2] ?? 4.5;
    $a = luminance($dark[$foreground]);
    $b = luminance($dark[$background]);
    $ratio = (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    $ok = $ratio >= $minimum;
    echo ($ok ? 'OK   ' : 'FAIL ') . "sombre $foreground / $background : " . number_format($ratio, 2) . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

exit($failures === 0 ? 0 : 1);
