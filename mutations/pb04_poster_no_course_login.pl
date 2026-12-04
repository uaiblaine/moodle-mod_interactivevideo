# PB04_poster_no_course_login: The poster does not ask a login to the course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    require_login($course, true);
    $cminfo = cm_info::create($cm);
~;
    $to = q~    $cminfo = cm_info::create($cm);
~;
}
s/\Q$from\E/$to/;
