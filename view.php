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
 * View Interactivevideo instance
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/locallib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->libdir . '/gradelib.php');

// Course module id.
$id = optional_param('id', 0, PARAM_INT);
$moment = optional_param('t', 0, PARAM_INT);
// Activity instance id.
$i = optional_param('i', 0, PARAM_INT);
$iframe = optional_param('iframe', 0, PARAM_INT);
$embed = optional_param('embed', 0, PARAM_INT);
$previewrequested = (bool) optional_param('preview', 0, PARAM_INT);
if ($id) {
    $cm = get_coursemodule_from_id('interactivevideo', $id, 0, false, MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
    $moduleinstance = $DB->get_record('interactivevideo', ['id' => $cm->instance], '*', MUST_EXIST);
} else {
    $moduleinstance = $DB->get_record('interactivevideo', ['id' => $i], '*', MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $moduleinstance->course], '*', MUST_EXIST);
    $cm = get_coursemodule_from_instance('interactivevideo', $moduleinstance->id, $course->id, false, MUST_EXIST);
}

$getcompletion = true;
$modulecontext = context_module::instance($cm->id);

if ($iframe) {
    /*
     * Set before require_login() so that a redirect to the login page stores this URL, without the
     * embed key, in $SESSION->wantsurl: qualified_me() answers from $PAGE->url once one is set. Only
     * for the embedded request: set on every request, it would drop t, dm, df, embed, preview and
     * forcetheme from an ordinary visitor's return URL. The page sets its URL again further down.
     */
    $embedurl = new moodle_url('/mod/interactivevideo/view.php', ['id' => $cm->id, 'iframe' => 1]);
    if (optional_param('mobileapp', 0, PARAM_INT)) {
        $embedurl->param('mobileapp', 1);
    }
    $PAGE->set_url($embedurl);

    /*
     * The app embeds this page in a web view that may carry no session, so the key it was handed
     * establishes one. It is single use, expires in a minute, and is bound to this course module
     * and to the address that asked for it.
     *
     * optional_param, not required_param: the app serves cached template HTML, so for a while after
     * an upgrade the web view still requests this page with no key at all. Falling through to
     * require_login() below sends those to the login page, which is recoverable; a missingparam
     * exception is not.
     */
    $embedkey = optional_param('key', '', PARAM_ALPHANUMEXT);
    \mod_interactivevideo\output\mobile::handle_embed_request($embedkey, $cm->id);
}

require_login($course, true, $cm);

// Require capability to view interactive video.
if (!has_capability('mod/interactivevideo:view', $modulecontext)) {
    // Redirect to course view.
    redirect(
        new moodle_url('/course/view.php', ['id' => $course->id]),
        get_string('nopermissiontoview', 'mod_interactivevideo'),
        5,
        \core\output\notification::NOTIFY_ERROR
    );
}

// Decided once, here, because it skips the view event, the view completion and the progress below.
$preview = interactivevideo_util::resolve_preview($previewrequested, $modulecontext);

if ($moduleinstance->displayoptions) {
    $moduleinstance->displayoptions = json_decode($moduleinstance->displayoptions, true);
} else {
    $moduleinstance->displayoptions = [];
}

// Get display options from url parameters.
// Dark mode.
$dmode = optional_param('dm', null, PARAM_INT);
$dfmode = optional_param('df', null, PARAM_INT);
if ($dmode !== null) {
    $moduleinstance->displayoptions['darkmode'] = $dmode;
}
if ($dmode === 1) {
    $dfmode = 1;
}
// Distraction free mode.
if ($dfmode !== null) {
    $moduleinstance->displayoptions['distractionfreemode'] = $dfmode;
}

if (!isset($moduleinstance->displayoptions['distractionfreemode'])) {
    $moduleinstance->displayoptions['distractionfreemode'] = 1;
}

