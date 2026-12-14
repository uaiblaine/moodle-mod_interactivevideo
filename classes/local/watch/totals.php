<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_interactivevideo\local\watch;

/**
 * Daily totals of the viewing sessions of a Bunny Stream library, for the central statistics panel.
 *
 * No user, course module or course in the answer: one entry per video and UTC day. The panel's nightly task calls it
 * for closed days only and copies the answer; it never reads the tables.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class totals {
    /**
     * The totals per video and UTC day of the sessions opened from $fromday up to the day before $today.
     *
     * @param string $libraryid The library.
     * @param int $fromday First day, as YYYYMMDD (UTC), included.
     * @param int $today The current day, as YYYYMMDD (UTC): it and later days are not closed and are left out.
     * @return array List of guid, day (YYYYMMDD), loads (sessions opened), played (sessions credited at least a
     *     second), seconds (credited) and dropped (claimed beyond the cap), ordered by day and guid.
     */
    public static function by_video_day(string $libraryid, int $fromday, int $today): array {
        global $DB;
        $from = self::day_start($fromday);
        $to = self::day_start($today);
        if ($from === null || $to === null || $from >= $to || $libraryid === '') {
            return [];
        }
        $daysql = 'FLOOR(timestart / ' . DAYSECS . ')';
        $rows = $DB->get_recordset_sql(
            "SELECT guid, $daysql AS daynumber, COUNT(1) AS loads,
                    SUM(CASE WHEN credited >= 1 THEN 1 ELSE 0 END) AS played,
                    SUM(credited) AS seconds, SUM(dropped) AS dropped
               FROM {" . recorder::SESSIONS . "}
              WHERE libraryid = :libraryid AND timestart >= :fromtime AND timestart < :totime
           GROUP BY guid, $daysql
           ORDER BY $daysql, guid",
            ['libraryid' => $libraryid, 'fromtime' => $from, 'totime' => $to]
        );
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'guid' => (string) $row->guid,
                'day' => (int) gmdate('Ymd', (int) $row->daynumber * DAYSECS),
                'loads' => (int) $row->loads,
                'played' => (int) $row->played,
                'seconds' => (int) round((float) $row->seconds),
                'dropped' => (int) round((float) $row->dropped),
            ];
        }
        $rows->close();
        return $list;
    }

    /**
     * The Unix time a UTC day starts at.
     *
     * @param int $day YYYYMMDD.
     * @return int|null Null when it is no date.
     */
    private static function day_start(int $day): ?int {
        $date = \DateTimeImmutable::createFromFormat('!Ymd', (string) $day, new \DateTimeZone('UTC'));
        return $date && (int) $date->format('Ymd') === $day ? $date->getTimestamp() : null;
    }
}
