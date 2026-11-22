# VI_state_course_completion_off: The state probe takes a course with completion off.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~JOIN {course} co ON co.id = cm.course AND co.enablecompletion = 1~;
    $to = q~JOIN {course} co ON co.id = cm.course~;
}
s/\Q$from\E/$to/;