if ($iframe) {
    $moduleinstance->displayoptions['darkmode'] = 0;
    $moduleinstance->displayoptions['distractionfreemode'] = 1;
    $PAGE->add_body_class('iframe mobiletheme');
    $getcompletion = false;
    /*
     * This request can carry the embed key in its query string, and Moodle sends no Referrer-Policy
     * by default, so every subresource would receive it in a Referer header. Set before any output:
     * core reads it in send_headers().
     *
     * An allowlist rather than a test for "unset": of the values admin/settings/security.php offers,
     * only these three withhold the path from a same-origin subresource, which every asset on this
     * page is. The policy is raised for this request only, and never lowered.
     *
     * Defence in depth: on most paths the key is already spent before anything renders. It is not
     * when a session presents another user's key, or when the request is refused before the key is
     * validated (plain http, or web services off).
     */
    if (!in_array($CFG->referrerpolicy ?? '', ['no-referrer', 'origin', 'strict-origin'], true)) {
        $CFG->referrerpolicy = 'strict-origin';
    }
}

if ($embed) {
    $PAGE->add_body_class('embed-mode bg-dark showcontrols');
    $moduleinstance->displayoptions['distractionfreemode'] = 1;
}

if ($preview) {
    $PAGE->add_body_class('preview-mode');
}

if (optional_param('mobileapp', 0, PARAM_INT)) {
    $PAGE->set_pagelayout('embedded');
    $PAGE->add_body_class('mobiletheme mobileapp');
}

// In default mode the page can show just the start screen, with the video opening in a popup on play.
// Embedding sets distraction-free mode above, and a link to a moment should go straight to the player.
$startscreenonly = !empty($moduleinstance->displayoptions['startscreenonly'])
    && empty($moduleinstance->displayoptions['distractionfreemode'])
    && !$preview && !$moment && !optional_param('mobileapp', 0, PARAM_INT);
if ($startscreenonly) {
    $PAGE->add_body_class('iv-startscreenonly');
}

$preloadsubplugins = interactivevideo_util::get_activitytypes_by_property('preloadstrings', true);
if (count($preloadsubplugins) > 0) {
    // Subplugins that have preloadstrings set to true.
    // Prepare strings for js files using string manager.
    $subplugins = \mod_interactivevideo\local\installed_contenttypes::get_enabled();
    // Add chapter to the list of subplugins.
    if (!in_array('ivplugin_chapter', $subplugins)) {
        $subplugins[] = 'ivplugin_chapter';
    }

    // Get interaction types used in the interactive video.
    $interactions = interactivevideo_util::get_items($cm->instance, $modulecontext->id);
    $interactions = array_map(function ($interaction) {
        return $interaction->type;
    }, $interactions);
    $interactions = array_unique($interactions);
    $preloadsubplugins = array_map(function ($s) {
        return $s['name'];
    }, $preloadsubplugins);
    $stringman = get_string_manager();
    foreach ($subplugins as $subplugin) {
        $name = explode('_', $subplugin);
        if (isset($name[1])) {
            $name = $name[1];
        } else {
            $name = $name[0];
        }
        if (substr($name, 0, 2) == 'iv') {
            $name = substr($name, 2);
        }
        if (!in_array($name, $interactions) && $name != 'chapter') {
            continue;
        }
        if (!in_array($name, $preloadsubplugins)) {
            continue;
        }
        $strings = $stringman->load_component_strings($subplugin, current_language());
        $PAGE->requires->strings_for_js(array_keys($strings), $subplugin);
    }
}

// What the player says while it draws, and what it says when the connection fails, come with the page.
$PAGE->requires->strings_for_js([
    'completioncompleted', 'completionincomplete', 'contentnotloaded', 'interactionsnotloaded', 'mutetooltip',
    'pausetooltip', 'playtooltip', 'thereisanissueloadingvideo', 'unmutetooltip', 'youcannotviewthisannotationyet',
    'youmustcompletethistaskfirst',
], 'mod_interactivevideo');
$PAGE->requires->strings_for_js(['reload', 'retry'], 'core');

// Enable jQuery UI.
$PAGE->requires->jquery_plugin('ui-css');

if ($cm->completion != COMPLETION_TRACKING_NONE) {
    $cmcompletion = new completion_info($course);
}

