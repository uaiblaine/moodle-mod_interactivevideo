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

namespace mod_interactivevideo\completion;

use core_completion\activity_custom_completion;

/**
 * Class custom_completion
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class custom_completion extends activity_custom_completion {
    /**
     * Plugins with completion.
     *
     * @var array
     */
    public $subplugins = [];

    /**
     * activity_custom_completion constructor.
     *
     * @param cm_info $cm
     * @param int $userid
     * @param array|null $completionstate The current state of the core completion criteria
     */
    public function __construct(\cm_info $cm, int $userid, ?array $completionstate = null) {
        $this->subplugins = \mod_interactivevideo\local\installed_contenttypes::get_enabled_classes('ivcompletion');
        parent::__construct($cm, $userid, $completionstate);
    }

    /**
     * Fetches the completion state for a given completion rule.
     *
     * Routes every read of derive_state() to the primary database. Core calls this whenever it
     * re-derives activity completion (save, view, grade change, bulk recalculation) and stores the
     * answer in course_modules_completion, so on a site with a read replica a copy that predates
     * the learner's last save would revoke a completion they earned. The whole derivation is
     * wrapped because the content types' ivcompletion classes it dispatches to read
     * interactivevideo_log and interactivevideo_items themselves. A pin made through
     * mark_tables_for_primary() lasts only the configured replica latency, so derive_state()
     * re-arms it before each decisive read; {@see \interactivevideo_util::read_from_primary()}.
     *
     * @param string $rule The completion rule.
     * @return int The completion state.
     */
    public function get_state(string $rule): int {
        global $CFG;

        // Not autoloaded, and not every path that re-derives completion has loaded it already.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        return \interactivevideo_util::read_from_primary(
            function () use ($rule) {
                return $this->derive_state($rule);
            },
            'interactivevideo_completion',
            'interactivevideo_log',
            'interactivevideo_items',
            'interactivevideo',
            \mod_interactivevideo\local\watch\recorder::SUMMARIES
        );
    }

    /**
     * Derive the state for one rule, reading whatever the rule needs.
     *
     * Only ever called through get_state(), which routes the reads made here — and by the
     * subplugin classes this dispatches to — at the primary database.
     *
     * @param string $rule The completion rule.
     * @return int The completion state.
     * @throws \moodle_exception When the rule is not used by this activity.
     */
    private function derive_state(string $rule): int {
        global $DB, $CFG;

        if (!$this->is_defined($rule)) {
            return COMPLETION_COMPLETE;
        }

        if (!$this->is_available($rule)) {
            throw new \moodle_exception("Custom completion rule '$rule' is not used by this activity.");
        }

        if ($rule === 'completionpercentage') {
            $userid = $this->userid;
            $cm = $this->cm;
            $completionpercentage = $cm->customdata['customcompletionrules']['completionpercentage'];
            // We must take into account the start and end times of the video as well.
            // Interactions the learner cannot reach must not count towards completion. The
            // rule is shared with the grade calculation so the two can never disagree.
            require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
            $relevantitems = \interactivevideo_util::get_reachable_gradable_items(
                $cm->instance,
                \context_module::instance($cm->id)->id
            );

            $relevantitems = array_map(function ($item) {
                return $item->id;
            }, $relevantitems);

            /* Re-armed: a pin lasts only the configured replica latency, and the item lookup above
               can outlive it. */
            \interactivevideo_util::pin_tables_to_primary('interactivevideo_completion');
            $usercompletion = $DB->get_field(
                'interactivevideo_completion',
                'completeditems',
                ['userid' => $userid, 'cmid' => $cm->instance]
            );
            if (!$usercompletion) {
                return COMPLETION_INCOMPLETE;
            }
            $usercompletion = json_decode($usercompletion, true);
            /* The rounded percentage the completion row stores and stamps its completion instant from, so the
               activity completes exactly when the report says it does (2 of 3 is 67, not 66.67). */
            $usercompletion = \interactivevideo_util::calculate_completion_percentage(
                is_array($usercompletion) ? $usercompletion : [],
                array_fill_keys(array_map('strval', $relevantitems), 0)
            );
            if ($usercompletion >= $completionpercentage) {
                return COMPLETION_COMPLETE;
            }
            return COMPLETION_INCOMPLETE;
        } else if ($rule === 'watchedpercent') {
            /* What the server credited of the video, never the player's position or percentage: the summary row of
               \mod_interactivevideo\local\watch\recorder, written under its row lock, read here from the primary. */
            \interactivevideo_util::pin_tables_to_primary(\mod_interactivevideo\local\watch\recorder::SUMMARIES);
            $required = (int) $this->cm->customdata['customcompletionrules']['watchedpercent'];
            $measured = \mod_interactivevideo\local\watch\recorder::user_percent($this->cm, $this->userid);
            return $required > 0 && $measured >= $required ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE;
        } else if ($rule === 'watchtillend') {
            $userid = $this->userid;
            $cm = $this->cm;
            // Re-armed for the same reason as the completionpercentage read above.
            \interactivevideo_util::pin_tables_to_primary('interactivevideo_completion');
            $usercompletion = $DB->get_field(
                'interactivevideo_completion',
                'timeended',
                ['userid' => $userid, 'cmid' => $cm->instance]
            );
            if (!$usercompletion) {
                return COMPLETION_INCOMPLETE;
            }
            if ($usercompletion > 0) {
                return COMPLETION_COMPLETE;
            }
            return COMPLETION_INCOMPLETE;
        } else {
            // The companion classes read the log and items tables directly; re-arm for them too.
            \interactivevideo_util::pin_tables_to_primary(
                'interactivevideo_completion',
                'interactivevideo_log',
                'interactivevideo_items'
            );
            foreach ($this->subplugins as $class) {
                if ($class::get_state($rule, $this->cm, $this->userid)) {
                    return COMPLETION_COMPLETE;
                }
            }
            return COMPLETION_INCOMPLETE;
        }
    }

    /**
     * Fetch the list of custom completion rules that this module defines.
     *
     * @return array
     */
    public static function get_defined_custom_rules(): array {
        $rules = ['completionpercentage', 'watchtillend', 'watchedpercent'];
        foreach (\mod_interactivevideo\local\installed_contenttypes::get_enabled_classes('ivcompletion') as $class) {
            $rules = $class::get_defined_custom_rules($rules);
        }
        return $rules;
    }

    /**
     * Returns an associative array of the descriptions of custom completion rules.
     *
     * @return array
     */
    public function get_custom_rule_descriptions(): array {
        $completionpercentage = $this->cm->customdata['customcompletionrules']['completionpercentage'];
        $description = [
            'completionpercentage' => get_string('completiondetail:percentage', 'interactivevideo', $completionpercentage),
            'watchtillend' => get_string('completiondetail:watchtillend', 'interactivevideo'),
            'watchedpercent' => get_string(
                'completiondetail:watchedpercent',
                'interactivevideo',
                (int) ($this->cm->customdata['customcompletionrules']['watchedpercent'] ?? 0)
            ),
        ];
        $extendedcompletion = $this->get_extended_completion();
        // Filter out the conditions that are no longer available.
        $allcustomrules = $this->get_defined_custom_rules();
        $nonexistentrules = array_diff(array_keys($extendedcompletion), $allcustomrules);
        foreach ($nonexistentrules as $rule) {
            $description[$rule] = get_string('completiondetail:nonexistent', 'interactivevideo', $rule);
            unset($extendedcompletion[$rule]);
        }
        foreach ($this->subplugins as $class) {
            $description = $class::get_descriptions($description, $extendedcompletion);
        }
        return $description;
    }

    /**
     * Returns an array of all completion rules, in the order they should be displayed to users.
     *
     * @return array
     */
    public function get_sort_order(): array {
        $customrules = $this->get_defined_custom_rules();
        // What if we restore the module from other sites with custom ivplugins and we don't have the plugin anymore?
        $extendedcompletion = $this->get_extended_completion();
        $customrules = array_merge($customrules, array_keys($extendedcompletion));
        // Add completionview as the first element.
        array_unshift($customrules, 'completionview');
        $customrules[] = 'completionusegrade';
        $customrules[] = 'completionpassgrade';
        return $customrules;
    }

    /**
     * The activity's extended completion conditions, keyed by rule name.
     *
     * The form and the CSV import both store an empty string when no extended condition is set, so
     * anything that does not decode to an array means no conditions.
     *
     * @return array Rule name => value.
     */
    private function get_extended_completion(): array {
        $decoded = json_decode((string) ($this->cm->customdata['extendedcompletion'] ?? ''), true);
        return is_array($decoded) ? $decoded : [];
    }
}
