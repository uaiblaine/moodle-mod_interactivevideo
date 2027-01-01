# RL_COURSE_DELETE_KEEPS_RETRIES: the course deletion hook leaves the course's learners on the retry list.
BEGIN {
    $from = q~        local\reconciler_state::forget_learners(
            $DB->get_fieldset('interactivevideo', 'id', ['course' => $hook->course->id])
        );~;
    $to = q~        // Mutated: the retry entries stay.~;
}
s/\Q$from\E/$to/;
