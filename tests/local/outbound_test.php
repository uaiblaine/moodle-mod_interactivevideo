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

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Every request the plugin sends verifies the server, and none is sent while the session is locked.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(outbound::class)]
final class outbound_test extends \advanced_testcase {
    /**
     * The plugin's own PHP files, tests left out, comments removed.
     *
     * @return string[] Relative path => code.
     */
    private function sources(): array {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $sources = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('~(^|/)(tests|lang|node_modules|vendor)/~', $path)) {
                continue;
            }
            $code = '';
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token[1]) : $token;
            }
            $sources[$path] = $code;
        }
        return $sources;
    }

    /**
     * Verification is on whatever the caller's own options say.
     */
    public function test_the_options_verify_the_server(): void {
        $options = outbound::options(['CURLOPT_TIMEOUT' => 5, 'CURLOPT_SSL_VERIFYPEER' => 0]);
        $this->assertSame(true, $options['CURLOPT_SSL_VERIFYPEER']);
        $this->assertSame(2, $options['CURLOPT_SSL_VERIFYHOST']);
        $this->assertSame(5, $options['CURLOPT_TIMEOUT'], 'control');
    }

    /**
     * Every call of a \curl object takes its options from the shared function.
     */
    public function test_every_request_uses_them(): void {
        $builders = [];
        foreach ($this->sources() as $path => $code) {
            if (!preg_match('~\bnew\s+\\\\?curl\b~', $code)) {
                continue;
            }
            $builders[] = $path;
            preg_match_all('~\$curl->(?:get|post|put|patch|delete|head|request|setopt|download_one)\(~', $code, $calls);
            $this->assertNotEmpty($calls[0], "$path: a request this scan does not recognise");
            // The catalogue sets its options before a plain get(); the VdoCipher service holds them in a variable.
            preg_match_all('~\$curl->\w+\((?:(?!\$curl->)[^;])*?(?:outbound::options\(|\$curloptions)~s', $code, $verified);
            $expected = $path === 'classes/local/plugins_catalog.php' ? count($calls[0]) - 1 : count($calls[0]);
            $this->assertCount($expected, $verified[0], "$path sends a request without outbound::options()");
            // Nothing else fills that variable.
            $other = '~\$curloptions\s*=(?!\s*\\\\mod_interactivevideo\\\\local\\\\outbound::)~';
            $this->assertSame(0, preg_match($other, $code), $path);
        }
        sort($builders);
        $this->assertSame([
            'ajax.php',
            'classes/local/plugins_catalog.php',
            'classes/local/registration_client.php',
            'classes/local/remote_fetcher.php',
            'lib.php',
        ], $builders, 'a new sender: make it use outbound::options() and add it here');
        foreach ($this->sources() as $path => $code) {
            $this->assertSame(0, preg_match('~\bcurl_(init|exec|setopt)\(~', $code), "$path opens a connection of its own");
        }
    }

    /**
     * Every script that asks a provider while the user waits releases the session first.
     */
    public function test_every_script_that_fetches_releases_the_session(): void {
        $found = [];
        foreach ($this->sources() as $path => $code) {
            if (!preg_match('~require(_once)?\b[^;]*config\.php~', $code)) {
                continue;
            }
            $fetch = preg_match('~remote_fetcher::|metadata_lookup::|new\s+\\\\?curl\b~', $code, $match, PREG_OFFSET_CAPTURE);
            if ($fetch) {
                $found[] = $path;
                $close = strpos($code, 'session\\manager::write_close()');
                $this->assertNotFalse($close, $path);
                $this->assertLessThan($match[0][1], $close, $path);
            }
        }
        sort($found);
        $this->assertSame(['ajax.php', 'plugins/iframe/ajax.php'], $found, 'control: the scan reads both scripts');
    }

    /**
     * Every web service that asks another server while the user waits releases the session first: readonlysession does it
     * only where the site set enable_read_only_sessions. The caption service asks through its source, and
     * session_release_test holds it.
     */
    public function test_every_service_that_fetches_releases_the_session(): void {
        $senders = '~remote_fetcher::|metadata_lookup::|registration_client::|contenttype_activation::|new\s+\\\\?curl\b'
            . '|download_file_content\(|get_from_url\(|plugins_catalog::(?!TARGET_)~';
        $found = [];
        foreach ($this->sources() as $path => $code) {
            if (!preg_match('~(^|/)classes/external/~', $path) || !preg_match($senders, $code, $match, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $found[] = $path;
            $close = strpos($code, 'session\\manager::write_close()');
            $this->assertNotFalse($close, $path);
            $this->assertLessThan($match[0][1], $close, $path);
        }
        $this->assertSame(['classes/external/get_plugins_catalog.php'], $found, 'control: the scan reads the catalog');
    }
}
