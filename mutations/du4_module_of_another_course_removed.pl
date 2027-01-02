# DU4_module_of_another_course_removed: the module is removed though it is in another course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            'id' => (int) $uploadinfo->coursemodule,
            'course' => $courseid,
~;
    $to = q~            'id' => (int) $uploadinfo->coursemodule,
~;
}
s/\Q$from\E/$to/;
