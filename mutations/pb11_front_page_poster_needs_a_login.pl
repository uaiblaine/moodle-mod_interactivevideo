# PB11_front_page_poster_needs_a_login: A visitor is sent to the login for a poster the front page shows them.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~require_course_login($course, true, null, false)~;
    $to = q~require_login($course, true, null, false)~;
}
s/\Q$from\E/$to/;
