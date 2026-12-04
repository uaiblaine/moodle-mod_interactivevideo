# ST02_hidden_course_entered: A hidden course is entered as staff without viewhiddencourses.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context)) {
            return false;
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
