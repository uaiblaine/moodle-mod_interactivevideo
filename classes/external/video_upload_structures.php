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

namespace mod_interactivevideo\external;

use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\rule_display;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\verdict;
use mod_interactivevideo\task\cleanup_uploads;

/**
 * The return structures the video upload services share, each beside the builder that fills it.
 *
 * A structure and its builder change together: the returns are an allowlist, and a key a builder adds
 * without its structure is dropped by core, a required one the builder does not fill fails the call.
 * Not a web service itself.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class video_upload_structures {
    /**
     * The fields of a verdict, as check_video returns it and upload_status nests it.
     *
     * @return array Name => external_value or structure.
     */
    public static function verdict_fields(): array {
        return [
            'outcome' => new external_value(PARAM_ALPHA, 'pass, warn, block or reject'),
            'reason' => new external_value(
                PARAM_ALPHA,
                'For a reject: toolarge or unreadable; unchecked for a pass the server cannot measure; empty otherwise'
            ),
            'rules' => new external_multiple_structure(new external_single_structure([
                'rule' => new external_value(PARAM_ALPHA, 'The rule'),
                'name' => new external_value(PARAM_TEXT, 'Its name, in the user\'s language'),
                'mode' => new external_value(PARAM_ALPHA, 'off, informative or required'),
                'passed' => new external_value(PARAM_BOOL, 'Whether the video passes it'),
                'actual' => new external_value(PARAM_TEXT, 'The value read from the video'),
                'expected' => new external_value(PARAM_TEXT, 'The limit or the accepted values of the compared format'),
            ]), 'One result per rule, every rule listed, off ones included'),
            'rowindex' => new external_value(PARAM_INT, 'The accepted format compared with, -1 for none'),
            'rowname' => new external_value(PARAM_TEXT, 'Its name'),
            'estimatedbytes' => new external_value(PARAM_INT, 'The size at that format\'s bitrate ceiling, in bytes'),
            'size' => new external_value(PARAM_INT, 'The size of the video, in bytes'),
            'maxbytes' => new external_value(PARAM_INT, 'The size cap, in bytes'),
            'rulesrevision' => new external_value(PARAM_INT, 'The revision of the rules the verdict was computed under'),
            'canbypass' => new external_value(PARAM_BOOL, 'Whether the caller may go on past a block, with the acknowledgement'),
            'acktext' => new external_value(
                PARAM_TEXT,
                'The acknowledgement text when the caller may go on only after acknowledging; empty otherwise'
            ),
        ];
    }

    /**
     * Fill {@see self::verdict_fields()}. The values of each rule are display text in the current language
     * ({@see rule_display}); the verdict keeps its stored tokens.
     *
     * @param verdict $verdict The verdict.
     * @param \context $context Where names are formatted.
     * @param bool $canbypass Whether the caller holds mod/interactivevideo:bypassvideorules there.
     * @param string $acktext The acknowledgement text to show, unformatted; empty when none is asked.
     * @return array
     */
    public static function verdict_values(verdict $verdict, \context $context, bool $canbypass, string $acktext): array {
        return [
            'outcome' => $verdict->outcome,
            'reason' => $verdict->reason,
            'rules' => array_map(fn(array $result): array => [
                'rule' => $result['rule'],
                'name' => rule_set::rule_label($result['rule']),
                'mode' => $result['mode'],
                'passed' => $result['passed'],
                'actual' => $result['actual'],
                'expected' => $result['expected'],
            ], rule_display::results($verdict->rules)),
            'rowindex' => $verdict->rowindex,
            'rowname' => format_string($verdict->rowname, true, ['context' => $context, 'escape' => false]),
            'estimatedbytes' => $verdict->estimatedbytes,
            'size' => $verdict->size,
            'maxbytes' => $verdict->maxbytes,
            'rulesrevision' => $verdict->rulesrevision,
            'canbypass' => $canbypass,
            'acktext' => format_string($acktext, true, ['context' => $context, 'escape' => false]),
        ];
    }

    /**
     * The fields of an upload session, as every upload service returns it. Never the lease token.
     *
     * @return array Name => external_value.
     */
    public static function session_fields(): array {
        return [
            'uploadid' => new external_value(PARAM_INT, 'The upload session'),
            'state' => new external_value(
                PARAM_ALPHA,
                'created, uploading, received, processing, ready, rejected, discarded or expired'
            ),
            'filename' => new external_value(PARAM_FILE, 'The file name'),
            'filesize' => new external_value(PARAM_INT, 'The size of the file, in bytes'),
            'receivedbytes' => new external_value(PARAM_INT, 'How many bytes from its start are on the server'),
            'leaseheld' => new external_value(PARAM_BOOL, 'Whether another writer holds a lease that has not expired'),
            'leaserenewed' => new external_value(PARAM_INT, 'When the lease was last granted or renewed; 0 for never'),
            'leaseexpires' => new external_value(PARAM_INT, 'When the lease expires; 0 for none'),
            'errorcode' => new external_value(
                PARAM_ALPHA,
                'Why it was rejected: toolarge, unreadable or blocked; empty otherwise'
            ),
            'needsack' => new external_value(PARAM_BOOL, 'Whether the ready video waits for the uploader\'s acknowledgement'),
            'timecreated' => new external_value(PARAM_INT, 'When the upload started'),
            'timemodified' => new external_value(PARAM_INT, 'The last activity, a chunk included'),
            'expires' => new external_value(PARAM_INT, 'When it is discarded if it stays idle; 0 once it is no longer active'),
        ];
    }

    /**
     * Fill {@see self::session_fields()}.
     *
     * @param \stdClass $row The session.
     * @param string $lease The caller's lease token, when it sent one: the lease is then not "another writer's".
     * @return array
     */
    public static function session_values(\stdClass $row, string $lease = ''): array {
        $yours = $lease !== '' && (string) $row->leasetoken !== '' && hash_equals((string) $row->leasetoken, $lease);
        return [
            'uploadid' => (int) $row->id,
            'state' => (string) $row->state,
            'filename' => (string) $row->filename,
            'filesize' => (int) $row->filesize,
            'receivedbytes' => (int) $row->receivedbytes,
            'leaseheld' => !$yours && upload_session::lease_is_live($row),
            'leaserenewed' => upload_session::lease_renewed($row),
            'leaseexpires' => (int) $row->leaseexpires,
            'errorcode' => (string) $row->errorcode,
            'needsack' => (bool) $row->needsack,
            'timecreated' => (int) $row->timecreated,
            'timemodified' => (int) $row->timemodified,
            'expires' => upload_session::expires($row),
        ];
    }

    /**
     * The fields of the draft a ready session stored its video in, for the activity form.
     *
     * @return array Name => external_value.
     */
    public static function draft_fields(): array {
        return [
            'draftitemid' => new external_value(
                PARAM_INT,
                'The draft item id holding the ready video, for the form\'s video field; 0 when not ready or gone'
            ),
            'draftfileurl' => new external_value(
                PARAM_URL,
                'The draft file URL of the ready video, for the preview; empty when not ready or gone'
            ),
            'draftexpires' => new external_value(
                PARAM_INT,
                'When core purges the draft if no activity has used it; 0 when not ready or gone'
            ),
            'videoduration' => new external_value(
                PARAM_FLOAT,
                'The ready video\'s duration in seconds, as the server measured it; 0 when unknown'
            ),
            'videowidth' => new external_value(PARAM_INT, 'The ready video\'s width as it plays; 0 when unknown'),
            'videoheight' => new external_value(PARAM_INT, 'The ready video\'s height as it plays; 0 when unknown'),
        ];
    }

    /**
     * Fill {@see self::draft_fields()} from the draft area itself, so a draft core has purged reads as gone.
     *
     * @param \stdClass $row The session.
     * @return array
     */
    public static function draft_values(\stdClass $row): array {
        $none = [
            'draftitemid' => 0,
            'draftfileurl' => '',
            'draftexpires' => 0,
            'videoduration' => 0.0,
            'videowidth' => 0,
            'videoheight' => 0,
        ];
        if ($row->state !== upload_session::STATE_READY || (int) $row->draftitemid <= 0) {
            return $none;
        }
        $usercontext = \context_user::instance((int) $row->userid);
        $files = get_file_storage()->get_area_files(
            $usercontext->id,
            'user',
            'draft',
            (int) $row->draftitemid,
            'id',
            false
        );
        $file = reset($files);
        if (!$file) {
            return $none;
        }
        // Core purges a draft area by its root directory's creation time ({@see \file_storage::cron()}).
        $root = get_file_storage()->get_file($usercontext->id, 'user', 'draft', (int) $row->draftitemid, '/', '.');
        $created = $root ? (int) $root->get_timecreated() : (int) $file->get_timecreated();
        return [
            'draftitemid' => (int) $row->draftitemid,
            'draftfileurl' => \moodle_url::make_draftfile_url(
                (int) $row->draftitemid,
                $file->get_filepath(),
                $file->get_filename()
            )->out(false),
            'draftexpires' => $created + cleanup_uploads::DRAFT_DAYS * DAYSECS,
        ] + self::shape_values((string) $row->contenthash);
    }

    /**
     * The duration and the display size of a ready video, from the server's measurement of its bytes.
     *
     * The banner shows them so two uploads of one name (a video converted twice has new bytes each time) can be told
     * apart. The display size is already the upright one ({@see \mod_interactivevideo\local\video\measurement::$displaywidth}).
     *
     * @param string $contenthash The session's content hash.
     * @return array videoduration, videowidth and videoheight; zeros when nothing was measured.
     */
    private static function shape_values(string $contenthash): array {
        $measurement = $contenthash === '' ? null : probe_store::measurement($contenthash);
        if (!$measurement) {
            return ['videoduration' => 0.0, 'videowidth' => 0, 'videoheight' => 0];
        }
        return [
            'videoduration' => round(max(0.0, $measurement->duration), 1),
            'videowidth' => $measurement->displaywidth,
            'videoheight' => $measurement->displayheight,
        ];
    }

    /**
     * The fields a writer needs: its token, where to send chunks, how large they may be.
     *
     * @return array Name => external_value.
     */
    public static function writer_fields(): array {
        return [
            'lease' => new external_value(PARAM_ALPHANUM, 'The lease token granted to the caller; empty when none was'),
            'chunkurl' => new external_value(PARAM_URL, 'The URL chunks are posted to'),
            'maxchunkbytes' => new external_value(PARAM_INT, 'The largest chunk accepted, in bytes'),
        ];
    }

    /**
     * Fill {@see self::writer_fields()}.
     *
     * @param \stdClass $row The session.
     * @param bool $granted Whether the caller was just granted the lease; only then is the token returned.
     * @return array
     */
    public static function writer_values(\stdClass $row, bool $granted): array {
        return [
            'lease' => $granted ? (string) $row->leasetoken : '',
            'chunkurl' => upload_session::chunk_url((int) $row->id),
            'maxchunkbytes' => upload_session::max_chunk_bytes(),
        ];
    }
}
