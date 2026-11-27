# CL1_settings_outlive_course: deleting a course leaves its settings row.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $DB->delete_records('interactivevideo_settings', ['courseid' => $courseid]);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