// Log view. On the start screen page that waits for the popup, which loads this page embedded.
if ($preview) {
    $getcompletion = false;
} else if (!$startscreenonly) {
    $event = \mod_interactivevideo\event\course_module_viewed::create([
        'objectid' => $moduleinstance->id,
        'context' => $modulecontext,
    ]);
    $event->add_record_snapshot('course', $course);
    $event->add_record_snapshot('interactivevideo', $moduleinstance);
    $event->trigger();

    // Set view completion.
    if ($cm->completionview == COMPLETION_VIEW_REQUIRED) {
        $cmcompletion = new completion_info($course);
        $cmcompletion->set_module_viewed($cm);
    }
}

if ($cm->completion == COMPLETION_TRACKING_NONE) {
    $getcompletion = false;
}

/* Editor or learner, for every flag of the page below: as staff, since require_login() above admits a teacher whose own
   enrolment lapsed as a temporary guest wherever guest access needs no password, and their role still holds :edit. */
$isstaffeditor = \mod_interactivevideo\local\coursestaff::is_staff($modulecontext, 'mod/interactivevideo:edit');
$isstaffreporter = \mod_interactivevideo\local\coursestaff::is_staff($modulecontext, 'mod/interactivevideo:viewreport');

// Add body class to display editor view vs student view.
if ($isstaffeditor) {
    $PAGE->add_body_class('editorview');
}

// Toggle dark-mode.
if ($moduleinstance->displayoptions['darkmode'] && $moduleinstance->displayoptions['distractionfreemode'] != 0) {
    $PAGE->add_body_class('darkmode bg-dark');
}

// Force theme.
// PARAM_THEME answers '' for a name that is not an installed theme; url_theme decides whether the URL may choose one.
$ft = optional_param('forcetheme', '', PARAM_THEME);
$theme = \mod_interactivevideo\local\url_theme::page_theme($ft, (string) ($moduleinstance->displayoptions['theme'] ?? ''));
if ($theme !== '') {
    $PAGE->force_theme($theme);
}

// Get completion information.
$completion = null;
if ($getcompletion) {
    $completionstate = $cmcompletion->internal_get_state($cm, $USER->id, true);
    $completiondetails = \core_completion\cm_completion_details::get_instance($PAGE->cm, $USER->id);
    if ($CFG->branch < 404) {
        $completion = $OUTPUT->activity_information($PAGE->cm, $completiondetails, []);
    } else {
        $activitycompletion = new \core_course\output\activity_completion($PAGE->cm, $completiondetails);
        $output = $PAGE->get_renderer('core');
        $activitycompletiondata = (array) $activitycompletion->export_for_template($output);
        if ($activitycompletiondata["hascompletion"]) {
            if ($CFG->branch >= 503 && !empty($activitycompletiondata["showmanualcompletion"])) {
                $completion = $OUTPUT->render_from_template('core_course/completion_manual', $activitycompletiondata);
            } else {
                $completion = $OUTPUT->render_from_template('core_course/activity_info', $activitycompletiondata);
            }
        }
    }
    $completed = $completiondetails->get_overall_completion();
}

// Check if this activity is associated with other activities' availability.
if ($cm->completion != COMPLETION_TRACKING_NONE && (!isset($completed) || !$completed)) {
    $withavailability = !empty($CFG->enableavailability) && core_availability\info::completion_value_used($course, $cm->id);
    if ($withavailability == 1) {
        $PAGE->add_body_class('withavailability');
    }
}

// Toggle distraction-free mode.
if ($moduleinstance->displayoptions['distractionfreemode'] == 1) {
    $PAGE->activityheader->disable(); // Disable activity header.
    $PAGE->set_pagelayout('embedded');
    $PAGE->add_body_class('distraction-free');
} else {
    $PAGE->add_body_class('default-mode');
    if ($moduleinstance->displayasstartscreen == 1 || $moduleinstance->displayoptions['showdescriptiononheader'] == 0) {
        // Don't repeat the description in the header unless it is specifically requested.
        $PAGE->activityheader->set_attrs(['description' => '']);
    }
    $moduleinstance->displayoptions['darkmode'] = 0;
}

$PAGE->set_url('/mod/interactivevideo/view.php', [
    'id' => $cm->id,
]);

$PAGE->set_title(format_string($moduleinstance->name));
$PAGE->set_heading(format_string($moduleinstance->name));
$PAGE->set_context($modulecontext);

