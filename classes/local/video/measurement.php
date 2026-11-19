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
 * What was measured in one video file, by ffprobe on the server or by the browser before the upload.
 *
 * The vocabulary is the plugin's own, so both measurers fill the same fields and one evaluator reads them
 * ({@see evaluator}): container is mp4, mov, matroska (Matroska and WebM alike) or the measurer's own name
 * for anything else; video codec h264, hevc, vp8, vp9, av1 or the measurer's own name; audio codec aac-lc,
 * aac-he, aac-hev2, aac (profile unknown), mp3, opus, vorbis, ac3, eac3 or the measurer's own name, and
 * the empty string when the file has no audio track. The profile is the measurer's name lower-cased with a
 * leading "constrained " dropped, so "Constrained Baseline" is baseline and "Main 10" is not main. Rotation
 * is clockwise, in degrees, 0 to 359.
 *
 * The coded size is the stored frame before rotation and pixel aspect ratio; the display size is what the
 * viewer sees. The short and long sides are taken from the display size, so a portrait phone video and its
 * landscape twin fall in the same class. The total average bitrate is always derived here, size times
 * eight over duration, and never taken from the measurer.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class measurement {
    /** @var string The container, in the vocabulary above. */
    public readonly string $container;

    /** @var string The video codec, in the vocabulary above; empty when the file has no video track. */
    public readonly string $videocodec;

    /** @var string The video codec profile token ("high", "main 10"), see the class docblock; empty when unknown. */
    public readonly string $profile;

    /** @var float|null The video codec level as the standard writes it (3.1, 4.0); null when unknown. */
    public readonly ?float $level;

    /** @var int Bits per sample of the video, 0 when unknown. */
    public readonly int $bitdepth;

    /** @var string Chroma subsampling ("4:2:0"); empty when unknown. */
    public readonly string $chroma;

    /** @var int Width of the stored frame, in pixels. */
    public readonly int $codedwidth;

    /** @var int Height of the stored frame, in pixels. */
    public readonly int $codedheight;

    /** @var int Width the viewer sees, after rotation and pixel aspect ratio. */
    public readonly int $displaywidth;

    /** @var int Height the viewer sees, after rotation and pixel aspect ratio. */
    public readonly int $displayheight;

    /** @var int Clockwise rotation applied on display, 0, 90, 180 or 270. */
    public readonly int $rotation;

    /** @var float Average frames per second. */
    public readonly float $fps;

    /** @var float Duration in seconds. */
    public readonly float $duration;

    /** @var int File size in bytes. */
    public readonly int $size;

    /** @var int Total average bitrate in bits per second: size times eight over duration, 0 without a duration. */
    public readonly int $totalbitrate;

    /** @var string The audio codec, in the vocabulary above; empty when the file has no audio track. */
    public readonly string $audiocodec;

    /** @var int Audio channels, 0 without audio. */
    public readonly int $audiochannels;

    /** @var int Audio bitrate in bits per second, 0 when unknown. */
    public readonly int $audiobitrate;

    /** @var bool|null Whether the MP4 index (moov) comes before the media data (mdat); null when unknown. */
    public readonly ?bool $indexfirst;

    /** @var array The field names {@see self::to_array()} writes and {@see self::from_array()} reads. */
    const FIELDS = [
        'container', 'videocodec', 'profile', 'level', 'bitdepth', 'chroma', 'codedwidth', 'codedheight',
        'displaywidth', 'displayheight', 'rotation', 'fps', 'duration', 'size', 'totalbitrate', 'audiocodec',
        'audiochannels', 'audiobitrate', 'indexfirst',
    ];

    /**
     * Build a measurement from named values; use {@see self::from_array()}.
     *
     * @param array $values The values, keyed by field name, already typed.
     */
    private function __construct(array $values) {
        $this->container = $values['container'];
        $this->videocodec = $values['videocodec'];
        $this->profile = $values['profile'];
        $this->level = $values['level'];
        $this->bitdepth = $values['bitdepth'];
        $this->chroma = $values['chroma'];
        $this->codedwidth = $values['codedwidth'];
        $this->codedheight = $values['codedheight'];
        $this->displaywidth = $values['displaywidth'];
        $this->displayheight = $values['displayheight'];
        $this->rotation = $values['rotation'];
        $this->fps = $values['fps'];
        $this->duration = $values['duration'];
        $this->size = $values['size'];
        $this->totalbitrate = $this->duration > 0 ? (int) round($this->size * 8 / $this->duration) : 0;
        $this->audiocodec = $values['audiocodec'];
        $this->audiochannels = $values['audiochannels'];
        $this->audiobitrate = $values['audiobitrate'];
        $this->indexfirst = $values['indexfirst'];
    }

    /**
     * Build a measurement from an array of values, as stored or as received.
     *
     * Missing keys take the "unknown" value of their field. Codec, container and profile names are lower-cased and
     * trimmed, and a profile loses a leading "constrained"; negative numbers become 0; a rotation is brought
     * into 0 to 359. Any totalbitrate key is
     * ignored, because it is derived. When the display size is missing it is the coded size, swapped for
     * a rotation of 90 or 270.
     *
     * @param array $values Field name => value.
     * @return self
     */
    public static function from_array(array $values): self {
        $text = fn(string $key): string => strtolower(trim((string) ($values[$key] ?? '')));
        $int = fn(string $key): int => max(0, (int) ($values[$key] ?? 0));
        $float = function (string $key) use ($values): float {
            $value = (float) ($values[$key] ?? 0);
            return is_finite($value) && $value > 0 ? $value : 0.0;
        };

        $level = $values['level'] ?? null;
        $level = ($level === null || $level === '' || !is_numeric($level) || (float) $level <= 0) ? null : (float) $level;
        $indexfirst = $values['indexfirst'] ?? null;
        $indexfirst = $indexfirst === null || $indexfirst === '' ? null : (bool) $indexfirst;
        $rotation = ((int) round((float) ($values['rotation'] ?? 0)) % 360 + 360) % 360;

        $codedwidth = $int('codedwidth');
        $codedheight = $int('codedheight');
        $displaywidth = $int('displaywidth');
        $displayheight = $int('displayheight');
        if ($displaywidth === 0 || $displayheight === 0) {
            $swap = ($rotation % 180) === 90;
            $displaywidth = $swap ? $codedheight : $codedwidth;
            $displayheight = $swap ? $codedwidth : $codedheight;
        }

        return new self([
            'container' => $text('container'),
            'videocodec' => $text('videocodec'),
            'profile' => preg_replace('/^constrained\s+/', '', $text('profile')),
            'level' => $level,
            'bitdepth' => $int('bitdepth'),
            'chroma' => trim((string) ($values['chroma'] ?? '')),
            'codedwidth' => $codedwidth,
            'codedheight' => $codedheight,
            'displaywidth' => $displaywidth,
            'displayheight' => $displayheight,
            'rotation' => $rotation,
            'fps' => $float('fps'),
            'duration' => $float('duration'),
            'size' => $int('size'),
            'audiocodec' => $text('audiocodec'),
            'audiochannels' => $int('audiochannels'),
            'audiobitrate' => $int('audiobitrate'),
            'indexfirst' => $indexfirst,
        ]);
    }

    /**
     * The measurement as an array, for JSON storage and for {@see self::from_array()}.
     *
     * @return array Field name => value, in the order of {@see self::FIELDS}.
     */
    public function to_array(): array {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $this->{$field};
        }
        return $values;
    }

    /**
     * The shorter side of the displayed frame, which decides the class.
     *
     * @return int Pixels.
     */
    public function short_side(): int {
        return min($this->displaywidth, $this->displayheight);
    }

    /**
     * The longer side of the displayed frame.
     *
     * @return int Pixels.
     */
    public function long_side(): int {
        return max($this->displaywidth, $this->displayheight);
    }

    /**
     * Whether the file has an audio track.
     *
     * @return bool
     */
    public function has_audio(): bool {
        return $this->audiocodec !== '';
    }

    /**
     * Whether the measurer read a playable video out of the file: a video track with a size and a duration.
     *
     * This is one of the two limits no rule mode can turn off.
     *
     * @return bool
     */
    public function is_readable(): bool {
        return $this->videocodec !== '' && $this->short_side() > 0 && $this->duration > 0;
    }
}
