# PF_COURSE_END_SCREEN_OPEN: the course defaults are served to a holder of the capability who may not enter the course.
BEGIN {
    $from = q~        require_login($course, true);
        // As staff:~;
    $to = q~        // Mutated: no login.
        // As staff:~;
}
s/\Q$from\E/$to/;