// Get end screen content.
$endcontent = file_rewrite_pluginfile_urls(
    $moduleinstance->endscreentext,
    'pluginfile.php',
    $modulecontext->id,
    'mod_interactivevideo',
    'endscreentext',
    0
);

$endcontent = format_text($endcontent, FORMAT_HTML, [
    'context' => $modulecontext,
    'noclean' => true,
    'overflowdiv' => true,
    'para' => false,
]);

// Fetch grade item.
$gradeitem = grade_item::fetch([
    'iteminstance' => $moduleinstance->id,
    'itemtype' => 'mod',
    'itemmodule' => 'interactivevideo',
    'itemnumber' => 0,
]);

$PAGE->add_body_class($moduleinstance->type . ($CFG->branch >= 500 ? ' bs-5' : ''));

// Use Bootstrap icons instead of fontawesome icons to avoid issues fontawesome icons support in Moodle 4.1.
$PAGE->requires->css(new moodle_url('/mod/interactivevideo/libraries/bootstrap-icons/bootstrap-icons.min.css'));
$PAGE->requires->js(
    new moodle_url('/mod/interactivevideo/libraries/confetti/confetti.browser.min.js'),
    true
);

echo $OUTPUT->header();
// The caption tracks extracted from an uploaded video, for the player; none for a linked one.
$captiontracks = [];
if ($moduleinstance->source == 'url') {
    $url = $moduleinstance->videourl;
} else {
    // The largest file of the video area, directories left out: the one the captions endpoint reads too.
    $file = \mod_interactivevideo\local\video\embedded_captions::activity_video($modulecontext);
    if (!$file) {
        $url = '';
    } else {
        $url = moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        )->out();
        $captiontracks = \mod_interactivevideo\local\video\embedded_captions::player_tracks($file, $modulecontext);
    }
    $moduleinstance->type = 'html5video';
}

if (empty($url)) {
    echo $OUTPUT->notification(get_string('novideourl', 'mod_interactivevideo'), 'warning');
    echo $OUTPUT->footer();
    die;
}

// Display page navigation.
$courseindex = '';
$rendernav = true;
if (!$moduleinstance->displayoptions['distractionfreemode']) {
    $rendernav = false;
}
if ($iframe || $embed) {
    $rendernav = false;
}
if ($rendernav) {
    $courseindex = isset($moduleinstance->displayoptions['courseindex']) && $moduleinstance->displayoptions['courseindex'] ?
        core_course_drawer() : '';
    // Understanding the course format: singlepage or multiplepages.
    $format = course_get_format($course);
    if (
        $format->get_course_display() == COURSE_DISPLAY_MULTIPAGE &&
        !$format->show_editor()
    ) {
        if ($CFG->branch >= 404) {
            // Section.php started to exist in Moodle 4.4.
            $returnurl = new moodle_url('/course/section.php', [
                'id' => $cm->section,
            ]);
        } else {
            $modinfo = get_fast_modinfo($course);
            $returnurl = new moodle_url('/course/view.php', [
                'id' => $course->id,
                'section' => $modinfo->get_cm($cm->id)->sectionnum,
            ]);
        }
    } else {
        $returnurl = new moodle_url('/course/view.php', ['id' => $course->id]);
    }

    // Render primary navigation.
    $primary = new core\navigation\output\primary($PAGE);
    $primarymenu = $primary->export_for_template();

    $allowdeleteprogress = $moduleinstance->displayoptions['allowdeleteprogress'] ?? 0;

    $datafortemplate = [
        "cmid" => $cm->id,
        "instance" => $cm->instance,
        "contextid" => $modulecontext->id,
        "courseid" => $course->id,
        "darkmode" => $moduleinstance->displayoptions['darkmode'] == '1',
        "returnurl" => $returnurl,
        "completion" => $completion,
        "manualcompletion" => $cm->completion == 1,
        "canedit" => $isstaffeditor,
        "settingurl" => $isstaffeditor
            ? new moodle_url('/course/modedit.php', ['update' => $cm->id]) : '',
        "reporturl" => $isstaffreporter
            ? new moodle_url('/mod/interactivevideo/report.php', ['id' => $cm->id]) : '',
        "interactionsurl" => $isstaffeditor
            ? new moodle_url('/mod/interactivevideo/interactions.php', ['id' => $cm->id]) : '',
        "useravatar" => $primarymenu['user'],
        "completed" => isset($completed) && $completed,
        "completedpass" => isset($completionstate)
            && ($completionstate == COMPLETION_COMPLETE_PASS || $completionstate == COMPLETION_COMPLETE),
        "completedfail" => isset($completionstate) && $completionstate == COMPLETION_COMPLETE_FAIL,
        "viewurl" => '',
        "backupurl" => has_capability('moodle/backup:backupactivity', $modulecontext) ? new moodle_url(
            '/backup/backup.php',
            [
                'cm' => $cm->id,
                'id' => $course->id,
            ]
        ) : '',
        "restoreurl" => has_capability('moodle/restore:restoreactivity', $modulecontext) ? new moodle_url(
            '/backup/restorefile.php',
            ['contextid' => $modulecontext->id]
        ) : '',
        "bs" => $CFG->branch >= 500 ? '-bs' : '',
        "hascourseindex" => !empty($courseindex),
        "allowdeleteprogress" => $allowdeleteprogress && !is_guest($modulecontext),
    ];
    echo $OUTPUT->render_from_template('mod_interactivevideo/pagenav', $datafortemplate);
}

