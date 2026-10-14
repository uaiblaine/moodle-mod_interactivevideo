# RK_no_grade_after_commit: Write no grade after a merge or a repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\interactivevideo_util::update_grade_from_xp($interactivevideo, $cm->course, $userid, $record->xp, $totalmax);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
