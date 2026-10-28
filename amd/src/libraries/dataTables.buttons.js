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

/**
 * Loads the DataTables Buttons extension from dataTables.buttons-lazy, under the name every importer already uses.
 *
 * Core leaves a module whose name contains -lazy out of the first.js bundle that every page
 * downloads ({@see core_requirejs::find_all_amd_modules()}), and core/chartjs does the same for
 * Chart.js. The library is fetched on its own the first time a page requires this module.
 *
 * @module     mod_interactivevideo/libraries/dataTables.buttons
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['mod_interactivevideo/libraries/dataTables.buttons-lazy'], function(library) {
    return library;
});
