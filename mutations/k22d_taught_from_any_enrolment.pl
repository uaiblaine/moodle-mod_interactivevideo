# K22D_taught_from_any_enrolment: "courses I teach" counts enrolments that grant no access.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        foreach (enrol_get_users_courses($userid, true) as $course) {~;
    $to = q~        foreach (enrol_get_users_courses($userid, false) as $course) {~;
}
s/\Q$from\E/$to/;
