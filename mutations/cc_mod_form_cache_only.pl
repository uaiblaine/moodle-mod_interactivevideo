# CC_MOD_FORM_CACHE_ONLY: the activity form reads the course defaults from the cache alone again, as before 2026112005.
BEGIN {
    $from = q~            $settings = \interactivevideo_util::get_course_settings((int) $current->course);
            $coursecontext = \context_course::instance($current->course);
            if (!empty((array) $settings)) {~;
    $to = q~            $settings = \cache::make('mod_interactivevideo', 'interactivevideo_settings')->get($current->course);
            $coursecontext = \context_course::instance($current->course);
            if ($settings) {~;
}
s/\Q$from\E/$to/;
