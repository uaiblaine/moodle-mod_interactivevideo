# UB_course_unchecked: --courseid names a course nobody checked exists.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$DB->record_exists('course', ['id' => $courseid])) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
