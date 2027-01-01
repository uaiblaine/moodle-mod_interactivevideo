# GVD_core_rule_course_mode: Core is asked at course level, so the course's group mode decides instead of the activity's.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return groups_user_groups_visible($course, $userid, $cm);~;
    $to = q~return groups_user_groups_visible($course, $userid);~;
}
s/\Q$from\E/$to/;
