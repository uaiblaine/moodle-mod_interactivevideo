# PF_COURSE_END_SCREEN_OPEN: the course default end screen is served to anyone, outside the course too.
BEGIN {
    $from = q~            require_login($course, true);~;
    $to = q~            // Mutated: no login.~;
}
s/\Q$from\E/$to/;