// Custom poster image.
if (isset($moduleinstance->displayoptions['usecustomposterimage']) && $moduleinstance->displayoptions['usecustomposterimage']) {
    $fs = get_file_storage();
    $posterfiles = $fs->get_area_files(
        $modulecontext->id,
        'mod_interactivevideo',
        'posterimage',
        0,
        'filesize DESC',
        false
    );
    $posterfiles = reset($posterfiles);
    if ($posterfiles) {
        $moduleinstance->posterimage = moodle_url::make_pluginfile_url(
            $posterfiles->get_contextid(),
            $posterfiles->get_component(),
            $posterfiles->get_filearea(),
            $posterfiles->get_itemid(),
            $posterfiles->get_filepath(),
            $posterfiles->get_filename()
        )->out();
    }
}

// A video whose source has a thumbnail, with no poster of its own: the stable address of that thumbnail.
$moduleinstance->posterimage = \mod_interactivevideo\local\videosource\dispatch::poster_or_thumbnail(
    (string) $moduleinstance->posterimage,
    (int) $cm->id,
    (string) $moduleinstance->videourl
);

// Fallback poster image.
if (empty($moduleinstance->posterimage) && optional_param('mobileapp', 0, PARAM_INT) == 1) {
    // Mobile app has no poster image.
    $moduleinstance->posterimage = $OUTPUT->get_generated_image_for_id($cm->id);
}

/* The column should hold a URL, but older rows may hold anything a PARAM_TEXT or PARAM_RAW field
   accepted, and it is often filled from a provider's oEmbed thumbnail. Normalised once here so both
   sinks below, the start screen template and the hidden img the player reads its poster from, get the
   same value; anything that is not a URL falls back to the generated image. PARAM_URL keeps
   parentheses, quotes and whitespace, which end the template's url(), so those are percent-encoded. */
$moduleinstance->posterimage = \mod_interactivevideo\local\sink_text::css_url(
    clean_param($moduleinstance->posterimage ?? '', PARAM_URL)
);

if (!isset($moduleinstance->displayoptions['beforecompletion'])) {
    $defaultappearance = [
        'useoriginalvideocontrols' => $moduleinstance->displayoptions['useoriginalvideocontrols'],
        'hidemainvideocontrols' => $moduleinstance->displayoptions['hidemainvideocontrols'],
        'interactionbar' => $moduleinstance->displayoptions['hideinteractions'] ? 0 : 1,
        'progressbar' => 1,
        'chaptertoggle' => $moduleinstance->displayoptions['disablechapternavigation'] ? 0 : 1,
        'chaptertitle' => 1,
        'timestamp' => 1,
        'rewind' => 0,
        'forward' => 0,
        'captions' => 1,
        'playbackrate' => 1,
        'quality' => 1,
        'mute' => 1,
        'share' => 1,
        'expand' => 1,
        'fullscreen' => 1,
    ];
    $moduleinstance->displayoptions['beforecompletion'] = $defaultappearance;
    $moduleinstance->displayoptions['aftercompletion'] = $defaultappearance;

    $defaultbehavior = [
        'preventskipping' => 0,
        'preventseeking' => 0,
        'disableinteractionclick' => 0,
        'disableinteractionclickuntilcompleted' => 0,
    ];
    $moduleinstance->displayoptions['beforecompletionbehavior'] = $defaultbehavior;
    $moduleinstance->displayoptions['aftercompletionbehavior'] = $defaultbehavior;
}

