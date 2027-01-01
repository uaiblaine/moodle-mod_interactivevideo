# PF_COURSE_END_SCREEN_OPEN: the course defaults are served to a holder of the capability who may not enter the course.
BEGIN {
    $from = q~        require_login($course, true);
        if (!has_any_capability(~;
    $to = q~        // Mutated: no login.
        if (!has_any_capability(~;
}
s/\Q$from\E/$to/;
