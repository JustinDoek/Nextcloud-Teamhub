<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\Db\ShiftAvailabilityMapper;

/**
 * When somebody is available to be rostered (v4.13.71, DESIGN §2.237; read
 * from My week since v4.22.59, §2.338).
 *
 * Somebody who saved their week is available for a shift that fits inside
 * their working hours, or inside the other times they gave for shifts: a
 * person can be at the office on a morning they cannot take a shift, and
 * anybody who works nights is the reverse.
 *
 * Somebody who has not is judged as before, by the half-days they once said
 * no to in `teamhub_shift_avail`. **An absent row means available**, so
 * somebody who never opens the screen stays rosterable.
 *
 * ## It is advice, not a lock
 *
 * A team admin **sees** who is unavailable and is not stopped from rostering
 * them anyway: somebody who says they cannot do Saturdays may still agree to
 * one, and a rota that refuses the conversation is a rota people work around.
 * Booked time off is different and still refuses, because that is a fact about
 * the day rather than a standing preference (`RosterService::absenceBlocking`).
 */
class ShiftAvailabilityService {

    /** A lunch break between two working times does not make a shift impossible. */
    private const BREAK_MINUTES = 60;

    public function __construct(
        private ShiftAvailabilityMapper $mapper,
        private PersonalWeekService     $weeks,
    ) {}

    /**
     * Of these people, who is not available for this shift.
     *
     * @param list<string> $userIds
     * @param string $shiftDate the date the shift starts on
     * @param int $start  minutes from that day's midnight
     * @param int $length minutes, over midnight where it applies
     * @param list<array{0: string, 1: int}> $halves the half-days the shift occupies
     * @return array<string, true>
     */
    public function unavailableFor(array $userIds, string $shiftDate, int $start, int $length, array $halves): array {
        $out   = [];
        $weeks = $this->weeks->shiftWeeks($userIds);
        foreach ($weeks as $uid => $blocks) {
            if (!WeekHours::covers($blocks, self::dayOfWeek($shiftDate), $start, $length, self::BREAK_MINUTES)) {
                $out[$uid] = true;
            }
        }

        $rest = array_values(array_filter($userIds, static fn (string $uid): bool => !isset($weeks[$uid])));
        foreach ($halves as [$date, $half]) {
            // `+`, not array_merge(): a numeric uid is an integer key.
            $out += $this->mapper->findUnavailable($rest, self::dayOfWeek($date), $half);
        }
        return $out;
    }

    /** 0 is Monday. */
    private static function dayOfWeek(string $date): int {
        return (int)(new \DateTimeImmutable($date . ' 12:00:00'))->format('N') - 1;
    }
}
