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

namespace mod_interactivevideo\output;

/**
 * Class mobile
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mobile {
    /**
     * Seconds an embed key stays valid. The same window tool_mobile allows its autologin key.
     */
    public const EMBED_KEY_TTL = 60;

    /**
     * The user_private_key script embed keys are issued under.
     */
    public const EMBED_KEY_SCRIPT = 'mod_interactivevideo/embed';

    /**
     * Returns the interactive video course view for the mobile app.
     *
     * @param mixed $args
     * @return array The templates to render in the app.
     */
    public static function mobile_module_view($args) {
        global $DB, $OUTPUT;
        $args = (object)$args;

        /*
         * The tool_mobile plugin hands this callback the request's cmid unvalidated, so authorise
         * here, before minting the key below, which is a session credential.
         */
        $cm = get_coursemodule_from_id('interactivevideo', $args->cmid, 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
        require_login($course, false, $cm, false, true);
        require_capability('mod/interactivevideo:view', \context_module::instance($cm->id));

        // Everything below follows from the resolved course module rather than from the request.
        $data = [
            'lang' => $args->applang,
            'cmid' => $cm->id,
            'key' => self::create_embed_key($cm->id),
        ];

        return [
            'templates' => [
                [
                    'id' => 'main',
                    'html' => $OUTPUT->render_from_template('mod_interactivevideo/mobile', $data),
                ],
            ],
        ];
    }

    /**
     * Mint a one-time key the app can trade for a web session on this activity.
     *
     * The app renders the activity in a web view that may carry no Moodle session, so the URL has to
     * be able to establish one. A user_private_key is the credential tool_mobile's autologin uses for
     * this: single use, valid for a minute, bound to the requesting address and to this one course
     * module. Never the permanent mobile web-service token, which a log or a browser history would
     * leak for good.
     *
     * @param int $cmid The course module the key is good for.
     * @return string The key value.
     */
    public static function create_embed_key($cmid) {
        global $USER;

        // One live key per user: minting a second must not leave the first usable.
        delete_user_key(self::EMBED_KEY_SCRIPT, $USER->id);

        return create_user_key(
            self::EMBED_KEY_SCRIPT,
            $USER->id,
            $cmid,
            getremoteaddr(),
            time() + self::EMBED_KEY_TTL
        );
    }

    /**
     * Establish a session from an embed key, or fail.
     *
     * Mirrors admin/tool/mobile/autologin.php; keep in step: validate the key, consume it, then prove
     * the account may still log in (not suspended, deleted or unconfirmed).
     *
     * Administrators are refused, as tool_mobile refuses them: complete_user_login() opens a session
     * for the whole site rather than for this activity, so an admin key is worth the site.
     *
     * @param string $key The key from the request.
     * @param int $cmid The course module being viewed.
     * @return void
     * @throws \moodle_exception When the key is unusable or the user may not log in this way.
     */
    public static function login_with_embed_key($key, $cmid) {
        global $CFG;

        if (empty($CFG->enablewebservices) || empty($CFG->enablemobilewebservice)) {
            throw new \moodle_exception('enablewsdescription', 'webservice');
        }
        // A credential in a query string is readable by anything between the app and the site.
        if (!is_https()) {
            throw new \moodle_exception('httpsrequired', 'tool_mobile');
        }

        // Bound to this course module, so a key minted for one activity cannot open another.
        $key = validate_user_key($key, self::EMBED_KEY_SCRIPT, $cmid);
        delete_user_key(self::EMBED_KEY_SCRIPT, $key->userid);

        if (is_siteadmin($key->userid) || has_capability('moodle/site:config', \context_system::instance(), $key->userid)) {
            throw new \moodle_exception('autologinnotallowedtoadmins', 'tool_mobile');
        }

        $user = \core_user::get_user($key->userid, '*', MUST_EXIST);
        \core_user::require_active_user($user, true, true);

        if (!$user = get_complete_user_data('id', $user->id)) {
            throw new \moodle_exception('cannotfinduser', '', '', $key->userid);
        }

        complete_user_login($user);
        \core\session\manager::apply_concurrent_login_limit($user->id, session_id());
    }

    /**
     * Consume an embed key that arrived on a request which already carries a session.
     *
     * Core's autologin.php spends the key on its already-logged-in branch too, and so must this. The
     * app auto-logins its web view only once every six minutes, so a request that already holds a
     * session is routine; without this its key would stay replayable from the access log for the rest
     * of its minute.
     *
     * It spends the session user's key, not the row named by $key: the app's web view carries its own
     * session beside its own key, so those are the same row, and keying on the session means this can
     * never be pointed at somebody else's (autologin.php deletes by a userid taken from the request).
     *
     * @param string $key The key from the request; an empty string when none was sent.
     * @return void
     */
    public static function discard_embed_key($key) {
        global $USER;

        if ($key === '' || !isloggedin() || isguestuser()) {
            return;
        }

        delete_user_key(self::EMBED_KEY_SCRIPT, $USER->id);
    }

    /**
     * Settle an embedded request: open a session from its key, or spend the key, and never throw.
     *
     * Kept out of view.php so that it can be unit tested.
     *
     * A refused key never answers with an exception page. The app caches the HTML a key was minted
     * into and reloads it, so a second visit presents a key the first already spent; every other
     * refusal (expired, another address, an administrator, plain http, web services off) ends the
     * same way, in the caller's require_login(): a web view holding a session renders the page, one
     * without gets the login page. The refusal is silent rather than a debugging() call, because a
     * spent key on a second visit is ordinary operation and debugging() fails PHPUnit and Behat.
     *
     * A guest session does not count as a session, as in autologin.php ("isloggedin() and
     * !isguestuser()"): view.php's require_login() runs with autologinguest on, so a site with
     * $CFG->autologinguests answers a refused key with a guest cookie, and counting that cookie as a
     * session would stop the learner's next key from opening their real one, and leave it unspent.
     *
     * @param string $key The key from the request; an empty string when none was sent.
     * @param int $cmid The course module being viewed.
     * @return void
     */
    public static function handle_embed_request($key, $cmid) {
        if ((!isloggedin() || isguestuser()) && $key !== '') {
            try {
                self::login_with_embed_key($key, $cmid);
            } catch (\moodle_exception $e) {
                unset($e);
            }
            return;
        }

        // Spend it anyway: see discard_embed_key().
        self::discard_embed_key($key);
    }
}
