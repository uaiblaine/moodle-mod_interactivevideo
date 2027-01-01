# NLK_batch_deletion_keeps_grades: Deleting several learners' progress leaves their grades.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            self::update_grade_from_xp($cm->instance, $courseid, $userid, 0.0, 0.0);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
