# CL2_defaults_outlive_course: deleting a course leaves its interaction defaults.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $DB->delete_records('interactivevideo_defaults', ['courseid' => $courseid]);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
