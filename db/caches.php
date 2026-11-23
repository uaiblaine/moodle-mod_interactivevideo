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

/**
 * Cache definitions for Interactive Video
 *
 * Documentation: {@link https://docs.moodle.org/dev/Cache_API}
 *
 * @package    mod_interactivevideo
 * @category   cache
 * @copyright  2025 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$definitions = [
    'interactivevideo_settings' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
    ],
    'iv_items_by_cmid' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
    ],
    'userprogress' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
        'ttl' => 3600,
    ],
    'oembed_by_url' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
        'ttl' => 3600,
    ],
    // A failed provider lookup by URL hash (local\metadata_lookup): shared, so no node refetches what another found
    // failing. The value is the time of the failure, read against metadata_lookup::FAILURE_TTL; the ttl only bounds
    // the entry.
    'oembed_failures' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 60,
    ],
    // The per-caller count of uncached provider lookups (local\metadata_lookup), by user id or, for the guest account,
    // by address: shared, because the session is read-only there and a caller's requests reach every node. No static
    // acceleration, so each read sees the other nodes' writes. The window is in the value; the ttl only bounds it.
    'oembed_lookup_rate' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 120,
    ],
    'iv_activation' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => false,
        'staticacceleration' => true,
    ],
    // A video's captions manifest by content hash (local\video\embedded_captions): shared, so one node reads it from
    // the file pool, which with tool_objectfs may be a request to the bucket. Set when the manifest is written, deleted
    // with it. No static acceleration: a long cron process would keep its own copy past another node's write.
    'embeddedcaptions' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
    ],
    // Whether ffprobe is usable (local\video\ffprobe_status), by path: a map from host name to that node's own answer,
    // each entry stamped with its time. A found binary is evidence for the site for a day, any other answer is fresh for
    // ten minutes; the stamps decide that, the ttl only bounds the whole record. Purged when pathtoffprobe changes.
    'ffprobestatus' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 86400,
    ],
    'iv_plugins_catalog' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => false,
        'staticacceleration' => true,
    ],
];
