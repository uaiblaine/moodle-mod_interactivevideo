# CC_LIB_CACHE_ONLY: the appearance and behaviour section reads the course defaults from the cache alone again.
BEGIN {
    $from = q~        $coursedefaults = \interactivevideo_util::get_course_settings((int) $current->course);
        if (!empty((array) $coursedefaults) && get_config('mod_interactivevideo', 'enablecoursesettings')) {~;
    $to = q~        $coursedefaults = \cache::make('mod_interactivevideo', 'interactivevideo_settings')->get($current->course);
        if ($coursedefaults && get_config('mod_interactivevideo', 'enablecoursesettings')) {~;
}
s/\Q$from\E/$to/;
