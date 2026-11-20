<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo\local;

/**
 * Accent-insensitive LIKE for the report table search and its text filters.
 *
 * On PostgreSQL the `unaccent` extension is used when it is installed; it is created only by
 * {@see self::ensure_unaccent()}, from db/install.php and db/upgrade.php, never on a request path.
 * MariaDB and MySQL rely on the column collation through core's sql_like().
 *
 * The PostgreSQL unaccent() approach (which core otherwise reports as unsupported) follows the
 * technique of the local_aise plugin, "Accent Insensitive Search Enabler", copyright 2023 Austrian
 * Federal Ministry of Education, released under the GNU GPL v3 or later:
 * https://github.com/Bildungsportal/moodle-local_aise
 * It is the same copy that local_ivanalytics uses for its learner search, so the two searches match alike.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_sql {
    /**
     * Whether the PostgreSQL `unaccent` extension is installed and usable right now.
     *
     * Read-only (one pg_extension lookup), so it is safe on a request path. Remembered for the request
     * only, in a request cache: a report page builds dozens of fragments, and on PostgreSQL
     * advanced_testcase rolls back each test's transaction, CREATE EXTENSION included, which a flag
     * outliving the request would not see. The test reset drops request caches.
     *
     * @return bool True when unaccent() can be used in SQL (PostgreSQL only).
     */
    public static function has_unaccent(): bool {
        global $DB;

        if ($DB->get_dbfamily() !== 'postgres') {
            return false;
        }

        $cache = self::request_cache();
        $known = $cache->get('hasunaccent');
        if ($known === false) {
            $known = $DB->record_exists_sql("SELECT 1 FROM pg_extension WHERE extname = 'unaccent'") ? 'yes' : 'no';
            $cache->set('hasunaccent', $known);
        }
        return $known === 'yes';
    }

    /**
     * The request cache that remembers the extension lookup.
     *
     * @return \core_cache\cache A request cache, or the disabled one while caches are off, during install.
     */
    private static function request_cache(): \core_cache\cache {
        return \cache::make_from_params(\cache_store::MODE_REQUEST, 'mod_interactivevideo', 'search_sql', [], [
            'simplekeys' => true,
            'simpledata' => true,
        ]);
    }

    /**
     * Provision the PostgreSQL `unaccent` extension, creating it when it is missing.
     *
     * DDL, so call it from install and upgrade only. A least-privilege database account cannot
     * create extensions, so failure is swallowed: the search stays accent-sensitive, which
     * {@see self::sql_like_ai()} learns from {@see self::has_unaccent()}.
     *
     * @return bool True when unaccent() can be used in SQL afterwards (PostgreSQL only).
     */
    public static function ensure_unaccent(): bool {
        global $DB;

        if (self::has_unaccent()) {
            return true;
        }
        if ($DB->get_dbfamily() !== 'postgres') {
            return false;
        }
        try {
            $DB->execute('CREATE EXTENSION IF NOT EXISTS unaccent');
            self::request_cache()->delete('hasunaccent');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * A case- and accent-insensitive LIKE fragment for PostgreSQL and MariaDB/MySQL.
     *
     * Without the extension, PostgreSQL stays accent-sensitive. The caller builds the bound value
     * with sql_like_escape() and its own wildcards.
     *
     * @param string $fieldname The column or SQL expression to match.
     * @param string $param The bound parameter placeholder (e.g. ':q1').
     * @return string The SQL LIKE fragment.
     */
    public static function sql_like_ai(string $fieldname, string $param): string {
        global $DB;

        if (self::has_unaccent()) {
            return "unaccent($fieldname) ILIKE unaccent($param) ESCAPE '\\'";
        }

        return $DB->sql_like($fieldname, $param, false, false);
    }
}
