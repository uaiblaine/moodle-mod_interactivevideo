# pf_course_end_screen_open: The course defaults are served without require_login().
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_login($course, true);
        // As staff: require_login() admits~;
    $to = q~        // Mutated: no login.
        // As staff: require_login() admits~;
}
s/\Q$from\E/$to/;
