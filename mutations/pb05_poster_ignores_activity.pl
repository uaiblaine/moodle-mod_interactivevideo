# PB05_poster_ignores_activity: The poster of a hidden activity is served to whoever enters the course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    if (!$cminfo->uservisible && !$cminfo->is_visible_on_course_page()) {
~;
    $to = q~    if (false) {
~;
}
s/\Q$from\E/$to/;
