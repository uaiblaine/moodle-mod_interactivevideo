# DU15_cache_cleared_per_activity: the course cache is cleared as each activity is made.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $data['coursemodule'] = $cmid = $DB->insert_record('course_modules', $d);
~;
    $to = q~            $data['coursemodule'] = $cmid = add_course_module($d);
~;
}
s/\Q$from\E/$to/;
