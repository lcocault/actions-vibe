<?php

declare(strict_types=1);

namespace App\Web;

use DateTimeImmutable;

/** Rendu des gabarits `views/*.php` dans la mise en page commune. */
final class View
{
    public const STATUS_LABELS = ['a_faire' => 'À faire', 'scheduled' => 'Planifiée', 'en_cours' => 'En cours', 'terminee' => 'Terminée'];
    public const RECURRENCE_LABELS = [
        'quotidienne' => 'Quotidienne',
        'hebdomadaire' => 'Hebdomadaire',
        'mensuelle' => 'Mensuelle',
        'annuelle' => 'Annuelle',
    ];

    public static function h(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function icon(string $name): string
    {
        $paths = [
            'edit' => '<path d="M4 20l4-.8L20 7l-3-3L4.8 16z"/><path d="M14.5 6.5l3 3"/>',
            'delete' => '<path d="M4 7h16M9 7V4h6v3m-9 0 1 13h10l1-13M10 10v7m4-7v7"/>',
            'start' => '<path d="M8 5v14l11-7z"/>',
            'finish' => '<path d="M4 12l5 5L20 6"/>',
            'schedule' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-9 3v5m-2.5-2.5h5"/>',
            'unschedule' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-11 5h4"/>',
            'reopen' => '<path d="M4 10V5m0 5h5M4 10a8 8 0 1 1 1 7"/>',
            'abandon' => '<path d="M6 6l12 12M18 6 6 18"/>',
            'todo' => '<circle cx="12" cy="12" r="8"/>',
            'scheduled' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18"/>',
            'progress' => '<circle cx="12" cy="12" r="8"/><path d="M12 7v5l3 2"/>',
            'done' => '<circle cx="12" cy="12" r="8"/><path d="M8 12l3 3 5-6"/>',
            'blocked' => '<circle cx="12" cy="12" r="8"/><path d="M6.5 6.5l11 11"/>',
            'pro' => '<rect x="4" y="7" width="16" height="12" rx="2"/><path d="M9 7V5h6v2M4 12h16"/>',
            'perso' => '<circle cx="12" cy="8" r="3"/><path d="M5 20c0-4 3-6 7-6s7 2 7 6"/>',
            'importance-mineure' => '<path d="M5 19V9"/>',
            'importance-majeure' => '<path d="M5 19V9m7 10V6"/>',
            'importance-critique' => '<path d="M5 19V9m7 10V6m7 13V3"/>',
        ];
        return '<svg class="icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            . $paths[$name] . '</svg>';
    }

    public static function iconContent(string $name, string $label): string
    {
        return self::icon($name) . '<span class="tooltip" aria-hidden="true">' . self::h($label) . '</span>';
    }

    public static function indicator(string $class, string $name, string $label): string
    {
        return '<span class="' . self::h($class) . ' icon-indicator has-tooltip" tabindex="0" role="img" aria-label="'
            . self::h($label) . '">' . self::iconContent($name, $label) . '</span>';
    }

    public static function duration(?int $minutes): string
    {
        if ($minutes === null) {
            return '';
        }
        return $minutes < 60 ? "$minutes min" : intdiv($minutes, 60) . ' h' . ($minutes % 60 ? sprintf(' %02d', $minutes % 60) : '');
    }

    /** @param list<array<string,mixed>> $tasks */
    public static function totalDuration(array $tasks): string
    {
        $minutes = array_sum(array_map(
            static fn(array $task): int => (int) ($task['duration_minutes'] ?? 0),
            $tasks,
        ));
        return self::duration($minutes);
    }

    public static function date(?string $iso): string
    {
        return $iso === null ? '' : (new DateTimeImmutable($iso))->format('d/m/Y');
    }

    public static function dateTime(string $iso): string
    {
        return (new DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y H:i:s');
    }

    public static function localDateTime(string $iso): string
    {
        return (new DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d\TH:i:s');
    }

    /** Une tâche non terminée est bloquée tant qu'un de ses prérequis n'est pas terminé. */
    public static function isBlocked(array $task): bool
    {
        if ($task['status'] === 'terminee') {
            return false;
        }
        foreach ($task['requirements'] as $req) {
            if ($req['status'] !== 'terminee') {
                return true;
            }
        }
        return false;
    }

    public static function isOverdue(array $task): bool
    {
        return $task['status'] !== 'terminee' && $task['due_date'] !== null && $task['due_date'] < date('Y-m-d');
    }

    public static function dueDateClass(array $task): string
    {
        if (self::isOverdue($task)) {
            return 'overdue';
        }
        return $task['status'] !== 'terminee' && $task['due_date'] === date('Y-m-d') ? 'due-today' : '';
    }

    /** @param array<string,mixed> $data */
    public static function render(string $view, string $title, array $data): string
    {
        $content = (static function () use ($view, $title, $data): string {
            extract($data + ['title' => $title], EXTR_SKIP);
            ob_start();
            require __DIR__ . '/views/' . $view . '.php';
            return (string) ob_get_clean();
        })();
        $flashes = $data['flashes'] ?? [];
        $csrf = $data['csrf'] ?? '';
        $theme = $data['theme'] ?? 'auto';
        $currentUrl = $data['currentUrl'] ?? '/';
        ob_start();
        require __DIR__ . '/views/layout.php';
        return (string) ob_get_clean();
    }
}