// Display options based on completion.
if (isset($completed) && $completed) {
    $appearance = $moduleinstance->displayoptions['aftercompletion'];
    $behavior = $moduleinstance->displayoptions['aftercompletionbehavior'];
} else {
    $appearance = $moduleinstance->displayoptions['beforecompletion'];
    $behavior = $moduleinstance->displayoptions['beforecompletionbehavior'];
}

foreach ($appearance as $key => $value) {
    if ($key == 'interactionbar') {
        $moduleinstance->displayoptions['hideinteractions'] = $value ? 0 : 1;
    } else if ($key == 'chaptertoggle') {
        $moduleinstance->displayoptions['disablechapternavigation'] = $value ? 0 : 1;
    }
    $moduleinstance->displayoptions[$key] = $value;
}
foreach ($behavior as $key => $value) {
    $moduleinstance->displayoptions[$key] = $value;
}

unset(
    $moduleinstance->displayoptions['beforecompletion'],
    $moduleinstance->displayoptions['beforecompletionbehavior'],
    $moduleinstance->displayoptions['aftercompletion'],
    $moduleinstance->displayoptions['aftercompletionbehavior']
);

// Display player.
$datafortemplate = [
    "darkmode" => $moduleinstance->displayoptions['darkmode'] == '1',
    "displayasstartscreen" => $moduleinstance->displayasstartscreen,
    "hasintro" => !empty($moduleinstance->intro),
    "intro" => format_module_intro('interactivevideo', $moduleinstance, $cm->id),
    "hasendscreentext" => !empty($moduleinstance->endscreentext),
    "endscreentext" => $endcontent,
    "html5" => $moduleinstance->type == 'html5video' ? true : false,
    "title" => format_string($moduleinstance->name),
    "displayoptions" => $moduleinstance->displayoptions,
    "posterimage" => $moduleinstance->posterimage,
    "completed" => isset($completed) && $completed,
    "bs" => $CFG->branch >= 500 ? '-bs' : '',
    'square' => $moduleinstance->displayoptions['squareposterimage'] ?? false,
    "useembedly" => in_array($moduleinstance->type, ['bunnystream', 'viostream'])
        || get_config('mod_interactivevideo', 'enableembedly'),
    "courseindex" => $courseindex,
    "hascourseindex" => !empty($courseindex) && $rendernav,
    "watermark" => \mod_interactivevideo\local\watermark::for_user($USER),
];

// The activity's outcomes, and where the learner stands on each. Both screens are rendered
// now and refreshed in place as progress is saved.
$outcomerows = \mod_interactivevideo\local\outcome_mapping::screen_rows(
    'interactivevideo',
    (int) $cm->instance,
    (int) $USER->id,
    $modulecontext
);
$showoutcomesonstartscreen = !empty($outcomerows)
    && !empty($moduleinstance->displayoptions['showoutcomesonstartscreen']);
$showoutcomesonendscreen = !empty($outcomerows)
    && !empty($moduleinstance->displayoptions['showoutcomesonendscreen']);
$datafortemplate['outcomes'] = $outcomerows;
$datafortemplate['showoutcomesonstartscreen'] = $showoutcomesonstartscreen;
$datafortemplate['showoutcomesonendscreen'] = $showoutcomesonendscreen;
$datafortemplate['startscreendocument'] = !empty($moduleinstance->displayasstartscreen) || $showoutcomesonstartscreen;
$datafortemplate['endscreendocument'] = !empty($moduleinstance->endscreentext) || $showoutcomesonendscreen;
// The description is shown on the start screen only when the teacher asked for it.
$datafortemplate['showintro'] = !empty($moduleinstance->displayasstartscreen)
    && !empty($datafortemplate['hasintro']);
