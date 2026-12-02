# K22S_staff_visibility: a hidden course is entered by anybody actively enrolled in it.
BEGIN {
    $from = q~        if (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context)) {
            return false;
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
