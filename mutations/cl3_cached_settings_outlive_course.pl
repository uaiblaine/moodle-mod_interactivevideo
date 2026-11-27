# CL3_cached_settings_outlive_course: deleting a course leaves its settings in the shared cache.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \interactivevideo_util::invalidate_course_settings($courseid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
