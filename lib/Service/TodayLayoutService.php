<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCP\IConfig;

/**
 * Each person's own arrangement of the home screen's Today widgets
 * (v4.21.6, DESIGN §2.295).
 *
 * Since v4.21.20 the greeting with its four numbers (`day`) and the
 * administrators' message (`message`) are widgets too. What is stored is the grid: one
 * `{i, x, y, w, h}` per widget, on the team home's 12-column grid, and the
 * widgets the person hid. Nothing is stored until the person saves, and the
 * browser draws its default until then, so the default can improve in a
 * later release for everybody who never changed theirs.
 *
 * Validated here, not trusted from the browser: an unknown widget, a cell off
 * the grid or a duplicate is dropped, and what remains is stored. A person
 * can only ever write their own preference.
 */
class TodayLayoutService {

    /** The `oc_preferences` key. Versioned so a new shape can start clean. */
    public const PREF_KEY = 'today_layout_v1';

    /**
     * The widgets the grid knows. Mirror of `TODAY_WIDGETS` in
     * `src/lib/todayLayout.js`; a widget missing here cannot be saved.
     */
    public const WIDGETS = ['day', 'message', 'where', 'appointments', 'due', 'tomorrow', 'shifts'];

    public const COLUMNS = 12;

    /** Rows a widget may be tall, and the deepest row it may start on. */
    private const MAX_HEIGHT = 20;
    private const MAX_ROW = 200;

    public function __construct(
        private IConfig $config,
    ) {}

    /**
     * The stored layout, or null when the person never saved one.
     *
     * @return array{items: list<array{i: string, x: int, y: int, w: int, h: int}>, hidden: list<string>}|null
     */
    public function get(string $uid): ?array {
        $raw = $this->config->getUserValue($uid, Application::APP_ID, self::PREF_KEY, '');
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        // Read through the same filter as a write: a widget removed in a
        // later release, or a hand-edited value, never reaches the browser.
        return self::sanitize($decoded);
    }

    /**
     * Store the layout, cleaned. Returns what was stored.
     *
     * @param array<mixed> $layout `{items: [...], hidden: [...]}`
     * @return array{items: list<array{i: string, x: int, y: int, w: int, h: int}>, hidden: list<string>}
     */
    public function save(string $uid, array $layout): array {
        $clean = self::sanitize($layout);
        $this->config->setUserValue($uid, Application::APP_ID, self::PREF_KEY, json_encode($clean, JSON_THROW_ON_ERROR));
        return $clean;
    }

    /** Back to the default: the stored value goes. */
    public function reset(string $uid): void {
        $this->config->deleteUserValue($uid, Application::APP_ID, self::PREF_KEY);
    }

    /**
     * Keep known widgets on the grid, once each, and known hidden ids, once
     * each. Public and static so it can be tested without a config.
     *
     * @param array<mixed> $layout
     * @return array{items: list<array{i: string, x: int, y: int, w: int, h: int}>, hidden: list<string>}
     */
    public static function sanitize(array $layout): array {
        $items = [];
        $seen  = [];
        foreach (is_array($layout['items'] ?? null) ? $layout['items'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = $item['i'] ?? null;
            if (!is_string($id) || !in_array($id, self::WIDGETS, true) || isset($seen[$id])) {
                continue;
            }
            $x = self::intIn($item['x'] ?? null, 0, self::COLUMNS - 1);
            $y = self::intIn($item['y'] ?? null, 0, self::MAX_ROW);
            $w = self::intIn($item['w'] ?? null, 1, self::COLUMNS);
            $h = self::intIn($item['h'] ?? null, 1, self::MAX_HEIGHT);
            if ($x === null || $y === null || $w === null || $h === null || $x + $w > self::COLUMNS) {
                continue;
            }
            $seen[$id] = true;
            $items[] = ['i' => $id, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        }

        $hidden = [];
        foreach (is_array($layout['hidden'] ?? null) ? $layout['hidden'] : [] as $id) {
            if (is_string($id) && in_array($id, self::WIDGETS, true) && !in_array($id, $hidden, true)) {
                $hidden[] = $id;
            }
        }

        return ['items' => $items, 'hidden' => $hidden];
    }

    /** An integer (or integer string) inside [min, max], else null. */
    private static function intIn(mixed $value, int $min, int $max): ?int {
        if (is_int($value)) {
            $n = $value;
        } elseif (is_string($value) && preg_match('/^-?\d{1,4}$/', $value) === 1) {
            $n = (int)$value;
        } else {
            return null;
        }
        return $n >= $min && $n <= $max ? $n : null;
    }
}
