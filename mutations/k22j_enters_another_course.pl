# K22J_enters_another_course: get_cm_by_courseid enters the site course and lists the posted one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~course_entry::require_capability($courseid, 'mod/interactivevideo:edit');~;
    $to = q~course_entry::require_capability(SITEID, 'mod/interactivevideo:edit');~;
}
s/\Q$from\E/$to/;
