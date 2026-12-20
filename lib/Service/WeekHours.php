<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

/**
 * The arithmetic of a week of blocks (v4.22.59, DESIGN §2.338). Pure.
 *
 * A block is `['day' => 0..6 (0 is Monday), 'start' => minutes, 'end' =>
 * minutes]`, on the person's own clock. `end` may pass 1440 for a shift that
 * ends the next day.
 */
final class WeekHours {

    private const DAY  = 1440;
    private const WEEK = 7 * self::DAY;
    private const NOON = 720;

    /** Less than this in a half-day is the tail of the other half. */
    private const HALF_DAY_MINIMUM = 60;

    /** 23:59 is the latest end a time field can say, and means midnight. */
    private const LAST_MINUTE = self::DAY - 1;

    /**
     * The fourteen half-days a week of work comes down to, for every reader
     * that plans in mornings and afternoons: the workplace of the block that
     * covers most of the half. A day with any work fills at least one half.
     *
     * @param list<array{day: int, start: int, end: int, typeId: ?int, roomId: ?int}> $blocks
     * @return list<array{day_of_week: int, half_day: int, presence_type_id: ?int, location_room_id: ?int}>
     */
    public static function halfDays(array $blocks): array {
        $cells = [];
        for ($day = 0; $day <= 6; $day++) {
            $total = [0, 0];
            $most  = [0, 0];
            $main  = [null, null];
            foreach ($blocks as $block) {
                if ($block['day'] !== $day) {
                    continue;
                }
                foreach ([[0, self::NOON], [self::NOON, self::DAY]] as $half => [$from, $to]) {
                    $minutes = max(0, min($block['end'], $to) - max($block['start'], $from));
                    $total[$half] += $minutes;
                    if ($minutes > $most[$half]) {
                        $most[$half] = $minutes;
                        $main[$half] = $block;
                    }
                }
            }
            $short = max($total) < self::HALF_DAY_MINIMUM;
            foreach ([0, 1] as $half) {
                $works = $short
                    ? $total[$half] > 0 && $half === ($total[1] > $total[0] ? 1 : 0)
                    : $total[$half] >= self::HALF_DAY_MINIMUM;
                $cells[] = [
                    'day_of_week'      => $day,
                    'half_day'         => $half,
                    'presence_type_id' => $works ? $main[$half]['typeId'] : null,
                    'location_room_id' => $works ? $main[$half]['roomId'] : null,
                ];
            }
        }
        return $cells;
    }

    /**
     * Does a stretch of time fall entirely inside the blocks? Blocks that
     * touch count as one, over midnight and from Sunday into Monday too.
     *
     * @param list<array{day: int, start: int, end: int}> $blocks
     * @param int $bridge a pause between two blocks of at most this many
     *                    minutes does not count as a gap
     */
    public static function covers(array $blocks, int $day, int $start, int $length, int $bridge = 0): bool {
        $spans = [];
        foreach ($blocks as $block) {
            $end = $block['end'] === self::LAST_MINUTE ? self::DAY : $block['end'];
            foreach ([-self::WEEK, 0, self::WEEK] as $week) {
                $base    = $week + $block['day'] * self::DAY;
                $spans[] = [$base + $block['start'], $base + $end];
            }
        }
        sort($spans);

        $from = $day * self::DAY + $start;
        $run  = null;
        foreach ($spans as $span) {
            if ($run === null || $span[0] > $run[1] + $bridge) {
                $run = $span;
            } else {
                $run[1] = max($run[1], $span[1]);
            }
            if ($run[0] <= $from && $from + $length <= $run[1]) {
                return true;
            }
        }
        return false;
    }
}
