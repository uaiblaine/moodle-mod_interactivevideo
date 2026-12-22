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

namespace mod_interactivevideo;

/**
 * The player of a video is chosen in one place, player/loader. Everything that plays a video by its type asks it.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class player_loader_sites_test extends \basic_testcase {
    /**
     * No other module builds the name of a player module, in the sources or in the built files.
     */
    public function test_only_the_loader_builds_the_name_of_a_player_module(): void {
        $root = dirname(__DIR__);
        $directories = array_merge(
            [$root . '/amd'],
            glob($root . '/plugins/*/amd')
        );
        $built = [];
        $checked = 0;
        foreach ($directories as $directory) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->getExtension() !== 'js') {
                    continue;
                }
                $checked++;
                $code = file_get_contents($file->getPathname());
                // The start of a player's name in a string that does not go on to name one player.
                if (preg_match('~["\'\x60]mod_interactivevideo/player/(?![A-Za-z0-9_-]+["\'\x60])~', $code)) {
                    $built[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($built);
        $this->assertSame(['amd/build/player/loader.min.js', 'amd/src/player/loader.js'], $built);
        $this->assertGreaterThan(60, $checked);
    }

    /**
     * The modules that play a video by its type ask the loader, in the sources and in the built files.
     */
    public function test_the_modules_that_play_a_video_ask_the_loader(): void {
        foreach (['editannotation', 'fb_util', 'fbmain', 'mod_form', 'viewannotation'] as $module) {
            $source = file_get_contents(dirname(__DIR__) . "/amd/src/{$module}.js");
            $this->assertStringContainsString('PlayerLoader.load(', $source, $module);
            $build = file_get_contents(dirname(__DIR__) . "/amd/build/{$module}.min.js");
            $this->assertStringContainsString('mod_interactivevideo/player/loader', $build, $module);
        }
    }
}
