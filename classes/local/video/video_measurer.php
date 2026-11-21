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
 * Measures activity videos that have no measurement yet (docs/video-upload-pipeline.md, 3.5): videos uploaded
 * before the upload pipeline existed, and videos that arrived through backup and restore, course copy or import.
 *
 * A batch takes the content hashes of files in the mod_interactivevideo video area that have no
 * interactivevideo_videoprobe row, or only an error row older than the given time, oldest file first, one file
 * per hash. Each file is made local through the file system ({@see \file_system::get_local_path_from_storedfile()}
 * with fetching on: with tool_objectfs that copies an object from the bucket back to the local pool, which
 * objectfs removes again later) and measured by ffprobe on that pool path, which the file system derives from
 * the content hash, never from a name a user chose. The size judged is the pool file's own.
 *
 * A file larger than the size cap is recorded as a reject on its pool size alone, never fetched nor read. A batch is
 * bounded by files ({@see self::BATCH}) and by the bytes it fetches ({@see self::BATCH_BYTES}, at least one file),
 * and stops the sequence, without fetching, when the file system holding the pool has less free space than the next
 * file plus {@see self::MIN_FREE_BYTES}.
 *
 * A file whose content cannot be made readable, which throws while being fetched, or on which ffprobe runs out of
 * time, gets an error row, tried again after {@see self::RETRY_AFTER}, and the batch goes on. A file ffprobe cannot
 * read is a measurement like any other: a reject for an unreadable video, as the finalisation records it. A missing
 * binary stops the batch before any file is touched.
 *
 * A measurer given an extractor of embedded captions also extracts them from each file it measured, while the file is
 * local; a failure there is let go, since the view queues the extraction of a video without a manifest.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class video_measurer {
    /** @var int Files measured per batch: each may be fetched whole from an object store first. */
    const BATCH = 20;

    /** @var int Bytes a batch fetches at most, past its first file: each fetched file may be copied to local disk. */
    const BATCH_BYTES = 2147483648;

    /** @var int Free space to leave on the pool's file system beyond the file about to be fetched, in bytes. */
    const MIN_FREE_BYTES = 5368709120;

    /** @var int How long an error row waits before a scheduled batch tries its file again, in seconds. */
    const RETRY_AFTER = DAYSECS;

    /** @var ffprobe The measurer. */
    protected ffprobe $probe;

    /** @var int The byte bound of a batch. */
    protected int $batchbytes;

    /** @var embedded_captions|null The extractor of embedded captions, or null to extract none. */
    protected ?embedded_captions $captions;

    /**
     * A measurer of activity videos.
     *
     * @param ffprobe $probe The ffprobe runner; the tasks pass the one the site configures.
     * @param int $batchbytes The bytes a batch fetches at most past its first file.
     * @param embedded_captions|null $captions The extractor of embedded captions; null to extract none.
     */
    public function __construct(ffprobe $probe, int $batchbytes = self::BATCH_BYTES, ?embedded_captions $captions = null) {
        $this->probe = $probe;
        $this->batchbytes = $batchbytes;
        $this->captions = $captions;
    }

    /**
     * The SQL that selects what a batch may measure.
     *
     * @param int $retrybefore Error rows last written before this time are tried again.
     * @return array The FROM and WHERE clause after SELECT, and its parameters.
     */
    protected static function candidates_sql(int $retrybefore): array {
        $sql = "FROM {files} f
           LEFT JOIN {" . probe_store::TABLE . "} p ON p.contenthash = f.contenthash
               WHERE f.component = :component AND f.filearea = :filearea AND f.filename <> :dot AND f.filesize > 0
                 AND (p.id IS NULL OR (p.outcome = :error AND p.timemodified < :retrybefore))";
        return [$sql, [
            'component' => 'mod_interactivevideo',
            'filearea' => 'video',
            'dot' => '.',
            'error' => probe_store::OUTCOME_ERROR,
            'retrybefore' => $retrybefore,
        ]];
    }

    /**
     * How many distinct videos a batch could measure now.
     *
     * @param int $retrybefore Error rows last written before this time count as not measured.
     * @return int
     */
    public static function count_unmeasured(int $retrybefore): int {
        global $DB;
        [$sql, $params] = self::candidates_sql($retrybefore);
        return $DB->count_records_sql("SELECT COUNT(DISTINCT f.contenthash) $sql", $params);
    }

    /**
     * Measure one batch.
     *
     * @param int $retrybefore Error rows last written before this time are tried again; a later error row is left.
     * @param int $limit Files to measure at most.
     * @return array Counts: measured, unreadable (a reject recorded), toolarge (a reject on size alone), failed (an
     *     error row recorded, a timeout included); more (bool: whether more may be left for another batch); and lowdisk
     *     (bool: the batch stopped for lack of free space, and the sequence must stop with it).
     * @throws \moodle_exception ffprobemissing when the binary is not there: nothing was touched.
     */
    public function measure_batch(int $retrybefore, int $limit = self::BATCH): array {
        global $DB;
        if (!$this->probe->is_available()) {
            throw new \moodle_exception('ffprobemissing', 'mod_interactivevideo', '', upload_settings::ffprobe_path());
        }
        [$sql, $params] = self::candidates_sql($retrybefore);
        $candidates = $DB->get_records_sql(
            "SELECT f.contenthash, MIN(f.id) AS fileid, MAX(f.filesize) AS filesize $sql
           GROUP BY f.contenthash ORDER BY MIN(f.id)",
            $params,
            0,
            $limit
        );
        $counts = [
            'measured' => 0,
            'unreadable' => 0,
            'toolarge' => 0,
            'failed' => 0,
            'more' => count($candidates) >= $limit,
            'lowdisk' => false,
        ];
        $fs = get_file_storage();
        // From the database, as reevaluation reads them: this runs in cron, whose config cache can be stale.
        $rules = rule_set::load(true);
        $maxbytes = reevaluation::effective_max_bytes();
        $fetched = 0;
        $started = false;
        foreach ($candidates as $candidate) {
            $hash = (string) $candidate->contenthash;
            $size = (int) $candidate->filesize;
            if ($size > $maxbytes) {
                probe_store::record_too_large($hash, $size, $rules, $maxbytes);
                $counts['toolarge']++;
                continue;
            }
            if ($started && $fetched + $size > $this->batchbytes) {
                $counts['more'] = true;
                break;
            }
            $free = $this->free_bytes();
            if ($free !== null && $free < $size + self::MIN_FREE_BYTES) {
                $counts['lowdisk'] = true;
                $counts['more'] = false;
                break;
            }
            $started = true;
            $fetched += $size;
            $file = $fs->get_file_by_id((int) $candidate->fileid);
            $path = $file ? $this->local_path($file) : null;
            if ($path === null) {
                probe_store::record_error($hash);
                $counts['failed']++;
                continue;
            }
            $size = (int) $file->get_filesize();
            try {
                $measured = measurement::from_array(array_merge($this->probe->probe($path)->to_array(), ['size' => $size]));
                $counts['measured']++;
                $this->extract_captions($hash, $path);
            } catch (\moodle_exception $e) {
                if ($e->errorcode === 'ffprobemissing') {
                    throw $e;
                }
                if ($e->errorcode === 'ffprobetimeout') {
                    // A loaded node or a cold container, not a fact about the file: an error row, tried again later.
                    probe_store::record_error($hash);
                    $counts['failed']++;
                    continue;
                }
                // What the finalisation records for a file ffprobe cannot read: no video, only its size.
                $measured = measurement::from_array(['size' => $size]);
                $counts['unreadable']++;
            }
            probe_store::record($hash, $measured, evaluator::evaluate($measured, $rules, $maxbytes));
        }
        return $counts;
    }

    /**
     * Extract the captions of a file just measured, while it is local; nothing of it may stop the batch.
     *
     * @param string $hash The file's content hash.
     * @param string $path Its local path.
     * @return void
     */
    protected function extract_captions(string $hash, string $path): void {
        if ($this->captions === null) {
            return;
        }
        try {
            $this->captions->extract($hash, $path);
        } catch (\Throwable $e) {
            // Left to the lazy extraction on the first view.
            return;
        }
    }

    /**
     * Free bytes on the file system that holds the file pool, where a fetched file lands.
     *
     * @return float|null Bytes, or null when the system cannot tell.
     */
    protected function free_bytes(): ?float {
        global $CFG;
        $dir = !empty($CFG->filedir) ? $CFG->filedir : $CFG->dataroot . '/filedir';
        $free = @disk_free_space(is_dir($dir) ? $dir : $CFG->dataroot);
        return $free === false ? null : (float) $free;
    }

    /**
     * A readable local path of a pool file, fetched from a remote store when the file system has one.
     *
     * @param \stored_file $file The file.
     * @return string|null The path, or null when the content cannot be read here.
     */
    protected function local_path(\stored_file $file): ?string {
        try {
            $path = get_file_storage()->get_file_system()->get_local_path_from_storedfile($file, true);
        } catch (\Throwable $e) {
            return null;
        }
        return is_string($path) && $path !== '' && is_readable($path) ? $path : null;
    }
}
