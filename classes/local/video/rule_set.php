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
 * The uploaded-video rules: the accepted-format rows and one mode per rule (docs/video-upload-pipeline.md, 3.1, 3.2).
 *
 * Stored as one JSON value in the plugin's config, mod_interactivevideo/videorules, so every node reads it
 * through the config cache; the revision changes on every save, and a measurement row records the
 * revision its verdict was computed under. Until an administrator saves the rules, the defaults apply:
 * the four classes of the video standard ({@see self::defaults()}) and every rule off.
 *
 * A row holds: name; containers, video codecs and audio codecs (lists in the vocabulary of
 * {@see measurement}); the allowed video profiles and chroma subsamplings (the tokens of
 * {@see self::PROFILES} and {@see self::CHROMAS}); maximum short side, long side, frame rate, average
 * bitrate (kbps, video plus audio), audio channels and bit depth; and whether the MP4 index must come
 * first. A stored row without the profile, chroma and bit depth fields is read with the defaults of
 * {@see self::FORMAT_DEFAULTS}.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rule_set {
    /** @var string The config name the rules are stored under. */
    const CONFIG_NAME = 'videorules';

    /** @var string A rule that is not checked. */
    const MODE_OFF = 'off';

    /** @var string A rule whose failure warns and asks for an acknowledgement. */
    const MODE_INFORMATIVE = 'informative';

    /** @var string A rule whose failure blocks, except for holders of mod/interactivevideo:bypassvideorules. */
    const MODE_REQUIRED = 'required';

    /** @var array The modes, in the order the form offers them. */
    const MODES = [self::MODE_OFF, self::MODE_INFORMATIVE, self::MODE_REQUIRED];

    /** @var array The rules, in the order the form and a verdict list them. */
    const RULES = [
        'container', 'videocodec', 'audiocodec', 'resolution', 'framerate', 'bitrate', 'indexfirst', 'audiochannels',
        'videoformat',
    ];

    /** @var array Containers a row may accept: value => label. */
    const CONTAINERS = [
        'mp4' => 'MP4',
        'mov' => 'QuickTime (MOV)',
        'matroska' => 'Matroska / WebM',
    ];

    /** @var array Video codecs a row may accept: value => label. */
    const VIDEO_CODECS = [
        'h264' => 'H.264 (AVC)',
        'hevc' => 'H.265 (HEVC)',
        'vp8' => 'VP8',
        'vp9' => 'VP9',
        'av1' => 'AV1',
    ];

    /** @var array Audio codecs a row may accept: value => label. */
    const AUDIO_CODECS = [
        'aac-lc' => 'AAC-LC',
        'aac-he' => 'HE-AAC',
        'aac-hev2' => 'HE-AAC v2',
        'aac' => 'AAC (profile unknown)',
        'mp3' => 'MP3',
        'opus' => 'Opus',
        'vorbis' => 'Vorbis',
        'ac3' => 'AC-3',
        'eac3' => 'E-AC-3',
    ];

    /** @var array Video profiles a row may accept: token => label; {@see measurement::from_array()} writes the tokens. */
    const PROFILES = [
        'baseline' => 'Baseline',
        'main' => 'Main',
        'high' => 'High',
    ];

    /** @var array Chroma subsamplings a row may accept: token => label; the token is the measurement's without colons. */
    const CHROMAS = [
        '420' => '4:2:0',
        '422' => '4:2:2',
        '444' => '4:4:4',
    ];

    /** @var array What a stored row lacking the video format fields is read with, and what the defaults seed. */
    const FORMAT_DEFAULTS = [
        'videoprofiles' => ['baseline', 'main', 'high'],
        'chromas' => ['420'],
        'maxbitdepth' => 8,
    ];

    /** @var array Bounds of the numeric row fields: field => [min, max]. */
    const BOUNDS = [
        'maxshortside' => [1, 10000],
        'maxlongside' => [1, 20000],
        'maxfps' => [1, 240],
        'maxbitrate' => [1, 1000000],
        'maxaudiochannels' => [1, 32],
        'maxbitdepth' => [8, 16],
    ];

    /** @var int The revision; 0 for the defaults, never saved. */
    public readonly int $revision;

    /** @var array Rule name => mode, one entry per rule of {@see self::RULES}. */
    public readonly array $modes;

    /** @var array The accepted-format rows, each an array as the class docblock describes; never empty. */
    public readonly array $rows;

    /**
     * Build a rule set from values already normalised; use {@see self::from_array()}.
     *
     * @param int $revision The revision.
     * @param array $modes Rule name => mode.
     * @param array $rows The rows, at least one.
     */
    private function __construct(int $revision, array $modes, array $rows) {
        $this->revision = $revision;
        $this->modes = $modes;
        $this->rows = $rows;
    }

    /**
     * The defaults: the four classes of the video standard, every rule off, revision 0.
     *
     * @return self
     */
    public static function defaults(): self {
        $row = fn(string $name, int $short, int $long, int $fps, int $kbps): array => [
            'name' => $name,
            'containers' => ['mp4'],
            'videocodecs' => ['h264'],
            'audiocodecs' => ['aac-lc'],
            'videoprofiles' => self::FORMAT_DEFAULTS['videoprofiles'],
            'chromas' => self::FORMAT_DEFAULTS['chromas'],
            'maxshortside' => $short,
            'maxlongside' => $long,
            'maxfps' => $fps,
            'maxbitrate' => $kbps,
            'maxaudiochannels' => 2,
            'maxbitdepth' => self::FORMAT_DEFAULTS['maxbitdepth'],
            'indexfirst' => true,
        ];
        return new self(0, array_fill_keys(self::RULES, self::MODE_OFF), [
            $row('720p30', 720, 1280, 30, 2700),
            $row('720p60', 720, 1280, 60, 3700),
            $row('1080p30', 1080, 1920, 30, 4700),
            $row('1080p60', 1080, 1920, 60, 6200),
        ]);
    }

    /**
     * The rules in force: the saved ones, or the defaults when none were saved or the stored value is unusable.
     *
     * get_config() answers from the config cache, whose static copy a long-running process (a cron runner going
     * through many tasks) may hold from before another node saved the rules; the re-evaluation reads the database
     * itself, so the revision it writes is the one stored ({@see reevaluation::run()}).
     *
     * @param bool $fromdatabase Read the stored value from the database rather than through the config cache.
     * @return self
     */
    public static function load(bool $fromdatabase = false): self {
        global $DB;
        $stored = $fromdatabase
            ? $DB->get_field('config_plugins', 'value', ['plugin' => 'mod_interactivevideo', 'name' => self::CONFIG_NAME])
            : get_config('mod_interactivevideo', self::CONFIG_NAME);
        if (!is_string($stored) || $stored === '') {
            return self::defaults();
        }
        $decoded = json_decode($stored, true);
        return is_array($decoded) ? self::from_array($decoded) : self::defaults();
    }

    /**
     * Store this rule set as the one in force, under the next revision, and queue the re-evaluation of every
     * stored measurement under it (docs/video-upload-pipeline.md, 3.5).
     *
     * The revision is read back from the stored value rather than from this object, so saving an object
     * built from an older load still moves the revision forward.
     *
     * @return self The rule set as stored, with its new revision.
     */
    public function save(): self {
        $saved = new self(self::load(true)->revision + 1, $this->modes, $this->rows);
        set_config(self::CONFIG_NAME, json_encode($saved->to_array()), 'mod_interactivevideo');
        reevaluation::queue($saved->revision);
        return $saved;
    }

    /**
     * Build a rule set from its array form, as stored.
     *
     * Lenient, because it reads what is stored: an unknown or missing mode is off, an unknown rule is
     * dropped, a row missing a field or out of bounds is dropped, and with no usable row left the default
     * rows apply. What an administrator types is checked by {@see self::validate_form_data()} instead.
     *
     * @param array $values The array form: revision, modes, rows.
     * @return self
     */
    public static function from_array(array $values): self {
        $modes = [];
        foreach (self::RULES as $rule) {
            $mode = $values['modes'][$rule] ?? self::MODE_OFF;
            $modes[$rule] = in_array($mode, self::MODES, true) ? $mode : self::MODE_OFF;
        }
        $rows = [];
        foreach ((array) ($values['rows'] ?? []) as $row) {
            if (is_array($row) && ($normalised = self::normalise_row($row)) !== null) {
                $rows[] = $normalised;
            }
        }
        if (!$rows) {
            $rows = self::defaults()->rows;
        }
        return new self(max(0, (int) ($values['revision'] ?? 0)), $modes, $rows);
    }

    /**
     * The array form, as stored and as {@see self::from_array()} reads it.
     *
     * @return array revision, modes and rows.
     */
    public function to_array(): array {
        return ['revision' => $this->revision, 'modes' => $this->modes, 'rows' => $this->rows];
    }

    /**
     * The list fields of a row and the vocabulary each draws its values from, in stored order.
     *
     * @return array Row field => [value => label].
     */
    private static function list_vocabularies(): array {
        return [
            'containers' => self::CONTAINERS,
            'videocodecs' => self::VIDEO_CODECS,
            'audiocodecs' => self::AUDIO_CODECS,
            'videoprofiles' => self::PROFILES,
            'chromas' => self::CHROMAS,
        ];
    }

    /**
     * One row in its stored shape, or null when it cannot be a row.
     *
     * @param array $row The row as stored.
     * @return array|null The row, or null when a list is empty or a bound is broken.
     */
    private static function normalise_row(array $row): ?array {
        $name = trim((string) ($row['name'] ?? ''));
        $row += self::FORMAT_DEFAULTS;
        $normalised = ['name' => $name];
        foreach (self::list_vocabularies() as $field => $vocabulary) {
            // PHP turns a numeric string array key (the chroma token '420') into an int: tokens are strings again here.
            $values = array_map('strval', array_values(array_intersect(
                array_map('strval', array_keys($vocabulary)),
                array_map('strval', array_filter((array) ($row[$field] ?? []), 'is_scalar'))
            )));
            if (!$values) {
                return null;
            }
            $normalised[$field] = $values;
        }
        foreach (self::BOUNDS as $field => [$min, $max]) {
            $value = (int) ($row[$field] ?? 0);
            if ($value < $min || $value > $max) {
                return null;
            }
            $normalised[$field] = $value;
        }
        if ($name === '' || $normalised['maxlongside'] < $normalised['maxshortside']) {
            return null;
        }
        $normalised['indexfirst'] = !empty($row['indexfirst']);
        return $normalised;
    }

    /**
     * The values the rules form is filled with ({@see \mod_interactivevideo\form\video_rules_form}).
     *
     * Each row field is an array indexed by row number, the shape moodleform's repeat_elements() uses,
     * and each mode is mode_<rule>.
     *
     * @return array Form element name => value.
     */
    public function to_form_data(): array {
        $data = ['rowrepeats' => count($this->rows)];
        foreach (self::RULES as $rule) {
            $data['mode_' . $rule] = $this->modes[$rule];
        }
        foreach ($this->rows as $i => $row) {
            $data['rowname'][$i] = $row['name'];
            foreach (array_keys(self::list_vocabularies()) as $field) {
                $data['row' . $field][$i] = $row[$field];
            }
            foreach (array_keys(self::BOUNDS) as $field) {
                $data['row' . $field][$i] = $row[$field];
            }
            $data['rowindexfirst'][$i] = $row['indexfirst'] ? 1 : 0;
            $data['rowdelete'][$i] = 0;
        }
        return $data;
    }

    /**
     * The rows of submitted form data that are kept: every row not ticked for deletion.
     *
     * @param array $data The submitted values, as {@see self::to_form_data()} names them.
     * @return array Row number => the row's values, in its stored shape before normalisation.
     */
    private static function kept_form_rows(array $data): array {
        $rows = [];
        foreach ((array) ($data['rowname'] ?? []) as $i => $name) {
            if (!empty($data['rowdelete'][$i])) {
                continue;
            }
            $row = ['name' => trim((string) $name), 'indexfirst' => !empty($data['rowindexfirst'][$i])];
            foreach (array_keys(self::list_vocabularies()) as $field) {
                $row[$field] = array_map('strval', array_values((array) ($data['row' . $field][$i] ?? [])));
            }
            foreach (array_keys(self::BOUNDS) as $field) {
                $row[$field] = $data['row' . $field][$i] ?? '';
            }
            $rows[$i] = $row;
        }
        return $rows;
    }

    /**
     * The errors in submitted form data, keyed by the form element they belong to.
     *
     * @param array $data The submitted values, as {@see self::to_form_data()} names them.
     * @return array Element name => message; empty when the data can be saved.
     */
    public static function validate_form_data(array $data): array {
        $errors = [];
        foreach (self::RULES as $rule) {
            if (!in_array($data['mode_' . $rule] ?? null, self::MODES, true)) {
                $errors['mode_' . $rule] = get_string('required');
            }
        }
        $rows = self::kept_form_rows($data);
        if (!$rows) {
            $errors['rowname[0]'] = get_string('videorulesnorow', 'mod_interactivevideo');
        }
        $vocabularies = self::list_vocabularies();
        foreach ($rows as $i => $row) {
            if ($row['name'] === '') {
                $errors["rowname[$i]"] = get_string('required');
            }
            foreach ($vocabularies as $field => $vocabulary) {
                if (!$row[$field] || array_diff($row[$field], array_map('strval', array_keys($vocabulary)))) {
                    $errors["row{$field}[$i]"] = get_string('required');
                }
            }
            foreach (self::BOUNDS as $field => [$min, $max]) {
                $value = trim((string) $row[$field]);
                if (!preg_match('/^\d+$/', $value) || (int) $value < $min || (int) $value > $max) {
                    $errors["row{$field}[$i]"] = get_string(
                        'videoruleserrorrange',
                        'mod_interactivevideo',
                        (object) ['min' => $min, 'max' => $max]
                    );
                }
            }
            if (!isset($errors["rowmaxlongside[$i]"]) && (int) $row['maxlongside'] < (int) $row['maxshortside']) {
                $errors["rowmaxlongside[$i]"] = get_string('videoruleslongside', 'mod_interactivevideo');
            }
        }
        return $errors;
    }

    /**
     * Build a rule set, revision 0, from submitted form data that {@see self::validate_form_data()} accepted.
     *
     * The revision is given by {@see self::save()}.
     *
     * @param array $data The submitted values, as {@see self::to_form_data()} names them.
     * @return self
     * @throws \coding_exception When the data was not validated first.
     */
    public static function from_form_data(array $data): self {
        if (self::validate_form_data($data)) {
            throw new \coding_exception('Video rules form data must be validated before it is read.');
        }
        $modes = [];
        foreach (self::RULES as $rule) {
            $modes[$rule] = $data['mode_' . $rule];
        }
        $rows = array_map(fn(array $row): array => self::normalise_row($row), array_values(self::kept_form_rows($data)));
        return new self(0, $modes, $rows);
    }

    /**
     * The name of a rule, for the form and for a verdict.
     *
     * @param string $rule One of {@see self::RULES}.
     * @return string
     * @throws \coding_exception On an unknown rule.
     */
    public static function rule_label(string $rule): string {
        return match ($rule) {
            'container' => get_string('videorule_container', 'mod_interactivevideo'),
            'videocodec' => get_string('videorule_videocodec', 'mod_interactivevideo'),
            'audiocodec' => get_string('videorule_audiocodec', 'mod_interactivevideo'),
            'resolution' => get_string('videorule_resolution', 'mod_interactivevideo'),
            'framerate' => get_string('videorule_framerate', 'mod_interactivevideo'),
            'bitrate' => get_string('videorule_bitrate', 'mod_interactivevideo'),
            'indexfirst' => get_string('videorule_indexfirst', 'mod_interactivevideo'),
            'audiochannels' => get_string('videorule_audiochannels', 'mod_interactivevideo'),
            'videoformat' => get_string('videorule_videoformat', 'mod_interactivevideo'),
            default => throw new \coding_exception('Unknown video rule: ' . $rule),
        };
    }

    /**
     * The name of a mode, for the form.
     *
     * @param string $mode One of {@see self::MODES}.
     * @return string
     * @throws \coding_exception On an unknown mode.
     */
    public static function mode_label(string $mode): string {
        return match ($mode) {
            self::MODE_OFF => get_string('videorulemode_off', 'mod_interactivevideo'),
            self::MODE_INFORMATIVE => get_string('videorulemode_informative', 'mod_interactivevideo'),
            self::MODE_REQUIRED => get_string('videorulemode_required', 'mod_interactivevideo'),
            default => throw new \coding_exception('Unknown video rule mode: ' . $mode),
        };
    }
}
