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

namespace mod_interactivevideo\local\video;

/**
 * A chunk the server will not write, with the HTTP status and the short code the chunk route answers.
 *
 * The browser's retry logic reads the status: 400 a malformed request, range or length, 403 a guest, a bad
 * sesskey, a course the user cannot enter or a missing capability, 404 no such session (or one that belongs
 * to another user), 409 the lease or the state, 413 a chunk larger than allowed, 422 a hash that does not
 * match, 500 a write that failed, 503 the session's lock is busy. The code tells cases of one status apart, and
 * the details carry what the browser needs to go on (the received bytes after a bad range, the last renewal of
 * another holder's lease).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chunk_refused extends \RuntimeException {
    /** @var int The HTTP status. */
    public readonly int $status;

    /** @var string A short machine-readable code. */
    public readonly string $errorcode;

    /** @var array Extra values for the answer, scalar only. */
    public readonly array $details;

    /**
     * Refuse a chunk.
     *
     * @param int $status The HTTP status.
     * @param string $errorcode A short code.
     * @param array $details Extra values for the answer.
     */
    public function __construct(int $status, string $errorcode, array $details = []) {
        parent::__construct($errorcode, $status);
        $this->status = $status;
        $this->errorcode = $errorcode;
        $this->details = $details;
    }

    /**
     * The JSON body of the answer.
     *
     * @return array
     */
    public function to_array(): array {
        return ['error' => $this->errorcode] + $this->details;
    }
}
