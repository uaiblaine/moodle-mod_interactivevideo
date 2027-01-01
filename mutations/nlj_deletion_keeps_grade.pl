# NLJ_deletion_keeps_grade: Deleting a learner's progress leaves the grade.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::update_grade_from_xp($cm->instance, $courseid, (int) $record->userid, 0.0, 0.0);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
