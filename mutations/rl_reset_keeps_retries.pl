# RL_RESET_KEEPS_RETRIES: a course reset of completion leaves the course's learners on the retry list.
BEGIN {
    $from = q~        \mod_interactivevideo\local\reconciler_state::forget_learners(
            $DB->get_fieldset('interactivevideo', 'id', ['course' => $courseid])
        );~;
    $to = q~        // Mutated: the retry entries stay.~;
}
s/\Q$from\E/$to/;