$datafortemplate['hascontent'] = $datafortemplate['showintro'] || $showoutcomesonstartscreen;
$posterurl = $moduleinstance->posterimage != "" ? $moduleinstance->posterimage : $OUTPUT->get_generated_image_for_id($cm->id);

if ($startscreenonly) {
    $datafortemplate['startscreenonly'] = true;
    $datafortemplate['posterimage'] = $posterurl;
    $datafortemplate['cmid'] = $cm->id;
    $datafortemplate['courseid'] = $course->id;
    $datafortemplate['contextid'] = $modulecontext->id;
    echo $OUTPUT->render_from_template('mod_interactivevideo/player/startscreenpage', $datafortemplate);
    // The launch module that handles play is loaded by hook_callbacks::launch_player_modal().
    echo $OUTPUT->footer();
    die;
}

echo $OUTPUT->render_from_template('mod_interactivevideo/player/player', $datafortemplate);

echo '<div id="iv-m-version" data-value="' . $CFG->branch . '"></div>';

$PAGE->requires->js_call_amd('mod_interactivevideo/viewannotation', 'init', [
    $url, // Video URL.
    $cm->id, // Course module id from coursemodule table.
    $cm->instance, // Activity id from interactivevideo table.
    $course->id,
    $preview ? 1 : $USER->id, // User id.
    $moduleinstance->starttime,
    $moduleinstance->endtime,
    $moduleinstance->completionpercentage, // Completion condition percentage.
    $gradeitem ? $gradeitem->iteminstance : 0, // Grade item instance from grade_items table.
    $gradeitem ? $gradeitem->grademax : 0, // Grade item maximum grade, which is set in mod_form.
    $moduleinstance->type, // Interactive video type (e.g. vimeo, wistia, etc.).
    isset($moduleinstance->displayoptions['preventskipping']) && $moduleinstance->displayoptions['preventskipping']
        && !$isstaffeditor
        ? true : false, // Prevent skipping, applicable to student only.
    $moment, // Current time in seconds.
    null, // Display options array set in mod_form.
    '', // Token: no longer issued; the slot keeps the player's positional arguments.
    $moduleinstance->extendedcompletion, // Extended completion settings.
    $preview, // Preview mode.
    $datafortemplate['completed'] ?? false, // Completed status.
    $isstaffeditor ? true : false, // Is editor.
]);
/* The interactions, the viewer's progress and the content types are printed into the page so the
   player does not fetch them through ajax.php at start: each such call is a full Moodle bootstrap,
   and they queue on the user's session. viewannotation.js falls back to those ajax actions when a
   block is absent.

   Encoded with the HEX flags so no value can close the textarea it sits in, whatever an author put
   in an interaction's content, and no entity in a value is decoded by the textarea into markup.
   Every JSON block printed into a textarea, here and on the other pages, uses the same flags. */
$inlineflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$inlineitems = interactivevideo_util::get_items_for_viewer($cm->instance, $modulecontext);
$inlineprogress = interactivevideo_util::get_progress(
    $cm->instance,
    $preview ? 1 : $USER->id,
    $preview
);
echo '<textarea id="ivinititems" style="display: none;">' . json_encode($inlineitems, $inlineflags) . '</textarea>';
echo '<textarea id="ivinitprogress" style="display: none;">' . json_encode($inlineprogress, $inlineflags) . '</textarea>';
echo '<textarea id="ivinitcontenttypes" style="display: none;">'
    . json_encode(interactivevideo_util::get_all_activitytypes(true), $inlineflags) . '</textarea>';
echo '<textarea id="ivinitcaptions" style="display: none;">' . json_encode($captiontracks, $inlineflags) . '</textarea>';
echo '<textarea id="doptions" style="display: none;">' . json_encode($moduleinstance->displayoptions, $inlineflags) . '</textarea>';
// The player reads the title back with val(), as text.
echo '<textarea id="titlehidden" style="display: none;">'
    . s(\mod_interactivevideo\local\sink_text::plain_name($moduleinstance->name)) . '</textarea>';
echo '<img id="posterimagehidden" style="display: none;" src="' . s($posterurl) . '" alt="">';
echo $OUTPUT->footer();
